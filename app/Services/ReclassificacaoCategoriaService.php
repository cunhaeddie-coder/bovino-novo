<?php

namespace App\Services;

use App\Models\Animal;
use App\Models\Papel;
use App\Models\ReclassificacaoCategoria;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\HojeDaFazenda;
use App\Support\Rebanho\FatoQueSegura;
use App\Support\Rebanho\FraseDoFato;
use App\Support\Rebanho\PresencaNoRebanho;
use App\Support\RotuloDoAnimal;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * O núcleo do Vertical 16 (Reclassificação em Lote — categoria), refeito na E4-A2.07 (RB4, desenho 6, LC2.19 a LC2.21): a mudança
 * tem o dia, trava os animais pela `Travas::animais`, passa pela `PresencaNoRebanho` e guarda em `antes` a categoria e a marca de
 * reprodução de cada animal, para o desfazer (`Desfazer\DesfazerReclassificacaoService`). Uma operação, não N (INV-010).
 *  - O futuro touro (marca `touro`) que vai para `adulto` ou `reprodutor` passa a `reprodutor` e perde a marca; o futuro rufião
 *    segue marcado (LC2.19).
 *  - O bezerro só sai de bezerro pela desmama, e ninguém vira bezerro à mão (LC2.21, QR1 com a A). O animal sem categoria muda
 *    (a leitura mais segura: ele não é bezerro).
 */
class ReclassificacaoCategoriaService
{
    use RegistraEventoDominio;

    public function buscar(int $usuarioId, int $reclassificacaoId): ?ReclassificacaoCategoria
    {
        $reclassificacao = ReclassificacaoCategoria::find($reclassificacaoId);
        if (! $reclassificacao) {
            return null;
        }

        if (! app(Acesso::class)->temPapel($usuarioId, $reclassificacao->fazenda_id, Papel::QUEM_OPERA)) {
            return null;
        }

        return $reclassificacao;
    }

    public function registrar(int $usuarioId, int $fazendaId, array $animalIds, string $categoriaNova, string $chaveIdempotencia, ?string $dia = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = ReclassificacaoCategoria::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
            return ['reenvio_detectado' => true, 'reclassificacao' => $existente];
        }

        if (empty($animalIds)) {
            throw new DomainException('Uma Reclassificação de Categoria precisa de pelo menos um animal.');
        }

        if (trim($categoriaNova) === '') {
            throw new DomainException('categoria_nova não pode ser vazia.');
        }

        $hoje = HojeDaFazenda::de($fazendaId);
        $dia = $dia === null ? $hoje->data() : PresencaNoRebanho::diaDoFato($dia);
        if ($dia > $hoje->data()) {
            throw new DomainException('A data não pode ser depois de hoje.');
        }
        $ids = array_values(array_unique(array_map('intval', $animalIds)));
        sort($ids);

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $animalIds, $ids, $categoriaNova, $chaveIdempotencia, $dia) {
                // E4-A2.07: os animais travados só pela chave, em ordem de id (DAp15); a fazenda e o `status` se conferem em PHP.
                $linhas = app(Travas::class)->animais($ids);
                if ($linhas->count() !== count($ids) || $linhas->contains(fn ($a) => (int) $a->fazenda_id !== $fazendaId || $a->status !== 'ativo')) {
                    throw new DomainException(
                        'Um ou mais animais pedidos não pertencem a esta Fazenda ou já não estão ativos — nenhum efeito parcial aplicado.'
                    );
                }

                // INV-072: o dia antes da chegada, o de dentro de um sumiço e o de depois da saída são recusados.
                PresencaNoRebanho::conferir($linhas, $dia);

                // LC2.21 (QR1, A): o bezerro só sai da categoria pela desmama e ninguém volta a bezerro por aqui. O pedido cai inteiro.
                if ($categoriaNova === 'bezerro') {
                    throw new DomainException('Nenhum animal volta a ser bezerro por aqui: desfaça a desmama dele.');
                }
                foreach ($linhas as $linha) {
                    if ($linha->categoria === 'bezerro') {
                        throw new DomainException(RotuloDoAnimal::de($linha->sexo, $linha->categoria, (int) $linha->id, true).' só deixa de ser '.($linha->sexo === 'femea' ? 'bezerra' : 'bezerro').' pela desmama.');
                    }
                }

                // LC2.20: a mudança com dia antes da última não desfeita do mesmo tipo, no mesmo animal, é recusada.
                $ultima = FatoQueSegura::primeiro($ids, date('Y-m-d', strtotime($dia.' +1 day')), [], ['reclassificacao_categoria']);
                if ($ultima !== null) {
                    throw new DomainException(FraseDoFato::daSaida($ultima));
                }

                // LC2.19: o futuro touro que vira adulto ou reprodutor passa a reprodutor e perde a marca.
                $antes = [];
                $paraTouro = [];
                foreach ($linhas as $linha) {
                    $antes[] = ['animal_id' => (int) $linha->id, 'categoria' => $linha->categoria, 'funcao_reprodutiva' => $linha->funcao_reprodutiva];
                    if ($linha->funcao_reprodutiva === Animal::FUNCAO_TOURO && in_array($categoriaNova, ['adulto', 'reprodutor'], true)) {
                        $paraTouro[] = (int) $linha->id;
                    }
                }
                $demais = array_values(array_diff($ids, $paraTouro));
                if ($demais !== []) {
                    Animal::whereIn('id', $demais)->update(['categoria' => $categoriaNova]);
                }
                foreach ($paraTouro as $id) {
                    Animal::where('id', $id)->firstOrFail()->update(['categoria' => 'reprodutor', 'funcao_reprodutiva' => null]);
                }

                $reclassificacao = ReclassificacaoCategoria::create([
                    'fazenda_id' => $fazendaId,
                    'animal_ids' => array_values($animalIds),
                    'categoria_nova' => $categoriaNova,
                    'data' => $dia,
                    'antes' => $antes,
                    'chave_idempotencia' => $chaveIdempotencia,
                ]);

                $this->registrarEvento('reclassificacao_categoria_registrada', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'reclassificacao_categoria_registrada', 'reclassificacao_id' => $reclassificacao->id,
                    'animal_ids' => array_values($animalIds), 'categoria_nova' => $categoriaNova, 'data' => $dia,
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'reclassificacao' => $reclassificacao];
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                return ['reenvio_detectado' => true, 'reclassificacao' => ReclassificacaoCategoria::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->firstOrFail()];
            }
            throw $e;
        }
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
