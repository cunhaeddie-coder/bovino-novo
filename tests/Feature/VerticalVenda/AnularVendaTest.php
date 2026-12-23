<?php

namespace Tests\Feature\VerticalVenda;

use App\Exceptions\FazendaNaoEncontrada;
use App\Models\Animal;
use App\Models\EtapaProtocolo;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\FormaPagamento;
use App\Models\Lancamento;
use App\Models\LancamentoFiscal;
use App\Models\Papel;
use App\Models\Piquete;
use App\Models\TaxaDaVendaHistorico;
use App\Models\Usuario;
use App\Models\Venda;
use App\Services\FormaPagamentoService;
use App\Services\OutboxService;
use App\Services\ProtocoloReprodutivoService;
use App\Services\VendaService;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\VerticalFormaPagamento\Concerns\PreparaTroca;
use Tests\Feature\VerticalVenda\Concerns\VendeNoMarketplace;
use Tests\TestCase;

/**
 * E4-A1.03 (DE10, DP2, 08/12/2026): "Anular a venda" só na venda feita em Vendas, quando ela não aconteceu.
 * O `VendaService::anular` cria a versão nova com zero animais e R$ 0,00 (`vendas.anulacao`), na data da venda, pelo
 * mesmo caminho da correção (INV-026, V1): a Carteira lança só a diferença, os animais voltam ao último piquete, as
 * parcelas pendentes são canceladas (`cancelada_em`) e as etapas de protocolo que a venda fechou reabrem (DE7).
 *
 * O cenário: três animais de custos diferentes vendidos por R$ 6.480,00 em 20/11/2026, com imposto de 1,5%.
 * Contrato escolhido para o serviço (a E4-A1.09 segue): `anular(int $usuarioId, int $vendaId, string $chaveIdempotencia): array`
 * com `reenvio_detectado`, `venda` (a versão da anulação) e `venda_original_id`; rota `POST /api/vendas/{venda}/anular`
 * com `chave_idempotencia`.
 */
class AnularVendaTest extends TestCase
{
    use PreparaTroca;
    use RefreshDatabase;
    use VendeNoMarketplace;

    private const DIA_DA_VENDA = '2026-11-20';

    private VendaService $vendas;

    private int $fazenda;

    private int $jose;

    private string $token;

    /** @var int[] */
    private array $animais;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vendas = app(VendaService::class);
        [$this->fazenda, $this->jose, $this->token] = $this->fazendaComDono('jose@fazenda.com');
        TaxaDaVendaHistorico::create(['fazenda_id' => $this->fazenda, 'usuario_id' => $this->jose, 'taxa' => 0.0150, 'vale_a_partir_de' => '2025-01-01', 'quem_paga_padrao' => 'vendedor']);
        $this->animais = collect([612.40, 845.15, 1033.70])
            ->map(fn (float $custo) => Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo'])->id)
            ->all();
    }

    /** DE10 — a versão nova tem zero animais e R$ 0,00, marcada como anulação, na data da venda; o imposto fecha em zero. */
    public function test_anular_cria_a_versao_com_zero_animais_e_zero_reais_marcada(): void
    {
        $original = $this->vender();

        $resposta = $this->vendas->anular($this->jose, $original->id, 'anular-1');

        $this->assertFalse($resposta['reenvio_detectado']);
        $anulacao = $resposta['venda'];
        $this->assertSame($original->id, $anulacao->venda_original_id);
        $this->assertSame(self::DIA_DA_VENDA.' 10:00:00', $anulacao->data_venda->format('Y-m-d H:i:s'), 'a_anulacao_fica_na_data_da_venda');
        $this->assertEqualsWithDelta(0.0, (float) $anulacao->valor_bruto, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $anulacao->cpv, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $anulacao->deducao_fiscal, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $anulacao->receita_liquida, 0.001);
        $this->assertSame([], $anulacao->animal_ids);
        $this->assertSame(0, $anulacao->animais()->count());
        $this->assertTrue((bool) DB::table('vendas')->where('id', $anulacao->id)->value('anulacao'), 'a_versao_nova_e_marcada_como_anulacao');
        $this->assertFalse((bool) DB::table('vendas')->where('id', $original->id)->value('anulacao'), 'a_original_nao_e_marcada');

        $this->assertSame([$anulacao->id], Venda::atuais()->where('fazenda_id', $this->fazenda)->pluck('id')->all(), 'a_venda_vale_pela_versao_atual');
        $this->assertEqualsWithDelta(0.0, (float) LancamentoFiscal::where('venda_id', $anulacao->id)->sole()->deducao_fiscal, 0.001, 'o_imposto_da_versao_fecha_em_zero');
        $this->assertEqualsWithDelta(0.0, (float) LancamentoFiscal::whereIn('venda_id', Venda::atuais()->pluck('id'))->sum('deducao_fiscal'), 0.001);

        $this->assertEqualsWithDelta(97.20, (float) $original->fresh()->deducao_fiscal, 0.001, 'a_original_nao_muda');
        $this->assertEqualsWithDelta(6480.00, (float) $original->fresh()->valor_bruto, 0.001);
    }

    /** DE10, DAp13 — os animais voltam a ativo e ao último piquete, sem data de saída. */
    public function test_os_animais_voltam_ativos_ao_ultimo_piquete(): void
    {
        $canto = Piquete::create(['fazenda_id' => $this->fazenda, 'nome' => 'Canto do Açude', 'dias_descanso' => 34]);
        $grota = Piquete::create(['fazenda_id' => $this->fazenda, 'nome' => 'Grota Funda', 'dias_descanso' => 41]);
        Animal::whereKey($this->animais[0])->update(['piquete_id' => $canto->id]);
        Animal::whereKey($this->animais[1])->update(['piquete_id' => $grota->id]);
        $original = $this->vender();
        $this->assertSame('vendido', Animal::find($this->animais[0])->status);

        $this->vendas->anular($this->jose, $original->id, 'anular-1');

        foreach ($this->animais as $id) {
            $animal = Animal::find($id);
            $this->assertSame('ativo', $animal->status, "animal_{$id}_volta_ao_rebanho");
            $this->assertNull($animal->data_saida, "animal_{$id}_sem_data_de_saida");
        }
        $this->assertSame($canto->id, Animal::find($this->animais[0])->piquete_id);
        $this->assertSame($grota->id, Animal::find($this->animais[1])->piquete_id);
        $this->assertNull(Animal::find($this->animais[2])->piquete_id);
    }

    /** DE10, DAp13 — o piquete do último lugar está arquivado: recusa sem efeito, no molde da correção. */
    public function test_piquete_arquivado_recusa_o_anular_sem_efeito(): void
    {
        $curral = Piquete::create(['fazenda_id' => $this->fazenda, 'nome' => 'Curral Velho', 'dias_descanso' => 29]);
        Animal::whereKey($this->animais[2])->update(['piquete_id' => $curral->id]);
        $original = $this->vender();
        Piquete::whereKey($curral->id)->update(['arquivado_em' => '2026-12-01 09:00:00']);

        $this->assertRecusada(function () use ($original) {
            $this->vendas->anular($this->jose, $original->id, 'anular-1');
        }, 'que está arquivado');
    }

    /** DE10 — a Carteira lança só a diferença, na data da venda, e o saldo volta a zero. */
    public function test_a_carteira_lanca_so_a_diferenca_na_data_da_venda(): void
    {
        $original = $this->vender();
        $this->assertEqualsWithDelta(6480.00, $this->saldoDaCarteira(), 0.01);

        $this->vendas->anular($this->jose, $original->id, 'anular-1');

        $this->assertEqualsWithDelta(0.00, $this->saldoDaCarteira(), 0.01, 'a_venda_anulada_nao_deixa_saldo');
        $this->assertSame(2, Lancamento::count(), 'a_entrada_e_um_so_lancamento_contrario');
        $saida = Lancamento::where('tipo', 'saida')->sole();
        $this->assertEqualsWithDelta(6480.00, (float) $saida->valor, 0.01);
        $this->assertSame(self::DIA_DA_VENDA, $saida->data_lancamento->format('Y-m-d'), 'a_diferenca_na_data_da_venda');
    }

    /** DE10, V1 — anulada antes da varredura processar a venda: a Carteira não recebe nada. */
    public function test_anular_antes_da_varredura_nao_lanca_nada_na_carteira(): void
    {
        $original = $this->vender();

        $this->vendas->anular($this->jose, $original->id, 'anular-1');

        $this->assertEqualsWithDelta(0.00, $this->saldoDaCarteira(), 0.01);
        $this->assertSame(0, Lancamento::count());
    }

    /** DE10 — as parcelas pendentes ficam canceladas; a paga na data da venda (a "à vista" criada com ela) não impede. */
    public function test_as_parcelas_pendentes_ficam_canceladas(): void
    {
        $original = $this->vender([
            ['nome' => 'Entrada', 'valor' => 1500.45, 'vencimento' => self::DIA_DA_VENDA, 'pago' => true, 'meio' => 'dinheiro'],
            ['nome' => '2ª parcela', 'valor' => 2000.30, 'vencimento' => '2026-12-20'],
            ['nome' => '3ª parcela', 'valor' => 2979.25, 'vencimento' => '2027-01-20'],
        ]);
        $this->assertEqualsWithDelta(1500.45, $this->saldoDaCarteira(), 0.01);

        $this->vendas->anular($this->jose, $original->id, 'anular-1');

        $formas = FormaPagamento::orderBy('id')->get()->keyBy('nome');
        $this->assertNotNull($formas['2ª parcela']->getAttribute('cancelada_em'), 'segunda_parcela_cancelada');
        $this->assertNotNull($formas['3ª parcela']->getAttribute('cancelada_em'), 'terceira_parcela_cancelada');
        $this->assertNull($formas['Entrada']->getAttribute('cancelada_em'), 'a_paga_nao_se_cancela');
        $this->assertEqualsWithDelta(0.00, $this->saldoDaCarteira(), 0.01, 'a_entrada_recebida_volta_pela_diferenca');
    }

    /** DE10, DE7 — as etapas de protocolo que a venda fechou reabrem; a que já tinha sido feita não muda. */
    public function test_as_etapas_de_protocolo_fechadas_pela_venda_reabrem(): void
    {
        $vaca = Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => 701.35, 'status' => 'ativo', 'sexo' => Animal::SEXO_FEMEA])->id;
        $protocolo = app(ProtocoloReprodutivoService::class)->iniciar($this->jose, $this->fazenda, [$vaca], '2026-11-10 08:00:00', 'protocolo-1')['protocolo'];
        $original = $this->vendas->registrar($this->jose, $this->fazenda, [$vaca], 2388.90, self::DIA_DA_VENDA.' 10:00:00', 'venda-vaca')['venda'];
        $fechadas = EtapaProtocolo::where('protocolo_reprodutivo_id', $protocolo->id)->get()->filter(fn (EtapaProtocolo $e) => $e->getAttribute('nao_feita_em') !== null);
        $this->assertCount(2, $fechadas, 'a_venda_fecha_as_duas_etapas_abertas');

        $this->vendas->anular($this->jose, $original->id, 'anular-vaca');

        $etapas = EtapaProtocolo::where('protocolo_reprodutivo_id', $protocolo->id)->get()->keyBy('tipo');
        foreach (['prostaglandina', 'retirada_ia'] as $tipo) {
            $this->assertNull($etapas[$tipo]->getAttribute('nao_feita_em'), "{$tipo}_reaberta");
            $this->assertNull($etapas[$tipo]->getAttribute('saida_tipo'));
            $this->assertNull($etapas[$tipo]->getAttribute('saida_id'));
            $this->assertNull($etapas[$tipo]->data_realizada, "{$tipo}_continua_por_fazer");
        }
        $this->assertNotNull($etapas['implante']->data_realizada, 'a_etapa_ja_feita_nao_muda');
        $this->assertNull($etapas['implante']->getAttribute('nao_feita_em'));
        $this->assertNull(DB::table('protocolos_reprodutivos')->where('id', $protocolo->id)->value('interrompido_em'), 'o_protocolo_deixa_de_estar_interrompido');
    }

    /** DE10 — a parcela a prazo já recebida: recusa com a frase aprovada, sem efeito. */
    public function test_parcela_a_prazo_recebida_recusa_com_a_frase_sem_efeito(): void
    {
        $original = $this->vender([
            ['nome' => '1ª parcela', 'valor' => 2718.30, 'vencimento' => '2026-12-05'],
            ['nome' => '2ª parcela', 'valor' => 3761.70, 'vencimento' => '2027-01-05'],
        ]);
        $primeira = FormaPagamento::where('nome', '1ª parcela')->sole();
        DB::table('formas_pagamento')->where('id', $primeira->id)->update(['pago_em' => '2026-11-28', 'meio_liquidacao' => 'dinheiro', 'valor_liquidado_reais' => 2718.30]);

        $this->assertRecusada(function () use ($original) {
            $this->vendas->anular($this->jose, $original->id, 'anular-1');
        }, 'Não dá para anular: a 1ª parcela, de R$ 2.718,30, foi recebida em 28/11/2026. A volta de uma venda que aconteceu é uma devolução, que ainda não existe.');
    }

    /** A venda a prazo com a 1ª parcela recebida com animal no dia da venda (cenário dos testes de achado R4). */
    private function venderComParcelaRecebidaComAnimal(): array
    {
        $original = $this->vender([
            ['nome' => '1ª parcela', 'valor' => 2718.30, 'vencimento' => '2026-12-05'],
            ['nome' => '2ª parcela', 'valor' => 3761.70, 'vencimento' => '2027-01-05'],
        ]);
        $primeira = FormaPagamento::where('nome', '1ª parcela')->sole();
        app(FormaPagamentoService::class)->liquidar($this->jose, $primeira->id, null, null, 'especie', 2210.40, 'dinheiro', null, self::DIA_DA_VENDA);

        return [$original, $primeira->fresh()];
    }

    /** R4 — a parcela recebida com animal, mesmo no dia da venda, segura o anular: recusa sem efeito. */
    public function test_parcela_recebida_com_animal_no_dia_da_venda_recusa_o_anular_sem_efeito(): void
    {
        [$original, $primeira] = $this->venderComParcelaRecebidaComAnimal();
        $this->assertSame('especie', $primeira->meio_liquidacao);
        $this->assertSame(self::DIA_DA_VENDA, $primeira->pago_em->toDateString());

        $this->assertRecusada(function () use ($original) {
            $this->vendas->anular($this->jose, $original->id, 'anular-1');
        }, 'Não dá para anular: a 2ª parcela, de R$ 2.210,40, foi recebida em 20/11/2026. A volta de uma venda que aconteceu é uma devolução, que ainda não existe.');
    }

    /** R4 — desfeito o recebimento, o anular passa e a Carteira fecha em zero. */
    public function test_desfeito_o_recebimento_com_animal_o_anular_passa_e_a_carteira_fecha_em_zero(): void
    {
        [$original, $primeira] = $this->venderComParcelaRecebidaComAnimal();

        $this->como($this->token)->postJson("/api/formas-pagamento/{$primeira->id}/desfazer-pagamento", ['chave_idempotencia' => 'desfaz-1'])->assertStatus(201);
        $this->vendas->anular($this->jose, $original->id, 'anular-1');

        app(OutboxService::class)->processarPendentes();
        $this->assertEqualsWithDelta(0.00, $this->saldoDaCarteira(), 0.001);
        $this->assertSame(1, EventoDominio::where('tipo', 'venda_anulada')->count());
    }

    /** R4 — o controle: a parcela paga em dinheiro no dia da venda não segura o anular. */
    public function test_parcela_paga_em_dinheiro_no_dia_da_venda_nao_segura_o_anular(): void
    {
        $original = $this->vender([
            ['nome' => '1ª parcela', 'valor' => 2718.30, 'vencimento' => self::DIA_DA_VENDA, 'pago' => true, 'meio' => 'dinheiro'],
            ['nome' => '2ª parcela', 'valor' => 3761.70, 'vencimento' => '2027-01-05'],
        ]);

        $this->vendas->anular($this->jose, $original->id, 'anular-1');

        $this->assertSame(1, EventoDominio::where('tipo', 'venda_anulada')->count());
    }

    /** DE10 — só a versão atual se anula: a que uma correção já substituiu é recusada, sem efeito. */
    public function test_versao_antiga_recusa_sem_efeito(): void
    {
        $original = $this->vender();
        $this->vendas->corrigir($this->jose, $original->id, array_slice($this->animais, 0, 2), 4310.65, 'correcao-1');

        $this->assertRecusada(function () use ($original) {
            $this->vendas->anular($this->jose, $original->id, 'anular-1');
        });
    }

    /** DE10, CV1 — a venda do Marketplace não se anula por aqui: a mesma frase da correção, sem efeito. */
    public function test_venda_do_marketplace_recusa_sem_efeito(): void
    {
        $venda = $this->vendaDoMarketplace($this->fazenda, $this->jose, $this->animais, 5890.35, 'neg-anular');

        $this->assertRecusada(function () use ($venda) {
            $this->vendas->anular($this->jose, $venda->id, 'anular-1');
        }, 'Feita no Marketplace: não se corrige nem se anula por aqui.');
    }

    /** DE10, DA30 — a venda que nasceu de pagamento com animal se desfaz pelo pagamento (DF3), não por aqui. */
    public function test_venda_da_troca_recusa_sem_efeito(): void
    {
        $entregue = Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => 1640.20, 'status' => 'ativo'])->id;
        $parcela = $this->parcela($this->fazenda, 'a_pagar', 1370.65, 'Frete #8');
        $this->liquidar($this->token, $parcela->id, ['meio' => 'especie', 'animal_id' => $entregue, 'valor_animal' => 1905.40, 'acerto_diferenca' => 'dinheiro'])->assertOk();
        $venda = $this->vendaDaTroca($parcela);
        app(OutboxService::class)->processarPendentes();

        $this->assertRecusada(function () use ($venda) {
            $this->vendas->anular($this->jose, $venda->id, 'anular-1');
        });
        $this->assertSame('vendido', Animal::find($entregue)->status);
    }

    /** C6 — o reenvio com a chave já gravada devolve o registro, sem efeito novo. */
    public function test_reenvio_do_anular_devolve_o_registro(): void
    {
        $original = $this->vender();
        $primeira = $this->vendas->anular($this->jose, $original->id, 'anular-1');
        app(OutboxService::class)->processarPendentes();
        $depois = $this->foto();

        $reenvio = $this->vendas->anular($this->jose, $original->id, 'anular-1');

        $this->assertTrue($reenvio['reenvio_detectado']);
        $this->assertSame($primeira['venda']->id, $reenvio['venda']->id);
        app(OutboxService::class)->processarPendentes();
        $this->assertSame($depois, $this->foto());
    }

    /** Achado da revisão do pacote 1 — a chave de reenvio da anulação de uma venda não anula outra: recusa, sem efeito. */
    public function test_a_chave_da_anulacao_de_outra_venda_e_recusada_e_o_reenvio_da_mesma_continua_devolvendo(): void
    {
        $a = $this->vender(null, 'venda-a');
        $outros = collect([733.90, 951.25])
            ->map(fn (float $custo) => Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo'])->id)->all();
        $b = $this->vendas->registrar($this->jose, $this->fazenda, $outros, 3920.00, self::DIA_DA_VENDA.' 10:00:00', 'venda-b')['venda'];
        $anulacaoDeA = $this->vendas->anular($this->jose, $a->id, 'anular-a');
        $antes = $this->foto();

        try {
            $this->vendas->anular($this->jose, $b->id, 'anular-a');
            $this->fail('A chave da anulação da venda A não pode anular a venda B.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('A chave de reenvio já pertence a outra venda', $e->getMessage());
        }

        $this->assertSame($antes, $this->foto());
        $this->assertSame('vendido', Animal::find($outros[0])->status, 'a venda B continua valendo');
        $reenvio = $this->vendas->anular($this->jose, $a->id, 'anular-a'); // o controle: a mesma venda devolve a mesma anulação
        $this->assertTrue($reenvio['reenvio_detectado']);
        $this->assertSame($anulacaoDeA['venda']->id, $reenvio['venda']->id);
    }

    /** C6 — o reenvio simultâneo: o primeiro envio termina entre a conferência e a transação do segundo. O segundo reconhece, não recusa. */
    public function test_reenvio_simultaneo_do_anular_devolve_o_registro_em_vez_de_recusar(): void
    {
        $original = $this->vender();
        $primeira = null;
        $this->aoAbrirATransacaoFazOPrimeiroEnvio(function () use ($original, &$primeira) {
            $primeira = $this->vendas->anular($this->jose, $original->id, 'anular-simultaneo');
        });

        $segunda = $this->vendas->anular($this->jose, $original->id, 'anular-simultaneo');

        $this->assertNotNull($primeira, 'o_primeiro_envio_aconteceu');
        $this->assertTrue($segunda['reenvio_detectado']);
        $this->assertSame($primeira['venda']->id, $segunda['venda']->id);
        $this->assertSame(2, Venda::where('fazenda_id', $this->fazenda)->count(), 'a_anulacao_nasceu_uma_vez_so');
    }

    /** DA12, INV-029 — a venda de outra fazenda e a que não existe recebem a mesma recusa, sem efeito. */
    public function test_quem_nao_opera_a_fazenda_recebe_a_mesma_recusa_de_venda_que_nao_existe(): void
    {
        $original = $this->vender();
        $intruso = Usuario::create(['nome' => 'Intruso'])->id;
        $outraFazenda = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        Papel::create(['usuario_id' => $intruso, 'fazenda_id' => $outraFazenda, 'papel' => 'dono']);
        $antes = $this->foto();

        foreach ([$original->id, 999999] as $vendaId) {
            try {
                $this->vendas->anular($intruso, $vendaId, 'anular-intruso');
                $this->fail('Quem não opera a fazenda da venda era para ser recusado.');
            } catch (FazendaNaoEncontrada $e) {
                $this->assertSame(FazendaNaoEncontrada::MENSAGEM, $e->getMessage());
            }
        }

        $this->assertSame($antes, $this->foto());
    }

    /** A rota: POST /api/vendas/{venda}/anular com a chave de reenvio; a resposta traz a versão nova. */
    public function test_anular_pela_api_e_o_reenvio(): void
    {
        $original = $this->vender();

        $resposta = $this->como($this->token)->postJson("/api/vendas/{$original->id}/anular", ['chave_idempotencia' => 'anular-http']);

        $resposta->assertSuccessful()->assertJsonPath('reenvio_detectado', false)->assertJsonPath('venda.venda_original_id', $original->id);
        $anulacaoId = $resposta->json('venda.id');
        $this->assertSame([$anulacaoId], Venda::atuais()->where('fazenda_id', $this->fazenda)->pluck('id')->all());

        $reenvio = $this->como($this->token)->postJson("/api/vendas/{$original->id}/anular", ['chave_idempotencia' => 'anular-http']);
        $reenvio->assertSuccessful()->assertJsonPath('reenvio_detectado', true)->assertJsonPath('venda.id', $anulacaoId);
        $this->assertSame(2, Venda::where('fazenda_id', $this->fazenda)->count());
    }

    /** A rota recusa com 422 e a frase, sem efeito. */
    public function test_a_rota_recusa_a_venda_do_marketplace_com_a_frase(): void
    {
        $venda = $this->vendaDoMarketplace($this->fazenda, $this->jose, $this->animais, 5120.80, 'neg-http');
        $antes = $this->foto();

        $this->como($this->token)->postJson("/api/vendas/{$venda->id}/anular", ['chave_idempotencia' => 'anular-http'])
            ->assertStatus(422)
            ->assertJsonPath('mensagem', 'Feita no Marketplace: não se corrige nem se anula por aqui.');

        $this->assertSame($antes, $this->foto());
    }

    /** LC19 — a anulação é terminal: anular de novo (outra chave), anular a versão de antes ou corrigir recusam com a data. */
    public function test_a_anulacao_e_terminal_no_anular_e_no_corrigir(): void
    {
        $original = $this->vender();
        $anulacao = $this->vendas->anular($this->jose, $original->id, 'anular-1')['venda'];

        foreach ([
            fn () => $this->vendas->anular($this->jose, $anulacao->id, 'anular-2'),
            fn () => $this->vendas->anular($this->jose, $original->id, 'anular-3'),
            fn () => $this->vendas->corrigir($this->jose, $anulacao->id, [$this->animais[0]], 1500.70, 'corrigir-1'),
            fn () => $this->vendas->corrigir($this->jose, $original->id, [$this->animais[0]], 1500.70, 'corrigir-2'),
        ] as $acao) {
            $this->assertRecusada($acao, 'Esta venda já foi anulada em '.HojeDaFazenda::de($this->fazenda)->dia()->format('d/m/Y').'.');
        }
    }

    /**
     * DE10, LC21 — as pendentes de todas as versões da cadeia ficam canceladas. A correção (E4-A1.09b) só passa com a venda
     * recebida inteira no dia dela, então a pendente de cada versão nasce aqui de uma parcela desfeita direto no banco.
     */
    public function test_pendentes_de_todas_as_versoes_e_parcela_recebida_numa_versao_antiga(): void
    {
        $original = $this->vender();
        $corrigida = $this->vendas->corrigir($this->jose, $original->id, array_slice($this->animais, 0, 2), 4310.65, 'correcao-1')['venda'];
        DB::table('formas_pagamento')->update(['pago_em' => null, 'meio_liquidacao' => null, 'valor_liquidado_reais' => null]);

        $this->vendas->anular($this->jose, $corrigida->id, 'anular-1');

        $this->assertSame(0, FormaPagamento::get()->filter(fn (FormaPagamento $f) => $f->pago_em === null && $f->getAttribute('cancelada_em') === null)->count(), 'nenhuma_pendente_de_nenhuma_versao_sobra');
        $this->assertSame(2, FormaPagamento::whereNotNull('cancelada_em')->count());
        $this->assertSame(1, EventoDominio::where('tipo', 'venda_anulada')->count());
        $evento = EventoDominio::where('tipo', 'venda_anulada')->sole();
        $this->assertSame($corrigida->id, $evento->payload['venda_original_id']);
        $this->assertSame('anular-1:evento', $evento->chave_idempotencia);
    }

    /** DE10 — a parcela da versão ANTIGA recebida noutro dia segura o anular da versão atual. */
    public function test_parcela_recebida_numa_versao_antiga_recusa_sem_efeito(): void
    {
        $original = $this->vender([
            ['nome' => '1ª parcela', 'valor' => 3100.20, 'vencimento' => self::DIA_DA_VENDA, 'pago' => true, 'meio' => 'dinheiro'],
            ['nome' => '2ª parcela', 'valor' => 3379.80, 'vencimento' => self::DIA_DA_VENDA, 'pago' => true, 'meio' => 'dinheiro'],
        ]);
        $corrigida = $this->vendas->corrigir($this->jose, $original->id, array_slice($this->animais, 0, 2), 4310.65, 'correcao-1')['venda'];
        DB::table('formas_pagamento')->where('nome', '1ª parcela')->update(['pago_em' => '2026-12-01']);

        $this->assertRecusada(function () use ($corrigida) {
            $this->vendas->anular($this->jose, $corrigida->id, 'anular-1');
        }, 'Não dá para anular: a 1ª parcela, de R$ 3.100,20, foi recebida em 01/12/2026.');
    }

    /** QL2 (A) — a venda da troca recusa o anular com a frase nova; o corrigir mantém a de hoje. */
    public function test_a_venda_da_troca_recusa_com_a_frase_nova_no_anular(): void
    {
        $entregue = Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => 1640.20, 'status' => 'ativo'])->id;
        $parcela = $this->parcela($this->fazenda, 'a_pagar', 1370.65, 'Frete #8');
        $this->liquidar($this->token, $parcela->id, ['meio' => 'especie', 'animal_id' => $entregue, 'valor_animal' => 1905.40, 'acerto_diferenca' => 'dinheiro'])->assertOk();
        $venda = $this->vendaDaTroca($parcela);

        $this->assertRecusada(function () use ($venda) {
            $this->vendas->anular($this->jose, $venda->id, 'anular-1');
        }, "A venda #{$venda->id} é o animal entregue em pagamento de 'Frete #8' e não se corrige nem se anula: para voltar atrás, desfaça o pagamento de 'Frete #8'.");
        $this->assertRecusada(function () use ($venda) {
            $this->vendas->corrigir($this->jose, $venda->id, [$this->animais[0]], 1500.00, 'corrigir-1');
        }, 'e não se corrige: a troca é definitiva, como qualquer liquidação.');
    }

    // --- apoio ---

    /** @param  array<int, array<string, mixed>>|null  $parcelas */
    private function vender(?array $parcelas = null, string $chave = 'venda-original'): Venda
    {
        return $this->vendas->registrar($this->jose, $this->fazenda, $this->animais, 6480.00, self::DIA_DA_VENDA.' 10:00:00', $chave, $parcelas)['venda'];
    }

    /** O que uma recusa não pode mexer: vendas, animais, imposto, parcelas, eventos e Carteira. */
    private function foto(): array
    {
        return [
            'vendas' => Venda::count(),
            'status' => Animal::orderBy('id')->pluck('status', 'id')->all(),
            'fiscais' => LancamentoFiscal::count(),
            'formas' => FormaPagamento::count(),
            'canceladas' => FormaPagamento::get()->filter(fn (FormaPagamento $f) => $f->getAttribute('cancelada_em') !== null)->count(),
            'eventos' => EventoDominio::count(),
            'lancamentos' => Lancamento::count(),
        ];
    }

    private function assertRecusada(callable $acao, ?string $frase = null): void
    {
        app(OutboxService::class)->processarPendentes();
        $antes = $this->foto();

        try {
            $acao();
            $this->fail('A ação era para ser recusada.');
        } catch (DomainException $e) {
            if ($frase !== null) {
                $this->assertStringContainsString($frase, $e->getMessage());
            }
        }

        app(OutboxService::class)->processarPendentes();
        $this->assertSame($antes, $this->foto(), 'a_recusa_nao_deixa_efeito');
    }

    /**
     * Simula o reenvio simultâneo sem processo paralelo: no instante em que a transação do envio em curso abre, o
     * primeiro envio (mesma chave) já termina. A conferência de fora da transação, que olhou antes, não o viu.
     */
    private function aoAbrirATransacaoFazOPrimeiroEnvio(callable $primeiroEnvio): void
    {
        $feito = false;
        Event::listen(TransactionBeginning::class, function () use (&$feito, $primeiroEnvio) {
            if ($feito) {
                return;
            }
            $feito = true;
            $primeiroEnvio();
        });
    }
}
