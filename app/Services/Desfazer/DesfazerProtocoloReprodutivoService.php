<?php

namespace App\Services\Desfazer;

use App\Exceptions\FazendaNaoEncontrada;
use App\Exceptions\RecusaPorFato;
use App\Models\Desfazer;
use App\Models\ProtocoloReprodutivo;
use App\Services\Acesso;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\Travas;
use App\Support\HojeDaFazenda;
use App\Support\Rebanho\FatoQueSegura;
use App\Support\Rebanho\FraseDoFato;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * E4-A2b.02 (DE21, QD2 = A): desfazer o protocolo reprodutivo lançado por engano, com etapas feitas, interrompido ou de vários
 * animais. O protocolo e as etapas não mudam (INV-026): o desfazer é um fato novo, a linha em `desfazeres` (tipo
 * `protocolo_reprodutivo`) e o evento `protocolo_reprodutivo_desfeito`, na mesma transação. Só o exame positivo não desfeito de uma
 * vaca dele que contou a inseminação (a `retirada_ia` feita, `FatoQueSegura::exameContadoDe`) segura; as etapas feitas não seguram,
 * porque são do próprio protocolo. Depois do desfazer, o `cumprirEtapa` recusa e a saída não fecha nem reabre etapa dele.
 *
 * Ordem das travas (a do `cumprirEtapa`): os animais do protocolo em ordem de id (lidos fora da transação, porque não mudam),
 * depois o protocolo, depois a fazenda no evento.
 */
class DesfazerProtocoloReprodutivoService
{
    use RegistraEventoDominio;

    /** @return array{{reenvio_detectado: bool, desfazer: Desfazer, marcacao: ProtocoloReprodutivo}} */
    public function desfazer(int $usuarioId, int $fazendaId, int $registroId, string $chave, ?string $motivo = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->pelaChave($fazendaId, $chave, $registroId)) {
            return ['reenvio_detectado' => true, 'desfazer' => $existente, 'protocolo' => ProtocoloReprodutivo::findOrFail($existente->registro_id)];
        }

        $hoje = HojeDaFazenda::de($fazendaId);

        $protocoloFora = ProtocoloReprodutivo::where('id', $registroId)->where('fazenda_id', $fazendaId)->first();
        $animalIds = collect($protocoloFora?->animal_ids ?? [])->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $registroId, $chave, $motivo, $hoje, $animalIds) {
                app(Travas::class)->animais($animalIds);

                $registro = ProtocoloReprodutivo::where('id', $registroId)->where('fazenda_id', $fazendaId)->lockForUpdate()->first();
                if (! $registro) {
                    throw new FazendaNaoEncontrada;
                }

                if ($jaDesfeito = Desfazer::where('tipo', 'protocolo_reprodutivo')->where('registro_id', $registro->id)->first()) {
                    throw new DomainException('Este protocolo já foi desfeito em '.Carbon::createFromFormat('!Y-m-d', $hoje->diaDe($jaDesfeito->created_at))->format('d/m/Y').'.');
                }

                $feitas = DB::table('etapas_protocolo')->where('protocolo_reprodutivo_id', $registro->id)->whereNotNull('data_realizada')
                    ->orderBy('data_realizada')->orderBy('id')->get(['tipo', 'data_realizada'])
                    ->map(fn ($e) => ['tipo' => $e->tipo, 'dia' => substr((string) $e->data_realizada, 0, 10)])->all();

                $inseminacao = collect($feitas)->firstWhere('tipo', 'retirada_ia');
                if ($inseminacao !== null) {
                    $fato = FatoQueSegura::exameContadoDe('inseminacao', $animalIds, $inseminacao['dia'], [(int) $registro->id]);
                    if ($fato !== null) {
                        throw new RecusaPorFato(FraseDoFato::de($fato, 'protocolo'), $fato);
                    }
                }

                $interrompidoEm = DB::table('protocolos_reprodutivos')->where('id', $registro->id)->value('interrompido_em');
                $detalhe = ['animal_ids' => $animalIds, 'etapas_feitas' => $feitas, 'interrompido_em' => $interrompidoEm === null ? null : substr((string) $interrompidoEm, 0, 10)];

                $desfazer = Desfazer::create([
                    'fazenda_id' => $fazendaId,
                    'tipo' => 'protocolo_reprodutivo',
                    'registro_id' => $registro->id,
                    'ocorrencia' => 1,
                    'usuario_id' => $usuarioId,
                    'motivo' => $motivo !== null && trim($motivo) !== '' ? $motivo : null,
                    'detalhe' => $detalhe,
                    'chave_idempotencia' => $chave,
                ]);

                $this->registrarEvento('protocolo_reprodutivo_desfeito', $fazendaId, $chave, [
                    'tipo' => 'protocolo_reprodutivo_desfeito', 'protocolo_id' => $registro->id, 'desfazer_id' => $desfazer->id, 'fazenda_id' => $fazendaId,
                    'animal_ids' => $animalIds,
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'desfazer' => $desfazer, 'protocolo' => $registro];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->pelaChave($fazendaId, $chave, $registroId))) {
                return ['reenvio_detectado' => true, 'desfazer' => $existente, 'protocolo' => ProtocoloReprodutivo::findOrFail($existente->registro_id)];
            }
            throw $e;
        }
    }

    private function pelaChave(int $fazendaId, string $chave, int $registroId): ?Desfazer
    {
        $existente = Desfazer::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente && ($existente->tipo !== 'protocolo_reprodutivo' || (int) $existente->registro_id !== $registroId)) {
            throw new DomainException('A chave de reenvio já pertence a outro desfazer: nenhum efeito aplicado.');
        }

        return $existente;
    }
}
