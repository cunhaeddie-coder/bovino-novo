<?php

namespace Tests\Feature\Invariantes;

use App\Models\Animal;
use App\Models\Compra;
use App\Models\Fazenda;
use App\Models\FormaPagamento;
use App\Models\Fornecedor;
use App\Models\Lancamento;
use App\Models\ObrigacaoFinanceira;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\AuthService;
use App\Services\FuncionarioService;
use App\Services\OutboxService;
use App\Services\ProtocoloReprodutivoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\TresHorarios;
use Tests\TestCase;

/**
 * E4-A1.04, DE8 (INV-008): as datas reais do pacote 1. A API recebe o dia (`AAAA-MM-DD`, `date_format:Y-m-d`),
 * grava o dia escolhido e recusa o dia depois de hoje (no horário da fazenda, INV-071) e o dia antes do fato
 * de que depende, com as frases do desenho 4 da conversa da etapa 4:
 *
 * - pago em: `pago_em` na rota de liquidar (a parcela do pagamento e o lançamento da Carteira ficam nesse dia);
 *   sem limite de baixo;
 * - feita em: `data_realizada` na rota das etapas do protocolo, gravado como "dia 00:00:00";
 *   "A data não pode ser antes do começo do protocolo (01/12/2026).";
 * - desligado em: `data_desligamento`, gravado como "dia 00:00:00";
 *   "A data não pode ser antes da contratação (20/11/2026).";
 * - "A data não pode ser depois de hoje." nos três.
 *
 * Nomes escolhidos: `pago_em` (campo novo); `data_realizada` e `data_desligamento` seguem os campos que as rotas já têm.
 * O "hoje" é 10/12/2026 em Brasília (15:00 UTC) e, nas fronteiras, o dia de cada fazenda nos quatro relógios (DAr13).
 */
class DataRealTest extends TestCase
{
    use RefreshDatabase;
    use TresHorarios;

    private const DEPOIS_DE_HOJE = 'A data não pode ser depois de hoje.';

    private int $fazenda;

    private int $jose;

    private string $token;

    private int $contador = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-10 15:00:00', 'UTC'));

        $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']);
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria', 'estado' => 'GO', 'titular_id' => $titular->id])->id;
        $usuario = app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        $this->jose = $usuario->id;
        Papel::create(['usuario_id' => $this->jose, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->token = Usuario::where('email', 'jose@fazenda.com')->firstOrFail()->createToken('teste')->plainTextToken;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function como(string $token): self
    {
        app('auth')->forgetGuards();

        return $this->withHeader('Authorization', "Bearer {$token}");
    }

    private function parcela(int $fazenda, float $valor): FormaPagamento
    {
        $compra = Compra::create([
            'fazenda_id' => $fazenda, 'fornecedor_id' => Fornecedor::create(['nome' => 'Marília '.uniqid()])->id,
            'chave_idempotencia' => 'compra-'.(++$this->contador).'-'.uniqid(), 'data_compra' => '2026-11-10', 'valor_total' => $valor,
        ]);
        $obrigacao = ObrigacaoFinanceira::create(['fazenda_id' => $fazenda, 'compra_id' => $compra->id, 'direcao' => 'a_pagar', 'valor' => $valor]);

        return FormaPagamento::create([
            'obrigacao_financeira_id' => $obrigacao->id, 'nome' => 'Parcela única', 'unidade' => 'dinheiro',
            'valor' => $valor, 'data' => '2026-11-10', 'vencimento' => '2026-12-20',
        ]);
    }

    private function protocolo(string $inicio = '2026-12-01'): int
    {
        $vaca = Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => 2000 + ++$this->contador * 111, 'status' => 'ativo', 'sexo' => 'femea']);

        return app(ProtocoloReprodutivoService::class)->iniciar($this->jose, $this->fazenda, [$vaca->id], "{$inicio} 08:00:00", 'protocolo-'.$this->contador.'-'.uniqid())['protocolo']->id;
    }

    private function funcionario(int $fazenda, int $usuario, string $contratacao = '2026-11-20'): int
    {
        return app(FuncionarioService::class)->contratar($usuario, $fazenda, 'Eddie '.uniqid(), 'Peão', 3180.0, "{$contratacao} 08:00:00", 'func-'.(++$this->contador).'-'.uniqid())['funcionario']->id;
    }

    // ---- pago em -------------------------------------------------------------

    public function test_o_dia_escolhido_e_o_pago_em_e_o_dia_do_lancamento(): void
    {
        $parcela = $this->parcela($this->fazenda, 1847.35);

        $this->como($this->token)->postJson("/api/formas-pagamento/{$parcela->id}/liquidar", ['pago_em' => '2026-12-04'])->assertOk();

        $this->assertSame('2026-12-04', $parcela->fresh()->pago_em->format('Y-m-d'));
        app(OutboxService::class)->processarPendentes();
        $lancamento = Lancamento::where('forma_pagamento_id', $parcela->id)->sole();
        $this->assertSame('2026-12-04', $lancamento->data_lancamento->format('Y-m-d'));
    }

    public function test_sem_o_dia_o_pago_em_e_hoje_da_fazenda(): void
    {
        $parcela = $this->parcela($this->fazenda, 962.10);

        $this->como($this->token)->postJson("/api/formas-pagamento/{$parcela->id}/liquidar", [])->assertOk();

        $this->assertSame('2026-12-10', $parcela->fresh()->pago_em->format('Y-m-d'));
    }

    public function test_o_pago_em_depois_de_hoje_e_recusado_sem_efeito(): void
    {
        $parcela = $this->parcela($this->fazenda, 1530.80);

        $resposta = $this->como($this->token)->postJson("/api/formas-pagamento/{$parcela->id}/liquidar", ['pago_em' => '2026-12-11']);

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', self::DEPOIS_DE_HOJE);
        $this->assertNull($parcela->fresh()->pago_em);
        $this->assertSame(0, DB::table('eventos_dominio')->where('tipo', 'forma_pagamento_liquidada')->count());
    }

    public function test_o_pago_em_so_aceita_o_dia_no_formato_aaaa_mm_dd(): void
    {
        $parcela = $this->parcela($this->fazenda, 1120.45);

        $this->como($this->token)->postJson("/api/formas-pagamento/{$parcela->id}/liquidar", ['pago_em' => '2026-12-04 10:00:00'])->assertStatus(422);
        $this->como($this->token)->postJson("/api/formas-pagamento/{$parcela->id}/liquidar", ['pago_em' => '04/12/2026'])->assertStatus(422);

        $this->assertNull($parcela->fresh()->pago_em);
    }

    /**
     * O "depois de hoje" é o do horário da fazenda (INV-071): Goiás, Mato Grosso do Sul e Acre, nos quatro relógios.
     * O dia de hoje entra; o seguinte é recusado, mesmo quando já é "hoje" em UTC.
     *
     * @param  string  $relogio  UTC
     */
    #[DataProvider('osQuatroRelogios')]
    public function test_o_depois_de_hoje_do_pago_em_e_o_da_fazenda(string $relogio, string $goias, string $ms, string $acre): void
    {
        $f = $this->tresFazendas();
        $this->travelTo(Carbon::parse($relogio, 'UTC'));

        foreach (['goias' => $goias, 'ms' => $ms, 'acre' => $acre] as $chave => $hoje) {
            $token = $f['donos'][$chave]->createToken('teste')->plainTextToken;
            $amanha = Carbon::parse($hoje)->addDay()->toDateString();

            $recusada = $this->parcela($f[$chave]->id, 1003.17 + strlen($chave));
            $this->como($token)->postJson("/api/formas-pagamento/{$recusada->id}/liquidar", ['pago_em' => $amanha])
                ->assertStatus(422)->assertJsonPath('mensagem', self::DEPOIS_DE_HOJE);
            $this->assertNull($recusada->fresh()->pago_em, "{$chave}: {$amanha} é depois de hoje ({$hoje})");

            $aceita = $this->parcela($f[$chave]->id, 2004.29 + strlen($chave));
            $this->como($token)->postJson("/api/formas-pagamento/{$aceita->id}/liquidar", ['pago_em' => $hoje])->assertOk();
            $this->assertSame($hoje, $aceita->fresh()->pago_em->format('Y-m-d'), "{$chave}: o dia de hoje entra");
        }
    }

    // ---- feita em (protocolo) ------------------------------------------------

    public function test_o_dia_escolhido_e_a_feita_em_da_etapa(): void
    {
        $protocolo = $this->protocolo('2026-12-01');

        $this->como($this->token)->postJson("/api/protocolos-reprodutivos/{$protocolo}/etapas", [
            'tipo_etapa' => 'prostaglandina', 'data_realizada' => '2026-12-04',
        ])->assertOk();

        $this->assertSame('2026-12-04 00:00:00', (string) DB::table('etapas_protocolo')->where('protocolo_reprodutivo_id', $protocolo)->where('tipo', 'prostaglandina')->value('data_realizada'));
    }

    public function test_a_feita_em_no_dia_do_comeco_do_protocolo_entra(): void
    {
        $protocolo = $this->protocolo('2026-12-02');

        $this->como($this->token)->postJson("/api/protocolos-reprodutivos/{$protocolo}/etapas", [
            'tipo_etapa' => 'prostaglandina', 'data_realizada' => '2026-12-02',
        ])->assertOk();
    }

    public function test_a_feita_em_depois_de_hoje_e_recusada_sem_efeito(): void
    {
        $protocolo = $this->protocolo('2026-12-01');

        $resposta = $this->como($this->token)->postJson("/api/protocolos-reprodutivos/{$protocolo}/etapas", [
            'tipo_etapa' => 'prostaglandina', 'data_realizada' => '2026-12-11',
        ]);

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', self::DEPOIS_DE_HOJE);
        $this->assertNull(DB::table('etapas_protocolo')->where('protocolo_reprodutivo_id', $protocolo)->where('tipo', 'prostaglandina')->value('data_realizada'));
    }

    public function test_a_feita_em_antes_do_comeco_do_protocolo_e_recusada_sem_efeito(): void
    {
        $protocolo = $this->protocolo('2026-12-01');

        $resposta = $this->como($this->token)->postJson("/api/protocolos-reprodutivos/{$protocolo}/etapas", [
            'tipo_etapa' => 'prostaglandina', 'data_realizada' => '2026-11-30',
        ]);

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', 'A data não pode ser antes do começo do protocolo (01/12/2026).');
        $this->assertNull(DB::table('etapas_protocolo')->where('protocolo_reprodutivo_id', $protocolo)->where('tipo', 'prostaglandina')->value('data_realizada'));
    }

    /**
     * LC22: o site de hoje manda o dia com hora (00:00:00). A API aceita `Y-m-d` e `Y-m-d H:i:s`, grava sempre
     * "dia 00:00:00" (descarta a hora mandada) e recusa qualquer outro formato.
     */
    public function test_a_feita_em_aceita_o_dia_com_ou_sem_hora_e_recusa_outro_formato(): void
    {
        $protocolo = $this->protocolo('2026-12-01');

        $this->como($this->token)->postJson("/api/protocolos-reprodutivos/{$protocolo}/etapas", [
            'tipo_etapa' => 'prostaglandina', 'data_realizada' => '04/12/2026',
        ])->assertStatus(422);
        $this->assertNull(DB::table('etapas_protocolo')->where('protocolo_reprodutivo_id', $protocolo)->where('tipo', 'prostaglandina')->value('data_realizada'));

        $this->como($this->token)->postJson("/api/protocolos-reprodutivos/{$protocolo}/etapas", [
            'tipo_etapa' => 'prostaglandina', 'data_realizada' => '2026-12-04 09:37:12',
        ])->assertOk();
        $this->assertSame('2026-12-04 00:00:00', (string) DB::table('etapas_protocolo')->where('protocolo_reprodutivo_id', $protocolo)->where('tipo', 'prostaglandina')->value('data_realizada'));
    }

    // ---- desligado em (funcionário) ------------------------------------------

    public function test_o_dia_escolhido_e_o_desligado_em(): void
    {
        $funcionario = $this->funcionario($this->fazenda, $this->jose, '2026-11-20');

        $this->como($this->token)->postJson("/api/funcionarios/{$funcionario}/desligar", ['data_desligamento' => '2026-12-04'])->assertOk();

        $this->assertSame('2026-12-04 00:00:00', (string) DB::table('funcionarios')->where('id', $funcionario)->value('data_desligamento'));
    }

    public function test_o_desligado_em_no_dia_da_contratacao_entra(): void
    {
        $funcionario = $this->funcionario($this->fazenda, $this->jose, '2026-11-20');

        $this->como($this->token)->postJson("/api/funcionarios/{$funcionario}/desligar", ['data_desligamento' => '2026-11-20'])->assertOk();
    }

    public function test_o_desligado_em_depois_de_hoje_e_recusado_sem_efeito(): void
    {
        $funcionario = $this->funcionario($this->fazenda, $this->jose, '2026-11-20');

        $resposta = $this->como($this->token)->postJson("/api/funcionarios/{$funcionario}/desligar", ['data_desligamento' => '2026-12-11']);

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', self::DEPOIS_DE_HOJE);
        $this->assertSame('ativo', DB::table('funcionarios')->where('id', $funcionario)->value('status'));
        $this->assertNull(DB::table('funcionarios')->where('id', $funcionario)->value('data_desligamento'));
    }

    public function test_o_desligado_em_antes_da_contratacao_e_recusado_sem_efeito(): void
    {
        $funcionario = $this->funcionario($this->fazenda, $this->jose, '2026-11-20');

        $resposta = $this->como($this->token)->postJson("/api/funcionarios/{$funcionario}/desligar", ['data_desligamento' => '2026-11-19']);

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', 'A data não pode ser antes da contratação (20/11/2026).');
        $this->assertSame('ativo', DB::table('funcionarios')->where('id', $funcionario)->value('status'));
    }

    /** LC22: o site de hoje manda o dia com hora (08:00:00). Aceita `Y-m-d` e `Y-m-d H:i:s`, grava "dia 00:00:00" e recusa outro formato. */
    public function test_o_desligado_em_aceita_o_dia_com_ou_sem_hora_e_recusa_outro_formato(): void
    {
        $funcionario = $this->funcionario($this->fazenda, $this->jose, '2026-11-20');

        $this->como($this->token)->postJson("/api/funcionarios/{$funcionario}/desligar", ['data_desligamento' => '04/12/2026'])->assertStatus(422);
        $this->assertSame('ativo', DB::table('funcionarios')->where('id', $funcionario)->value('status'));

        $this->como($this->token)->postJson("/api/funcionarios/{$funcionario}/desligar", ['data_desligamento' => '2026-12-04 08:00:00'])->assertOk();
        $this->assertSame('2026-12-04 00:00:00', (string) DB::table('funcionarios')->where('id', $funcionario)->value('data_desligamento'));
    }

    /** O depois de hoje do desligamento é o dia da fazenda: Acre às 02:30 UTC de 08/12 ainda é 07/12. */
    public function test_o_depois_de_hoje_do_desligado_em_e_o_da_fazenda(): void
    {
        $f = $this->tresFazendas();
        $this->travelTo(Carbon::parse('2026-12-08 02:30:00', 'UTC'));
        $dono = $f['donos']['acre'];
        $token = $dono->createToken('teste')->plainTextToken;
        $recusado = $this->funcionario($f['acre']->id, $dono->id, '2026-11-20');
        $aceito = $this->funcionario($f['acre']->id, $dono->id, '2026-11-21');

        $this->como($token)->postJson("/api/funcionarios/{$recusado}/desligar", ['data_desligamento' => '2026-12-08'])
            ->assertStatus(422)->assertJsonPath('mensagem', self::DEPOIS_DE_HOJE);
        $this->como($token)->postJson("/api/funcionarios/{$aceito}/desligar", ['data_desligamento' => '2026-12-07'])->assertOk();
    }
}
