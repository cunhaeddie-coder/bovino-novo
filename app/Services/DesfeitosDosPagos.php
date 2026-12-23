<?php

namespace App\Services;

use App\Models\CompraInsumoDesfeita;
use App\Models\Desfazer;
use App\Models\FormaPagamento;
use App\Models\ObrigacaoFinanceira;
use App\Models\Venda;
use App\Support\HojeDaFazenda;
use Illuminate\Support\Collection;

/**
 * E4-A2c.03 (DE22, item 2, FG5 = A): os fatos em que o dinheiro se moveu e depois se desfez, para a aba "Desfeitos" de Pagos
 * e recebidos: o pagamento desfeito (também o da cascata da troca), a venda anulada com recebido, a compra de animais e a
 * compra de insumo desfeitas com parcela ainda paga. Só leitura: tudo filtra pela fazenda pedida, em consultas por lote.
 * Da data mais nova para a mais antiga; no mesmo dia, o desfeito mais novo primeiro.
 */
class DesfeitosDosPagos
{
    /** @return list<array<string, mixed>> */
    public function ler(int $fazendaId): array
    {
        $hoje = HojeDaFazenda::de($fazendaId);
        $linhas = [
            ...$this->pagamentos($fazendaId, $hoje),
            ...$this->vendas($fazendaId, $hoje),
            ...$this->compras($fazendaId, $hoje),
            ...$this->comprasDeInsumo($fazendaId, $hoje),
        ];

        usort($linhas, fn (array $a, array $b) => [$b['data'], $b['desfeito']['em'], $b['_instante'], $b['_id']] <=> [$a['data'], $a['desfeito']['em'], $a['_instante'], $a['_id']]);

        return array_map(function (array $linha) {
            unset($linha['_instante'], $linha['_id']);

            return $linha;
        }, $linhas);
    }

    /** @return list<array<string, mixed>> */
    private function pagamentos(int $fazendaId, HojeDaFazenda $hoje): array
    {
        $desfazeres = Desfazer::where('fazenda_id', $fazendaId)->where('tipo', 'pagamento')->with('usuario:id,nome')->orderBy('id')->get();
        if ($desfazeres->isEmpty()) {
            return [];
        }

        $formas = FormaPagamento::with($this->relacoesDaForma())->whereIn('id', $desfazeres->pluck('registro_id')->unique()->all())->get()->keyBy('id');
        // O último desfazer de cada parcela: só ele pode ter deixado a parcela pendente.
        $ultimo = $desfazeres->groupBy('registro_id')->map(fn (Collection $d) => (int) $d->max('id'));

        $linhas = [];
        foreach ($desfazeres as $d) {
            $forma = $formas[$d->registro_id] ?? null;
            if ($forma === null) {
                continue;
            }
            $obrigacao = $forma->obrigacaoFinanceira;
            $dia = $hoje->diaDe($d->created_at);

            $linhas[] = [
                'chave' => "pagamento-{$d->id}",
                'tipo' => 'pagamento',
                'data' => $d->detalhe['pago_em'] ?? $dia,
                'valor' => $this->dinheiro($d->detalhe['valor_em_reais'] ?? 0),
                'direcao' => $this->direcao($obrigacao),
                'nome' => $forma->nome,
                'desfeito' => ['em' => $dia, 'por' => $d->usuario?->nome],
                'origem' => app(OrigemDaConta::class)->de($obrigacao),
                'voltou' => null,
                'voltou_a_pendentes' => $forma->pago_em === null && $forma->cancelada_em === null && $ultimo[$forma->id] === (int) $d->id,
                '_instante' => $d->created_at->format('Y-m-d H:i:s'),
                '_id' => (int) $d->id,
            ];
        }

        return $linhas;
    }

    /** @return list<array<string, mixed>> */
    private function vendas(int $fazendaId, HojeDaFazenda $hoje): array
    {
        $anulacoes = Venda::where('fazenda_id', $fazendaId)->where('anulacao', true)->whereNotNull('venda_original_id')->orderBy('id')->get();
        if ($anulacoes->isEmpty()) {
            return [];
        }

        $obrigacoes = ObrigacaoFinanceira::with($this->relacoesDaObrigacao())->where('fazenda_id', $fazendaId)
            ->whereIn('venda_id', $anulacoes->pluck('venda_original_id')->all())->get()->keyBy('venda_id');
        $recebidas = $this->pagasDe($obrigacoes->pluck('id')->all());
        $anuladas = app(DetalheNegocioService::class)->anuladasDasVendas($fazendaId, $anulacoes);

        $linhas = [];
        foreach ($anulacoes as $anulacao) {
            $obrigacao = $obrigacoes[$anulacao->venda_original_id] ?? null;
            $pagas = $obrigacao === null ? collect() : ($recebidas[$obrigacao->id] ?? collect());
            if ($pagas->isEmpty()) {
                continue;
            }
            $anulada = $anuladas[(int) $anulacao->venda_original_id];

            $linhas[] = [
                'chave' => "venda-{$anulacao->venda_original_id}",
                'tipo' => 'venda',
                'data' => $this->diaMaisAntigo($pagas),
                'valor' => $this->somar($pagas),
                'direcao' => 'recebido',
                'nome' => null,
                'desfeito' => ['em' => $anulada['em'], 'por' => $anulada['por']],
                'origem' => app(OrigemDaConta::class)->de($obrigacao),
                'voltou' => null,
                'voltou_a_pendentes' => null,
                '_instante' => $anulacao->created_at->format('Y-m-d H:i:s'),
                '_id' => (int) $anulacao->id,
            ];
        }

        return $linhas;
    }

    /** @return list<array<string, mixed>> */
    private function compras(int $fazendaId, HojeDaFazenda $hoje): array
    {
        $desfazeres = Desfazer::where('fazenda_id', $fazendaId)->where('tipo', 'compra')->with('usuario:id,nome')->orderBy('id')->get();
        if ($desfazeres->isEmpty()) {
            return [];
        }

        $obrigacoes = ObrigacaoFinanceira::with($this->relacoesDaObrigacao())->where('fazenda_id', $fazendaId)
            ->whereIn('compra_id', $desfazeres->pluck('registro_id')->all())->orderBy('id')->get()->groupBy('compra_id');
        $voltas = ObrigacaoFinanceira::where('fazenda_id', $fazendaId)->whereIn('desfazer_id', $desfazeres->pluck('id')->all())->get()->keyBy('desfazer_id');
        $pagas = $this->pagasDe($obrigacoes->flatten()->pluck('id')->merge($voltas->pluck('id'))->all());

        $linhas = [];
        foreach ($desfazeres as $d) {
            // A conta da compra e a do imposto (DQ11) saem numa linha só, com a origem da primeira.
            $contas = $obrigacoes[$d->registro_id] ?? collect();
            $obrigacao = $contas->first();
            $doPago = $contas->flatMap(fn (ObrigacaoFinanceira $o) => $pagas[$o->id] ?? collect());
            if ($doPago->isEmpty()) {
                continue;
            }
            $volta = isset($voltas[$d->id]) ? ($pagas[$voltas[$d->id]->id] ?? collect()) : collect();

            $linhas[] = [
                'chave' => "compra-{$d->registro_id}",
                'tipo' => 'compra',
                'data' => $this->diaMaisAntigo($doPago),
                'valor' => $this->somar($doPago),
                'direcao' => $this->direcao($obrigacao),
                'nome' => null,
                'desfeito' => ['em' => $hoje->diaDe($d->created_at), 'por' => $d->usuario?->nome],
                'origem' => app(OrigemDaConta::class)->de($obrigacao),
                'voltou' => $volta->isEmpty() ? null : ['valor' => $this->somar($volta), 'data' => $this->diaMaisAntigo($volta)],
                'voltou_a_pendentes' => null,
                '_instante' => $d->created_at->format('Y-m-d H:i:s'),
                '_id' => (int) $d->id,
            ];
        }

        return $linhas;
    }

    /** @return list<array<string, mixed>> */
    private function comprasDeInsumo(int $fazendaId, HojeDaFazenda $hoje): array
    {
        $desfeitas = CompraInsumoDesfeita::where('fazenda_id', $fazendaId)->with('usuario:id,nome')->orderBy('id')->get();
        if ($desfeitas->isEmpty()) {
            return [];
        }

        $obrigacoes = ObrigacaoFinanceira::with($this->relacoesDaObrigacao())->where('fazenda_id', $fazendaId)
            ->whereIn('compra_insumo_id', $desfeitas->pluck('compra_insumo_id')->all())->orderBy('id')->get()->groupBy('compra_insumo_id');
        $voltas = ObrigacaoFinanceira::where('fazenda_id', $fazendaId)->whereIn('compra_insumo_desfeita_id', $desfeitas->pluck('id')->all())->get()->keyBy('compra_insumo_desfeita_id');
        $pagas = $this->pagasDe($obrigacoes->flatten()->pluck('id')->merge($voltas->pluck('id'))->all());

        $linhas = [];
        foreach ($desfeitas as $d) {
            // A conta da compra e a do imposto (DQ11) saem numa linha só, com a origem da primeira.
            $contas = $obrigacoes[$d->compra_insumo_id] ?? collect();
            $obrigacao = $contas->first();
            $doPago = $contas->flatMap(fn (ObrigacaoFinanceira $o) => $pagas[$o->id] ?? collect());
            if ($doPago->isEmpty()) {
                continue;
            }
            $volta = isset($voltas[$d->id]) ? ($pagas[$voltas[$d->id]->id] ?? collect()) : collect();

            $linhas[] = [
                'chave' => "compra-insumo-{$d->compra_insumo_id}",
                'tipo' => 'compra_insumo',
                'data' => $this->diaMaisAntigo($doPago),
                'valor' => $this->somar($doPago),
                'direcao' => $this->direcao($obrigacao),
                'nome' => null,
                'desfeito' => ['em' => $hoje->diaDe($d->created_at), 'por' => $d->usuario?->nome],
                'origem' => app(OrigemDaConta::class)->de($obrigacao),
                'voltou' => $volta->isEmpty() ? null : ['valor' => $this->somar($volta), 'data' => $this->diaMaisAntigo($volta)],
                'voltou_a_pendentes' => null,
                '_instante' => $d->created_at->format('Y-m-d H:i:s'),
                '_id' => (int) $d->id,
            ];
        }

        return $linhas;
    }

    /**
     * As parcelas ainda pagas de cada conta.
     *
     * @param  array<int, int>  $obrigacaoIds
     * @return Collection<int, Collection<int, FormaPagamento>> obrigacao_financeira_id => parcelas
     */
    private function pagasDe(array $obrigacaoIds): Collection
    {
        if ($obrigacaoIds === []) {
            return collect();
        }

        return FormaPagamento::whereIn('obrigacao_financeira_id', $obrigacaoIds)->whereNotNull('pago_em')->orderBy('id')->get()->groupBy('obrigacao_financeira_id');
    }

    private function direcao(ObrigacaoFinanceira $obrigacao): string
    {
        return $obrigacao->direcao === 'a_receber' ? 'recebido' : 'pago';
    }

    private function dinheiro(float|string $valor): string
    {
        return number_format((float) $valor, 2, '.', '');
    }

    /** @param  Collection<int, FormaPagamento>  $parcelas */
    private function somar(Collection $parcelas): string
    {
        return $this->dinheiro(round((float) $parcelas->sum(fn (FormaPagamento $p) => (float) $p->valor_liquidado_reais), 2));
    }

    /** @param  Collection<int, FormaPagamento>  $parcelas */
    private function diaMaisAntigo(Collection $parcelas): string
    {
        return $parcelas->map(fn (FormaPagamento $p) => $p->pago_em->toDateString())->min();
    }

    /** @return list<string> as relações da forma de pagamento que a origem lê */
    private function relacoesDaForma(): array
    {
        return OrigemDaConta::RELACOES;
    }

    /** @return list<string> as mesmas, a partir da obrigação */
    private function relacoesDaObrigacao(): array
    {
        return array_map(fn (string $r) => substr($r, strlen('obrigacaoFinanceira.')), OrigemDaConta::RELACOES);
    }
}
