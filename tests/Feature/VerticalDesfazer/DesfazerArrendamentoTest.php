<?php

namespace Tests\Feature\VerticalDesfazer;

use App\Models\Arrendamento;
use App\Models\Desfazer;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\Arrendamento\EncerramentoArrendamentoService;
use App\Services\ArrendamentoService;
use App\Services\AuthService;
use App\Services\Desfazer\DesfazerEncerramentoArrendamentoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * E4-A3.06 (PA9, DP1): desfazer o contrato de arrendamento (`POST /api/arrendamentos/{id}/desfazer`). O contrato não muda
 * (INV-026); as parcelas a pagar ficam canceladas, e cada fato que segura recusa com a frase da FA1, sem efeito nenhum.
 * A recusa pelo encerramento usa o serviço do encerrar e o do desfazer dele (E4-A3.07). "Hoje" é 08/12/2026.
 * Valores diferentes em cada teste (R3).
 */
class DesfazerArrendamentoTest extends TestCase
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

    private function registrar(string $chave, float $valor, string $inicio, string $fim, int $antes = 0): Arrendamento
    {
        return app(ArrendamentoService::class)->registrar($this->usuario, $this->fazenda, $this->fornecedor, $valor, 'mensal', $inicio, $fim, $chave, null, $antes)['arrendamento'];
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

    private function desfazer(int $id, string $chave, ?int $fazenda = null, array $extra = [], ?string $token = null)
    {
        return $this->withHeader('Authorization', 'Bearer '.($token ?? $this->token))
            ->postJson("/api/arrendamentos/{$id}/desfazer", ['fazenda_id' => $fazenda ?? $this->fazenda, 'chave_idempotencia' => $chave] + $extra);
    }

    private function retrato(): array
    {
        return [
            'formas' => DB::table('formas_pagamento')->orderBy('id')->get()->all(),
            'obrigacoes' => DB::table('obrigacoes_financeiras')->orderBy('id')->get()->all(),
            'desfazeres' => DB::table('desfazeres')->count(),
            'eventos' => DB::table('eventos_dominio')->count(),
        ];
    }

    public function test_efeitos_exatos_do_desfazer(): void
    {
        // 6 parcelas de R$ 1.234,56 (01/09/2026 a 01/02/2027), as 2 primeiras pagas antes do Bovino: ficam 4 linhas.
        $contrato = $this->registrar('arr-efeitos', 1234.56, '2026-08-01', '2027-01-31', 2);
        $formas = $this->formasDe($contrato);
        $this->assertCount(4, $formas);
        $contratoAntes = (array) DB::table('arrendamentos')->where('id', $contrato->id)->first();
        $parcelasAntes = DB::table('parcelas_arrendamento')->orderBy('id')->get()->all();
        $obrigacoesAntes = DB::table('obrigacoes_financeiras')->orderBy('id')->get()->all();

        $r = $this->desfazer($contrato->id, 'desf-1', extra: ['motivo' => 'Lancei no fornecedor errado'])->assertCreated();
        $r->assertJsonPath('reenvio_detectado', false)->assertJsonPath('desfazer.tipo', 'arrendamento')->assertJsonPath('arrendamento.id', $contrato->id);

        // O contrato, as parcelas e as obrigações não mudam (INV-026).
        $this->assertEquals($contratoAntes, (array) DB::table('arrendamentos')->where('id', $contrato->id)->first());
        $this->assertEquals($parcelasAntes, DB::table('parcelas_arrendamento')->orderBy('id')->get()->all());
        $this->assertEquals($obrigacoesAntes, DB::table('obrigacoes_financeiras')->orderBy('id')->get()->all());

        // As 4 formas pendentes ficam canceladas, e nenhuma ganha pagamento.
        $canceladas = DB::table('formas_pagamento')->whereIn('id', array_values($formas))->get();
        $this->assertCount(4, $canceladas);
        foreach ($canceladas as $f) {
            $this->assertNotNull($f->cancelada_em);
            $this->assertNull($f->pago_em);
        }

        $linha = Desfazer::where('tipo', 'arrendamento')->sole();
        $this->assertSame([$this->fazenda, $contrato->id, 1, $this->usuario, 'Lancei no fornecedor errado', 'desf-1'], [(int) $linha->fazenda_id, (int) $linha->registro_id, (int) $linha->ocorrencia, (int) $linha->usuario_id, $linha->motivo, $linha->chave_idempotencia]);
        $this->assertSame(array_values($formas), $linha->detalhe['forma_pagamento_ids']);

        $evento = EventoDominio::where('tipo', 'arrendamento_desfeito')->sole();
        $this->assertSame($this->usuario, (int) $evento->usuario_id);
        $this->assertSame($contrato->id, $evento->payload['arrendamento_id']);
        $this->assertSame($linha->id, $evento->payload['desfazer_id']);
        $this->assertSame(array_values($formas), $evento->payload['forma_pagamento_ids']);
        $this->assertEquals(4938.24, $evento->payload['valor_cancelado']);
    }

    public function test_a_diferenca_criada_pela_edicao_antes_do_desfazer_tambem_e_cancelada(): void
    {
        // 3 parcelas de R$ 2.345,67; a 2ª cai para R$ 1.111,11 pela rota, e a "Diferença" de R$ 1.234,56 nasce a pagar.
        $contrato = $this->registrar('arr-dif', 2345.67, '2026-09-01', '2026-11-30');
        $formas = $this->formasDe($contrato);
        $this->assertCount(3, $formas);

        $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->putJson("/api/formas-pagamento/{$formas[2]}", ['valor' => 1111.11])->assertOk();
        $diferenca = DB::table('formas_pagamento')->whereNotIn('id', array_values($formas))->sole();
        $this->assertEquals(1234.56, (float) $diferenca->valor);
        $this->assertNull($diferenca->cancelada_em);

        $this->desfazer($contrato->id, 'desf-dif')->assertCreated();

        $this->assertNotNull(DB::table('formas_pagamento')->where('id', $diferenca->id)->value('cancelada_em'));
        $ids = array_merge(array_values($formas), [(int) $diferenca->id]);
        sort($ids);
        $evento = EventoDominio::where('tipo', 'arrendamento_desfeito')->sole();
        $this->assertSame($ids, $evento->payload['forma_pagamento_ids']);
        $this->assertSame($ids, Desfazer::where('tipo', 'arrendamento')->sole()->detalhe['forma_pagamento_ids']);
        // 2.345,67 + 1.111,11 + 2.345,67 + 1.234,56
        $this->assertEquals(7037.01, $evento->payload['valor_cancelado']);
        $this->assertSame(0, DB::table('formas_pagamento')->where('id', '>', 0)->whereNull('cancelada_em')->count());
    }

    public function test_a_edicao_de_parcela_do_contrato_desfeito_e_recusada_e_nada_se_grava(): void
    {
        $contrato = $this->registrar('arr-edi', 2345.67, '2026-09-01', '2026-11-30');
        $formas = $this->formasDe($contrato);
        $this->desfazer($contrato->id, 'desf-edi')->assertCreated();
        $antes = $this->retrato() + ['historico' => DB::table('formas_pagamento_historico')->count()];

        $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->putJson("/api/formas-pagamento/{$formas[1]}", ['valor' => 1111.11])
            ->assertStatus(422)->assertJsonFragment(['Esta parcela foi cancelada em 08/12/2026 e não se edita.']);

        $this->assertEquals($antes, $this->retrato() + ['historico' => DB::table('formas_pagamento_historico')->count()]);
    }

    public function test_a_leitura_do_contrato_desfeito_traz_quem_quando_e_saiu_com_o_desfazer(): void
    {
        $contrato = $this->registrar('arr-leitura', 2250.75, '2026-01-01', '2026-03-31');
        $this->desfazer($contrato->id, 'desf-leitura')->assertCreated();

        $r = $this->withHeader('Authorization', "Bearer {$this->token}")->getJson("/api/arrendamentos/{$contrato->id}?fazenda_id={$this->fazenda}")->assertOk();
        $r->assertJsonPath('arrendamento.situacao', 'desfeito');
        $r->assertJsonPath('arrendamento.desfeito', ['em' => '2026-12-08', 'por' => 'José']);
        $this->assertSame(['desfazer', 'desfazer', 'desfazer'], array_column($r->json('arrendamento.parcelas'), 'motivo_cancelamento'));

        // O que foi desfeito não aparece nas Pendentes.
        $ids = array_values($this->formasDe($contrato));
        $this->assertSame(0, DB::table('formas_pagamento')->whereIn('id', $ids)->whereNull('cancelada_em')->count());
    }

    public function test_recusa_pela_parcela_paga_com_a_frase_da_fa1_e_o_fato_que_o_site_abre(): void
    {
        $contrato = $this->registrar('arr-paga', 2250.00, '2026-01-01', '2026-12-31');
        $formas = $this->formasDe($contrato);
        // A 7ª e a 3ª pagas: a frase cita a de menor número. Pagas com valores diferentes do da
        // parcela (desconto e juros): a frase mostra o valor da parcela, não o valor pago (R3).
        DB::table('formas_pagamento')->where('id', $formas[7])->update(['pago_em' => '2026-08-05', 'valor_liquidado_reais' => 2318.65]);
        DB::table('formas_pagamento')->where('id', $formas[3])->update(['pago_em' => '2026-04-02', 'valor_liquidado_reais' => 2193.40]);
        $antes = $this->retrato();

        $this->desfazer($contrato->id, 'desf-paga')->assertStatus(422)
            ->assertJsonPath('mensagem', 'Não dá para desfazer: a 3ª parcela, de R$ 2.250,00, foi paga em 02/04/2026. Desfaça esse pagamento antes.')
            ->assertJsonPath('fato', ['tipo' => 'forma_pagamento', 'id' => $formas[3], 'animal_id' => null, 'data' => '2026-04-02']);

        $this->assertEquals($antes, $this->retrato(), 'a recusa não deixa efeito nenhum');
    }

    public function test_recusa_pelo_encerramento_ativo_e_o_encerramento_desfeito_nao_segura(): void
    {
        $contrato = $this->registrar('arr-enc', 987.65, '2026-01-01', '2027-12-31');
        $encerramento = app(EncerramentoArrendamentoService::class)->encerrar($this->usuario, $this->fazenda, $contrato->id, '2026-06-15', 'acordo', null, 'enc-servico')['encerramento'];
        $antes = $this->retrato();

        $this->desfazer($contrato->id, 'desf-enc')->assertStatus(422)
            ->assertJsonPath('mensagem', 'Não dá para desfazer: o contrato foi encerrado em 15/06/2026. Desfaça o encerramento antes.');
        $this->assertEquals($antes, $this->retrato());

        // Com o encerramento desfeito, o contrato se desfaz.
        app(DesfazerEncerramentoArrendamentoService::class)->desfazer($this->usuario, $this->fazenda, $encerramento->id, 'desf-enc-servico');
        $this->desfazer($contrato->id, 'desf-enc-2')->assertCreated();
    }

    public function test_desfazer_duas_vezes_recusa_com_a_frase_e_o_reenvio_devolve_o_mesmo(): void
    {
        $contrato = $this->registrar('arr-duas', 3120.30, '2026-10-01', '2027-03-31');
        $primeiro = $this->desfazer($contrato->id, 'desf-a')->assertCreated();

        // O reenvio com a mesma chave devolve o mesmo desfazer, sem efeito novo.
        $this->desfazer($contrato->id, 'desf-a')->assertOk()
            ->assertJsonPath('reenvio_detectado', true)->assertJsonPath('desfazer.id', $primeiro->json('desfazer.id'));
        $this->assertSame(1, Desfazer::where('tipo', 'arrendamento')->count());
        $this->assertSame(1, EventoDominio::where('tipo', 'arrendamento_desfeito')->count());

        // Outra chave: o contrato já foi desfeito.
        $this->desfazer($contrato->id, 'desf-b')->assertStatus(422)
            ->assertJsonPath('mensagem', 'Este arrendamento já foi desfeito em 08/12/2026.');
        $this->assertSame(1, Desfazer::where('tipo', 'arrendamento')->count());
    }

    public function test_a_chave_de_outro_desfazer_e_recusada(): void
    {
        $a = $this->registrar('arr-chave-a', 1410.10, '2026-10-01', '2026-12-31');
        $b = $this->registrar('arr-chave-b', 1520.20, '2026-10-01', '2026-12-31');
        $this->desfazer($a->id, 'mesma-chave')->assertCreated();

        $this->desfazer($b->id, 'mesma-chave')->assertStatus(422);
        $this->assertSame(0, Desfazer::where('registro_id', $b->id)->count());
    }

    public function test_a_fazenda_de_outro_recebe_a_recusa_uniforme_e_nada_muda(): void
    {
        $contrato = $this->registrar('arr-alheio', 1660.60, '2026-10-01', '2026-12-31');
        $outraFazenda = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        $outro = app(AuthService::class)->registrar('Maria', 'maria@vizinha.com', null, 'senha123');
        Papel::create(['usuario_id' => $outro->id, 'fazenda_id' => $outraFazenda, 'papel' => 'dono']);
        $tokenDela = Usuario::findOrFail($outro->id)->createToken('teste')->plainTextToken;
        $antes = $this->retrato();

        // Pela fazenda dela, com o id do contrato alheio, e pela fazenda alheia.
        $pelaDela = $this->desfazer($contrato->id, 'desf-x', $outraFazenda, token: $tokenDela)->assertStatus(422);
        $pelaAlheia = $this->desfazer($contrato->id, 'desf-y', $this->fazenda, token: $tokenDela)->assertStatus(422);
        $this->assertSame($pelaDela->json('mensagem'), 'Arrendamento não encontrado.');
        $this->assertNotSame('Arrendamento não encontrado.', $pelaAlheia->json('mensagem'), 'sem papel na fazenda: a recusa uniforme de acesso');

        $this->assertEquals($antes, $this->retrato());
    }

    public function test_a_validacao_pede_a_fazenda_e_a_chave(): void
    {
        $contrato = $this->registrar('arr-valida', 1880.80, '2026-10-01', '2026-12-31');
        $this->withHeader('Authorization', "Bearer {$this->token}")->postJson("/api/arrendamentos/{$contrato->id}/desfazer", [])
            ->assertStatus(422)->assertJsonValidationErrors(['fazenda_id', 'chave_idempotencia']);
    }
}
