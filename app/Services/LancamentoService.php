<?php

namespace App\Services;

use App\Models\CompraInsumoDesfeita;
use App\Models\Conta;
use App\Models\Desfazer;
use App\Models\EventoDominio;
use App\Models\FormaPagamento;
use App\Models\Lancamento;
use App\Models\ObrigacaoFinanceira;
use App\Models\Venda;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * SCHEMA-CONTRATO-CARTEIRA.md — núcleo do Vertical 27 (Carteira/Conta),
 * parte 2. `lancarManual()` é a única ação direta do usuário; o consumidor
 * de `forma_pagamento_liquidada` (chamado por OutboxService::processar())
 * é a outra origem, nunca acionada por uma rota.
 */
class LancamentoService
{
    public function lancarManual(int $usuarioId, int $contaId, string $tipo, float $valor, string $dataLancamento, string $descricao, string $chaveIdempotencia): array
    {
        $conta = Conta::findOrFail($contaId);

        app(Acesso::class)->garantirDonoDoTitular($usuarioId, $conta->titular_id);

        // SCHEMA-CONTRATO-CARTEIRA.md §3 / INV-054 — só o consumidor de
        // outbox escreve na Conta 'bovino'.
        if ($conta->tipo === 'bovino') {
            throw new DomainException('Lançamento manual não é permitido em Conta do tipo bovino — ela só reflete o que o próprio Bovino Novo processa.');
        }

        if (! in_array($tipo, ['entrada', 'saida'], true)) {
            throw new DomainException("tipo precisa ser 'entrada' ou 'saida' (recebido: {$tipo}).");
        }

        if ($valor <= 0) {
            throw new DomainException("Lançamento exige valor positivo (recebido: {$valor}).");
        }

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = Lancamento::where('conta_id', $contaId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
            return ['reenvio_detectado' => true, 'lancamento' => $existente];
        }

        try {
            $lancamento = Lancamento::create([
                'conta_id' => $contaId,
                'tipo' => $tipo,
                'valor' => $valor,
                'data_lancamento' => $dataLancamento,
                'descricao' => $descricao,
                'origem' => 'manual',
                'forma_pagamento_id' => null,
                'chave_idempotencia' => $chaveIdempotencia,
            ]);

            return ['reenvio_detectado' => false, 'lancamento' => $lancamento];
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                return ['reenvio_detectado' => true, 'lancamento' => Lancamento::where('conta_id', $contaId)->where('chave_idempotencia', $chaveIdempotencia)->firstOrFail()];
            }
            throw $e;
        }
    }

    // SCHEMA-CONTRATO-CARTEIRA.md §4 — chamado por OutboxService::processar()
    // pra eventos tipo='forma_pagamento_liquidada'. Nunca lança exceção pra
    // "Fazenda sem Titular" — é ausência de capacidade, não erro (mesmo
    // espírito do gate de KYC).
    public function processarLiquidacao(EventoDominio $evento): void
    {
        $formaPagamentoId = $evento->payload['forma_pagamento_id'];

        $forma = FormaPagamento::with('obrigacaoFinanceira.fazenda')->find($formaPagamentoId);
        $fazenda = $forma?->obrigacaoFinanceira?->fazenda;

        if ($fazenda === null || $fazenda->titular_id === null) {
            return;
        }

        // A Conta Bovino é obtida ANTES da transação da diferença. Sob REPEATABLE
        // READ, a leitura sem trava dentro de uma transação já aberta usa a foto
        // da primeira leitura e não enxerga a Conta que outro consumidor acabou
        // de gravar (ataque CC: 2 Contas). Fora da transação externa, a busca
        // ou criação (que trava o Titular e relê) sempre vê o dado commitado.
        $conta = app(ContaService::class)->buscarOuCriarContaBovino($fazenda->titular_id);

        // LC12: o evento novo leva o pagamento (número, dia e valor em reais): a chave e a data saem dele, nunca do estado da
        // parcela, que depois pode ter sido desfeita ou paga de novo. O evento antigo, sem esses campos, lê a parcela como antes.
        $payload = $evento->payload;
        $doPagamento = isset($payload['numero_pagamento'], $payload['pago_em'], $payload['valor_em_reais']);
        $chave = $doPagamento ? FormaPagamento::chaveDoPagamento($forma->id, (int) $payload['numero_pagamento']) : "forma-pagamento-{$forma->id}";
        $dia = $doPagamento ? (string) $payload['pago_em'] : $forma->pago_em;

        try {
            DB::transaction(function () use ($forma, $conta, $payload, $doPagamento, $chave, $dia) {
                $tipo = $forma->obrigacaoFinanceira->direcao === 'a_receber' ? 'entrada' : 'saida';
                $valor = $doPagamento ? (float) $payload['valor_em_reais'] : (float) $forma->valor_liquidado_reais;
                // DA29 (1d) — a diferença de uma troca se descreve pelo nome
                // ("Diferença da troca: Frete #7"), para a Carteira dizer o que é.
                $descricao = $forma->diferenca_de_forma_pagamento_id !== null
                    ? $forma->nome
                    : $this->descricaoParaObrigacao($forma->obrigacaoFinanceira);

                // V1 (28/10/2026) — venda corrigida vale uma vez só: o lançamento
                // leva a Carteira até o valor da versão atual, descontando o que
                // as outras versões da mesma venda já lançaram. Nunca o valor
                // cheio de novo. DA10 (A7): a conta inteira roda sob a trava da
                // venda raiz da cadeia, para duas varreduras ao mesmo tempo não
                // lerem o mesmo "já lançado" e lançarem a diferença em dobro.
                // Ordem das travas: venda raiz → lançamentos das versões → Conta.
                if ($forma->obrigacaoFinanceira->venda_id !== null) {
                    $versoes = $this->versoesDaVendaTravandoARaiz(Venda::findOrFail($forma->obrigacaoFinanceira->venda_id));
                    if ($versoes->count() > 1) {
                        $diferenca = round((float) $versoes->last()->valor_bruto - $this->jaLancadoNaCarteira($versoes), 2);
                        if ($diferenca == 0.0) {
                            return;
                        }
                        $tipo = $diferenca > 0 ? 'entrada' : 'saida';
                        $valor = abs($diferenca);
                        $descricao = "Venda #{$versoes->first()->id} corrigida (versão atual #{$versoes->last()->id}): ajuste";
                    }
                }

                Lancamento::create([
                    'conta_id' => $conta->id,
                    'tipo' => $tipo,
                    'valor' => $valor,
                    // INV-008 — o dia em que o dinheiro entrou ou saiu, nunca o
                    // dia em que a varredura processou o evento.
                    'data_lancamento' => $dia,
                    'descricao' => $descricao,
                    'origem' => 'automatico',
                    'forma_pagamento_id' => $forma->id,
                    'chave_idempotencia' => $chave,
                ]);
            });
        } catch (QueryException $e) {
            if (! $this->violacaoDeUnicidade($e)) {
                throw $e;
            }
            // Reprocessamento do mesmo evento (varredura + fila disputando
            // o mesmo EventoDominio) — o Lançamento já existe, nada a fazer.
        }
    }

    /**
     * DE9, LC12: o lançamento contrário de um pagamento desfeito (`forma_pagamento_desfeita`). Grava o espelho do lançamento
     * daquele pagamento: tipo invertido, mesmo valor, mesma conta, mesma data (V1: espelha o que foi lançado, mesmo que tenha
     * sido um ajuste), com a chave `…:desfeito`; o `UNIQUE(conta_id, chave_idempotencia)` garante um só. Sem o lançamento
     * original: se o evento da liquidação já foi processado, não lança nada (V1 com diferença zero, ou fazenda sem titular);
     * se ainda está pendente, lança exceção e o evento fica para a próxima volta.
     */
    public function processarDesfeito(EventoDominio $evento): void
    {
        $payload = $evento->payload;
        $formaId = (int) $payload['forma_pagamento_id'];
        $numero = (int) $payload['numero_pagamento'];

        $forma = FormaPagamento::with('obrigacaoFinanceira.fazenda')->find($formaId);
        $fazenda = $forma?->obrigacaoFinanceira?->fazenda;
        if ($fazenda === null || $fazenda->titular_id === null) {
            return;
        }

        $original = Lancamento::where('forma_pagamento_id', $formaId)->where('chave_idempotencia', FormaPagamento::chaveDoPagamento($formaId, $numero))->first();
        if ($original === null) {
            $liquidacao = EventoDominio::where('fazenda_id', $evento->fazenda_id)
                ->where('chave_idempotencia', FormaPagamento::chaveDoPagamento($formaId, $numero).':evento')->first();
            if ($liquidacao === null || $liquidacao->status_consequencia === 'concluido') {
                return;
            }
            throw new DomainException('O lançamento do pagamento desfeito ainda não foi processado: o contrário espera a próxima volta.');
        }

        try {
            Lancamento::create([
                'conta_id' => $original->conta_id,
                'tipo' => $original->tipo === 'entrada' ? 'saida' : 'entrada',
                'valor' => $original->valor,
                // INV-008: a data do pagamento que foi desfeito, não a do clique.
                'data_lancamento' => $original->data_lancamento,
                'descricao' => 'Pagamento desfeito: '.$original->descricao,
                'origem' => 'automatico',
                'forma_pagamento_id' => $formaId,
                'chave_idempotencia' => FormaPagamento::chaveDoPagamento($formaId, $numero, ':desfeito'),
            ]);
        } catch (QueryException $e) {
            if (! $this->violacaoDeUnicidade($e)) {
                throw $e;
            }
            // Reprocessamento do mesmo evento: o contrário já existe, nada a fazer.
        }
    }

    /**
     * DE10, LC21: a venda anulada (`venda_anulada`). Sob a trava da raiz (V1, a mesma ordem do `processarLiquidacao`: venda raiz,
     * lançamentos das versões, Conta), lança `0 − jaLancado` na data da venda, com a chave `venda-anulada-{anulacaoId}`. O
     * lançamento é automático e leva a última parcela da cadeia que tem lançamento (a guarda do `Lancamento` e a INV-056 pedem
     * uma forma real), e por isso o `jaLancadoNaCarteira` já o conta. Diferença zero (anulada antes de a Carteira lançar, ou
     * fazenda sem titular): não lança nada. A ordem das varreduras não muda o resultado: a liquidação atrasada de uma versão
     * lê a anulação como última versão, de R$ 0.
     */
    public function processarAnulacao(EventoDominio $evento): void
    {
        $anulacaoId = (int) $evento->payload['anulacao_id'];
        $anulacao = Venda::with('fazenda')->find($anulacaoId);
        $fazenda = $anulacao?->fazenda;

        if ($fazenda === null || $fazenda->titular_id === null) {
            return;
        }

        // A Conta Bovino antes da transação (ataque CC), como no `processarLiquidacao`.
        $conta = app(ContaService::class)->buscarOuCriarContaBovino($fazenda->titular_id);

        try {
            DB::transaction(function () use ($anulacao, $conta) {
                $versoes = $this->versoesDaVendaTravandoARaiz($anulacao);
                $diferenca = round(0.0 - $this->jaLancadoNaCarteira($versoes), 2);
                if ($diferenca == 0.0) {
                    return;
                }

                $formas = FormaPagamento::whereHas('obrigacaoFinanceira', fn ($obrigacao) => $obrigacao->whereIn('venda_id', $versoes->pluck('id')))->pluck('id');
                $formaId = Lancamento::whereIn('forma_pagamento_id', $formas)->max('forma_pagamento_id');

                Lancamento::create([
                    'conta_id' => $conta->id,
                    'tipo' => $diferenca > 0 ? 'entrada' : 'saida',
                    'valor' => abs($diferenca),
                    // INV-008: o dia da venda, nunca o da anulação nem o da varredura.
                    'data_lancamento' => $versoes->first()->data_venda->toDateString(),
                    'descricao' => "Venda #{$versoes->first()->id} anulada (versão atual #{$anulacao->id}): ajuste",
                    'origem' => 'automatico',
                    'forma_pagamento_id' => $formaId,
                    'chave_idempotencia' => "venda-anulada-{$anulacao->id}",
                ]);
            });
        } catch (QueryException $e) {
            if (! $this->violacaoDeUnicidade($e)) {
                throw $e;
            }
            // Reprocessamento do mesmo evento: o lançamento já existe, nada a fazer.
        }
    }

    /**
     * Trava a venda raiz da cadeia e só então monta as versões (a cadeia pode
     * ter crescido enquanto esta transação esperava a trava).
     *
     * @return Collection<int, Venda>
     */
    private function versoesDaVendaTravandoARaiz(Venda $venda): Collection
    {
        $raizId = $venda->id;
        while (($pai = Venda::whereKey($raizId)->value('venda_original_id')) !== null) {
            $raizId = $pai;
        }
        Venda::whereKey($raizId)->lockForUpdate()->firstOrFail();

        return $this->versoesDaVenda(Venda::findOrFail($venda->id));
    }

    /** @return Collection<int, Venda> da venda original até a versão atual, em ordem */
    private function versoesDaVenda(Venda $venda): Collection
    {
        $raiz = $venda;
        while ($raiz->original !== null) {
            $raiz = $raiz->original;
        }

        $versoes = collect([$raiz]);
        while ($versoes->last()->correcao !== null) {
            $versoes->push($versoes->last()->correcao);
        }

        return $versoes;
    }

    /** @param Collection<int, Venda> $versoes */
    private function jaLancadoNaCarteira(Collection $versoes): float
    {
        $formas = FormaPagamento::whereHas('obrigacaoFinanceira', fn ($obrigacao) => $obrigacao->whereIn('venda_id', $versoes->pluck('id')))->pluck('id');

        return (float) Lancamento::whereIn('forma_pagamento_id', $formas)->lockForUpdate()->get()
            ->sum(fn (Lancamento $lancamento) => $lancamento->tipo === 'entrada' ? (float) $lancamento->valor : -(float) $lancamento->valor);
    }

    private function descricaoParaObrigacao(ObrigacaoFinanceira $obrigacao): string
    {
        return match (true) {
            $obrigacao->venda_id !== null => "Venda #{$obrigacao->venda_id} liquidada",
            $obrigacao->compra_id !== null => "Compra #{$obrigacao->compra_id} liquidada",
            $obrigacao->compra_insumo_id !== null => "Compra de Insumo #{$obrigacao->compra_insumo_id} liquidada",
            $obrigacao->compra_insumo_desfeita_id !== null => 'Compra de Insumo #'.CompraInsumoDesfeita::findOrFail($obrigacao->compra_insumo_desfeita_id)->compra_insumo_id.' desfeita: valor de volta',
            $obrigacao->desfazer_id !== null => $this->descricaoDaVoltaDoDesfazer(Desfazer::findOrFail($obrigacao->desfazer_id)),
            $obrigacao->folha_pagamento_id !== null => "Folha de Pagamento #{$obrigacao->folha_pagamento_id} liquidada",
            $obrigacao->parcela_arrendamento_id !== null => "Parcela de Arrendamento #{$obrigacao->parcela_arrendamento_id} liquidada",
            $obrigacao->ordem_frete_id !== null => "Frete #{$obrigacao->ordem_frete_id} liquidado",
            default => "Obrigação Financeira #{$obrigacao->id} liquidada",
        };
    }

    /** A volta do dinheiro de um desfazer (LC1): "Compra #N desfeita: valor de volta", no molde da compra de insumo. */
    private function descricaoDaVoltaDoDesfazer(Desfazer $desfazer): string
    {
        return match ($desfazer->tipo) {
            'compra' => "Compra #{$desfazer->registro_id} desfeita: valor de volta",
            default => "Desfazer #{$desfazer->id}: valor de volta",
        };
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
