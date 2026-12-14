<?php

namespace App\Services\Desfazer;

use App\Exceptions\FazendaNaoEncontrada;
use App\Models\Desfazer;
use App\Models\ProducaoLeiteira;
use App\Services\Acesso;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\Travas;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * E4-A2b.02 (DE21): desfazer o lançamento do leite, o da vaca ou o total de todas juntas. O lançamento não muda (INV-026): o
 * desfazer é um fato novo, a linha em `desfazeres` (tipo `producao_leiteira`) e o evento `producao_leiteira_desfeita`, na mesma
 * transação. Nada segura o lançamento, e nada mais lê o leite além da lista e do `FatoQueSegura`.
 *
 * Ordem das travas: a vaca, quando há (lida fora da transação, porque não muda), depois o lançamento, depois a fazenda no evento.
 */
class DesfazerProducaoLeiteiraService
{
    use RegistraEventoDominio;

    /** @return array{{reenvio_detectado: bool, desfazer: Desfazer, marcacao: ProducaoLeiteira}} */
    public function desfazer(int $usuarioId, int $fazendaId, int $registroId, string $chave, ?string $motivo = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->pelaChave($fazendaId, $chave, $registroId)) {
            return ['reenvio_detectado' => true, 'desfazer' => $existente, 'producao' => ProducaoLeiteira::findOrFail($existente->registro_id)];
        }

        $hoje = HojeDaFazenda::de($fazendaId);

        $producaoFora = ProducaoLeiteira::where('id', $registroId)->where('fazenda_id', $fazendaId)->first();
        $animalIds = $producaoFora?->animal_id === null ? [] : [(int) $producaoFora->animal_id];

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $registroId, $chave, $motivo, $hoje, $animalIds) {
                app(Travas::class)->animais($animalIds);

                $registro = ProducaoLeiteira::where('id', $registroId)->where('fazenda_id', $fazendaId)->lockForUpdate()->first();
                if (! $registro) {
                    throw new FazendaNaoEncontrada;
                }

                if ($jaDesfeito = Desfazer::where('tipo', 'producao_leiteira')->where('registro_id', $registro->id)->first()) {
                    throw new DomainException('Este lançamento de leite já foi desfeito em '.Carbon::createFromFormat('!Y-m-d', $hoje->diaDe($jaDesfeito->created_at))->format('d/m/Y').'.');
                }

                $detalhe = [
                    'animal_id' => $registro->animal_id === null ? null : (int) $registro->animal_id, 'dia' => $registro->data_producao->format('Y-m-d'),
                    'quantidade_total' => (float) $registro->quantidade_total, 'quantidade_vendida' => (float) $registro->quantidade_vendida,
                ];

                $desfazer = Desfazer::create([
                    'fazenda_id' => $fazendaId,
                    'tipo' => 'producao_leiteira',
                    'registro_id' => $registro->id,
                    'ocorrencia' => 1,
                    'usuario_id' => $usuarioId,
                    'motivo' => $motivo !== null && trim($motivo) !== '' ? $motivo : null,
                    'detalhe' => $detalhe,
                    'chave_idempotencia' => $chave,
                ]);

                $this->registrarEvento('producao_leiteira_desfeita', $fazendaId, $chave, [
                    'tipo' => 'producao_leiteira_desfeita', 'producao_id' => $registro->id, 'desfazer_id' => $desfazer->id, 'fazenda_id' => $fazendaId,
                    'animal_id' => $detalhe['animal_id'], 'dia' => $detalhe['dia'],
                    'quantidade_total' => $detalhe['quantidade_total'], 'quantidade_vendida' => $detalhe['quantidade_vendida'],
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'desfazer' => $desfazer, 'producao' => $registro];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->pelaChave($fazendaId, $chave, $registroId))) {
                return ['reenvio_detectado' => true, 'desfazer' => $existente, 'producao' => ProducaoLeiteira::findOrFail($existente->registro_id)];
            }
            throw $e;
        }
    }

    private function pelaChave(int $fazendaId, string $chave, int $registroId): ?Desfazer
    {
        $existente = Desfazer::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente && ($existente->tipo !== 'producao_leiteira' || (int) $existente->registro_id !== $registroId)) {
            throw new DomainException('A chave de reenvio já pertence a outro desfazer: nenhum efeito aplicado.');
        }

        return $existente;
    }
}
