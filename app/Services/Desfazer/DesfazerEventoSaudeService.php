<?php

namespace App\Services\Desfazer;

use App\Models\ConsumoInsumo;
use App\Models\Desfazer;
use App\Models\EventoSaude;
use App\Models\Insumo;
use App\Services\Acesso;
use App\Services\Campo\EnvioDoCampoService;
use App\Services\Campo\ValidacaoService;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\Travas;
use App\Support\HojeDaFazenda;
use App\Support\Insumo\ConversoesDoInsumo;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * E4-A1.11 (DE12): desfazer o evento de saúde lançado por engano. O evento e o consumo originais não mudam (INV-026):
 * o desfazer é um fato novo. Numa transação, grava:
 *  - duas linhas em `desfazeres`: `evento_saude` (a chave do pedido) e `consumo_insumo` (a chave + ":consumo");
 *  - a quantidade do consumo de volta ao estoque do insumo;
 *  - o evento `evento_saude_desfeito`.
 * Nada segura este desfazer (LC23): o `GtaService` não lê a vacinação.
 *
 * Ordem das travas (a mesma da A1.10, o `EventoSaudeService`): os animais do evento (pela `Travas::animais`, ids lidos
 * fora da transação, nota D3 da compra de insumo), depois o evento, depois o insumo. Assim o desfazer não cruza com
 * uma vacina nova do mesmo insumo, que trava os animais antes do insumo. O "hoje" da fazenda nasce antes das travas.
 */
class DesfazerEventoSaudeService
{
    use RegistraEventoDominio;

    /** @return array{reenvio_detectado: bool, desfazer: Desfazer, evento: EventoSaude} */
    public function desfazer(int $usuarioId, int $fazendaId, int $eventoId, string $chave, ?string $motivo = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->pelaChave($fazendaId, $chave, $eventoId)) {
            return ['reenvio_detectado' => true, 'desfazer' => $existente, 'evento' => EventoSaude::findOrFail($existente->registro_id)];
        }

        $hoje = HojeDaFazenda::de($fazendaId);

        // Os animais do evento não mudam: lidos fora da transação para travá-los antes de qualquer outra leitura.
        $animalIds = EventoSaude::where('id', $eventoId)->where('fazenda_id', $fazendaId)->first()?->animal_ids ?? [];

        $envioId = EnvioDoCampoService::envioDoFato($fazendaId, 'evento_saude', $eventoId);

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $eventoId, $chave, $motivo, $hoje, $animalIds, $envioId) {
                $envio = app(EnvioDoCampoService::class)->travarDoFato($envioId, 'evento_saude', $eventoId);
                app(Travas::class)->animais($animalIds);

                $evento = EventoSaude::where('id', $eventoId)->where('fazenda_id', $fazendaId)->lockForUpdate()->first();
                if (! $evento) {
                    throw new DomainException('Registro de saúde não encontrado.');
                }

                $consumo = ConsumoInsumo::where('id', $evento->consumo_insumo_id)->where('fazenda_id', $fazendaId)->firstOrFail();
                $insumo = Insumo::where('id', $consumo->insumo_id)->where('fazenda_id', $fazendaId)->lockForUpdate()->firstOrFail();

                // Com o evento travado, ninguém mais o desfaz: as leituras comuns daqui em diante já veem o último commit.
                if ($jaDesfeito = Desfazer::where('tipo', 'evento_saude')->where('registro_id', $evento->id)->first()) {
                    throw new DomainException('Este registro de saúde já foi desfeito em '.Carbon::createFromFormat('!Y-m-d', $hoje->diaDe($jaDesfeito->created_at))->format('d/m/Y').'.');
                }

                // LP27: a vacina de antes de uma conversão volta vezes o fator, na unidade de agora.
                $volta = round((float) $consumo->quantidade * ConversoesDoInsumo::de($insumo->id)->fator('consumo', $consumo->id), 2);
                $insumo->quantidade = round((float) $insumo->quantidade + $volta, 2);
                $insumo->save();

                $desfazer = Desfazer::create([
                    'fazenda_id' => $fazendaId,
                    'tipo' => 'evento_saude',
                    'registro_id' => $evento->id,
                    'ocorrencia' => 1,
                    'usuario_id' => $usuarioId,
                    'motivo' => $motivo !== null && trim($motivo) !== '' ? $motivo : null,
                    'detalhe' => ['animal_ids' => array_values($animalIds), 'consumo_insumo_id' => $consumo->id],
                    'chave_idempotencia' => $chave,
                ]);

                Desfazer::create([
                    'fazenda_id' => $fazendaId,
                    'tipo' => 'consumo_insumo',
                    'registro_id' => $consumo->id,
                    'ocorrencia' => 1,
                    'usuario_id' => $usuarioId,
                    'motivo' => $desfazer->motivo,
                    'detalhe' => ['evento_saude_id' => $evento->id],
                    'chave_idempotencia' => $chave.':consumo',
                ]);

                $this->registrarEvento('evento_saude_desfeito', $fazendaId, $chave, [
                    'tipo' => 'evento_saude_desfeito', 'evento_saude_id' => $evento->id, 'desfazer_id' => $desfazer->id,
                    'consumo_insumo_id' => $consumo->id, 'insumo_id' => $insumo->id, 'quantidade' => $volta,
                    'animal_ids' => array_values($animalIds), 'fazenda_id' => $fazendaId,
                ], $usuarioId);
                app(ValidacaoService::class)->devolver($envio, $usuarioId, 'fato_desfeito');

                return ['reenvio_detectado' => false, 'desfazer' => $desfazer, 'evento' => $evento];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->pelaChave($fazendaId, $chave, $eventoId))) {
                return ['reenvio_detectado' => true, 'desfazer' => $existente, 'evento' => EventoSaude::findOrFail($existente->registro_id)];
            }
            throw $e;
        }
    }

    private function pelaChave(int $fazendaId, string $chave, int $eventoId): ?Desfazer
    {
        $existente = Desfazer::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente && ($existente->tipo !== 'evento_saude' || (int) $existente->registro_id !== $eventoId)) {
            throw new DomainException('A chave de reenvio já pertence a outro desfazer: nenhum efeito aplicado.');
        }

        return $existente;
    }
}
