<?php

namespace App\Services\Desfazer;

use App\Models\ConsumoInsumo;
use App\Models\Desfazer;
use App\Models\Insumo;
use App\Services\Acesso;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\HojeDaFazenda;
use App\Support\Insumo\ConversoesDoInsumo;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * E4-A4.06 (LP29): desfazer o uso direto do estoque (o arame da cerca, o sal). O uso original não muda (INV-026): o desfazer é um fato
 * novo. Numa transação, sob a trava do insumo, devolve ao estoque `quantidade × fator` (LP27, o fator das conversões que vieram depois
 * do uso), grava a linha `consumo_insumo` em `desfazeres` e o evento `uso_de_insumo_desfeito`.
 *
 * O uso que veio da Saúde se desfaz pela Saúde (`DesfazerEventoSaudeService`): aqui é recusado, com a frase da FES1.
 *
 * Ordem das travas: o insumo do uso (lido fora da transação, o uso não muda de insumo), a primeira consulta; as leituras comuns vêm depois;
 * a fazenda por último, no evento. O "hoje" da fazenda nasce antes da transação.
 */
class DesfazerConsumoService
{
    use RegistraEventoDominio;

    /** @return array{reenvio_detectado: bool, desfazer: Desfazer, consumo: ConsumoInsumo, insumo: Insumo} */
    public function desfazer(int $usuarioId, int $fazendaId, int $consumoId, string $chave, ?string $motivo = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->pelaChave($fazendaId, $chave, $consumoId)) {
            return $this->reenvio($existente);
        }

        $hoje = HojeDaFazenda::de($fazendaId);

        $insumoId = ConsumoInsumo::where('id', $consumoId)->where('fazenda_id', $fazendaId)->value('insumo_id');
        if ($insumoId === null) {
            throw new DomainException('Uso não encontrado.');
        }

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $consumoId, $chave, $motivo, $insumoId, $hoje) {
                $insumo = Insumo::where('id', $insumoId)->where('fazenda_id', $fazendaId)->lockForUpdate()->firstOrFail();

                $consumo = ConsumoInsumo::where('id', $consumoId)->where('fazenda_id', $fazendaId)->firstOrFail();
                if (DB::table('eventos_saude')->where('consumo_insumo_id', $consumo->id)->exists()) {
                    throw new DomainException('Este uso veio da Saúde. Para desfazer, abra a vacina na Saúde.');
                }
                if ($jaDesfeito = Desfazer::where('tipo', 'consumo_insumo')->where('registro_id', $consumo->id)->first()) {
                    throw new DomainException('Este uso já foi desfeito em '.Carbon::createFromFormat('!Y-m-d', $hoje->diaDe($jaDesfeito->created_at))->format('d/m/Y').'.');
                }

                // LP27: o que foi usado antes de uma conversão volta vezes o fator, na unidade de agora.
                $volta = round((float) $consumo->quantidade * ConversoesDoInsumo::de($insumo->id)->fator('consumo', $consumo->id), 2);
                $insumo->quantidade = round((float) $insumo->quantidade + $volta, 2);
                $insumo->save();

                $desfazer = Desfazer::create([
                    'fazenda_id' => $fazendaId,
                    'tipo' => 'consumo_insumo',
                    'registro_id' => $consumo->id,
                    'ocorrencia' => 1,
                    'usuario_id' => $usuarioId,
                    'motivo' => $motivo !== null && trim($motivo) !== '' ? $motivo : null,
                    'detalhe' => ['insumo_id' => $insumo->id],
                    'chave_idempotencia' => $chave,
                ]);

                $this->registrarEvento('uso_de_insumo_desfeito', $fazendaId, $chave, [
                    'tipo' => 'uso_de_insumo_desfeito', 'consumo_insumo_id' => $consumo->id, 'desfazer_id' => $desfazer->id,
                    'insumo_id' => $insumo->id, 'quantidade' => $volta, 'fazenda_id' => $fazendaId,
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'desfazer' => $desfazer, 'consumo' => $consumo, 'insumo' => $insumo->fresh()];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->pelaChave($fazendaId, $chave, $consumoId))) {
                return $this->reenvio($existente);
            }
            throw $e;
        }
    }

    private function pelaChave(int $fazendaId, string $chave, int $consumoId): ?Desfazer
    {
        $existente = Desfazer::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente && ($existente->tipo !== 'consumo_insumo' || (int) $existente->registro_id !== $consumoId)) {
            throw new DomainException('A chave de reenvio já pertence a outro desfazer: nenhum efeito aplicado.');
        }

        return $existente;
    }

    /** @return array{reenvio_detectado: bool, desfazer: Desfazer, consumo: ConsumoInsumo, insumo: Insumo} */
    private function reenvio(Desfazer $existente): array
    {
        $consumo = ConsumoInsumo::findOrFail($existente->registro_id);

        return ['reenvio_detectado' => true, 'desfazer' => $existente, 'consumo' => $consumo, 'insumo' => Insumo::findOrFail($consumo->insumo_id)];
    }
}
