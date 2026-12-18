<?php

namespace App\Services;

use App\Models\CompraInsumoItem;
use App\Models\ConsumoInsumo;
use App\Models\ConversaoInsumo;
use App\Models\Insumo;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\UnidadeDoInsumo;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * "Passar a contar pela unidade de dentro" (E4-A4.06; DE17, LP25, LP26, QP4 = A): o insumo em frasco, saco ou unidade, sem embalagem,
 * passa a ser contado em dose, mL, litro, kg ou m (12 frascos viram 600 doses). Numa transação, sob a trava do insumo:
 *  - a `quantidade` vezes o fator; a unidade nova; a embalagem com o nome da unidade de antes;
 *  - o `valor_referencia` dividido pelo fator (arredondado, só informativo) e o `preco_embalagem_referencia` com o de antes;
 *  - a `conversoes_insumo`, com o maior id de item de compra, de uso e de compra desfeita naquele momento (LP26), e o evento `insumo_convertido`.
 * O desfazer é o `Desfazer\DesfazerConversaoInsumoService`.
 *
 * Ordem das travas: o insumo (a primeira consulta); o limite do antes e do depois se lê só depois dela; a fazenda por último, no evento.
 */
class ConversaoInsumoService
{
    use RegistraEventoDominio;

    /** As unidades que se contam por embalagem e podem ser convertidas. */
    public const DE = ['frasco', 'saco', 'unidade'];

    /** As unidades de dentro, para onde se converte. */
    public const PARA = ['dose', 'ml', 'litro', 'kg', 'm'];

    /** @return array{reenvio_detectado: bool, conversao: ConversaoInsumo, insumo: Insumo} */
    public function converter(int $usuarioId, int $fazendaId, int $insumoId, string $unidadeNova, mixed $quantidadePorEmbalagem, ?string $embalagem, ?string $embalagemPlural, string $chave): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->pelaChave($fazendaId, $chave, $insumoId)) {
            return ['reenvio_detectado' => true, 'conversao' => $existente, 'insumo' => Insumo::findOrFail($existente->insumo_id)];
        }

        $embalagem = trim((string) $embalagem);
        $embalagemPlural = trim((string) $embalagemPlural);
        if (! in_array($unidadeNova, self::PARA, true)) {
            throw new DomainException('Escolha a unidade nova: '.$this->listaPara().'.');
        }
        // Arredonda antes de conferir: 0,004 vira 0, e o fator zero dividiria o valor de referência (como no Editar).
        if (! is_numeric($quantidadePorEmbalagem) || round((float) $quantidadePorEmbalagem, 2) <= 0) {
            throw new DomainException('Quanto vem em cada '.($embalagem === '' ? 'embalagem' : $embalagem).' tem de ser maior que zero.');
        }
        if ($embalagem === '' || $embalagemPlural === '') {
            throw new DomainException('Informe o nome da embalagem e o plural.');
        }
        if (mb_strlen($embalagem) > 30 || mb_strlen($embalagemPlural) > 30) {
            throw new DomainException('O nome da embalagem pode ter no máximo 30 letras.');
        }
        $fator = round((float) $quantidadePorEmbalagem, 2);

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $insumoId, $unidadeNova, $embalagem, $embalagemPlural, $fator, $chave) {
                $insumo = Insumo::where('id', $insumoId)->where('fazenda_id', $fazendaId)->lockForUpdate()->first();
                if (! $insumo) {
                    throw new DomainException('Insumo não encontrado.');
                }

                // O reenvio de quem esperou a trava (no molde do consumo).
                if ($existente = $this->pelaChave($fazendaId, $chave, $insumoId)) {
                    return ['reenvio_detectado' => true, 'conversao' => $existente, 'insumo' => $insumo];
                }

                if ($insumo->embalagem !== null || ! in_array($insumo->unidade, self::DE, true)) {
                    throw new DomainException("Só se passa a contar pela unidade de dentro o insumo em frasco, saco ou unidade, sem embalagem. {$insumo->nome} não está nesse caso.");
                }

                $antes = (float) $insumo->quantidade;
                $depois = round($antes * $fator, 2);
                $valorAntes = (float) $insumo->valor_referencia;

                $conversao = ConversaoInsumo::create([
                    'fazenda_id' => $fazendaId,
                    'insumo_id' => $insumo->id,
                    'unidade_antes' => $insumo->unidade,
                    'unidade_depois' => $unidadeNova,
                    'quantidade_por_embalagem' => $fator,
                    'quantidade_antes' => $antes,
                    'quantidade_depois' => $depois,
                    'valor_referencia_antes' => $valorAntes,
                    'ultimo_item_compra_id' => CompraInsumoItem::where('insumo_id', $insumo->id)->max('id'),
                    'ultimo_consumo_id' => ConsumoInsumo::where('insumo_id', $insumo->id)->max('id'),
                    'ultima_compra_desfeita_id' => DB::table('compras_insumo_desfeitas as d')
                        ->join('compra_insumo_itens as i', 'i.compra_insumo_id', '=', 'd.compra_insumo_id')
                        ->where('i.insumo_id', $insumo->id)->max('d.id'),
                    // Todo desfazer de uso (direto ou da Saúde) trava o insumo antes de gravar: o id maior é o que veio depois.
                    'ultimo_desfazer_id' => DB::table('desfazeres as d')
                        ->join('consumos_insumo as k', 'k.id', '=', 'd.registro_id')
                        ->where('d.tipo', 'consumo_insumo')->where('k.insumo_id', $insumo->id)->max('d.id'),
                    'usuario_id' => $usuarioId,
                    'chave_idempotencia' => $chave,
                ]);

                $insumo->update([
                    'quantidade' => $depois,
                    'unidade' => $unidadeNova,
                    'valor_referencia' => round($valorAntes / $fator, 2),
                    'preco_embalagem_referencia' => $valorAntes,
                    'embalagem' => $embalagem,
                    'embalagem_plural' => $embalagemPlural,
                    'quantidade_por_embalagem' => $fator,
                ]);

                $this->registrarEvento('insumo_convertido', $fazendaId, $chave, [
                    'tipo' => 'insumo_convertido', 'insumo_id' => $insumo->id, 'conversao_id' => $conversao->id,
                    'unidade_antes' => $conversao->unidade_antes, 'unidade_depois' => $unidadeNova,
                    'quantidade_por_embalagem' => $fator, 'quantidade_antes' => $antes, 'quantidade_depois' => $depois,
                    'fazenda_id' => $fazendaId,
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'conversao' => $conversao, 'insumo' => $insumo->fresh()];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->pelaChave($fazendaId, $chave, $insumoId))) {
                return ['reenvio_detectado' => true, 'conversao' => $existente, 'insumo' => Insumo::findOrFail($existente->insumo_id)];
            }
            throw $e;
        }
    }

    private function pelaChave(int $fazendaId, string $chave, int $insumoId): ?ConversaoInsumo
    {
        $existente = ConversaoInsumo::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente && (int) $existente->insumo_id !== $insumoId) {
            throw new DomainException('A chave de reenvio já pertence a outra operação: nenhum efeito aplicado.');
        }

        return $existente;
    }

    private function listaPara(): string
    {
        $nomes = array_map(fn (string $u) => UnidadeDoInsumo::nome($u, false), self::PARA);
        $ultimo = array_pop($nomes);

        return implode(', ', $nomes).' ou '.$ultimo;
    }
}
