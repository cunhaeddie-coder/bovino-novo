<?php

namespace Tests\Feature\VerticalArrendamento;

use App\Models\Arrendamento;
use App\Models\Desfazer;
use App\Models\EncerramentoArrendamento;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\FormaPagamento;
use App\Models\Fornecedor;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\Arrendamento\EncerramentoArrendamentoService;
use App\Services\ArrendamentoService;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * E4-A3.07 (PA10, AR6): o encerramento do contrato de arrendamento (`POST /api/arrendamentos/{id}/encerrar`) e o desfazer dele
 * (`POST /api/encerramentos-arrendamento/{id}/desfazer`). As frases são as da FA1. "Hoje" é 08/12/2026; o contrato de 24
 * parcelas mensais começa em 01/01/2026 e a parcela k vence em 01/(k+1)/2026, como no exemplo da FA1 (a 6ª vence em 01/07/2026).
 * Valores diferentes em cada teste (R3).
 */
class EncerramentoTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private int $fazenda;

    private int $usuario;

    private int $fornecedor;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-08 15:00:00');
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $dono = app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        $this->usuario = $dono->id;
        Papel::create(['usuario_id' => $dono->id, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->fornecedor = Fornecedor::create(['nome' => 'João Pereira', 'fazenda_dona_id' => $this->fazenda])->id;
        $this->token = Usuario::where('email', 'jose@fazenda.com')->firstOrFail()->createToken('teste')->plainTextToken;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function registrar(string $chave, float $valor, string $inicio = '2026-01-01', string $fim = '2027-12-31'): Arrendamento
    {
        return app(ArrendamentoService::class)->registrar($this->usuario, $this->fazenda, $this->fornecedor, $valor, 'mensal', $inicio, $fim, $chave)['arrendamento'];
    }

    /** @return array<int,int> numero_parcela => id da forma de pagamento */
    private function formasDe(Arrendamento $contrato): array
    {
        return DB::table('parcelas_arrendamento as p')
            ->join('obrigacoes_financeiras as o', 'o.parcela_arrendamento_id', '=', 'p.id')
            ->join('formas_pagamento as f', 'f.obrigacao_financeira_id', '=', 'o.id')
            ->where('p.arrendamento_id', $contrato->id)->orderBy('p.numero_parcela')
            ->pluck('f.id', 'p.numero_parcela')->all();
    }

    private function encerrar(int $id, string $data, string $chave, array $extra = [], ?int $fazenda = null, ?string $token = null)
    {
        return $this->withHeader('Authorization', 'Bearer '.($token ?? $this->token))
            ->postJson("/api/arrendamentos/{$id}/encerrar", $extra + ['fazenda_id' => $fazenda ?? $this->fazenda, 'data' => $data, 'como_terminou' => 'retomada', 'chave_idempotencia' => $chave]);
    }

    private function desfazerEncerramento(int $id, string $chave, array $extra = [], ?int $fazenda = null, ?string $token = null)
    {
        return $this->withHeader('Authorization', 'Bearer '.($token ?? $this->token))
            ->postJson("/api/encerramentos-arrendamento/{$id}/desfazer", $extra + ['fazenda_id' => $fazenda ?? $this->fazenda, 'chave_idempotencia' => $chave]);
    }

    private function retrato(): array
    {
        return [
            'formas' => DB::table('formas_pagamento')->orderBy('id')->get()->all(),
            'encerramentos' => DB::table('encerramentos_arrendamento')->count(),
            'desfazeres' => DB::table('desfazeres')->count(),
            'eventos' => DB::table('eventos_dominio')->count(),
        ];
    }

    public function test_efeitos_exatos_do_encerramento(): void
    {
        $contrato = $this->registrar('enc-efeitos', 1234.56);
        $formas = $this->formasDe($contrato);
        $this->assertCount(24, $formas);
        // A 5ª (vence em 01/06) já paga: fica como está, com o encerramento no dia 15/06.
        DB::table('formas_pagamento')->where('id', $formas[5])->update(['pago_em' => '2026-06-01', 'valor_liquidado_reais' => 1234.56]);
        $contratoAntes = (array) DB::table('arrendamentos')->where('id', $contrato->id)->first();
        $parcelasAntes = DB::table('parcelas_arrendamento')->orderBy('id')->get()->all();

        $r = $this->encerrar($contrato->id, '2026-06-15', 'enc-1', ['como_terminou' => 'retomada', 'observacao' => 'O dono pediu a terra de volta'])->assertCreated();
        $r->assertJsonPath('reenvio_detectado', false)->assertJsonPath('encerramento.como_terminou', 'retomada')->assertJsonPath('arrendamento.id', $contrato->id);

        // O contrato e as parcelas não mudam (INV-026).
        $this->assertEquals($contratoAntes, (array) DB::table('arrendamentos')->where('id', $contrato->id)->first());
        $this->assertEquals($parcelasAntes, DB::table('parcelas_arrendamento')->orderBy('id')->get()->all());

        // A 6ª à 24ª (19 parcelas) ficam canceladas; da 1ª à 5ª, nada muda.
        $saem = array_values(array_slice($formas, 5, null, true));
        $this->assertCount(19, $saem);
        foreach ($formas as $numero => $id) {
            $f = DB::table('formas_pagamento')->where('id', $id)->first();
            $numero >= 6 ? $this->assertNotNull($f->cancelada_em, "parcela {$numero}") : $this->assertNull($f->cancelada_em, "parcela {$numero}");
        }
        $this->assertNotNull(DB::table('formas_pagamento')->where('id', $formas[5])->value('pago_em'));

        $linha = EncerramentoArrendamento::sole();
        $this->assertSame([$this->fazenda, $contrato->id, '2026-06-15', 'retomada', 'O dono pediu a terra de volta', $this->usuario, 'enc-1'],
            [(int) $linha->fazenda_id, (int) $linha->arrendamento_id, $linha->data->format('Y-m-d'), $linha->como_terminou, $linha->observacao, (int) $linha->usuario_id, $linha->chave_idempotencia]);
        $this->assertSame($saem, $linha->forma_pagamento_ids);

        $evento = EventoDominio::where('tipo', 'arrendamento_encerrado')->sole();
        $this->assertSame($this->usuario, (int) $evento->usuario_id);
        $this->assertSame($contrato->id, $evento->payload['arrendamento_id']);
        $this->assertSame($linha->id, $evento->payload['encerramento_id']);
        $this->assertSame($saem, $evento->payload['forma_pagamento_ids']);
        $this->assertEquals(23456.64, $evento->payload['valor_cancelado']); // 19 x 1.234,56
    }

    public function test_a_parcela_paga_que_vence_depois_do_dia_segura_com_a_frase_da_fa1_e_o_fato(): void
    {
        $contrato = $this->registrar('enc-paga', 1475.30);
        $formas = $this->formasDe($contrato);
        // A 9ª e a 6ª pagas adiantadas: a frase cita a de menor número.
        DB::table('formas_pagamento')->where('id', $formas[9])->update(['pago_em' => '2026-05-02', 'valor_liquidado_reais' => 1475.30]);
        DB::table('formas_pagamento')->where('id', $formas[6])->update(['pago_em' => '2026-06-28', 'valor_liquidado_reais' => 1475.30]);
        $antes = $this->retrato();

        $this->encerrar($contrato->id, '2026-06-15', 'enc-segura')->assertStatus(422)
            ->assertJsonPath('mensagem', 'Não dá para encerrar em 15/06/2026: a 6ª parcela, que vence em 01/07/2026, foi paga em 28/06/2026. Desfaça esse pagamento antes.')
            ->assertJsonPath('fato', ['tipo' => 'forma_pagamento', 'id' => $formas[6], 'animal_id' => null, 'data' => '2026-06-28']);
        $this->assertEquals($antes, $this->retrato(), 'a recusa não deixa efeito nenhum');

        // Encerrando no dia 01/07, a 6ª (vence nesse dia) deixa de segurar; a 9ª ainda segura.
        $this->encerrar($contrato->id, '2026-07-01', 'enc-segura-2')->assertStatus(422)
            ->assertJsonPath('mensagem', 'Não dá para encerrar em 01/07/2026: a 9ª parcela, que vence em 01/10/2026, foi paga em 02/05/2026. Desfaça esse pagamento antes.');

        // Desfeito o pagamento da 9ª, o encerramento passa e a 6ª (paga, vence no dia) fica como está.
        DB::table('formas_pagamento')->where('id', $formas[9])->update(['pago_em' => null, 'valor_liquidado_reais' => null]);
        $this->encerrar($contrato->id, '2026-07-01', 'enc-segura-3')->assertCreated();
        $this->assertNull(DB::table('formas_pagamento')->where('id', $formas[6])->value('cancelada_em'));
        $this->assertNotNull(DB::table('formas_pagamento')->where('id', $formas[7])->value('cancelada_em'));
    }

    public function test_a_parcela_que_volta_se_paga_e_a_cancelada_nao_se_paga(): void
    {
        $contrato = $this->registrar('enc-volta', 1580.90);
        $formas = $this->formasDe($contrato);
        $encerramento = $this->encerrar($contrato->id, '2026-06-15', 'enc-volta-1')->assertCreated()->json('encerramento.id');

        // Cancelada, a parcela não se paga e sai das Pendentes.
        $pagar = fn (int $id) => $this->withHeader('Authorization', "Bearer {$this->token}")->postJson("/api/formas-pagamento/{$id}/liquidar", ['fazenda_id' => $this->fazenda]);
        $pagar($formas[8])->assertStatus(422)->assertJsonPath('mensagem', 'Esta parcela foi cancelada em 08/12/2026 e não se paga.');
        $this->assertSame(0, FormaPagamento::whereIn('id', array_slice($formas, 5, null, true))->pendentes()->count());
        $this->assertSame(5, FormaPagamento::whereIn('id', $formas)->pendentes()->count());

        $r = $this->desfazerEncerramento($encerramento, 'desf-enc-1', ['motivo' => 'Foi engano'])->assertCreated();
        $r->assertJsonPath('reenvio_detectado', false)->assertJsonPath('desfazer.tipo', 'arrendamento_encerramento')->assertJsonPath('encerramento.id', $encerramento);

        // As 19 voltam às contas a pagar, e só elas; a 8ª se paga.
        $this->assertSame(24, FormaPagamento::whereIn('id', $formas)->pendentes()->count());
        $this->assertSame(0, DB::table('formas_pagamento')->whereIn('id', $formas)->whereNotNull('cancelada_em')->count());
        $pagar($formas[8])->assertOk();
        $this->assertNotNull(DB::table('formas_pagamento')->where('id', $formas[8])->value('pago_em'));

        $linha = Desfazer::where('tipo', 'arrendamento_encerramento')->sole();
        $this->assertSame([$this->fazenda, $encerramento, 1, $this->usuario, 'Foi engano', 'desf-enc-1'], [(int) $linha->fazenda_id, (int) $linha->registro_id, (int) $linha->ocorrencia, (int) $linha->usuario_id, $linha->motivo, $linha->chave_idempotencia]);
        $this->assertSame(array_values(array_slice($formas, 5, null, true)), $linha->detalhe['forma_pagamento_ids']);

        $evento = EventoDominio::where('tipo', 'encerramento_arrendamento_desfeito')->sole();
        $this->assertSame($this->usuario, (int) $evento->usuario_id);
        $this->assertSame($encerramento, $evento->payload['encerramento_id']);
        $this->assertSame($linha->id, $evento->payload['desfazer_id']);
        $this->assertEquals(30037.10, $evento->payload['valor_voltado']); // 19 x 1.580,90

        // O contrato pode ser encerrado de novo (o encerramento desfeito não segura), e o desfazer do contrato volta a valer sem ele.
        $this->encerrar($contrato->id, '2026-09-10', 'enc-volta-2')->assertCreated();
    }

    public function test_a_parcela_que_volta_so_volta_se_estava_cancelada_pelo_encerramento(): void
    {
        $contrato = $this->registrar('enc-so-ela', 1690.15, '2026-01-01', '2026-06-30');
        $formas = $this->formasDe($contrato);
        $encerramento = $this->encerrar($contrato->id, '2026-03-20', 'enc-so-ela-1')->assertCreated()->json('encerramento.id');
        // Só as parcelas 3 a 6 saem (a 3ª vence em 01/04); as duas primeiras ficam a pagar.
        $this->assertSame(2, FormaPagamento::whereIn('id', $formas)->pendentes()->count());

        $this->desfazerEncerramento($encerramento, 'desf-so-ela')->assertCreated();
        $this->assertSame(6, FormaPagamento::whereIn('id', $formas)->pendentes()->count());
    }

    public function test_encerrar_duas_vezes_recusa_com_a_frase_e_o_reenvio_devolve_o_mesmo(): void
    {
        $contrato = $this->registrar('enc-duas', 1795.45);
        $primeiro = $this->encerrar($contrato->id, '2026-06-15', 'enc-a')->assertCreated();

        // O reenvio com a mesma chave devolve o mesmo encerramento, sem efeito novo.
        $this->encerrar($contrato->id, '2026-06-15', 'enc-a')->assertOk()
            ->assertJsonPath('reenvio_detectado', true)->assertJsonPath('encerramento.id', $primeiro->json('encerramento.id'));
        $this->assertSame(1, EncerramentoArrendamento::count());
        $this->assertSame(1, EventoDominio::where('tipo', 'arrendamento_encerrado')->count());

        // Outra chave, outro dia: o contrato já foi encerrado.
        $this->encerrar($contrato->id, '2026-07-20', 'enc-b')->assertStatus(422)
            ->assertJsonPath('mensagem', 'Este contrato já foi encerrado em 15/06/2026.');
        $this->assertSame(1, EncerramentoArrendamento::count());
    }

    public function test_a_chave_de_outro_encerramento_e_recusada(): void
    {
        $a = $this->registrar('enc-chave-a', 1410.10, '2026-01-01', '2026-12-31');
        $b = $this->registrar('enc-chave-b', 1520.20, '2026-01-01', '2026-12-31');
        $this->encerrar($a->id, '2026-03-10', 'mesma-chave')->assertCreated();

        $this->encerrar($b->id, '2026-03-10', 'mesma-chave')->assertStatus(422);
        $this->assertSame(0, EncerramentoArrendamento::where('arrendamento_id', $b->id)->count());
    }

    public function test_as_datas_fora_dos_limites_recusam_com_as_frases_da_fa1_e_nada_muda(): void
    {
        $longo = $this->registrar('enc-datas-a', 1850.75);
        $terminado = $this->registrar('enc-datas-b', 1960.85, '2026-01-01', '2026-06-30');
        $antes = $this->retrato();

        $this->encerrar($longo->id, '2025-12-31', 'dt-1')->assertStatus(422)
            ->assertJsonPath('mensagem', 'O contrato começou em 01/01/2026. A data não pode ser antes disso.');
        // Depois de hoje (08/12/2026): a frase já aprovada, mesmo antes do fim do contrato.
        $this->encerrar($longo->id, '2026-12-09', 'dt-2')->assertStatus(422)->assertJsonPath('mensagem', 'A data não pode ser depois de hoje.');
        // O contrato que já acabou: o dia do fim e os depois dele recusam ("tem de ser antes").
        $this->encerrar($terminado->id, '2026-06-30', 'dt-3')->assertStatus(422)
            ->assertJsonPath('mensagem', 'O contrato termina em 30/06/2026: o encerramento tem de ser antes disso.');
        $this->encerrar($terminado->id, '2026-08-15', 'dt-4')->assertStatus(422)
            ->assertJsonPath('mensagem', 'O contrato termina em 30/06/2026: o encerramento tem de ser antes disso.');
        $this->assertEquals($antes, $this->retrato(), 'a recusa não deixa efeito nenhum');

        // Os dois limites que valem: o dia do início, e o dia antes do fim.
        $this->encerrar($longo->id, '2026-01-01', 'dt-5')->assertCreated();
        $this->encerrar($terminado->id, '2026-06-29', 'dt-6')->assertCreated();
    }

    public function test_o_contrato_desfeito_nao_se_encerra(): void
    {
        $contrato = $this->registrar('enc-desfeito', 1305.65);
        $this->withHeader('Authorization', "Bearer {$this->token}")->postJson("/api/arrendamentos/{$contrato->id}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'desf-contrato'])->assertCreated();
        $antes = $this->retrato();

        $this->encerrar($contrato->id, '2026-06-15', 'enc-desfeito-1')->assertStatus(422)
            ->assertJsonPath('mensagem', 'Este arrendamento já foi desfeito em 08/12/2026.');
        $this->assertEquals($antes, $this->retrato());
    }

    public function test_o_contrato_encerrado_se_desfaz_so_depois_de_desfazer_o_encerramento(): void
    {
        $contrato = $this->registrar('enc-e-desfaz', 1215.35);
        $encerramento = $this->encerrar($contrato->id, '2026-06-15', 'enc-e-desfaz-1')->assertCreated()->json('encerramento.id');
        $desfazerContrato = fn (string $chave) => $this->withHeader('Authorization', "Bearer {$this->token}")->postJson("/api/arrendamentos/{$contrato->id}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => $chave]);

        $desfazerContrato('dc-1')->assertStatus(422)->assertJsonPath('mensagem', 'Não dá para desfazer: o contrato foi encerrado em 15/06/2026. Desfaça o encerramento antes.');
        $this->desfazerEncerramento($encerramento, 'de-1')->assertCreated();
        $desfazerContrato('dc-2')->assertCreated();
    }

    public function test_desfazer_o_encerramento_duas_vezes_recusa_com_a_frase_e_o_reenvio_devolve_o_mesmo(): void
    {
        $contrato = $this->registrar('enc-desf-duas', 1125.95);
        $encerramento = $this->encerrar($contrato->id, '2026-06-15', 'enc-desf-duas-1')->assertCreated()->json('encerramento.id');
        $primeiro = $this->desfazerEncerramento($encerramento, 'de-a')->assertCreated();

        $this->desfazerEncerramento($encerramento, 'de-a')->assertOk()
            ->assertJsonPath('reenvio_detectado', true)->assertJsonPath('desfazer.id', $primeiro->json('desfazer.id'));
        $this->assertSame(1, Desfazer::where('tipo', 'arrendamento_encerramento')->count());
        $this->assertSame(1, EventoDominio::where('tipo', 'encerramento_arrendamento_desfeito')->count());

        $this->desfazerEncerramento($encerramento, 'de-b')->assertStatus(422)
            ->assertJsonPath('mensagem', 'Este encerramento já foi desfeito em 08/12/2026.');
        $this->assertSame(1, Desfazer::where('tipo', 'arrendamento_encerramento')->count());

        // A chave de outro desfazer.
        $outro = $this->registrar('enc-desf-duas-b', 1235.05);
        $outroEnc = $this->encerrar($outro->id, '2026-06-15', 'enc-desf-duas-2')->assertCreated()->json('encerramento.id');
        $this->desfazerEncerramento($outroEnc, 'de-a')->assertStatus(422);
        $this->assertSame(0, Desfazer::where('registro_id', $outroEnc)->count());
    }

    public function test_a_leitura_do_contrato_encerrado_traz_o_encerramento_e_saiu_com_o_encerramento(): void
    {
        $contrato = $this->registrar('enc-leitura', 1345.25);
        $encerramento = $this->encerrar($contrato->id, '2026-06-15', 'enc-leitura-1', ['como_terminou' => 'acordo', 'observacao' => 'Combinado com o dono'])->assertCreated()->json('encerramento.id');
        $ler = fn () => $this->withHeader('Authorization', "Bearer {$this->token}")->getJson("/api/arrendamentos/{$contrato->id}?fazenda_id={$this->fazenda}")->assertOk();

        $r = $ler();
        $r->assertJsonPath('arrendamento.situacao', 'encerrado');
        $r->assertJsonPath('arrendamento.encerramento', ['id' => $encerramento, 'data' => '2026-06-15', 'como_terminou' => 'acordo', 'observacao' => 'Combinado com o dono', 'por' => 'José']);
        $motivos = array_column($r->json('arrendamento.parcelas'), 'motivo_cancelamento');
        $this->assertSame(array_merge(array_fill(0, 5, null), array_fill(0, 19, 'encerramento')), $motivos);

        // Desfeito o encerramento, o contrato volta a "Em vigor", sem parcela cancelada.
        $this->desfazerEncerramento($encerramento, 'de-leitura')->assertCreated();
        $r = $ler();
        $r->assertJsonPath('arrendamento.situacao', 'em_vigor');
        $r->assertJsonPath('arrendamento.encerramento', null);
        $this->assertSame(array_fill(0, 24, null), array_column($r->json('arrendamento.parcelas'), 'motivo_cancelamento'));
    }

    public function test_a_fazenda_de_outro_recebe_a_recusa_uniforme_e_nada_muda(): void
    {
        $contrato = $this->registrar('enc-alheio', 1455.55, '2026-01-01', '2026-12-31');
        // O encerramento de José sai pelo serviço: o token do pedido é guardado entre os pedidos do mesmo teste, e o de Maria tem de ser o primeiro.
        $encerramento = app(EncerramentoArrendamentoService::class)->encerrar($this->usuario, $this->fazenda, $contrato->id, '2026-03-10', 'retomada', null, 'enc-alheio-1')['encerramento']->id;
        $contrato2 = $this->registrar('enc-alheio-2', 1565.65, '2026-01-01', '2026-12-31');
        $outraFazenda = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        $outro = app(AuthService::class)->registrar('Maria', 'maria@vizinha.com', null, 'senha123');
        Papel::create(['usuario_id' => $outro->id, 'fazenda_id' => $outraFazenda, 'papel' => 'dono']);
        $tokenDela = Usuario::findOrFail($outro->id)->createToken('teste')->plainTextToken;
        $antes = $this->retrato();

        $this->encerrar($contrato2->id, '2026-03-10', 'x-1', fazenda: $outraFazenda, token: $tokenDela)->assertStatus(422)->assertJsonPath('mensagem', 'Arrendamento não encontrado.');
        $this->desfazerEncerramento($encerramento, 'x-2', fazenda: $outraFazenda, token: $tokenDela)->assertStatus(422)->assertJsonPath('mensagem', 'Encerramento não encontrado.');
        // Pela fazenda alheia, sem papel nela: a recusa uniforme de acesso.
        $this->assertNotSame('Arrendamento não encontrado.', $this->encerrar($contrato2->id, '2026-03-10', 'x-3', token: $tokenDela)->assertStatus(422)->json('mensagem'));
        $this->assertNotSame('Encerramento não encontrado.', $this->desfazerEncerramento($encerramento, 'x-4', token: $tokenDela)->assertStatus(422)->json('mensagem'));

        $this->assertEquals($antes, $this->retrato());
    }

    public function test_a_validacao_pede_a_fazenda_o_dia_o_como_terminou_e_a_chave(): void
    {
        $contrato = $this->registrar('enc-valida', 1675.75);
        $this->withHeader('Authorization', "Bearer {$this->token}")->postJson("/api/arrendamentos/{$contrato->id}/encerrar", [])
            ->assertStatus(422)->assertJsonValidationErrors(['fazenda_id', 'data', 'como_terminou', 'chave_idempotencia']);
        $this->encerrar($contrato->id, '15/06/2026', 'v-1')->assertStatus(422)->assertJsonValidationErrors(['data']);
        $this->encerrar($contrato->id, '2026-06-15', 'v-2', ['como_terminou' => 'sumiu'])->assertStatus(422)->assertJsonValidationErrors(['como_terminou']);
        $this->encerrar($contrato->id, '2026-06-15', 'v-3', ['observacao' => str_repeat('a', 501)])->assertStatus(422)->assertJsonValidationErrors(['observacao']);
        $this->withHeader('Authorization', "Bearer {$this->token}")->postJson('/api/encerramentos-arrendamento/1/desfazer', [])
            ->assertStatus(422)->assertJsonValidationErrors(['fazenda_id', 'chave_idempotencia']);
        $this->assertSame(0, EncerramentoArrendamento::count());

        // A data com hora grava o dia.
        $this->encerrar($contrato->id, '2026-06-15 18:30:00', 'v-4')->assertCreated();
        $this->assertSame('2026-06-15', EncerramentoArrendamento::sole()->data->format('Y-m-d'));
    }
}
