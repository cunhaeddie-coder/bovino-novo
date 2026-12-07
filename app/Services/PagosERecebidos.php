<?php

namespace App\Services;

use App\Models\FormaPagamento;

/**
 * DAc9 (B13) — leitura de "Pagos e recebidos" da fazenda: as formas de
 * pagamento já pagas das obrigações da fazenda, do mais novo ao mais antigo.
 * A venda corrigida vale uma vez, pela versão atual (V1, a mesma regra do
 * LancamentoService na Carteira); os totais são a soma dos itens.
 */
class PagosERecebidos
{
    /** @return array{itens: array<int, array<string, mixed>>, total_pago: string, total_recebido: string} */
    public function ler(int $fazendaId): array
    {
        $formas = FormaPagamento::query()
            ->with(OrigemDaConta::RELACOES)
            ->whereNotNull('pago_em')
            ->whereHas('obrigacaoFinanceira', function ($obrigacao) use ($fazendaId) {
                $obrigacao->where('fazenda_id', $fazendaId)
                    // V1: a versão substituída de uma venda fica de fora.
                    ->where(fn ($q) => $q->whereNull('venda_id')->orWhereHas('venda', fn ($venda) => $venda->atuais()));
            })
            ->orderByDesc('pago_em')
            ->orderByDesc('id')
            ->get();

        $itens = $formas->map(fn (FormaPagamento $forma) => $this->item($forma))->values();

        $soma = fn (string $direcao) => number_format(round((float) $itens->where('direcao', $direcao)->sum(fn ($i) => (float) $i['valor']), 2), 2, '.', '');

        return [
            'itens' => $itens->all(),
            'total_pago' => $soma('pago'),
            'total_recebido' => $soma('recebido'),
        ];
    }

    /** @return array<string, mixed> */
    private function item(FormaPagamento $forma): array
    {
        $obrigacao = $forma->obrigacaoFinanceira;

        return [
            'forma_pagamento_id' => $forma->id,
            'data' => $forma->pago_em->toDateString(),
            'direcao' => $obrigacao->direcao === 'a_receber' ? 'recebido' : 'pago',
            'valor' => number_format((float) $forma->valor_liquidado_reais, 2, '.', ''),
            'meio' => $forma->meio_liquidacao === 'especie' ? 'animal' : 'dinheiro',
            'animal_id' => $forma->meio_liquidacao === 'especie' ? $forma->animal_id : null,
            'nome' => $forma->nome,
            'origem' => app(OrigemDaConta::class)->de($obrigacao),
        ];
    }
}
