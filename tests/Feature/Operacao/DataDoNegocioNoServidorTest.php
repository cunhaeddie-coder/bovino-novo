<?php

namespace Tests\Feature\Operacao;

use App\Models\Animal;
use App\Models\Anuncio;
use App\Models\Compra;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Lancamento;
use App\Models\LancamentoFiscal;
use App\Models\ObrigacaoFinanceira;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Models\Venda;
use App\Services\GtaService;
use App\Services\NegociacaoService;
use App\Services\OutboxService;
use App\Services\SeparacaoVendaService;
use App\Support\HojeDaFazenda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\VerticalFormaPagamento\Concerns\PreparaTroca;
use Tests\TestCase;

/**
 * DAr11: `vendas.data_venda` e `compras.data_compra` guardam a hora de parede da fazenda
 * ("AAAA-MM-DD HH:MM:SS"), e o dia dessa hora é o dia de tudo o que nasce junto (saída do
 * animal, lançamento fiscal, parcelas). Os cinco caminhos em que o servidor escolhe o dia
 * (troca a pagar, troca a receber, GTA, separação e negociação) valem às 23h30 de Brasília
 * (02:30 UTC do dia seguinte) e ao meio-dia. Os instantes (`data_conclusao`, `concluida_em`)
 * continuam em UTC.
 */
class DataDoNegocioNoServidorTest extends TestCase
{
    use PreparaTroca;
    use RefreshDatabase;

    /** @return array<string, array{0:string,1:string,2:string}> relógio UTC, dia e hora da fazenda */
    public static function relogios(): array
    {
        return [
            'noite' => ['2026-12-08 02:30:00', '2026-12-07', '2026-12-07 23:30:00'],
            'meio-dia' => ['2026-12-08 15:00:00', '2026-12-08', '2026-12-08 12:00:00'],
        ];
    }

    private function relogio(string $relogio): Carbon
    {
        $instante = Carbon::parse($relogio, 'UTC');
        $this->travelTo($instante);

        return $instante;
    }

    /** O que nasce da venda fica no dia da fazenda: saída, fiscal, e as parcelas da conta. */
    private function conferirVenda(Venda $venda, string $dia, string $agora, bool $comAnimais = true): void
    {
        $venda = $venda->fresh();
        $this->assertSame($agora, $venda->data_venda->format('Y-m-d H:i:s'));
        if ($comAnimais) {
            foreach ($venda->animal_ids as $id) {
                $this->assertSame($dia, Animal::findOrFail($id)->data_saida->format('Y-m-d'));
            }
        }
        $this->assertSame($dia, LancamentoFiscal::where('venda_id', $venda->id)->sole()->data_lancamento->format('Y-m-d'));
        $this->conferirParcelas(ObrigacaoFinanceira::where('venda_id', $venda->id)->sole(), $dia);
    }

    private function conferirParcelas(ObrigacaoFinanceira $obrigacao, string $dia): void
    {
        $formas = $obrigacao->formasPagamento()->get();
        $this->assertNotEmpty($formas);
        foreach ($formas as $forma) {
            $this->assertSame($dia, $forma->data->format('Y-m-d'), "data de {$forma->nome}");
            $this->assertSame($dia, $forma->vencimento->format('Y-m-d'), "vencimento de {$forma->nome}");
            $this->assertSame($dia, $forma->pago_em->format('Y-m-d'), "pago_em de {$forma->nome}");
        }
    }

    /** @return array{0:int,1:int,2:int[]} fazenda, dono, animais */
    private function fazendaComAnimais(int $quantidade): array
    {
        $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']);
        $fazenda = Fazenda::create(['nome' => 'Fazenda Alegria', 'titular_id' => $titular->id])->id;
        $dono = Usuario::create(['nome' => 'José'])->id;
        Papel::create(['usuario_id' => $dono, 'fazenda_id' => $fazenda, 'papel' => 'dono']);
        $animais = collect(range(1, $quantidade))
            ->map(fn () => Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => 100, 'status' => 'ativo'])->id)
            ->all();

        return [$fazenda, $dono, $animais];
    }

    #[DataProvider('relogios')]
    public function test_agora_e_a_hora_da_fazenda_e_data_sao_os_10_primeiros_caracteres(string $relogio, string $dia, string $agora): void
    {
        $this->relogio($relogio);
        $hoje = HojeDaFazenda::de(Fazenda::create(['nome' => 'Fazenda Alegria', 'estado' => 'GO']));

        $this->assertSame($agora, $hoje->agora());
        $this->assertSame($dia, $hoje->data());
        $this->assertSame(substr($hoje->agora(), 0, 10), $hoje->data());
    }

    #[DataProvider('relogios')]
    public function test_troca_a_pagar_grava_a_venda_do_animal_no_dia_da_fazenda(string $relogio, string $dia, string $agora): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => 2000, 'status' => 'ativo']);
        $p = $this->parcela($fazenda, 'a_pagar', 1250, 'Frete #7');
        $this->relogio($relogio);

        $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 2480.00, 'acerto_diferenca' => 'dinheiro'])->assertOk();

        $p->refresh();
        $this->assertSame($dia, $p->pago_em->format('Y-m-d'));
        $venda = $this->vendaDaTroca($p);
        $this->assertEqualsWithDelta(2480.00, (float) $venda->valor_bruto, 0.001);
        $this->conferirVenda($venda, $dia, $agora);
    }

    #[DataProvider('relogios')]
    public function test_troca_a_receber_grava_a_compra_do_animal_no_dia_da_fazenda(string $relogio, string $dia, string $agora): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_receber', 7150, 'Venda a prazo');
        $this->relogio($relogio);

        $this->liquidar($token, $p->id, ['meio' => 'especie', 'valor_animal' => 7400.00, 'acerto_diferenca' => 'dinheiro'])->assertOk();

        $p->refresh();
        $this->assertSame($dia, $p->pago_em->format('Y-m-d'));
        $compra = Compra::findOrFail($this->compraDaTroca($p)->id);
        $this->assertEqualsWithDelta(7400.00, (float) $compra->valor_total, 0.001);
        $this->assertSame($agora, $compra->data_compra->format('Y-m-d H:i:s'));
        $this->conferirParcelas(ObrigacaoFinanceira::where('compra_id', $compra->id)->sole(), $dia);
    }

    #[DataProvider('relogios')]
    public function test_gta_concluida_grava_a_venda_no_dia_da_fazenda_e_a_conclusao_em_utc(string $relogio, string $dia, string $agora): void
    {
        [$fazenda, $dono, $animais] = $this->fazendaComAnimais(2);
        $gtas = app(GtaService::class);
        $registro = $gtas->registrar($dono, $fazenda, $animais, 'Frigorífico Central', 2, 112340.00, '2026-01-01 08:00:00', 'gta-dia');
        $instante = $this->relogio($relogio);

        $resultado = $gtas->concluir($dono, $registro['gta']->id);

        $venda = $resultado['venda'];
        $this->assertEqualsWithDelta(112340.00, (float) $venda->fresh()->valor_bruto, 0.001);
        $this->conferirVenda($venda, $dia, $agora);
        $this->assertSame($instante->toDateTimeString(), $resultado['gta']->fresh()->data_conclusao->toDateTimeString());
        $this->conferirCarteiraELeitura($fazenda, $dono, $venda, $dia);
    }

    #[DataProvider('relogios')]
    public function test_separacao_concluida_grava_a_venda_no_dia_da_fazenda_e_a_conclusao_em_utc(string $relogio, string $dia, string $agora): void
    {
        [$fazenda, $dono, $animais] = $this->fazendaComAnimais(2);
        $separacoes = app(SeparacaoVendaService::class);
        $registro = $separacoes->registrar($dono, $fazenda, $animais, 98765.00, '2026-01-01 08:00:00', 'separacao-dia');
        $instante = $this->relogio($relogio);

        $resultado = $separacoes->concluir($dono, $registro['separacao']->id);

        $venda = $resultado['venda'];
        $this->assertEqualsWithDelta(98765.00, (float) $venda->fresh()->valor_bruto, 0.001);
        $this->conferirVenda($venda, $dia, $agora);
        $this->assertSame($instante->toDateTimeString(), $resultado['separacao']->fresh()->data_conclusao->toDateTimeString());
        $this->conferirCarteiraELeitura($fazenda, $dono, $venda, $dia);
    }

    /** A Carteira (depois do outbox) e a leitura pela API mostram o mesmo dia. */
    private function conferirCarteiraELeitura(int $fazenda, int $dono, Venda $venda, string $dia): void
    {
        app(OutboxService::class)->processarPendentes();
        $lancamentos = Lancamento::all();
        $this->assertNotEmpty($lancamentos);
        foreach ($lancamentos as $lancamento) {
            $this->assertSame($dia, $lancamento->data_lancamento->format('Y-m-d'));
        }

        $token = Usuario::findOrFail($dono)->createToken('teste')->plainTextToken;
        $lista = $this->withHeader('Authorization', "Bearer {$token}")->getJson("/api/vendas?fazenda_id={$fazenda}")->assertOk();
        $this->assertStringStartsWith($dia, $lista->json('vendas.0.data_venda'));

        app('auth')->forgetGuards();
        $detalhe = $this->withHeader('Authorization', "Bearer {$token}")->getJson("/api/vendas/{$venda->id}?fazenda_id={$fazenda}")->assertOk();
        $this->assertSame($dia, $detalhe->json('venda.animais.0.situacao.data'));
    }

    #[DataProvider('relogios')]
    public function test_negociacao_concluida_grava_venda_e_compra_iguais_no_dia_da_fazenda(string $relogio, string $dia, string $agora): void
    {
        $vendedora = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $compradora = Fazenda::create(['nome' => 'Sítio Alegria'])->id;
        $joao = Usuario::create(['nome' => 'João'])->id;
        $maria = Usuario::create(['nome' => 'Maria'])->id;
        Papel::create(['usuario_id' => $joao, 'fazenda_id' => $vendedora, 'papel' => 'dono']);
        Papel::create(['usuario_id' => $maria, 'fazenda_id' => $compradora, 'papel' => 'dono']);
        $titular = Titular::create(['documento' => '111.444.777-35'.uniqid(), 'tipo_documento' => 'cpf']);
        Fazenda::where('id', $compradora)->update(['titular_id' => $titular->id]);
        Kyc::create(['titular_id' => $titular->id, 'status' => 'aprovado', 'verificado_em' => now()]);
        $anuncio = Anuncio::create(['fazenda_id' => $vendedora, 'preco_total' => 1337, 'status' => 'ativo', 'publicado_em' => '2026-01-01']);
        $a1 = Animal::create(['fazenda_id' => $vendedora, 'lote_id' => null, 'custo_aquisicao' => 600, 'status' => 'ativo']);
        $a2 = Animal::create(['fazenda_id' => $vendedora, 'lote_id' => null, 'custo_aquisicao' => 600, 'status' => 'ativo']);
        $anuncio->animais()->attach([$a1->id, $a2->id]);
        $service = app(NegociacaoService::class);
        $negociacao = $service->propor($maria, $anuncio->id, $compradora, 1337, 'negociacao-dia')['negociacao'];
        $service->aceitar($joao, $negociacao->id);
        $service->confirmarVendedor($joao, $negociacao->id);
        $instante = $this->relogio($relogio);

        $service->confirmarComprador($maria, $negociacao->id);

        $final = $negociacao->fresh();
        $this->assertSame('concluida', $final->status);
        $this->assertSame($instante->toDateTimeString(), $final->concluida_em->toDateTimeString());
        $venda = Venda::findOrFail($final->venda_id);
        $compra = Compra::findOrFail($final->compra_id);
        $this->assertEqualsWithDelta(1337.00, (float) $venda->valor_bruto, 0.001);
        $this->conferirVenda($venda, $dia, $agora);
        $this->assertSame($agora, $compra->data_compra->format('Y-m-d H:i:s'));
        $this->assertSame($venda->data_venda->format('Y-m-d H:i:s'), $compra->data_compra->format('Y-m-d H:i:s'));
        $this->conferirParcelas(ObrigacaoFinanceira::where('compra_id', $compra->id)->sole(), $dia);
    }
}
