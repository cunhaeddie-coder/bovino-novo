<?php

namespace App\Services;

use App\Models\Animal;
use App\Models\Papel;
use App\Models\ReclassificacaoFinalidade;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\HojeDaFazenda;
use App\Support\Rebanho\FatoQueSegura;
use App\Support\Rebanho\FraseDoFato;
use App\Support\Rebanho\PresencaNoRebanho;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * O núcleo do Vertical 16 (Reclassificação em Lote — finalidade), refeito na E4-A2.07 (RB4, LC2.20): a mesma forma da categoria, com
 * o dia, a trava dos animais, a `PresencaNoRebanho` e o valor de antes de cada animal em `antes`. Uma operação, não N (INV-010).
 */
class ReclassificacaoFinalidadeService
{
    use RegistraEventoDominio;

    public function buscar(int $usuarioId, int $reclassificacaoId): ?ReclassificacaoFinalidade
    {
        $reclassificacao = ReclassificacaoFinalidade::find($reclassificacaoId);
        if (! $reclassificacao) {
            return null;
        }

        if (! app(Acesso::class)->temPapel($usuarioId, $reclassificacao->fazenda_id, Papel::QUEM_OPERA)) {
            return null;
        }

        return $reclassificacao;
    }

    public function registrar(int $usuarioId, int $fazendaId, array $animalIds, string $finalidadeNova, string $chaveIdempotencia, ?string $dia = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = ReclassificacaoFinalidade::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
            return ['reenvio_detectado' => true, 'reclassificacao' => $existente];
        }

        if (empty($animalIds)) {
            throw new DomainException('Uma Reclassificação de Finalidade precisa de pelo menos um animal.');
        }

        if (trim($finalidadeNova) === '') {
            throw new DomainException('finalidade_nova não pode ser vazia.');
        }

        $hoje = HojeDaFazenda::de($fazendaId);
        $dia = $dia === null ? $hoje->data() : PresencaNoRebanho::diaDoFato($dia);
        if ($dia > $hoje->data()) {
            throw new DomainException('A data não pode ser depois de hoje.');
        }
        $ids = array_values(array_unique(array_map('intval', $animalIds)));
        sort($ids);

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $animalIds, $ids, $finalidadeNova, $chaveIdempotencia, $dia) {
                // E4-A2.07: os animais travados só pela chave, em ordem de id (DAp15); a fazenda e o `status` se conferem em PHP.
                $linhas = app(Travas::class)->animais($ids);
                if ($linhas->count() !== count($ids) || $linhas->contains(fn ($a) => (int) $a->fazenda_id !== $fazendaId || $a->status !== 'ativo')) {
                    throw new DomainException(
                        'Um ou mais animais pedidos não pertencem a esta Fazenda ou já não estão ativos — nenhum efeito parcial aplicado.'
                    );
                }

                // INV-072: o dia antes da chegada, o de dentro de um sumiço e o de depois da saída são recusados.
                PresencaNoRebanho::conferir($linhas, $dia);

                // LC2.20: a mudança com dia antes da última não desfeita do mesmo tipo, no mesmo animal, é recusada.
                $ultima = FatoQueSegura::primeiro($ids, date('Y-m-d', strtotime($dia.' +1 day')), [], ['reclassificacao_finalidade']);
                if ($ultima !== null) {
                    throw new DomainException(FraseDoFato::daSaida($ultima));
                }

                $antes = [];
                foreach ($linhas as $linha) {
                    $antes[] = ['animal_id' => (int) $linha->id, 'finalidade' => $linha->finalidade];
                }
                // INV-010 — uma única operação, não N.
                Animal::whereIn('id', $ids)->update(['finalidade' => $finalidadeNova]);

                $reclassificacao = ReclassificacaoFinalidade::create([
                    'fazenda_id' => $fazendaId,
                    'animal_ids' => array_values($animalIds),
                    'finalidade_nova' => $finalidadeNova,
                    'data' => $dia,
                    'antes' => $antes,
                    'chave_idempotencia' => $chaveIdempotencia,
                ]);

                $this->registrarEvento('reclassificacao_finalidade_registrada', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'reclassificacao_finalidade_registrada', 'reclassificacao_id' => $reclassificacao->id,
                    'animal_ids' => array_values($animalIds), 'finalidade_nova' => $finalidadeNova, 'data' => $dia,
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'reclassificacao' => $reclassificacao];
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                return ['reenvio_detectado' => true, 'reclassificacao' => ReclassificacaoFinalidade::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->firstOrFail()];
            }
            throw $e;
        }
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
