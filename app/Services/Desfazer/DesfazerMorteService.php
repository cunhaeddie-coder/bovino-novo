<?php

namespace App\Services\Desfazer;

use App\Exceptions\FazendaNaoEncontrada;
use App\Models\Animal;
use App\Models\Desfazer;
use App\Models\Morte;
use App\Services\Acesso;
use App\Services\Campo\EnvioDoCampoService;
use App\Services\Campo\ValidacaoService;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\Travas;
use App\Support\HojeDaFazenda;
use App\Support\PiqueteNaFrase;
use App\Support\Rebanho\Identificacao;
use App\Support\Rebanho\SaidaDoRebanho;
use App\Support\RotuloDoAnimal;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * E4-A2.07 (RB3, desenho 7, LC2.5, LC2.18): desfazer a morte ("foi engano"). Vale para o registro inteiro (todos os animais dele). A
 * morte não muda (INV-026): os animais voltam a `ativo`, sem a `data_saida`, ao piquete e ao lote que guardaram, o protocolo que a
 * morte fechou reabre, e o desfazer é um fato novo (`desfazeres`, tipo `morte`; evento `morte_desfeita`). Não confere fato: nenhum
 * pode vir depois da morte (INV-072). Seguram só o piquete arquivado e o brinco que já é de outro ativo (LC2.6). O sumiço não se
 * desfaz aqui: o sumido volta pelo "O animal voltou".
 *
 * Ordem das travas: a morte, os animais dela em ordem de id (lidos fora da transação), os piquetes, a fazenda no evento.
 */
class DesfazerMorteService
{
    use RegistraEventoDominio;

    /** @return array{reenvio_detectado: bool, desfazer: Desfazer, morte: Morte} */
    public function desfazer(int $usuarioId, int $fazendaId, int $morteId, string $chave, ?string $motivo = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->pelaChave($fazendaId, $chave, $morteId)) {
            return ['reenvio_detectado' => true, 'desfazer' => $existente, 'morte' => Morte::findOrFail($existente->registro_id)];
        }

        $hoje = HojeDaFazenda::de($fazendaId);

        $animalIds = collect(Morte::where('id', $morteId)->where('fazenda_id', $fazendaId)->first()?->animal_ids ?? [])
            ->map(fn ($id) => (int) $id)->sort()->values()->all();

        $envioId = EnvioDoCampoService::envioDoFato($fazendaId, 'morte', $morteId);

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $morteId, $chave, $motivo, $hoje, $animalIds, $envioId) {
                $envio = app(EnvioDoCampoService::class)->travarDoFato($envioId, 'morte', $morteId);
                $morte = Morte::where('id', $morteId)->where('fazenda_id', $fazendaId)->lockForUpdate()->first();
                if (! $morte) {
                    throw new FazendaNaoEncontrada;
                }
                if ($morte->tipo === 'sumico') {
                    throw new DomainException('O sumiço não se desfaz: quando o animal aparecer, use \'O animal voltou\'.');
                }

                $linhas = app(Travas::class)->animais($animalIds);

                if ($jaDesfeita = Desfazer::where('tipo', 'morte')->where('registro_id', $morte->id)->first()) {
                    throw new DomainException('Esta morte já foi desfeita em '.Carbon::createFromFormat('!Y-m-d', $hoje->diaDe($jaDesfeita->created_at))->format('d/m/Y').'.');
                }

                if ($linhas->count() !== count($animalIds) || $linhas->contains(fn ($a) => $a->status !== 'morto')) {
                    throw new DomainException('Um ou mais animais desta morte já não estão mortos: nenhum efeito foi aplicado.');
                }
                $piquetes = app(Travas::class)->piquetes($linhas->pluck('piquete_id')->filter()->all());
                foreach ($linhas as $linha) {
                    $rotulo = RotuloDoAnimal::de($linha->sexo, $linha->categoria, (int) $linha->id, true);
                    $piquete = $piquetes->get($linha->piquete_id);
                    if ($piquete !== null && $piquete->arquivado_em !== null) {
                        $nome = PiqueteNaFrase::de($piquete->nome);
                        throw new DomainException("{$rotulo} volta para o {$nome}, que está arquivado: reative o {$nome} antes de desfazer a morte.");
                    }
                    Identificacao::conferirVolta($fazendaId, $linha);
                }
                Identificacao::conferirVoltaJunta($linhas);

                foreach (Animal::whereIn('id', $animalIds)->orderBy('id')->get() as $animal) {
                    $animal->update(['status' => 'ativo', 'data_saida' => null]);
                }
                SaidaDoRebanho::reabrirProtocolos('morte', (int) $morte->id);

                $desfazer = Desfazer::create([
                    'fazenda_id' => $fazendaId,
                    'tipo' => 'morte',
                    'registro_id' => $morte->id,
                    'ocorrencia' => 1,
                    'usuario_id' => $usuarioId,
                    'motivo' => $motivo !== null && trim($motivo) !== '' ? $motivo : null,
                    'detalhe' => ['animal_ids' => $animalIds],
                    'chave_idempotencia' => $chave,
                ]);

                $this->registrarEvento('morte_desfeita', $fazendaId, $chave, [
                    'tipo' => 'morte_desfeita', 'morte_id' => $morte->id, 'desfazer_id' => $desfazer->id, 'animal_ids' => $animalIds,
                ], $usuarioId);
                app(ValidacaoService::class)->devolver($envio, $usuarioId, 'fato_desfeito');

                return ['reenvio_detectado' => false, 'desfazer' => $desfazer, 'morte' => $morte];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000') {
                if ($existente = $this->pelaChave($fazendaId, $chave, $morteId)) {
                    return ['reenvio_detectado' => true, 'desfazer' => $existente, 'morte' => Morte::findOrFail($existente->registro_id)];
                }
                // O UNIQUE do brinco pegou o que a conferência não viu (LC2.6): a mesma frase.
                foreach (DB::table('animais')->whereIn('id', $animalIds)->whereNotNull('identificacao')->orderBy('id')->get(['id', 'sexo', 'categoria', 'identificacao']) as $a) {
                    Identificacao::conferirVolta($fazendaId, $a);
                }
            }
            throw $e;
        }
    }

    private function pelaChave(int $fazendaId, string $chave, int $morteId): ?Desfazer
    {
        $existente = Desfazer::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente && ($existente->tipo !== 'morte' || (int) $existente->registro_id !== $morteId)) {
            throw new DomainException('A chave de reenvio já pertence a outro desfazer: nenhum efeito aplicado.');
        }

        return $existente;
    }
}
