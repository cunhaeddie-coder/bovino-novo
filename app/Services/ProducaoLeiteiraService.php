<?php

namespace App\Services;

use App\Models\Animal;
use App\Models\Papel;
use App\Models\ProducaoLeiteira;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\Rebanho\PresencaNoRebanho;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * O núcleo do Vertical 14 (Produção Leiteira), nascido de
 * VERTICAL-PRODUCAO-LEITEIRA.md, traduzindo
 * SCHEMA-CONTRATO-PRODUCAO-LEITEIRA.md pra código real. INSERT puro; a vaca, quando há, é travada
 * para a INV-072 (DE6).
 *
 * Decisão do produtor (28/10/2026): o lançamento normal é o total de todas
 * as vacas juntas (animal_id null); uma vaca separada só raramente. O leite
 * pro bezerro saiu: ele mama no peito, ninguém mede.
 */
class ProducaoLeiteiraService
{
    use RegistraEventoDominio;

    public function buscar(int $usuarioId, int $producaoId): ?ProducaoLeiteira
    {
        $producao = ProducaoLeiteira::find($producaoId);
        if (! $producao) {
            return null;
        }

        if (! app(Acesso::class)->temPapel($usuarioId, $producao->fazenda_id, Papel::QUEM_OPERA)) {
            return null;
        }

        return $producao;
    }

    public function registrar(int $usuarioId, int $fazendaId, ?int $animalId, string $dataProducao, float $quantidadeTotal, float $quantidadeVendida, string $chaveIdempotencia): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = ProducaoLeiteira::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
            return ['reenvio_detectado' => true, 'producao' => $existente];
        }

        if ($animalId !== null && ! Animal::where('fazenda_id', $fazendaId)->where('id', $animalId)->exists()) {
            throw new DomainException("Animal #{$animalId} não encontrado ou não pertence a esta Fazenda.");
        }

        if ($quantidadeTotal <= 0) {
            throw new DomainException("Produção Leiteira exige quantidade_total positiva (recebido: {$quantidadeTotal}).");
        }

        if ($quantidadeVendida < 0) {
            throw new DomainException('quantidade_vendida não pode ser negativa.');
        }

        // Achado real ao expor via HTTP (30/09/2026): esta regra só era
        // validada pelo guard do Model (INV-039), que lança LogicException
        // crua — não capturada pelo handler de DomainException em
        // bootstrap/app.php, virava 500 em vez de 422. Mesma disciplina de
        // toda checagem de domínio no Service: falhar limpo antes da
        // transação, nunca deixar o guard de infraestrutura ser a única
        // defesa.
        if (round($quantidadeVendida, 2) > round($quantidadeTotal, 2)) {
            throw new DomainException('quantidade_vendida não pode exceder quantidade_total (INV-039).');
        }

        try {
            $producao = DB::transaction(function () use ($usuarioId, $fazendaId, $animalId, $dataProducao, $quantidadeTotal, $quantidadeVendida, $chaveIdempotencia) {
                // INV-072 (DE6): a vaca travada e conferida pelo dia do leite. O total da fazenda (sem animal) não tem vaca.
                if ($animalId !== null) {
                    PresencaNoRebanho::conferir(app(Travas::class)->animais([$animalId]), PresencaNoRebanho::diaDoFato($dataProducao));
                }

                $producao = ProducaoLeiteira::create([
                    'fazenda_id' => $fazendaId,
                    'animal_id' => $animalId,
                    'data_producao' => $dataProducao,
                    'quantidade_total' => $quantidadeTotal,
                    'quantidade_vendida' => $quantidadeVendida,
                    'chave_idempotencia' => $chaveIdempotencia,
                ]);

                $this->registrarEvento('producao_leiteira_registrada', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'producao_leiteira_registrada', 'producao_id' => $producao->id,
                    'animal_id' => $animalId, 'quantidade_total' => $quantidadeTotal,
                ], $usuarioId);

                return $producao;
            });

            return ['reenvio_detectado' => false, 'producao' => $producao];
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                return ['reenvio_detectado' => true, 'producao' => ProducaoLeiteira::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->firstOrFail()];
            }
            throw $e;
        }
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
