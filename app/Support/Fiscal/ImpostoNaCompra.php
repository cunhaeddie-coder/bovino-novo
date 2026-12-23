<?php

namespace App\Support\Fiscal;

use App\Models\FormaPagamento;
use App\Models\ObrigacaoFinanceira;
use DomainException;

/**
 * O imposto na compra (IM3, DQ11, PL6): as recusas, o rateio pelo valor e a parcela própria, que é uma obrigação a pagar à parte,
 * marcada `imposto`. Serve à compra de animais, à de insumo e ao lado de quem compra no Marketplace.
 */
final class ImpostoNaCompra
{
    /** O nome da parcela do imposto informado na compra (IM3). */
    public const NOME = 'Imposto da compra';

    /** O nome da parcela do imposto que quem compra descontou de quem vendeu (PL6). */
    public const NOME_DESCONTADO = 'Imposto descontado na compra';

    /**
     * As recusas (IC1), antes de qualquer gravação. Sem imposto, devolve nulo e o vencimento não se lê.
     *
     * @return array{valor: float, vencimento: string}|null
     */
    public static function conferir(?float $imposto, float $valorDaCompra, ?string $vencimento, string $diaDaCompra): ?array
    {
        if ($imposto === null) {
            return null;
        }
        if (round($imposto, 2) <= 0 || abs($imposto * 100 - round($imposto * 100)) > 0.000001) {
            throw new DomainException('Valor maior que zero, com até 2 casas.');
        }
        if (round($imposto, 2) > round($valorDaCompra, 2)) {
            throw new DomainException('O imposto não pode ser maior que o valor da compra.');
        }
        $vence = $vencimento === null ? $diaDaCompra : substr($vencimento, 0, 10);
        if ($vence < $diaDaCompra) {
            throw new DomainException('O vencimento do imposto não pode ser antes da compra.');
        }

        return ['valor' => round($imposto, 2), 'vencimento' => $vence];
    }

    /**
     * A parte de cada item no imposto, em centavos, pelo valor dele: cada um leva a parte arredondada para baixo, e o centavo que
     * sobra vai ao último. A soma é sempre o imposto inteiro.
     *
     * @param  list<int>  $valoresEmCentavos  na ordem dos itens
     * @return list<int>
     */
    public static function ratear(int $impostoEmCentavos, array $valoresEmCentavos): array
    {
        $total = array_sum($valoresEmCentavos);
        $partes = array_map(fn (int $valor) => (int) floor($impostoEmCentavos * $valor / $total), $valoresEmCentavos);
        $partes[count($partes) - 1] += $impostoEmCentavos - array_sum($partes);

        return $partes;
    }

    /** O valor de um item da compra de insumo, em centavos, pelo que a linha grava (LP22: em embalagens, é embalagens × preço). */
    public static function centavosDoItem(int|float|string|null $embalagens, int|float|string|null $precoEmbalagem, int|float|string $quantidade, int|float|string $valorUnitario): int
    {
        return $embalagens !== null && $precoEmbalagem !== null
            ? (int) $embalagens * (int) round((float) $precoEmbalagem * 100)
            : (int) round(round((float) $quantidade, 2) * round((float) $valorUnitario, 2) * 100);
    }

    /**
     * A parte de cada linha gravada de uma compra de insumo, em centavos, por id do item.
     *
     * @param  iterable<object>  $itens  as linhas de `compra_insumo_itens` de UMA compra
     * @return array<int, int>
     */
    public static function partesDosItens(int|float|string $imposto, iterable $itens): array
    {
        $porId = collect($itens)->sortBy('id')->values();
        $centavos = $porId->map(fn (object $i) => self::centavosDoItem($i->quantidade_embalagens, $i->preco_embalagem, $i->quantidade, $i->valor_unitario))->all();

        return array_combine($porId->pluck('id')->map(fn ($id) => (int) $id)->all(), self::ratear((int) round((float) $imposto * 100), $centavos));
    }

    /**
     * A conta a pagar do imposto, à parte da compra, com uma parcela pendente. Quem chama está dentro da transação da compra.
     *
     * @param  array{compra_id: int}|array{compra_insumo_id: int}  $origem
     */
    public static function criarParcela(int $fazendaId, array $origem, float $valor, string $nome, string $diaDaCompra, string $vencimento): FormaPagamento
    {
        $obrigacao = ObrigacaoFinanceira::create($origem + [
            'fazenda_id' => $fazendaId, 'direcao' => 'a_pagar', 'valor' => $valor, 'imposto' => true,
        ]);

        return FormaPagamento::create([
            'obrigacao_financeira_id' => $obrigacao->id,
            'nome' => $nome,
            'unidade' => 'dinheiro',
            'valor' => $valor,
            'data' => $diaDaCompra,
            'vencimento' => $vencimento,
        ]);
    }

    /**
     * A parcela do imposto de cada compra, para a tela (a primeira de cada conta: as "Diferença" de uma edição vêm depois).
     *
     * @param  'compra_id'|'compra_insumo_id'  $coluna
     * @param  array<int, int>  $ids
     * @return array<int, array{forma_pagamento_id: int, nome: string, valor: string, vencimento: ?string, pago_em: ?string, cancelada_em: ?string}>
     */
    public static function parcelas(int $fazendaId, string $coluna, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return ObrigacaoFinanceira::where('fazenda_id', $fazendaId)->whereIn($coluna, $ids)->where('imposto', true)
            ->with(['formasPagamento' => fn ($q) => $q->orderBy('id')])->get()
            ->filter(fn (ObrigacaoFinanceira $o) => $o->formasPagamento->isNotEmpty())
            ->mapWithKeys(function (ObrigacaoFinanceira $o) use ($coluna) {
                $forma = $o->formasPagamento->first();

                return [(int) $o->{$coluna} => [
                    'forma_pagamento_id' => (int) $forma->id,
                    'nome' => $forma->nome,
                    'valor' => number_format((float) $forma->valor, 2, '.', ''),
                    'vencimento' => $forma->vencimento?->format('Y-m-d'),
                    'pago_em' => $forma->pago_em?->format('Y-m-d'),
                    'cancelada_em' => $forma->cancelada_em?->toJSON(),
                ]];
            })->all();
    }
}
