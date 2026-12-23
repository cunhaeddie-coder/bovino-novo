<?php

namespace Tests\Feature\VerticalVenda;

use App\Models\Animal;
use App\Models\EventoDominio;
use App\Models\FormaPagamento;
use App\Models\Lancamento;
use App\Models\LancamentoFiscal;
use App\Models\TaxaDaVendaHistorico;
use App\Models\Venda;
use App\Services\Desfazer\DesfazerPagamentoService;
use App\Services\FormaPagamentoService;
use App\Services\OutboxService;
use App\Services\VendaService;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\VerticalFormaPagamento\Concerns\PreparaTroca;
use Tests\TestCase;

/**
 * E4-A1.09b (QL3 A, D1, D2, D3; achado de 12/12/2026): a correção da venda a prazo.
 *
 * O V1 foi desenhado para a venda recebida inteira, em dinheiro, no dia dela: a versão nova nasce "à vista, recebida no dia da
 * venda". Por isso o `corrigir` recusa, sem efeito, a venda com parcela a receber, recebida noutro dia ou em arroba (D1); a
 * Carteira lança cada pagamento pelo valor dele e o à vista da correção pela diferença das duas versões, qualquer que seja a
 * ordem das varreduras (D2); e o pagamento da versão substituída não se desfaz (D3).
 *
 * O cenário: três animais de custos diferentes vendidos por R$ 6.480,00 em 20/11/2026 (entrada de R$ 1.500,45, 2ª parcela de
 * R$ 2.000,30 e 3ª de R$ 2.979,25), corrigidos para R$ 5.000,10.
 */
class CorrecaoVendaAPrazoTest extends TestCase
{
    use PreparaTroca;
    use RefreshDatabase;

    private const DIA = '2026-11-20';

    private VendaService $vendas;

    private int $fazenda;

    private int $jose;

    /** @var int[] */
    private array $animais;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vendas = app(VendaService::class);
        [$this->fazenda, $this->jose] = $this->fazendaComDono('jose@fazenda.com');
        TaxaDaVendaHistorico::create(['fazenda_id' => $this->fazenda, 'usuario_id' => $this->jose, 'taxa' => 0.0150, 'vale_a_partir_de' => '2025-01-01', 'quem_paga_padrao' => 'vendedor']);
        $this->animais = collect([612.40, 845.15, 1033.70])
            ->map(fn (float $custo) => Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo'])->id)
            ->all();
    }

    /** S1 — a venda a prazo do achado: a correção recusa com a frase da QL3 (A), sem efeito, e a Carteira não muda. */
    public function test_s1_venda_a_prazo_recusa_a_correcao_com_a_frase(): void
    {
        $v1 = $this->vender($this->aPrazo());
        $this->assertEqualsWithDelta(1500.45, $this->saldoDaCarteira(), 0.001);

        $this->assertRecusada(
            fn () => $this->corrigir($v1),
            'Não dá para corrigir: a 2ª parcela, de R$ 2.000,30, ainda não foi recebida. Só se corrige a venda recebida inteira no dia dela: para mudar esta, anule a venda e lance de novo.',
        );

        $this->assertEqualsWithDelta(1500.45, $this->saldoDaCarteira(), 0.001, 'a_carteira_fica_no_que_foi_recebido');
        $this->assertSame([$v1->id], Venda::atuais()->where('fazenda_id', $this->fazenda)->pluck('id')->all(), 'a_venda_continua_a_mesma');
        $this->assertSame(2, FormaPagamento::pendentes()->count(), 'as_duas_parcelas_continuam_a_receber');

        // O caminho que a frase aponta: anular volta a Carteira a zero e cancela as parcelas.
        $this->vendas->anular($this->jose, $v1->id, 'anular-1');
        $this->assertEqualsWithDelta(0.0, $this->saldoDaCarteira(), 0.001);
        $this->assertSame(0, FormaPagamento::pendentes()->count());
    }

    /** S2 — o à vista desfeito e depois corrigido recusa. Controle: recebido de novo no dia da venda, a correção passa. */
    public function test_s2_a_vista_desfeito_recusa_e_recebido_de_novo_no_dia_passa(): void
    {
        $v1 = $this->vender();
        $this->assertEqualsWithDelta(6480.00, $this->saldoDaCarteira(), 0.001);
        $aVista = $this->forma($v1->id, 'à vista');
        app(DesfazerPagamentoService::class)->desfazer($this->jose, $aVista->id, 'desfazer-1');
        $this->assertEqualsWithDelta(0.0, $this->saldoDaCarteira(), 0.001);

        $this->assertRecusada(
            fn () => $this->corrigir($v1),
            'Não dá para corrigir: a 1ª parcela, de R$ 6.480,00, ainda não foi recebida. Só se corrige a venda recebida inteira no dia dela: para mudar esta, anule a venda e lance de novo.',
        );

        // Controle negativo: o mesmo caminho, com o à vista recebido de novo no dia da venda, corrige.
        $this->liquidar($aVista->id, self::DIA);
        $v2 = $this->corrigir($v1);

        $this->assertSame($v1->id, $v2->venda_original_id);
        $this->assertEqualsWithDelta(5000.10, $this->saldoDaCarteira(), 0.001);
        $this->assertSame(
            [self::DIA => 5000.10],
            Lancamento::get()->groupBy(fn (Lancamento $l) => $l->data_lancamento->toDateString())->map(fn ($g) => round((float) $g->sum(fn ($l) => $l->tipo === 'entrada' ? $l->valor : -$l->valor), 2))->all(),
            'tudo_na_data_real_da_venda',
        );
    }

    /**
     * S3 — a correção do à vista seguida do desfazer do recebimento da versão atual deixa a Carteira em R$ 0,00; recebido de novo
     * em 05/12, a Carteira vai a R$ 5.000,10 na data 05/12. Vale em qualquer ordem das varreduras (D2, INV-008).
     *
     * @param  int[]  $ordem  a posição dos quatro eventos de pagamento, na ordem em que a varredura os processa
     */
    #[DataProvider('ordensDosQuatroEventos')]
    public function test_s3_corrigir_desfazer_e_receber_de_novo_fecha_em_qualquer_ordem(array $ordem): void
    {
        $v1 = $this->vender();
        $v2 = $this->corrigir($v1);
        $aVista = $this->forma($v2->id, 'à vista');
        app(DesfazerPagamentoService::class)->desfazer($this->jose, $aVista->id, 'desfazer-1');
        $eventosAteOZero = $this->eventosDePagamento();
        $this->assertCount(3, $eventosAteOZero, 'a_venda, a_correcao_e_o_desfazer');
        $this->liquidar($aVista->id, '2026-12-05');
        $eventos = $this->eventosDePagamento();
        $this->assertCount(4, $eventos);

        // O desfazer que chega antes da liquidação espera (a exceção deixa o evento para a próxima volta): a varredura repete.
        for ($volta = 0; $volta < 6; $volta++) {
            foreach ($ordem as $posicao) {
                if ($eventos[$posicao]->fresh()->status_consequencia !== 'concluido') {
                    app(OutboxService::class)->processar($eventos[$posicao]->fresh());
                }
            }
        }

        $this->assertSame(0, EventoDominio::whereIn('id', collect($eventos)->pluck('id'))->where('status_consequencia', '!=', 'concluido')->count(), 'todos_os_eventos_de_pagamento_concluidos');
        $this->assertEqualsWithDelta(5000.10, $this->somaDoLivro(), 0.001);
        $porDia = Lancamento::get()->groupBy(fn (Lancamento $l) => $l->data_lancamento->toDateString())
            ->map(fn ($g) => round((float) $g->sum(fn ($l) => $l->tipo === 'entrada' ? $l->valor : -$l->valor), 2))->all();
        ksort($porDia);
        $this->assertSame(['2026-11-20' => 0.0, '2026-12-05' => 5000.10], $porDia, 'zero_na_data_da_venda_e_o_valor_na_data_do_recebimento');
        $this->assertSame(4, Lancamento::count(), 'um_lancamento_por_evento_e_nenhum_a_mais');
    }

    /** O mesmo caminho, só até o desfazer: a Carteira fica em R$ 0,00 (a versão atual a receber). */
    public function test_s3_so_ate_o_desfazer_a_carteira_fica_em_zero(): void
    {
        $v1 = $this->vender();
        $v2 = $this->corrigir($v1);
        $this->assertEqualsWithDelta(5000.10, $this->saldoDaCarteira(), 0.001);

        app(DesfazerPagamentoService::class)->desfazer($this->jose, $this->forma($v2->id, 'à vista')->id, 'desfazer-1');

        $this->assertEqualsWithDelta(0.0, $this->saldoDaCarteira(), 0.001);
        $this->assertSame(1, FormaPagamento::pendentes()->count());
    }

    /** O à vista da correção de diferença zero (mesmo valor, menos um animal): o desfazer ainda lança o contrário do valor. */
    public function test_a_correcao_de_mesmo_valor_nao_lanca_e_o_desfazer_fecha_em_zero(): void
    {
        $v1 = $this->vender();
        $v2 = $this->vendas->corrigir($this->jose, $v1->id, array_slice($this->animais, 0, 2), 6480.00, 'correcao-1')['venda'];
        $this->assertEqualsWithDelta(6480.00, $this->saldoDaCarteira(), 0.001);
        $this->assertSame(1, Lancamento::count(), 'diferenca_zero_nao_lanca');

        app(DesfazerPagamentoService::class)->desfazer($this->jose, $this->forma($v2->id, 'à vista')->id, 'desfazer-1');

        $this->assertEqualsWithDelta(0.0, $this->saldoDaCarteira(), 0.001);
    }

    /** S4 — a parcela recebida noutro dia recusa, com a frase da variante. */
    public function test_s4_parcela_recebida_noutro_dia_recusa(): void
    {
        $v1 = $this->vender($this->aPrazo());
        $this->liquidar($this->forma($v1->id, '2a parcela')->id, '2026-12-05');
        $this->assertEqualsWithDelta(3500.75, $this->saldoDaCarteira(), 0.001);

        $this->assertRecusada(
            fn () => $this->corrigir($v1),
            'Não dá para corrigir: a 2ª parcela, de R$ 2.000,30, foi recebida em 05/12/2026. Só se corrige a venda recebida inteira no dia dela: desfaça esse recebimento, anule a venda e lance de novo.',
        );

        $this->assertEqualsWithDelta(3500.75, $this->saldoDaCarteira(), 0.001);
    }

    /** R4 — a parcela recebida com animal no dia da venda recusa o corrigir, com a frase nova. */
    public function test_parcela_recebida_com_animal_no_dia_da_venda_recusa(): void
    {
        $v1 = $this->vender($this->aPrazo());
        $forma = $this->forma($v1->id, '2a parcela');
        app(FormaPagamentoService::class)->liquidar($this->jose, $forma->id, null, null, 'especie', 1700.55, 'dinheiro', null, self::DIA);
        $this->liquidar($this->forma($v1->id, '3a parcela')->id, self::DIA);

        $this->assertRecusada(
            fn () => $this->corrigir($v1),
            'Não dá para corrigir: a 3ª parcela, de R$ 1.700,55, foi recebida com um animal. Só se corrige a venda recebida inteira no dia dela, em dinheiro: desfaça esse recebimento, anule a venda e lance de novo.',
        );
    }

    /** R4 — o controle: a parcela paga em dinheiro no dia da venda não segura o corrigir. */
    public function test_parcela_paga_em_dinheiro_no_dia_da_venda_nao_segura_o_corrigir(): void
    {
        $v1 = $this->vender($this->aPrazo());
        $this->liquidar($this->forma($v1->id, '2a parcela')->id, self::DIA);
        $this->liquidar($this->forma($v1->id, '3a parcela')->id, self::DIA);

        $this->assertNotNull($this->corrigir($v1)->id);
    }

    /** S5 — a parcela em arroba recusa (as outras estão recebidas no dia da venda). */
    public function test_s5_parcela_em_arroba_recusa(): void
    {
        $v1 = $this->vender($this->aPrazo());
        $this->liquidar($this->forma($v1->id, '2a parcela')->id, self::DIA);
        app(FormaPagamentoService::class)->editar($this->jose, $this->forma($v1->id, '3a parcela')->id, ['unidade' => 'arroba', 'valor' => 9.5]);
        $this->assertEqualsWithDelta(3500.75, $this->saldoDaCarteira(), 0.001);

        $this->assertRecusada(
            fn () => $this->corrigir($v1),
            'Não dá para corrigir: a 3ª parcela, de 9,5 arrobas, é em arroba. Só se corrige a venda recebida inteira no dia dela, em dinheiro: para mudar esta, anule a venda e lance de novo.',
        );
    }

    /** A parcela de uma versão antiga da cadeia também segura a correção da versão atual. */
    public function test_a_parcela_a_receber_de_qualquer_versao_da_cadeia_segura(): void
    {
        $v1 = $this->vender();
        $v2 = $this->corrigir($v1);
        // O à vista da versão atual desfeito: a versão atual tem parcela a receber.
        app(DesfazerPagamentoService::class)->desfazer($this->jose, $this->forma($v2->id, 'à vista')->id, 'desfazer-1');

        $this->assertRecusada(
            fn () => $this->vendas->corrigir($this->jose, $v2->id, array_slice($this->animais, 0, 1), 3000.20, 'correcao-2'),
            'Não dá para corrigir: a 1ª parcela, de R$ 5.000,10, ainda não foi recebida.',
        );
    }

    /** S6 — o desfazer do à vista da versão substituída recusa, sem efeito (D3). */
    public function test_s6_desfazer_o_a_vista_da_versao_substituida_recusa(): void
    {
        $v1 = $this->vender();
        $v2 = $this->corrigir($v1);
        $this->assertEqualsWithDelta(5000.10, $this->saldoDaCarteira(), 0.001);
        $dia = Carbon::createFromFormat('!Y-m-d', HojeDaFazenda::de($this->fazenda)->diaDe($v2->created_at))->format('d/m/Y');

        $this->assertRecusada(
            fn () => app(DesfazerPagamentoService::class)->desfazer($this->jose, $this->forma($v1->id, 'à vista')->id, 'desfazer-1'),
            "Esta parcela é da venda #{$v1->id}, corrigida em {$dia}: o pagamento dela não se desfaz.",
        );

        $this->assertEqualsWithDelta(5000.10, $this->saldoDaCarteira(), 0.001, 'a_carteira_nao_mudou');
        $this->assertSame(0, FormaPagamento::pendentes()->count(), 'a_parcela_nao_voltou_para_pendentes');
    }

    /** A cadeia anulada fecha em zero, mesmo com o desfazer da versão atual processado depois da anulação. */
    public function test_a_cadeia_anulada_fecha_em_zero_com_o_desfazer_depois_da_anulacao(): void
    {
        $v1 = $this->vender();
        $v2 = $this->corrigir($v1);
        $this->assertEqualsWithDelta(5000.10, $this->saldoDaCarteira(), 0.001);
        app(DesfazerPagamentoService::class)->desfazer($this->jose, $this->forma($v2->id, 'à vista')->id, 'desfazer-1');
        $this->assertEqualsWithDelta(0.0, $this->saldoDaCarteira(), 0.001);
        $this->liquidar($this->forma($v2->id, 'à vista')->id, self::DIA);
        $this->assertEqualsWithDelta(5000.10, $this->saldoDaCarteira(), 0.001);

        $this->vendas->anular($this->jose, $v2->id, 'anular-1');

        $this->assertEqualsWithDelta(0.0, $this->saldoDaCarteira(), 0.001);
    }

    /** @return array<string, array{0: int[]}> */
    public static function ordensDosQuatroEventos(): array
    {
        $ordens = [];
        foreach (self::permutacoes([0, 1, 2, 3]) as $p) {
            $ordens[implode('-', $p)] = [$p];
        }

        return $ordens;
    }

    /** @return list<list<int>> */
    private static function permutacoes(array $itens): array
    {
        if (count($itens) <= 1) {
            return [$itens];
        }
        $saida = [];
        foreach ($itens as $i => $item) {
            $resto = $itens;
            unset($resto[$i]);
            foreach (self::permutacoes(array_values($resto)) as $p) {
                $saida[] = array_merge([$item], $p);
            }
        }

        return $saida;
    }

    /** @return list<EventoDominio> os eventos do pagamento (liquidado e desfeito), na ordem em que nasceram */
    private function eventosDePagamento(): array
    {
        return EventoDominio::whereIn('tipo', ['forma_pagamento_liquidada', 'forma_pagamento_desfeita'])->orderBy('id')->get()->all();
    }

    private function vender(?array $parcelas = null): Venda
    {
        return $this->vendas->registrar($this->jose, $this->fazenda, $this->animais, 6480.00, self::DIA.' 10:00:00', 'venda-original', $parcelas)['venda'];
    }

    private function corrigir(Venda $versao): Venda
    {
        return $this->vendas->corrigir($this->jose, $versao->id, array_slice($this->animais, 0, 2), 5000.10, 'correcao-1')['venda'];
    }

    private function aPrazo(): array
    {
        return [
            ['nome' => 'Entrada', 'valor' => 1500.45, 'vencimento' => self::DIA, 'pago' => true, 'meio' => 'dinheiro'],
            ['nome' => '2a parcela', 'valor' => 2000.30, 'vencimento' => '2026-12-20'],
            ['nome' => '3a parcela', 'valor' => 2979.25, 'vencimento' => '2027-01-20'],
        ];
    }

    private function forma(int $vendaId, string $nome): FormaPagamento
    {
        return FormaPagamento::whereHas('obrigacaoFinanceira', fn ($o) => $o->where('venda_id', $vendaId))->where('nome', $nome)->sole();
    }

    private function liquidar(int $formaId, string $dia): void
    {
        app(FormaPagamentoService::class)->liquidar($this->jose, $formaId, null, null, 'dinheiro', null, null, null, $dia);
    }

    /** O livro como está, sem varrer o que está pendente. */
    private function somaDoLivro(): float
    {
        return round((float) Lancamento::all()->sum(fn (Lancamento $l) => $l->tipo === 'entrada' ? (float) $l->valor : -(float) $l->valor), 2);
    }

    /** O que uma recusa não pode mexer: vendas, animais, imposto, parcelas, eventos e Carteira (a `foto()` do AnularVendaTest). */
    private function foto(): array
    {
        return [
            'vendas' => Venda::count(),
            'status' => Animal::orderBy('id')->pluck('status', 'id')->all(),
            'fiscais' => LancamentoFiscal::count(),
            'formas' => FormaPagamento::count(),
            'canceladas' => FormaPagamento::get()->filter(fn (FormaPagamento $f) => $f->getAttribute('cancelada_em') !== null)->count(),
            'pagas' => FormaPagamento::get()->filter(fn (FormaPagamento $f) => $f->pago_em !== null)->count(),
            'eventos' => EventoDominio::count(),
            'lancamentos' => Lancamento::count(),
        ];
    }

    private function assertRecusada(callable $acao, string $frase): void
    {
        app(OutboxService::class)->processarPendentes();
        $antes = $this->foto();

        try {
            $acao();
            $this->fail('A ação era para ser recusada.');
        } catch (DomainException $e) {
            $this->assertStringContainsString($frase, $e->getMessage());
        }

        app(OutboxService::class)->processarPendentes();
        $this->assertSame($antes, $this->foto(), 'a_recusa_nao_deixa_efeito');
    }
}
