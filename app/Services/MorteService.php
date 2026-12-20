<?php

namespace App\Services;

use App\Models\Animal;
use App\Models\Morte;
use App\Models\Papel;
use App\Services\Campo\EnvioDoCampoService;
use App\Services\Campo\EnvioJaLancadoPeloMesmoPedido;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\HojeDaFazenda;
use App\Support\Rebanho\PresencaNoRebanho;
use App\Support\Rebanho\SaidaDoRebanho;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * O núcleo do Vertical 7 (Rebanho — Morte), nascido de VERTICAL-MORTE.md,
 * traduzindo SCHEMA-CONTRATO-MORTE.md pra código real. Diferente de
 * Marketplace/GTA, NUNCA chama VendaService — isso fabricaria um resultado
 * financeiro (CPV, receita, ObrigacaoFinanceira) que a Morte, por decisão
 * direta do produtor, nunca tem. Desde a E4 (DA10) a morte não toca o lote
 * nem o custo de ninguém: cada animal tem o custo dele, e o lote só conta os
 * animais ativos, lidos dos animais (INV-001, "venda, morte, perda").
 */
class MorteService
{
    use RegistraEventoDominio;

    /** A lista de causas de quem morreu (RB3, LC2.16) e a de quem sumiu; `outra` vale para a morte, com o texto. */
    public const CAUSAS_DA_MORTE = ['doença', 'acidente', 'parto', 'picada de cobra', 'raio', 'desconhecida', 'outra'];

    public const CAUSAS_DO_SUMICO = ['desaparecido', 'roubado'];

    public const CAUSA_OUTRA_MAXIMO = 120;

    public function buscar(int $usuarioId, int $morteId): ?Morte
    {
        $morte = Morte::find($morteId);
        if (! $morte) {
            return null;
        }

        if (! app(Acesso::class)->temPapel($usuarioId, $morte->fazenda_id, Papel::QUEM_OPERA)) {
            return null;
        }

        return $morte;
    }

    /**
     * Morte ou sumiço (RB3, E4-A2.07). `$tipo` é `morte` (o animal vira `morto`) ou `sumico` (vira `sumido`); em `morte` a causa é da
     * lista ou `outra` com o texto em `$causaOutra` (é o que se grava em `causa`); em `sumico`, `desaparecido` ou `roubado`. O animal
     * guarda o lote e o piquete. Só ativo, no rebanho no dia, não depois de hoje. Desfazer: `Desfazer\DesfazerMorteService` (a morte) e
     * `VoltaAoRebanhoService` (o sumiço).
     */
    public function registrar(int $usuarioId, int $fazendaId, array $animalIds, string $causa, string $dataMorte, string $chaveIdempotencia, string $tipo = 'morte', ?string $observacao = null, ?string $causaOutra = null, ?int $envioId = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = Morte::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
            return ['reenvio_detectado' => true, 'morte' => $existente];
        }

        if (empty($animalIds)) {
            throw new DomainException('Uma Morte precisa de pelo menos um animal.');
        }

        $causa = $this->causaGravada($tipo, $causa, $causaOutra);
        $observacao = $observacao !== null && trim($observacao) !== '' ? trim($observacao) : null;

        $hoje = HojeDaFazenda::de($fazendaId);
        $dataSaida = PresencaNoRebanho::diaDoFato($dataMorte);
        if ($dataSaida > $hoje->data()) {
            throw new DomainException('A data não pode ser depois de hoje.');
        }

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $animalIds, $causa, $tipo, $observacao, $dataSaida, $chaveIdempotencia, $envioId, $hoje) {
                $envio = $envioId !== null ? app(EnvioDoCampoService::class)->travarParaLancar($fazendaId, $envioId, $hoje, $usuarioId, 'morte') : null;
                // DAp15, regra 1: os animais travados só pela chave, em ordem de id; a fazenda e o `status` se
                // conferem em PHP, nas linhas travadas (que vêm atuais). Sem filtro de `status` na consulta (M1).
                $linhas = app(Travas::class)->animais(array_map('intval', $animalIds));
                $animais = Animal::hydrate(
                    $linhas->filter(fn ($a) => (int) $a->fazenda_id === $fazendaId && $a->status === 'ativo')->map(fn ($a) => (array) $a)->values()->all()
                );

                if ($animais->count() !== count($animalIds)) {
                    // Mesmo padrão de VendaService::registrar() — pode ser
                    // reenvio que perdeu a corrida pelo lock, não pedido
                    // inválido.
                    $concorrente = Morte::where('fazenda_id', $fazendaId)
                        ->where('chave_idempotencia', $chaveIdempotencia)
                        ->lockForUpdate()
                        ->first();
                    if ($concorrente) {
                        return ['reenvio_detectado' => true, 'morte' => $concorrente];
                    }

                    throw new DomainException(
                        'Um ou mais animais pedidos não pertencem a esta Fazenda ou já não estão ativos — nenhum efeito parcial aplicado.'
                    );
                }

                // INV-072, do lado da saída: o dia antes da chegada ou antes de um fato já lançado é recusado, sem efeito.
                PresencaNoRebanho::conferirSaida($animais->map(fn (Animal $a) => (object) $a->getAttributes()), $dataSaida);
                $status = $tipo === 'sumico' ? 'sumido' : 'morto';
                $animais->each(fn (Animal $a) => $a->update(['status' => $status, 'data_saida' => $dataSaida]));

                // E4 (DA10) — a morte não toca o lote nem o custo de ninguém: o lote só
                // conta os animais ativos, lidos dos animais, e o animal que morreu
                // continua apontando para o lote dele.

                $morte = Morte::create([
                    'fazenda_id' => $fazendaId,
                    'animal_ids' => array_values($animalIds),
                    'causa' => $causa,
                    'tipo' => $tipo,
                    'observacao' => $observacao,
                    'data_morte' => $dataSaida,
                    'chave_idempotencia' => $chaveIdempotencia,
                ]);

                // FD1 (DE7): as etapas abertas dos protocolos dos animais que saíram ficam "não feitas", pela saída.
                SaidaDoRebanho::fecharProtocolos(array_map('intval', $animalIds), $dataSaida, $tipo, $morte->id);

                $this->registrarEvento('morte_registrada', $fazendaId, $chaveIdempotencia, [
                    'tipo' => $tipo, 'morte_id' => $morte->id,
                    'animal_ids' => array_values($animalIds), 'causa' => $causa,
                ], $usuarioId);

                if ($envio !== null) {
                    app(EnvioDoCampoService::class)->marcarLancado($envio, 'morte', (int) $morte->id, $usuarioId);
                }

                return ['reenvio_detectado' => false, 'morte' => $morte];
            });
        } catch (EnvioJaLancadoPeloMesmoPedido $e) {
            // LA1: o segundo "Lançar" do mesmo pedido, que esperou a trava do envio, responde igual ao primeiro.
            $existente = Morte::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->first();
            if ($existente === null || (int) $existente->id !== $e->fatoId) {
                throw new DomainException($e->getMessage());
            }

            return ['reenvio_detectado' => true, 'morte' => $existente];
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                return ['reenvio_detectado' => true, 'morte' => Morte::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->firstOrFail()];
            }
            throw $e;
        }
    }

    /** A causa que se grava (LC2.16, INV-038): da lista do tipo; `outra` grava o texto digitado. As frases estão na FR1. */
    private function causaGravada(string $tipo, string $causa, ?string $causaOutra): string
    {
        if (! in_array($tipo, ['morte', 'sumico'], true)) {
            throw new DomainException('Escolha se o animal morreu ou sumiu.');
        }
        $causa = trim($causa);
        if ($causa === '' || ! in_array($causa, $tipo === 'morte' ? self::CAUSAS_DA_MORTE : self::CAUSAS_DO_SUMICO, true)) {
            throw new DomainException($tipo === 'morte' ? "Escolha a causa da lista ou 'Outra'." : 'Escolha se o animal desapareceu ou foi roubado.');
        }
        if ($causa !== 'outra') {
            return $causa;
        }

        $texto = trim((string) $causaOutra);
        if ($texto === '') {
            throw new DomainException('Escreva a causa.');
        }
        if (mb_strlen($texto) > self::CAUSA_OUTRA_MAXIMO) {
            throw new DomainException('A causa tem no máximo '.self::CAUSA_OUTRA_MAXIMO.' letras e números.');
        }

        return $texto;
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
