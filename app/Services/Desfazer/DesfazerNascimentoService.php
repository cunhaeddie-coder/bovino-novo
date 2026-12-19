<?php

namespace App\Services\Desfazer;

use App\Exceptions\FazendaNaoEncontrada;
use App\Exceptions\RecusaPorFato;
use App\Models\Animal;
use App\Models\Desfazer;
use App\Models\Nascimento;
use App\Services\Acesso;
use App\Services\Campo\EnvioDoCampoService;
use App\Services\Campo\ValidacaoService;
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
 * E4-A2.06 (RB1, DE5): desfazer o nascimento lançado por engano. O nascimento não muda (INV-026): o desfazer é um fato novo. Numa
 * transação: os bezerros ficam `desfeito` (saem no dia do desfazer, DE4), a linha em `desfazeres` (tipo `nascimento`) e o evento
 * `nascimento_desfeito`. Recusa, sem efeito, quando um fato dos bezerros a partir do dia do parto segura (`FatoQueSegura`, LC2.5: a
 * pesagem, a desmama, a venda...). O nascido morto não tem animal: nada o segura. O parto previsto da mãe volta (LC2.7).
 *
 * Ordem das travas (a da compra): o nascimento, os animais dele em ordem de id (lidos fora da transação), a fazenda no evento.
 */
class DesfazerNascimentoService
{
    use RegistraEventoDominio;

    /** @return array{reenvio_detectado: bool, desfazer: Desfazer, nascimento: Nascimento} */
    public function desfazer(int $usuarioId, int $fazendaId, int $nascimentoId, string $chave, ?string $motivo = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->pelaChave($fazendaId, $chave, $nascimentoId)) {
            return ['reenvio_detectado' => true, 'desfazer' => $existente, 'nascimento' => Nascimento::findOrFail($existente->registro_id)];
        }

        $hoje = HojeDaFazenda::de($fazendaId);

        $animalIds = collect(Nascimento::where('id', $nascimentoId)->where('fazenda_id', $fazendaId)->first()?->animal_ids ?? [])
            ->map(fn ($id) => (int) $id)->sort()->values()->all();

        $envioId = EnvioDoCampoService::envioDoFato($fazendaId, 'nascimento', $nascimentoId);

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $nascimentoId, $chave, $motivo, $hoje, $animalIds, $envioId) {
                $envio = app(EnvioDoCampoService::class)->travarDoFato($envioId, 'nascimento', $nascimentoId);
                $nascimento = Nascimento::where('id', $nascimentoId)->where('fazenda_id', $fazendaId)->lockForUpdate()->first();
                if (! $nascimento) {
                    throw new FazendaNaoEncontrada;
                }

                app(Travas::class)->animais($animalIds);

                if ($jaDesfeito = Desfazer::where('tipo', 'nascimento')->where('registro_id', $nascimento->id)->first()) {
                    throw new DomainException('Este nascimento já foi desfeito em '.Carbon::createFromFormat('!Y-m-d', $hoje->diaDe($jaDesfeito->created_at))->format('d/m/Y').'.');
                }

                $dia = $nascimento->data_nascimento->format('Y-m-d');
                $fato = FatoQueSegura::primeiro($animalIds, $dia);
                if ($fato !== null) {
                    throw new RecusaPorFato(FraseDoFato::de($fato, 'nascimento'), $fato);
                }

                $animais = Animal::whereIn('id', $animalIds)->orderBy('id')->get();
                if ($animais->contains(fn (Animal $a) => $a->status !== 'ativo')) {
                    throw new DomainException('Um ou mais animais deste nascimento já não estão no rebanho: nenhum efeito foi aplicado.');
                }
                $animais->each(fn (Animal $a) => $a->update(['status' => 'desfeito', 'data_saida' => $hoje->data()]));

                $desfazer = Desfazer::create([
                    'fazenda_id' => $fazendaId,
                    'tipo' => 'nascimento',
                    'registro_id' => $nascimento->id,
                    'ocorrencia' => 1,
                    'usuario_id' => $usuarioId,
                    'motivo' => $motivo !== null && trim($motivo) !== '' ? $motivo : null,
                    'detalhe' => ['animal_ids' => $animalIds, 'mae_id' => $nascimento->mae_id, 'mortos' => $nascimento->mortos],
                    'chave_idempotencia' => $chave,
                ]);

                $this->registrarEvento('nascimento_desfeito', $fazendaId, $chave, [
                    'tipo' => 'nascimento_desfeito', 'nascimento_id' => $nascimento->id, 'desfazer_id' => $desfazer->id,
                    'animal_ids' => $animalIds, 'mae_id' => $nascimento->mae_id, 'mortos' => $nascimento->mortos,
                ], $usuarioId);
                app(ValidacaoService::class)->devolver($envio, $usuarioId, 'fato_desfeito');

                return ['reenvio_detectado' => false, 'desfazer' => $desfazer, 'nascimento' => $nascimento];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->pelaChave($fazendaId, $chave, $nascimentoId))) {
                return ['reenvio_detectado' => true, 'desfazer' => $existente, 'nascimento' => Nascimento::findOrFail($existente->registro_id)];
            }
            throw $e;
        }
    }

    private function pelaChave(int $fazendaId, string $chave, int $nascimentoId): ?Desfazer
    {
        $existente = Desfazer::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente && ($existente->tipo !== 'nascimento' || (int) $existente->registro_id !== $nascimentoId)) {
            throw new DomainException('A chave de reenvio já pertence a outro desfazer: nenhum efeito aplicado.');
        }

        return $existente;
    }
}
