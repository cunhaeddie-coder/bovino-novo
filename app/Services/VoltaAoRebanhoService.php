<?php

namespace App\Services;

use App\Models\Animal;
use App\Models\VoltaAoRebanho;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\HojeDaFazenda;
use App\Support\PiqueteNaFrase;
use App\Support\Rebanho\Identificacao;
use App\Support\Rebanho\PresencaNoRebanho;
use App\Support\Rebanho\SaidaDoRebanho;
use App\Support\RotuloDoAnimal;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * "O animal voltou" (RB3, LC2.17, E4-A2.07): o animal `sumido` volta a `ativo`, sem a `data_saida`, no último piquete e no lote que
 * guardou (DE4). Grava a linha em `voltas_ao_rebanho` e o evento `animal_voltou`, e reabre o protocolo que o sumiço fechou. O sumiço
 * não muda (INV-026). A volta não tem desfazer: a que foi lançada por engano se acerta com outro sumiço.
 *
 * Recusa, sem efeito: o animal que não é sumido (o morto volta pelo "foi engano" da morte), o dia antes do sumiço ou depois de hoje, o
 * piquete arquivado e o brinco que já é de outro ativo (LC2.6). Ordem das travas: o animal, o piquete dele, a fazenda no evento.
 */
class VoltaAoRebanhoService
{
    use RegistraEventoDominio;

    /** @return array{reenvio_detectado: bool, volta: VoltaAoRebanho} */
    public function voltar(int $usuarioId, int $fazendaId, int $animalId, string $dia, string $chave): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->pelaChave($fazendaId, $chave, $animalId)) {
            return ['reenvio_detectado' => true, 'volta' => $existente];
        }

        $dia = PresencaNoRebanho::diaDoFato($dia);
        if ($dia > HojeDaFazenda::de($fazendaId)->data()) {
            throw new DomainException('A data não pode ser depois de hoje.');
        }

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $animalId, $dia, $chave) {
                $linha = app(Travas::class)->animais([$animalId])->first();
                if ($linha === null || (int) $linha->fazenda_id !== $fazendaId) {
                    throw new DomainException('Animal não encontrado.');
                }
                $rotulo = RotuloDoAnimal::de($linha->sexo, $linha->categoria, $animalId, true);
                if ($linha->status !== 'sumido') {
                    throw new DomainException(match ($linha->status) {
                        'ativo' => "{$rotulo} está no rebanho.",
                        'morto' => "{$rotulo} morreu em ".$this->diaDaMorte($fazendaId, $animalId, $linha).". Se foi engano, use 'Desfazer: foi engano'.",
                        default => "{$rotulo} não está sumido.",
                    });
                }

                $sumico = $this->sumicoDoAnimal($fazendaId, $animalId);
                if ($sumico === null) {
                    throw new DomainException("{$rotulo} não está sumido.");
                }
                $diaDoSumico = substr((string) $sumico->data_morte, 0, 10);
                if ($dia < $diaDoSumico) {
                    throw new DomainException("{$rotulo} sumiu em ".Carbon::createFromFormat('!Y-m-d', $diaDoSumico)->format('d/m/Y').'. A data não pode ser antes disso.');
                }

                $piquete = $linha->piquete_id === null ? null : app(Travas::class)->piquetes([(int) $linha->piquete_id])->get((int) $linha->piquete_id);
                if ($piquete !== null && $piquete->arquivado_em !== null) {
                    $nome = PiqueteNaFrase::de($piquete->nome);
                    throw new DomainException("{$rotulo} volta para o {$nome}, que está arquivado: reative o {$nome} antes de confirmar a volta.");
                }
                Identificacao::conferirVolta($fazendaId, $linha);

                Animal::where('id', $animalId)->firstOrFail()->update(['status' => 'ativo', 'data_saida' => null]);
                SaidaDoRebanho::reabrirProtocolos('sumico', (int) $sumico->id, [$animalId]);

                $volta = VoltaAoRebanho::create([
                    'fazenda_id' => $fazendaId, 'animal_id' => $animalId, 'morte_id' => $sumico->id, 'dia' => $dia,
                    'usuario_id' => $usuarioId, 'chave_idempotencia' => $chave,
                ]);

                $this->registrarEvento('animal_voltou', $fazendaId, $chave, [
                    'tipo' => 'animal_voltou', 'volta_id' => $volta->id, 'animal_id' => $animalId, 'morte_id' => (int) $sumico->id, 'dia' => $dia,
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'volta' => $volta];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000') {
                if ($existente = $this->pelaChave($fazendaId, $chave, $animalId)) {
                    return ['reenvio_detectado' => true, 'volta' => $existente];
                }
                // O UNIQUE do brinco pegou o que a conferência não viu (LC2.6): a mesma frase.
                $brinco = DB::table('animais')->where('id', $animalId)->first(['id', 'sexo', 'categoria', 'identificacao']);
                if ($brinco !== null) {
                    Identificacao::conferirVolta($fazendaId, $brinco);
                }
            }
            throw $e;
        }
    }

    /** O dia da morte, dd/mm/aaaa: a `data_saida` do animal, ou o dia da morte lançada. */
    private function diaDaMorte(int $fazendaId, int $animalId, object $linha): string
    {
        $dia = $linha->data_saida ?? null;
        if ($dia === null) {
            foreach (DB::table('mortes')->where('fazenda_id', $fazendaId)->where('tipo', 'morte')->orderByDesc('id')->get(['animal_ids', 'data_morte']) as $morte) {
                if (in_array($animalId, array_map('intval', json_decode((string) $morte->animal_ids, true) ?: []), true)) {
                    $dia = $morte->data_morte;
                    break;
                }
            }
        }

        return Carbon::createFromFormat('!Y-m-d', substr((string) $dia, 0, 10))->format('d/m/Y');
    }

    /** O sumiço de que o animal saiu: o último sumiço dele sem volta. */
    private function sumicoDoAnimal(int $fazendaId, int $animalId): ?object
    {
        $voltou = DB::table('voltas_ao_rebanho')->where('animal_id', $animalId)->pluck('morte_id')->map(fn ($id) => (int) $id)->all();

        foreach (DB::table('mortes')->where('fazenda_id', $fazendaId)->where('tipo', 'sumico')->orderByDesc('data_morte')->orderByDesc('id')->get(['id', 'animal_ids', 'data_morte']) as $morte) {
            if (in_array($animalId, array_map('intval', json_decode((string) $morte->animal_ids, true) ?: []), true) && ! in_array((int) $morte->id, $voltou, true)) {
                return $morte;
            }
        }

        return null;
    }

    private function pelaChave(int $fazendaId, string $chave, int $animalId): ?VoltaAoRebanho
    {
        $existente = VoltaAoRebanho::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente && (int) $existente->animal_id !== $animalId) {
            throw new DomainException('A chave de reenvio já pertence a outra volta: nenhum efeito aplicado.');
        }

        return $existente;
    }
}
