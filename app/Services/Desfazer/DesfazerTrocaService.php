<?php

namespace App\Services\Desfazer;

use App\Exceptions\FazendaNaoEncontrada;
use App\Exceptions\RecusaPorFato;
use App\Models\Animal;
use App\Models\Desfazer;
use App\Models\Troca;
use App\Services\Acesso;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\Travas;
use App\Support\HojeDaFazenda;
use App\Support\PiqueteNaFrase;
use App\Support\Rebanho\FatoQueSegura;
use App\Support\Rebanho\FraseDoFato;
use App\Support\Rebanho\Identificacao;
use App\Support\Rebanho\SaidaDoRebanho;
use App\Support\RotuloDoAnimal;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * E4-A2.09 (RB7, DE5, DE13, desenho 10, LC2.5, LC2.33): desfazer a troca inteira, pelo molde. Os animais que entraram ficam `desfeito`
 * (saem do rebanho no dia do desfazer); os que saíram voltam a `ativo`, sem a `data_saida`, ao lote e ao piquete que guardaram, e o
 * protocolo que a troca fechou reabre. A troca não muda (INV-026): o desfazer é um fato novo (`desfazeres`, tipo `troca`; evento
 * `troca_desfeita`). Recusa, sem efeito, o fato dos que entraram a partir do dia da troca (o `FatoQueSegura` inteiro, `>=`), o piquete
 * arquivado e o brinco de quem volta que já é de outro ativo (LC2.6).
 *
 * Ordem das travas: a troca, os animais dos dois lados em ordem de id, os piquetes; a fazenda por último, no evento.
 */
class DesfazerTrocaService
{
    use RegistraEventoDominio;

    /** @return array{reenvio_detectado: bool, desfazer: Desfazer, troca: Troca} */
    public function desfazer(int $usuarioId, int $fazendaId, int $trocaId, string $chave, ?string $motivo = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->pelaChave($fazendaId, $chave, $trocaId)) {
            return ['reenvio_detectado' => true, 'desfazer' => $existente, 'troca' => Troca::findOrFail($existente->registro_id)];
        }

        $hoje = HojeDaFazenda::de($fazendaId);

        // Os animais, lidos fora da transação (a troca não muda) para travá-los em ordem de id depois da troca.
        $visivel = Troca::where('id', $trocaId)->where('fazenda_id', $fazendaId)->first();
        $idsQueSaem = $visivel?->idsQueSaem() ?? [];
        $idsQueEntram = $visivel?->idsQueEntram() ?? [];
        $todos = array_values(array_unique(array_merge($idsQueSaem, $idsQueEntram)));
        sort($todos);

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $trocaId, $chave, $motivo, $hoje, $idsQueSaem, $idsQueEntram, $todos) {
                $troca = Troca::where('id', $trocaId)->where('fazenda_id', $fazendaId)->lockForUpdate()->first();
                if (! $troca) {
                    throw new FazendaNaoEncontrada;
                }
                $travados = app(Travas::class)->animais($todos)->keyBy('id');

                if ($jaDesfeita = Desfazer::where('tipo', 'troca')->where('registro_id', $troca->id)->first()) {
                    throw new DomainException('Esta troca já foi desfeita em '.Carbon::createFromFormat('!Y-m-d', $hoje->diaDe($jaDesfeita->created_at))->format('d/m/Y').'.');
                }

                $diaDaTroca = substr((string) $troca->getRawOriginal('dia'), 0, 10);
                $fato = FatoQueSegura::primeiro($idsQueEntram, $diaDaTroca);
                if ($fato !== null) {
                    throw new RecusaPorFato(FraseDoFato::de($fato, 'troca'), $fato);
                }

                foreach ($idsQueEntram as $id) {
                    if (($travados[$id]->status ?? null) !== 'ativo') {
                        throw new DomainException('Um ou mais animais que entraram nesta troca já não estão no rebanho: nenhum efeito foi aplicado.');
                    }
                }
                foreach ($idsQueSaem as $id) {
                    if (($travados[$id]->status ?? null) !== 'trocado') {
                        throw new DomainException('Um ou mais animais que saíram nesta troca já não estão trocados: nenhum efeito foi aplicado.');
                    }
                }

                $piquetes = app(Travas::class)->piquetes(collect($idsQueSaem)->map(fn ($id) => $travados[$id]->piquete_id)->filter()->all());
                foreach ($idsQueSaem as $id) {
                    $linha = $travados[$id];
                    $piquete = $piquetes->get($linha->piquete_id);
                    if ($piquete !== null && $piquete->arquivado_em !== null) {
                        $nome = PiqueteNaFrase::de($piquete->nome);
                        throw new DomainException(RotuloDoAnimal::de($linha->sexo, $linha->categoria, $id, true)." volta para o {$nome}, que está arquivado: reative o {$nome} antes de desfazer a troca.");
                    }
                    // Quem entra sai do rebanho neste mesmo desfazer: o brinco dele não conta.
                    Identificacao::conferirVolta($fazendaId, $linha, $idsQueEntram);
                }
                Identificacao::conferirVoltaJunta(array_map(fn ($id) => $travados[$id], array_values($idsQueSaem)));

                // Os que entraram saem primeiro (liberam o brinco); a linha em `desfazeres` vem antes de reabrir os que saíram (a guarda do `Animal`).
                foreach (Animal::whereIn('id', $idsQueEntram)->orderBy('id')->get() as $animal) {
                    $animal->update(['status' => 'desfeito', 'data_saida' => $hoje->data()]);
                }

                $desfazer = Desfazer::create([
                    'fazenda_id' => $fazendaId,
                    'tipo' => 'troca',
                    'registro_id' => $troca->id,
                    'ocorrencia' => 1,
                    'usuario_id' => $usuarioId,
                    'motivo' => $motivo !== null && trim($motivo) !== '' ? $motivo : null,
                    'detalhe' => ['saem' => $idsQueSaem, 'entram' => $idsQueEntram],
                    'chave_idempotencia' => $chave,
                ]);

                foreach (Animal::whereIn('id', $idsQueSaem)->orderBy('id')->get() as $animal) {
                    $animal->update(['status' => 'ativo', 'data_saida' => null]);
                }
                SaidaDoRebanho::reabrirProtocolos('troca', (int) $troca->id);

                $this->registrarEvento('troca_desfeita', $fazendaId, $chave, [
                    'tipo' => 'troca_desfeita', 'troca_id' => $troca->id, 'desfazer_id' => $desfazer->id, 'fazenda_id' => $fazendaId,
                    'saem' => $idsQueSaem, 'entram' => $idsQueEntram,
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'desfazer' => $desfazer, 'troca' => $troca];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000') {
                if ($existente = $this->pelaChave($fazendaId, $chave, $trocaId)) {
                    return ['reenvio_detectado' => true, 'desfazer' => $existente, 'troca' => Troca::findOrFail($existente->registro_id)];
                }
                // O UNIQUE do brinco pegou o que a conferência não viu (LC2.6): a mesma frase.
                foreach (DB::table('animais')->whereIn('id', $idsQueSaem)->whereNotNull('identificacao')->orderBy('id')->get(['id', 'sexo', 'categoria', 'identificacao']) as $a) {
                    Identificacao::conferirVolta($fazendaId, $a, $idsQueEntram);
                }
            }
            throw $e;
        }
    }

    private function pelaChave(int $fazendaId, string $chave, int $trocaId): ?Desfazer
    {
        $existente = Desfazer::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente && ($existente->tipo !== 'troca' || (int) $existente->registro_id !== $trocaId)) {
            throw new DomainException('A chave de reenvio já pertence a outro desfazer: nenhum efeito aplicado.');
        }

        return $existente;
    }
}
