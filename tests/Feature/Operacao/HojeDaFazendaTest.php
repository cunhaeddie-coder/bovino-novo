<?php

namespace Tests\Feature\Operacao;

use App\Models\Fazenda;
use App\Models\Funcionario;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\ConfiguracaoPlataformaService;
use App\Services\FolhaPagamentoService;
use App\Services\FormaPagamentoService;
use App\Services\MotoristaService;
use App\Services\TransferenciaFazendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalMovimentoPastagem\Concerns\PreparaMovimento;
use Tests\TestCase;

/**
 * DAr9 (RT02) e DAr13: o "hoje da fazenda" é o dia do horário dela, não o de UTC. A fazenda do
 * `PreparaMovimento` é de Mato Grosso (`America/Cuiaba`, 1 hora atrás de Brasília). Às 23h30 de
 * Cuiabá de 07/12/2026 o servidor (UTC) já está em 08/12 às 03h30; as travas e as
 * contas que nascem no servidor têm de continuar em 07/12.
 */
class HojeDaFazendaTest extends TestCase
{
    use PreparaMovimento;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
        Carbon::setTestNow(Carbon::parse('2026-12-07 23:30:00', 'America/Cuiaba'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Uma folha gerada: a conta pendente de cada funcionário. @return int[] ids das formas de pagamento */
    private function contasDaFolha(int $quantidade = 1, string $mes = '2026-12'): array
    {
        for ($i = 1; $i <= $quantidade; $i++) {
            Funcionario::create([
                'fazenda_id' => $this->fazenda, 'nome' => "Peão {$i}", 'salario' => 2000 + $i * 100, 'status' => 'ativo',
                'data_contratacao' => '2026-01-01 08:00:00', 'chave_idempotencia' => "func-hoje-{$i}",
            ]);
        }
        app(FolhaPagamentoService::class)->gerarMes($this->dono, $this->fazenda, $mes);

        return DB::table('formas_pagamento')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function test_mover_com_data_de_amanha_e_recusado_e_com_a_de_hoje_passa(): void
    {
        [$lote] = $this->loteCom(2, 'Garrotes');
        $acude = $this->piquete('Açude', 30);

        $this->assertRecusa($this->mover($this->selecaoLote($lote), [['piquete_id' => $acude]], '2026-12-08'), 'A data não pode ser depois de hoje.');
        $this->mover($this->selecaoLote($lote), [['piquete_id' => $acude]], '2026-12-07')->assertCreated();
    }

    public function test_situacao_a_mao_com_desde_de_amanha_e_recusada(): void
    {
        $piquete = $this->piquete('Grota', 30);
        $corpo = fn (string $data, string $chave) => [
            'fazenda_id' => $this->fazenda, 'situacao' => 'reforma', 'data' => $data, 'chave_idempotencia' => $chave,
        ];

        $r = $this->como($this->token)->postJson("/api/piquetes/{$piquete}/situacao", $corpo('2026-12-08', 'sit-1'));
        $this->assertRecusa($r, 'A data não pode ser depois de hoje.');
        $this->como($this->token)->postJson("/api/piquetes/{$piquete}/situacao", $corpo('2026-12-07', 'sit-2'))->assertSuccessful();
    }

    public function test_colocar_no_lote_levando_grava_hoje_e_um_mover_de_hoje_passa(): void
    {
        [$lote, $doLote] = $this->loteCom(1, 'Garrotes');
        $acude = $this->piquete('Açude', 30);
        $this->noPiquete($doLote, $acude);
        $livres = $this->animais(2, ['categoria' => 'jovem']);

        $this->como($this->token)->postJson("/api/lotes/{$lote}/colocar", [
            'fazenda_id' => $this->fazenda, 'animal_ids' => $livres, 'chave_idempotencia' => 'colocar-1',
            'levar_para_piquete_id' => $acude,
        ])->assertOk();

        $this->assertSame('2026-12-07', $this->dia(DB::table('movimentos_pastagem')->value('data')));
        $outro = $this->piquete('Grota', 30);
        $this->mover($this->selecaoAnimais($livres), [['piquete_id' => $outro]], '2026-12-07')->assertCreated();
    }

    public function test_liquidar_grava_pago_em_de_hoje_e_pagos_e_recebidos_mostra_hoje(): void
    {
        [$forma] = $this->contasDaFolha();

        app(FormaPagamentoService::class)->liquidar($this->dono, $forma);

        $this->assertSame('2026-12-07', $this->dia(DB::table('formas_pagamento')->where('id', $forma)->value('pago_em')));
        $r = $this->como($this->token)->getJson("/api/pagos-e-recebidos?fazenda_id={$this->fazenda}")->assertOk();
        $this->assertSame('2026-12-07', $r->json('itens.0.data'));
    }

    public function test_painel_nao_conta_como_vencida_a_conta_que_vence_hoje(): void
    {
        [$forma] = $this->contasDaFolha();
        DB::table('formas_pagamento')->where('id', $forma)->update(['vencimento' => '2026-12-07']);

        $r = $this->como($this->token)->getJson("/api/painel?fazenda_id={$this->fazenda}")->assertOk();

        $this->assertSame([['tipo' => 'contas_pendentes', 'quantidade' => 1, 'vencidas' => 0]], $r->json('avisos'));
    }

    public function test_piquete_com_movimento_de_hoje_mostra_zero_dias(): void
    {
        [$lote] = $this->loteCom(2, 'Garrotes');
        $acude = $this->piquete('Açude', 30);
        $this->moverLoteEm($lote, $acude, '2026-12-07');

        $r = $this->como($this->token)->getJson("/api/piquetes?fazenda_id={$this->fazenda}")->assertOk();

        $item = collect($r->json('piquetes'))->firstWhere('id', $acude);
        $this->assertSame('em_uso', $item['situacao']['codigo']);
        $this->assertSame(0, $item['situacao']['dias']);
    }

    public function test_a_conta_do_frete_e_a_da_folha_nascem_com_a_data_de_hoje(): void
    {
        [$folha] = $this->contasDaFolha();
        $this->assertSame('2026-12-07', $this->dia(DB::table('formas_pagamento')->where('id', $folha)->value('data')));

        $admin = Usuario::create(['nome' => 'Admin', 'eh_administrador' => true]);
        app(ConfiguracaoPlataformaService::class)->definirComissaoFrete($admin->id, 10.0);
        $motorista = app(MotoristaService::class)->cadastrar(Usuario::create(['nome' => 'Carlos'])->id, 'CNH 1');
        $motorista = app(MotoristaService::class)->aprovar($admin->id, $motorista->id);

        $this->como($this->token)->postJson('/api/ordens-frete/contratar-direto', [
            'fazenda_id' => $this->fazenda, 'motorista_id' => $motorista->id, 'valor_frete' => 1237.50,
            'vencimento' => '2026-12-20', 'chave_idempotencia' => 'fr-hoje-1',
        ])->assertCreated();

        $frete = DB::table('formas_pagamento')->where('nome', 'like', 'Frete #%')->first();
        $this->assertSame('2026-12-07', $this->dia($frete->data));
    }

    public function test_a_transferencia_grava_data_saida_de_hoje(): void
    {
        $titular = Fazenda::findOrFail($this->fazenda)->titular_id;
        $destino = Fazenda::create(['nome' => 'Fazenda Destino', 'estado' => 'MT', 'titular_id' => $titular])->id;
        Papel::create(['usuario_id' => $this->dono, 'fazenda_id' => $destino, 'papel' => 'dono']);
        $animal = $this->animal();

        app(TransferenciaFazendaService::class)->transferir($this->dono, $this->fazenda, $destino, [$animal], 'transf-hoje');

        $this->assertSame('2026-12-07', $this->dia(DB::table('animais')->where('id', $animal)->value('data_saida')));
    }

    public function test_as_00h30_de_brasilia_o_hoje_ja_e_o_dia_seguinte_em_todos(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 00:30:00', 'America/Cuiaba'));
        [$lote] = $this->loteCom(2, 'Garrotes');
        $acude = $this->piquete('Açude', 30);

        $this->assertRecusa($this->mover($this->selecaoLote($lote), [['piquete_id' => $acude]], '2026-12-09'), 'A data não pode ser depois de hoje.');
        $this->moverLoteEm($lote, $acude, '2026-12-08');

        [$forma] = $this->contasDaFolha();
        $this->assertSame('2026-12-08', $this->dia(DB::table('formas_pagamento')->where('id', $forma)->value('data')));
        app(FormaPagamentoService::class)->liquidar($this->dono, $forma);
        $this->assertSame('2026-12-08', $this->dia(DB::table('formas_pagamento')->where('id', $forma)->value('pago_em')));

        $r = $this->como($this->token)->getJson("/api/piquetes?fazenda_id={$this->fazenda}")->assertOk();
        $this->assertSame(0, collect($r->json('piquetes'))->firstWhere('id', $acude)['situacao']['dias']);
    }
}
