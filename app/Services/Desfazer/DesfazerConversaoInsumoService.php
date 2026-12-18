<?php

namespace App\Services\Desfazer;

use App\Models\ConversaoInsumo;
use App\Models\Desfazer;
use App\Models\Insumo;
use App\Services\Acesso;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * E4-A4.06 (LP28): desfazer a mudança de unidade do insumo ("A Vacina contra aftosa volta a contar por frasco: as 600 doses voltam a ser
 * 12 frascos"). A conversão original não muda (INV-026): o desfazer é um fato novo. Numa transação, sob a trava do insumo:
 *  - a linha `conversao_insumo` em `desfazeres` e o evento `conversao_de_insumo_desfeita`;
 *  - a unidade, o valor de referência e o cadastro da embalagem de antes (o insumo não tinha embalagem, LP25) e a quantidade dividida pelo fator.
 *
 * Recusa, com as frases da FES1 e sem efeito, se o estoque já mudou na unidade nova: veio depois da conversão algum uso, compra ou
 * vacina que não foi desfeito, ou foi desfeito (depois dela) um movimento de antes dela. Também recusa se veio outra conversão depois
 * (a frase é nova, relatada à sessão principal).
 *
 * Ordem das travas: o insumo (a primeira consulta); as leituras comuns vêm depois; a fazenda por último, no evento. O "hoje" da fazenda
 * nasce antes da transação.
 */
class DesfazerConversaoInsumoService
{
    use RegistraEventoDominio;

    /** @return array{reenvio_detectado: bool, desfazer: Desfazer, conversao: ConversaoInsumo, insumo: Insumo} */
    public function desfazer(int $usuarioId, int $fazendaId, int $conversaoId, string $chave): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->pelaChave($fazendaId, $chave, $conversaoId)) {
            return $this->reenvio($existente);
        }

        $hoje = HojeDaFazenda::de($fazendaId);

        // O insumo da conversão não muda: lido fora da transação para travá-lo antes de qualquer outra leitura.
        $insumoId = ConversaoInsumo::where('id', $conversaoId)->where('fazenda_id', $fazendaId)->value('insumo_id');
        if ($insumoId === null) {
            throw new DomainException('Mudança de unidade não encontrada.');
        }

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $conversaoId, $chave, $insumoId, $hoje) {
                $insumo = Insumo::where('id', $insumoId)->where('fazenda_id', $fazendaId)->lockForUpdate()->firstOrFail();

                // Com o insumo travado, ninguém mais mexe no estoque dele: as leituras comuns daqui em diante já veem o último commit.
                $conversao = ConversaoInsumo::where('id', $conversaoId)->where('fazenda_id', $fazendaId)->firstOrFail();
                if ($jaDesfeita = Desfazer::where('tipo', 'conversao_insumo')->where('registro_id', $conversao->id)->first()) {
                    throw new DomainException('Esta mudança de unidade já foi desfeita em '.Carbon::createFromFormat('!Y-m-d', $hoje->diaDe($jaDesfeita->created_at))->format('d/m/Y').'.');
                }

                $this->conferirQueOEstoqueNaoMudou($conversao);

                // Nada mexeu no estoque depois da mudança (conferido acima): ele volta ao que era, sem dividir pelo fator. A divisão não
                // fecha com fator quebrado (1,25 saco x 0,5 = 0,63 kg, que voltaria como 1,26).
                $insumo->update([
                    'quantidade' => (float) $conversao->quantidade_antes,
                    'unidade' => $conversao->unidade_antes,
                    'valor_referencia' => $conversao->valor_referencia_antes,
                    'embalagem' => null,
                    'embalagem_plural' => null,
                    'quantidade_por_embalagem' => null,
                    'preco_embalagem_referencia' => null,
                ]);

                $desfazer = Desfazer::create([
                    'fazenda_id' => $fazendaId,
                    'tipo' => 'conversao_insumo',
                    'registro_id' => $conversao->id,
                    'ocorrencia' => 1,
                    'usuario_id' => $usuarioId,
                    'detalhe' => ['insumo_id' => $insumo->id],
                    'chave_idempotencia' => $chave,
                ]);

                $this->registrarEvento('conversao_de_insumo_desfeita', $fazendaId, $chave, [
                    'tipo' => 'conversao_de_insumo_desfeita', 'insumo_id' => $insumo->id, 'conversao_id' => $conversao->id,
                    'desfazer_id' => $desfazer->id, 'unidade' => $conversao->unidade_antes,
                    'quantidade_antes' => (float) $conversao->quantidade_depois, 'quantidade_depois' => (float) $insumo->quantidade,
                    'fazenda_id' => $fazendaId,
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'desfazer' => $desfazer, 'conversao' => $conversao, 'insumo' => $insumo->fresh()];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->pelaChave($fazendaId, $chave, $conversaoId))) {
                return $this->reenvio($existente);
            }
            throw $e;
        }
    }

    /** As frases da FES1, com o substantivo de cada fato (LP38). */
    private function conferirQueOEstoqueNaoMudou(ConversaoInsumo $conversao): void
    {
        $insumoId = $conversao->insumo_id;
        $limiteItem = (int) $conversao->ultimo_item_compra_id;
        $limiteConsumo = (int) $conversao->ultimo_consumo_id;
        $limiteDesfeita = (int) $conversao->ultima_compra_desfeita_id;

        // Veio depois e não foi desfeito: a compra, o uso direto, a vacina.
        $compra = DB::table('compra_insumo_itens as i')
            ->join('compras_insumo as c', 'c.id', '=', 'i.compra_insumo_id')
            ->leftJoin('compras_insumo_desfeitas as d', 'd.compra_insumo_id', '=', 'c.id')
            ->where('i.insumo_id', $insumoId)->where('i.id', '>', $limiteItem)->whereNull('d.id')
            ->orderBy('i.id')->value('c.data_compra');
        if ($compra !== null) {
            throw new DomainException($this->houve('a compra', 'essa compra', $compra));
        }

        $usos = $this->consumosDepois($insumoId, '>', $limiteConsumo)->whereNull('d.id')->orderBy('k.id')->get(['k.data_consumo', 'e.id as evento_id']);
        $uso = $usos->firstWhere('evento_id', null);
        if ($uso !== null) {
            throw new DomainException($this->houve('o uso', 'esse uso', $uso->data_consumo));
        }
        $vacina = $usos->first();
        if ($vacina !== null) {
            throw new DomainException($this->houve('a vacina', 'essa vacina', $vacina->data_consumo));
        }

        // Um movimento de antes dela foi desfeito depois dela: o estoque já mudou na unidade nova.
        $compraDesfeita = DB::table('compra_insumo_itens as i')
            ->join('compras_insumo as c', 'c.id', '=', 'i.compra_insumo_id')
            ->join('compras_insumo_desfeitas as d', 'd.compra_insumo_id', '=', 'c.id')
            ->where('i.insumo_id', $insumoId)->where('i.id', '<=', $limiteItem)->where('d.id', '>', $limiteDesfeita)
            ->orderBy('d.id')->value('c.data_compra');
        if ($compraDesfeita !== null) {
            throw new DomainException($this->desfeito('a compra', 'desfeita', $compraDesfeita));
        }

        // O desfazer do uso depois da conversão: o id dele passa do `ultimo_desfazer_id` que a conversão guardou (LP26).
        $desfeitos = $this->consumosDepois($insumoId, '<=', $limiteConsumo)->whereNotNull('d.id')->where('d.id', '>', (int) $conversao->ultimo_desfazer_id)
            ->orderBy('k.id')->get(['k.data_consumo', 'e.id as evento_id']);
        if (($uso = $desfeitos->firstWhere('evento_id', null)) !== null) {
            throw new DomainException($this->desfeito('o uso', 'desfeito', $uso->data_consumo));
        }
        if (($vacina = $desfeitos->first()) !== null) {
            throw new DomainException($this->desfeito('a vacina', 'desfeita', $vacina->data_consumo));
        }

        $outra = ConversaoInsumo::where('insumo_id', $insumoId)->where('id', '>', $conversao->id)
            ->whereNotIn('id', DB::table('desfazeres')->where('tipo', 'conversao_insumo')->select('registro_id'))->exists();
        if ($outra) {
            throw new DomainException('Não dá para desfazer: depois da mudança, houve outra mudança de unidade. Desfaça essa mudança antes.');
        }
    }

    /** Os usos do insumo (`k`), com o desfazer deles (`d`) e o evento de saúde (`e`), se vieram da Saúde. */
    private function consumosDepois(int $insumoId, string $operador, int $limite): Builder
    {
        return DB::table('consumos_insumo as k')
            ->leftJoin('desfazeres as d', fn ($j) => $j->on('d.registro_id', '=', 'k.id')->where('d.tipo', '=', 'consumo_insumo'))
            ->leftJoin('eventos_saude as e', 'e.consumo_insumo_id', '=', 'k.id')
            ->where('k.insumo_id', $insumoId)->where('k.id', $operador, $limite);
    }

    private function houve(string $fato, string $esse, string $data): string
    {
        return "Não dá para desfazer: depois da mudança, houve {$fato} de {$this->dia($data)}. Desfaça {$esse} antes.";
    }

    private function desfeito(string $fato, string $participio, string $data): string
    {
        return "Não dá para desfazer: depois da mudança, {$fato} de {$this->dia($data)} foi {$participio}, e o estoque já mudou na unidade nova.";
    }

    private function dia(string $data): string
    {
        return Carbon::createFromFormat('!Y-m-d', substr($data, 0, 10))->format('d/m/Y');
    }

    private function pelaChave(int $fazendaId, string $chave, int $conversaoId): ?Desfazer
    {
        $existente = Desfazer::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente && ($existente->tipo !== 'conversao_insumo' || (int) $existente->registro_id !== $conversaoId)) {
            throw new DomainException('A chave de reenvio já pertence a outro desfazer: nenhum efeito aplicado.');
        }

        return $existente;
    }

    /** @return array{reenvio_detectado: bool, desfazer: Desfazer, conversao: ConversaoInsumo, insumo: Insumo} */
    private function reenvio(Desfazer $existente): array
    {
        $conversao = ConversaoInsumo::findOrFail($existente->registro_id);

        return ['reenvio_detectado' => true, 'desfazer' => $existente, 'conversao' => $conversao, 'insumo' => Insumo::findOrFail($conversao->insumo_id)];
    }
}
