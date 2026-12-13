<?php

namespace App\Services\Concerns;

use App\Models\FormaPagamento;
use App\Models\ObrigacaoFinanceira;
use Carbon\Carbon;
use DomainException;

/**
 * Etapa 1d / DA27 — parcelas declaradas no registro de uma Venda ou Compra
 * (hoje só a troca de animal por dentro; nenhuma rota de venda ou compra as
 * passa). Cada item: nome, valor, vencimento, pago (bool), meio (null ou
 * 'dinheiro') e diferenca_de_forma_pagamento_id. A paga nasce com pago_em e
 * valor_liquidado_reais e com o evento forma_pagamento_liquidada, como o
 * "à vista"; a pendente nasce sem evento. Usado junto com RegistraEventoDominio.
 */
trait DeclaraParcelas
{
    /** Confere tudo ANTES de qualquer gravação: soma igual ao total e cada valor maior que zero. */
    private function validarParcelasDeclaradas(array $parcelas, float $valorTotal): void
    {
        if ($parcelas === []) {
            throw new DomainException('Parcelas declaradas precisam ter ao menos uma parcela.');
        }

        $soma = 0.0;
        foreach ($parcelas as $parcela) {
            if (trim((string) ($parcela['nome'] ?? '')) === '') {
                throw new DomainException('Toda parcela declarada precisa de nome.');
            }
            $valor = $parcela['valor'] ?? null;
            if (! is_numeric($valor) || round((float) $valor, 2) <= 0) {
                throw new DomainException('Toda parcela declarada precisa de valor maior que zero.');
            }
            if (! in_array($parcela['meio'] ?? null, [null, 'dinheiro'], true)) {
                throw new DomainException("Parcela declarada só aceita meio nulo ou 'dinheiro'.");
            }
            if (empty($parcela['pago']) && empty($parcela['vencimento'])) {
                throw new DomainException('Parcela declarada pendente precisa de vencimento.');
            }
            $soma += round((float) $valor, 2);
        }

        if (round($soma, 2) !== round($valorTotal, 2)) {
            throw new DomainException('A soma das parcelas declaradas ('.number_format($soma, 2, ',', '.').') precisa ser igual ao total ('.number_format($valorTotal, 2, ',', '.').').');
        }
    }

    /** @return FormaPagamento[] */
    private function criarParcelasDeclaradas(ObrigacaoFinanceira $obrigacao, array $parcelas, string $dia, int $usuarioId): array
    {
        $criadas = [];
        foreach ($parcelas as $parcela) {
            $valor = round((float) $parcela['valor'], 2);
            $pago = ! empty($parcela['pago']);
            $dados = [
                'obrigacao_financeira_id' => $obrigacao->id,
                'nome' => $parcela['nome'],
                'unidade' => 'dinheiro',
                'valor' => $valor,
                'data' => $dia,
                'vencimento' => ! empty($parcela['vencimento']) ? Carbon::parse($parcela['vencimento'])->toDateString() : $dia,
                'diferenca_de_forma_pagamento_id' => $parcela['diferenca_de_forma_pagamento_id'] ?? null,
                'diferenca_do_pagamento' => $parcela['diferenca_do_pagamento'] ?? null,
            ];
            if ($pago) {
                $dados += ['pago_em' => $dia, 'meio_liquidacao' => $parcela['meio'] ?? null, 'valor_liquidado_reais' => $valor];
            }

            $forma = FormaPagamento::create($dados);
            if ($pago) {
                $this->registrarEvento('forma_pagamento_liquidada', $obrigacao->fazenda_id, "forma-pagamento-{$forma->id}", [
                    'tipo' => 'forma_pagamento_liquidada', 'forma_pagamento_id' => $forma->id,
                    'obrigacao_financeira_id' => $obrigacao->id, 'fazenda_id' => $obrigacao->fazenda_id,
                    // LC12: a parcela que nasce paga foi paga uma vez; o pagamento vai no evento.
                    'numero_pagamento' => 1, 'pago_em' => $dia, 'valor_em_reais' => $valor,
                ], $usuarioId);
            }
            $criadas[] = $forma;
        }

        return $criadas;
    }
}
