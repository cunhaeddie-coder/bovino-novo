<?php

namespace App\Services\Desfazer;

use App\Exceptions\FazendaNaoEncontrada;
use App\Exceptions\RecusaPorFato;
use App\Models\Animal;
use App\Models\Desfazer;
use App\Models\Desmama;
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
 * E4-A2.06 (RB2, LC2.13, LC2.14): desfazer a desmama. A desmama não muda (INV-026). Cada animal volta à categoria, ao custo e ao
 * "estimado" de antes dela (o `antes` de `desmamas.valores`): quem recebeu o valor depois, pelo "Usar o valor das Configurações",
 * também o perde, porque a pendência nasceu da desmama (INV-012). Segura o fato dos animais a partir do dia da desmama (`>=`, LC4),
 * menos a própria desmama. Grava `desfazeres` (tipo `desmama`) e o evento `desmama_desfeita`.
 *
 * Ordem das travas: a desmama, os animais dela em ordem de id (lidos fora da transação), a fazenda no evento.
 */
class DesfazerDesmamaService
{
    use RegistraEventoDominio;

    /** @return array{reenvio_detectado: bool, desfazer: Desfazer, desmama: Desmama} */
    public function desfazer(int $usuarioId, int $fazendaId, int $desmamaId, string $chave, ?string $motivo = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->pelaChave($fazendaId, $chave, $desmamaId)) {
            return ['reenvio_detectado' => true, 'desfazer' => $existente, 'desmama' => Desmama::findOrFail($existente->registro_id)];
        }

        $hoje = HojeDaFazenda::de($fazendaId);

        $animalIds = collect(Desmama::where('id', $desmamaId)->where('fazenda_id', $fazendaId)->first()?->animal_ids ?? [])
            ->map(fn ($id) => (int) $id)->sort()->values()->all();

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $desmamaId, $chave, $motivo, $hoje, $animalIds) {
                $desmama = Desmama::where('id', $desmamaId)->where('fazenda_id', $fazendaId)->lockForUpdate()->first();
                if (! $desmama) {
                    throw new FazendaNaoEncontrada;
                }

                app(Travas::class)->animais($animalIds);

                if ($jaDesfeita = Desfazer::where('tipo', 'desmama')->where('registro_id', $desmama->id)->first()) {
                    throw new DomainException('Esta desmama já foi desfeita em '.Carbon::createFromFormat('!Y-m-d', $hoje->diaDe($jaDesfeita->created_at))->format('d/m/Y').'.');
                }

                $fato = FatoQueSegura::primeiro($animalIds, $desmama->dia->format('Y-m-d'), [], null, ['desmama']);
                if ($fato !== null) {
                    throw new RecusaPorFato(FraseDoFato::de($fato, 'desmama'), $fato);
                }

                $animais = Animal::whereIn('id', $animalIds)->orderBy('id')->get()->keyBy('id');
                if ($animais->contains(fn (Animal $a) => $a->status !== 'ativo')) {
                    throw new DomainException('Um ou mais animais desta desmama já não estão no rebanho: nenhum efeito foi aplicado.');
                }
                foreach ($desmama->valores as $item) {
                    $animais->get((int) $item['animal_id'])->update([
                        'categoria' => $item['antes']['categoria'],
                        'custo_aquisicao' => $item['antes']['custo'],
                        'custo_e_estimativa' => (bool) $item['antes']['estimado'],
                    ]);
                }

                $desfazer = Desfazer::create([
                    'fazenda_id' => $fazendaId,
                    'tipo' => 'desmama',
                    'registro_id' => $desmama->id,
                    'ocorrencia' => 1,
                    'usuario_id' => $usuarioId,
                    'motivo' => $motivo !== null && trim($motivo) !== '' ? $motivo : null,
                    'detalhe' => ['animal_ids' => $animalIds],
                    'chave_idempotencia' => $chave,
                ]);

                $this->registrarEvento('desmama_desfeita', $fazendaId, $chave, [
                    'tipo' => 'desmama_desfeita', 'desmama_id' => $desmama->id, 'desfazer_id' => $desfazer->id, 'animal_ids' => $animalIds,
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'desfazer' => $desfazer, 'desmama' => $desmama];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->pelaChave($fazendaId, $chave, $desmamaId))) {
                return ['reenvio_detectado' => true, 'desfazer' => $existente, 'desmama' => Desmama::findOrFail($existente->registro_id)];
            }
            throw $e;
        }
    }

    private function pelaChave(int $fazendaId, string $chave, int $desmamaId): ?Desfazer
    {
        $existente = Desfazer::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente && ($existente->tipo !== 'desmama' || (int) $existente->registro_id !== $desmamaId)) {
            throw new DomainException('A chave de reenvio já pertence a outro desfazer: nenhum efeito aplicado.');
        }

        return $existente;
    }
}
