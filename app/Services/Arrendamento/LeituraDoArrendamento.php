<?php

namespace App\Services\Arrendamento;

use App\Models\Arrendamento;
use App\Models\EncerramentoArrendamento;
use App\Models\Usuario;
use App\Support\Arrendamento\PeriodoDoContrato;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * PA11 (pacote 3 da etapa 4): as leituras do Arrendamento, sem consulta por linha: a lista, o contrato aberto e a prévia.
 * A conta de parcelas e vencimentos é só da PeriodoDoContrato (a prévia usa a mesma, para a tela não ter regra própria).
 *
 * A `situacao` do contrato: `desfeito` (há linha em `desfazeres`), `encerrado` (há encerramento sem desfazer),
 * `terminou` (o fim já passou) ou `em_vigor`. O motivo da parcela cancelada (PA10) se deriva: a forma que está em
 * `forma_pagamento_ids` do encerramento ativo saiu com o encerramento; no contrato desfeito, todas saíram com o desfazer.
 */
class LeituraDoArrendamento
{
    /** @return list<array<string,mixed>> */
    public function lista(int $fazendaId): array
    {
        $hoje = HojeDaFazenda::de($fazendaId);
        $contratos = $this->contratos($fazendaId)->orderByDesc('data_inicio')->orderByDesc('id')->get();

        return $this->montar($fazendaId, $hoje, $contratos, false)->values()->all();
    }

    /**
     * O contrato aberto: tudo da lista, mais as parcelas e o "registrado por" (DA13, a chave do contrato + ':evento').
     *
     * @return array{arrendamento: array<string,mixed>, registrado_por: ?string}
     */
    public function aberto(int $fazendaId, int $arrendamentoId): array
    {
        $hoje = HojeDaFazenda::de($fazendaId);
        $contrato = $this->contratos($fazendaId)->where('id', $arrendamentoId)->first();
        if (! $contrato) {
            throw new DomainException("Arrendamento #{$arrendamentoId} não encontrado nesta fazenda.");
        }

        return [
            'arrendamento' => $this->montar($fazendaId, $hoje, collect([$contrato]), true)->first(),
            'registrado_por' => $this->registradoPor($fazendaId, $contrato->chave_idempotencia),
        ];
    }

    /**
     * A prévia do que o registro vai gravar: só leitura, pela mesma PeriodoDoContrato. Os dados que não fecham viram
     * DomainException com a frase da FA1 (422).
     *
     * @param  array{periodicidade: string, valor_parcela: numeric, inicio: string, fim: string, primeiro_vencimento?: ?string, parcelas_antes?: ?int}  $d
     * @return array<string,mixed>
     */
    public function previa(int $fazendaId, array $d): array
    {
        $hoje = HojeDaFazenda::de($fazendaId);
        $periodicidade = $d['periodicidade'];
        $inicio = substr($d['inicio'], 0, 10);
        $fim = substr($d['fim'], 0, 10);
        $parcelasAntes = (int) ($d['parcelas_antes'] ?? 0);

        $valor = round((float) $d['valor_parcela'], 2);
        if ($valor <= 0) {
            throw new DomainException('O valor de cada parcela tem de ser maior que zero.');
        }

        $n = PeriodoDoContrato::numeroDeParcelas($inicio, $fim, $periodicidade);
        $primeiro = ($d['primeiro_vencimento'] ?? null) === null
            ? PeriodoDoContrato::primeiroVencimentoPadrao($inicio, $periodicidade)
            : substr($d['primeiro_vencimento'], 0, 10);
        PeriodoDoContrato::conferirPrimeiroVencimento($inicio, $periodicidade, $primeiro);
        $vencidas = PeriodoDoContrato::vencidasAte($inicio, $periodicidade, $primeiro, $n, $hoje->data());
        PeriodoDoContrato::conferirParcelasAntes($parcelasAntes, $vencidas);

        $vencimentos = PeriodoDoContrato::vencimentos($inicio, $periodicidade, $primeiro, $n);
        $aPagar = $n - $parcelasAntes;

        return ['previa' => [
            'numero_parcelas' => $n,
            'valor_parcela' => $this->dinheiro($valor),
            'valor_total' => $this->dinheiro($valor * $n),
            'primeiro_vencimento' => $vencimentos[0],
            'ultimo_vencimento' => $vencimentos[$n - 1],
            'parcelas_antes' => $parcelasAntes,
            'vencidas_ate_hoje' => $vencidas,
            'a_pagar' => $aPagar,
            'valor_a_pagar' => $this->dinheiro($valor * $aPagar),
            // A 1ª parcela que vai nascer (a seguinte às pagas antes do Bovino); nula se todas já foram pagas.
            'proxima' => $aPagar > 0 ? [
                'numero_parcela' => $parcelasAntes + 1,
                'vencimento' => $vencimentos[$parcelasAntes],
                'valor' => $this->dinheiro($valor),
                'vencida' => $vencimentos[$parcelasAntes] < $hoje->data(),
            ] : null,
        ]];
    }

    private function contratos(int $fazendaId)
    {
        return Arrendamento::where('fazenda_id', $fazendaId)
            ->with(['fornecedor:id,nome', 'desfeita', 'encerramentos.desfeita']);
    }

    /**
     * @param  Collection<int,Arrendamento>  $contratos
     * @return Collection<int,array<string,mixed>>
     */
    private function montar(int $fazendaId, HojeDaFazenda $hoje, Collection $contratos, bool $comParcelas): Collection
    {
        $parcelas = $this->parcelasDe($contratos->pluck('id')->all())->groupBy('arrendamento_id');

        // Os nomes de quem desfez e de quem encerrou, numa consulta só.
        $usuarioIds = $contratos->flatMap(fn (Arrendamento $c) => array_filter([
            $c->desfeita?->usuario_id,
            ...$c->encerramentos->filter(fn (EncerramentoArrendamento $e) => $e->desfeita === null)->pluck('usuario_id')->all(),
        ]))->unique()->all();
        $nomes = $usuarioIds === [] ? collect() : Usuario::whereIn('id', $usuarioIds)->pluck('nome', 'id');

        return $contratos->map(function (Arrendamento $c) use ($hoje, $parcelas, $nomes, $comParcelas) {
            $hojeData = $hoje->data();
            $encerramento = $c->encerramentos->first(fn (EncerramentoArrendamento $e) => $e->desfeita === null);
            $fim = $c->data_fim->format('Y-m-d');
            $situacao = match (true) {
                $c->desfeita !== null => 'desfeito',
                $encerramento !== null => 'encerrado',
                $fim < $hojeData => 'terminou',
                default => 'em_vigor',
            };

            $formasDoEncerramento = $encerramento ? array_map('intval', $encerramento->forma_pagamento_ids ?? []) : [];
            $linhas = ($parcelas[$c->id] ?? collect())->map(function ($p) use ($c, $hoje, $hojeData, $formasDoEncerramento) {
                $vencimento = substr((string) $p->vencimento, 0, 10);
                $paga = $p->pago_em !== null;
                $cancelada = $p->cancelada_em !== null;
                $motivo = match (true) {
                    ! $cancelada => null,
                    $c->desfeita !== null => 'desfazer',
                    in_array((int) $p->forma_pagamento_id, $formasDoEncerramento, true) => 'encerramento',
                    default => null,
                };

                return [
                    'numero_parcela' => (int) $p->numero_parcela,
                    'valor' => $this->dinheiro($p->valor),
                    'vencimento' => $vencimento,
                    'forma_pagamento_id' => (int) $p->forma_pagamento_id,
                    'pago_em' => $paga ? substr((string) $p->pago_em, 0, 10) : null,
                    'cancelada_em' => $cancelada ? $hoje->diaDe($p->cancelada_em) : null,
                    'motivo_cancelamento' => $motivo,
                    'vencida' => ! $paga && ! $cancelada && $vencimento < $hojeData,
                ];
            })->values();

            $proxima = $linhas->first(fn (array $l) => $l['pago_em'] === null && $l['cancelada_em'] === null);

            $dados = [
                'id' => $c->id,
                'fornecedor' => ['id' => $c->fornecedor_id, 'nome' => $c->fornecedor?->nome],
                'periodicidade' => $c->periodicidade,
                'valor_parcela' => $c->valor_parcela === null ? null : $this->dinheiro($c->valor_parcela),
                'valor_total' => $this->dinheiro($c->valor_total),
                'data_inicio' => $c->data_inicio->format('Y-m-d'),
                'data_fim' => $fim,
                'primeiro_vencimento' => $c->primeiro_vencimento?->format('Y-m-d'),
                'numero_parcelas' => $c->numero_parcelas,
                'parcelas_antes' => (int) $c->parcelas_antes,
                'pagas' => $linhas->filter(fn (array $l) => $l['pago_em'] !== null)->count(),
                'proxima' => $proxima === null ? null : [
                    'numero_parcela' => $proxima['numero_parcela'],
                    'vencimento' => $proxima['vencimento'],
                    'valor' => $proxima['valor'],
                    'vencida' => $proxima['vencida'],
                ],
                'situacao' => $situacao,
                'desfeito' => $c->desfeita === null ? null : [
                    'em' => $hoje->diaDe($c->desfeita->created_at),
                    'por' => $nomes[$c->desfeita->usuario_id] ?? null,
                ],
                'encerramento' => $encerramento === null ? null : [
                    'id' => $encerramento->id,
                    'data' => $encerramento->data->format('Y-m-d'),
                    'como_terminou' => $encerramento->como_terminou,
                    'observacao' => $encerramento->observacao,
                    'por' => $nomes[$encerramento->usuario_id] ?? null,
                ],
            ];

            return $comParcelas ? $dados + ['parcelas' => $linhas->all()] : $dados;
        });
    }

    /**
     * As parcelas de todos os contratos numa consulta só: a parcela, a obrigação e a forma original (a de menor id).
     *
     * @param  list<int>  $arrendamentoIds
     * @return Collection<int,object>
     */
    private function parcelasDe(array $arrendamentoIds): Collection
    {
        if ($arrendamentoIds === []) {
            return collect();
        }

        return DB::table('parcelas_arrendamento as p')
            ->join('obrigacoes_financeiras as o', 'o.parcela_arrendamento_id', '=', 'p.id')
            ->join('formas_pagamento as f', 'f.obrigacao_financeira_id', '=', 'o.id')
            ->whereIn('p.arrendamento_id', $arrendamentoIds)
            ->orderBy('p.arrendamento_id')->orderBy('p.numero_parcela')->orderBy('f.id')
            ->get(['p.arrendamento_id', 'p.numero_parcela', 'p.valor', 'f.id as forma_pagamento_id', 'f.vencimento', 'f.pago_em', 'f.cancelada_em'])
            ->unique(fn ($l) => $l->arrendamento_id.'-'.$l->numero_parcela)
            ->values();
    }

    /** PAc7: o nome de quem registrou, lido do evento do contrato (a chave + ':evento'), no molde do `DetalheNegocioService::registradoPor`. */
    private function registradoPor(int $fazendaId, ?string $chaveDoFato): ?string
    {
        if ($chaveDoFato === null) {
            return null;
        }

        $usuarioId = DB::table('eventos_dominio')->where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveDoFato.':evento')->value('usuario_id');

        return $usuarioId === null ? null : Usuario::whereKey($usuarioId)->value('nome');
    }

    private function dinheiro(float|int|string $valor): string
    {
        return number_format(round((float) $valor, 2), 2, '.', '');
    }
}
