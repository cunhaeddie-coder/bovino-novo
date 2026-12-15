<?php

namespace App\Services\Desfazer;

use App\Exceptions\FazendaNaoEncontrada;
use App\Exceptions\RecusaPorFato;
use App\Models\Desfazer;
use App\Models\MarcacaoCio;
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
 * E4-A2b.02 (DE21, QL1 = A): desfazer a marcação do cio lançada por engano. A marcação não muda (INV-026): o desfazer é um fato
 * novo, a linha em `desfazeres` (tipo `marcacao_cio`) e o evento `marcacao_cio_desfeita`, na mesma transação. Só o exame positivo
 * não desfeito da vaca que contou este cio (`FatoQueSegura::exameContadoDe`, QD2 = A) segura; o cio lançado em dobro no mesmo dia
 * sai sem prender. Vale pela marcação, tanto pela ficha da vaca quanto pela do rufião.
 *
 * Ordem das travas: a vaca e o rufião em ordem de id (lidos fora da transação, porque não mudam), depois a marcação, depois a
 * fazenda no evento.
 */
class DesfazerMarcacaoCioService
{
    use RegistraEventoDominio;

    /** @return array{{reenvio_detectado: bool, desfazer: Desfazer, marcacao: MarcacaoCio}} */
    public function desfazer(int $usuarioId, int $fazendaId, int $registroId, string $chave, ?string $motivo = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->pelaChave($fazendaId, $chave, $registroId)) {
            return ['reenvio_detectado' => true, 'desfazer' => $existente, 'marcacao' => MarcacaoCio::findOrFail($existente->registro_id)];
        }

        $hoje = HojeDaFazenda::de($fazendaId);

        $marcacaoFora = MarcacaoCio::where('id', $registroId)->where('fazenda_id', $fazendaId)->first();
        $animalIds = $marcacaoFora === null ? [] : collect([$marcacaoFora->vaca_id, $marcacaoFora->rufiao_id])->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $registroId, $chave, $motivo, $hoje, $animalIds) {
                app(Travas::class)->animais($animalIds);

                $registro = MarcacaoCio::where('id', $registroId)->where('fazenda_id', $fazendaId)->lockForUpdate()->first();
                if (! $registro) {
                    throw new FazendaNaoEncontrada;
                }

                if ($jaDesfeito = Desfazer::where('tipo', 'marcacao_cio')->where('registro_id', $registro->id)->first()) {
                    throw new DomainException('Esta marcação de cio já foi desfeita em '.Carbon::createFromFormat('!Y-m-d', $hoje->diaDe($jaDesfeito->created_at))->format('d/m/Y').'.');
                }

                $dia = $registro->data_marcacao->format('Y-m-d');
                $fato = FatoQueSegura::exameContadoDe('cio', [(int) $registro->vaca_id], $dia, [(int) $registro->id]);
                if ($fato !== null) {
                    throw new RecusaPorFato(FraseDoFato::de($fato, 'cio'), $fato);
                }

                $detalhe = ['vaca_id' => (int) $registro->vaca_id, 'rufiao_id' => (int) $registro->rufiao_id, 'dia' => $dia];

                $desfazer = Desfazer::create([
                    'fazenda_id' => $fazendaId,
                    'tipo' => 'marcacao_cio',
                    'registro_id' => $registro->id,
                    'ocorrencia' => 1,
                    'usuario_id' => $usuarioId,
                    'motivo' => $motivo !== null && trim($motivo) !== '' ? $motivo : null,
                    'detalhe' => $detalhe,
                    'chave_idempotencia' => $chave,
                ]);

                $this->registrarEvento('marcacao_cio_desfeita', $fazendaId, $chave, [
                    'tipo' => 'marcacao_cio_desfeita', 'marcacao_id' => $registro->id, 'desfazer_id' => $desfazer->id, 'fazenda_id' => $fazendaId,
                    'vaca_id' => (int) $registro->vaca_id, 'rufiao_id' => (int) $registro->rufiao_id,
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'desfazer' => $desfazer, 'marcacao' => $registro];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->pelaChave($fazendaId, $chave, $registroId))) {
                return ['reenvio_detectado' => true, 'desfazer' => $existente, 'marcacao' => MarcacaoCio::findOrFail($existente->registro_id)];
            }
            throw $e;
        }
    }

    private function pelaChave(int $fazendaId, string $chave, int $registroId): ?Desfazer
    {
        $existente = Desfazer::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente && ($existente->tipo !== 'marcacao_cio' || (int) $existente->registro_id !== $registroId)) {
            throw new DomainException('A chave de reenvio já pertence a outro desfazer: nenhum efeito aplicado.');
        }

        return $existente;
    }
}
