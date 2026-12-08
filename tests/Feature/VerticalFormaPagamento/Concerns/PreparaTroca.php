<?php

namespace Tests\Feature\VerticalFormaPagamento\Concerns;

use App\Models\Compra;
use App\Models\Fazenda;
use App\Models\FormaPagamento;
use App\Models\Fornecedor;
use App\Models\Kyc;
use App\Models\Lancamento;
use App\Models\ObrigacaoFinanceira;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Models\Venda;
use App\Services\AuthService;
use App\Services\OutboxService;
use App\Support\HojeDaFazenda;
use Tests\Concerns\CongelaNaNoiteDeBrasilia;

/**
 * Apoio dos testes da etapa 1d (valor do animal na troca e a diferença):
 * fazenda com Titular (para a Carteira), conta a pagar/receber criada no
 * banco com o valor da parcela como total, liquidação pela rota e leitura do
 * que nasceu (venda ou compra da troca, parcela da diferença, saldo).
 */
trait PreparaTroca
{
    use CongelaNaNoiteDeBrasilia;

    private int $ultimaFazendaComDono;

    /** @return array{0:int,1:int,2:string} fazenda, usuario, token */
    private function fazendaComDono(string $email): array
    {
        $fazenda = Fazenda::create(['nome' => "Fazenda {$email}"]);
        $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']);
        $fazenda->update(['titular_id' => $titular->id]);
        $this->ultimaFazendaComDono = $fazenda->id;
        Kyc::create(['titular_id' => $titular->id, 'status' => 'aprovado', 'verificado_em' => now()]);
        $usuario = app(AuthService::class)->registrar('Dono', $email, null, 'senha123');
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $fazenda->id, 'papel' => 'dono']);
        $token = Usuario::where('email', $email)->firstOrFail()->createToken('teste')->plainTextToken;

        return [$fazenda->id, $usuario->id, $token];
    }

    /**
     * Conta com UMA parcela pendente. O total da conta é o valor da parcela
     * (em reais), ou $totalConta quando a parcela é em arroba.
     */
    private function parcela(int $fazenda, string $direcao, float $valor, string $nome, string $unidade = 'dinheiro', string $vencimento = '2026-02-10', ?float $totalConta = null): FormaPagamento
    {
        $total = $totalConta ?? $valor;
        if ($direcao === 'a_pagar') {
            $fornecedor = Fornecedor::create(['nome' => 'Marília '.uniqid()])->id;
            $origem = Compra::create([
                'fazenda_id' => $fazenda, 'fornecedor_id' => $fornecedor,
                'chave_idempotencia' => 'compra-'.uniqid(), 'data_compra' => '2026-01-01', 'valor_total' => $total,
            ]);
            $obrigacao = ObrigacaoFinanceira::create(['fazenda_id' => $fazenda, 'compra_id' => $origem->id, 'direcao' => 'a_pagar', 'valor' => $total]);
        } else {
            $origem = Venda::create([
                'fazenda_id' => $fazenda, 'chave_idempotencia' => 'venda-'.uniqid(), 'animal_ids' => [],
                'data_venda' => '2026-01-01 10:00:00', 'valor_bruto' => $total, 'cpv' => 0, 'deducao_fiscal' => 0,
                'fiscal_e_premissa' => true, 'receita_liquida' => $total,
            ]);
            $obrigacao = ObrigacaoFinanceira::create(['fazenda_id' => $fazenda, 'venda_id' => $origem->id, 'direcao' => 'a_receber', 'valor' => $total]);
        }

        return FormaPagamento::create([
            'obrigacao_financeira_id' => $obrigacao->id, 'nome' => $nome, 'unidade' => $unidade,
            'valor' => $valor, 'data' => '2026-01-10', 'vencimento' => $vencimento,
        ]);
    }

    private function liquidar(string $token, int $formaId, array $corpo)
    {
        return $this->como($token)->postJson("/api/formas-pagamento/{$formaId}/liquidar", $corpo);
    }

    // Duas fazendas no mesmo teste: o guard guarda o usuário da requisição anterior.
    private function como(string $token): self
    {
        app('auth')->forgetGuards();

        return $this->withHeader('Authorization', "Bearer {$token}");
    }

    /** O dia da fazenda dada, ou o da última criada por `fazendaComDono` (todas de Brasília nesses testes). */
    private function hoje(?int $fazendaId = null): string
    {
        return HojeDaFazenda::de($fazendaId ?? $this->ultimaFazendaComDono)->data();
    }

    private function vendaDaTroca(FormaPagamento $p): Venda
    {
        return Venda::where('chave_idempotencia', "forma-pagamento-{$p->id}:especie")->sole();
    }

    private function compraDaTroca(FormaPagamento $p): Compra
    {
        return Compra::where('chave_idempotencia', "forma-pagamento-{$p->id}:recebimento")->sole();
    }

    private function obrigacaoDaVenda(Venda $venda): ObrigacaoFinanceira
    {
        return ObrigacaoFinanceira::where('venda_id', $venda->id)->sole();
    }

    private function obrigacaoDaCompra(Compra $compra): ObrigacaoFinanceira
    {
        return ObrigacaoFinanceira::where('compra_id', $compra->id)->sole();
    }

    private function diferencaDe(FormaPagamento $p): ?FormaPagamento
    {
        return FormaPagamento::where('diferenca_de_forma_pagamento_id', $p->id)->first();
    }

    /** @return array<string, FormaPagamento> as parcelas da conta, por nome */
    private function parcelasPorNome(ObrigacaoFinanceira $obrigacao): array
    {
        return $obrigacao->formasPagamento()->get()->keyBy('nome')->all();
    }

    /** Processa os eventos pendentes e devolve o saldo da Carteira (entradas menos saídas). */
    private function saldoDaCarteira(): float
    {
        app(OutboxService::class)->processarPendentes();

        return round((float) Lancamento::all()->sum(fn (Lancamento $l) => $l->tipo === 'entrada' ? (float) $l->valor : -(float) $l->valor), 2);
    }
}
