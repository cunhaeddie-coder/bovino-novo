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
    /** @return array{itens: array<int, array<string, mixed>>, total_pago: string, total_recebido: string, desfeitos: list<array<string, mixed>>} */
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

        $desfeitos = app(PagamentosDesfeitos::class)->das($fazendaId, $formas->pluck('id')->all());
        $itens = $formas->map(fn (FormaPagamento $forma) => $this->item($forma, $desfeitos[$forma->id] ?? []))->values();

        $soma = fn (string $direcao) => number_format(round((float) $itens->where('direcao', $direcao)->sum(fn ($i) => (float) $i['valor']), 2), 2, '.', '');

        return [
            'itens' => $itens->all(),
            'total_pago' => $soma('pago'),
            'total_recebido' => $soma('recebido'),
            // E4-A2c.03 (DE22, FG5 = A): o que foi pago ou recebido e depois desfeito; `itens` e os totais não mudam.
            'desfeitos' => app(DesfeitosDosPagos::class)->ler($fazendaId),
        ];
    }

    /** @return array<string, mixed> */
    private function item(FormaPagamento $forma, array $pagamentosDesfeitos): array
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
            // E4-A1.12 (DE9): o número deste pagamento, quando foi cancelada e os pagamentos desfeitos antes dele.
            'numero_pagamento' => (int) $forma->numero_pagamento,
            'cancelada_em' => $forma->cancelada_em?->toJSON(),
            'pagamentos_desfeitos' => $pagamentosDesfeitos,
            'origem' => app(OrigemDaConta::class)->de($obrigacao),
        ];
    }
}
