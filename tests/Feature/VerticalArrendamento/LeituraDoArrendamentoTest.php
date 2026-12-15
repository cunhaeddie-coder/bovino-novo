<?php

namespace Tests\Feature\VerticalArrendamento;

use App\Models\Arrendamento;
use App\Models\EncerramentoArrendamento;
use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\ArrendamentoService;
use App\Services\AuthService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * E4-A3.05 (PA11): as leituras do Arrendamento (a lista, o contrato aberto e a prévia). "Hoje" é 10/12/2026 e cada
 * valor de dinheiro é diferente dos outros (R3). O pagamento, o desfazer e o encerramento entram direto no banco: o que
 * se prova aqui é a leitura, não as ações (que são das tarefas A3.06 e A3.07).
 */
class LeituraDoArrendamentoTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private int $fazenda;

    private int $usuario;

    private int $fornecedor;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 12:00:00');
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

    private function auth(): self
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    private function registrar(string $chave, float $valor, string $periodicidade, string $inicio, string $fim, ?string $primeiro = null, int $antes = 0): Arrendamento
    {
        return app(ArrendamentoService::class)->registrar($this->usuario, $this->fazenda, $this->fornecedor, $valor, $periodicidade, $inicio, $fim, $chave, $primeiro, $antes)['arrendamento'];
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

    private function pontoDePartida(): array
    {
        // 6 parcelas de R$ 1.234,56, as 2 primeiras pagas antes do Bovino; vencem 01/09, 01/10, 01/11, 01/12, 01/01 e 01/02.
        $a = $this->registrar('leitura-a', 1234.56, 'mensal', '2026-08-01', '2027-01-31', null, 2);
        // Desfeito: 3 parcelas de R$ 2.250,75.
        $b = $this->registrar('leitura-b', 2250.75, 'mensal', '2026-01-01', '2026-03-31');
        // Encerrado em 05/12: 6 parcelas de R$ 987,65 (vencem 01/11, 01/12, 01/01, 01/02, 01/03 e 01/04).
        $c = $this->registrar('leitura-c', 987.65, 'mensal', '2026-10-01', '2027-03-31', '2026-11-01');
        // Já terminou: 2 parcelas anuais de R$ 18.400,10, nenhuma paga.
        $d = $this->registrar('leitura-d', 18400.10, 'anual', '2024-01-01', '2025-12-31');

        return [$a, $b, $c, $d];
    }

    public function test_a_lista_traz_cada_contrato_com_a_situacao_a_proxima_e_as_pagas(): void
    {
        [$a, $b, $c, $d] = $this->pontoDePartida();

        // A parcela 3 do contrato A (vence 01/11) foi paga; a 4 (vence 01/12) está vencida e é a próxima.
        DB::table('formas_pagamento')->where('id', $this->formasDe($a)[3])->update(['pago_em' => '2026-11-03']);

        // O contrato B foi desfeito por José: as parcelas saem das contas.
        DB::table('desfazeres')->insert(['fazenda_id' => $this->fazenda, 'tipo' => 'arrendamento', 'registro_id' => $b->id, 'ocorrencia' => 1, 'usuario_id' => $this->usuario, 'chave_idempotencia' => 'desfez-b', 'created_at' => now()]);
        DB::table('formas_pagamento')->whereIn('id', $this->formasDe($b))->update(['cancelada_em' => now()]);

        // O contrato C foi encerrado em 05/12: as parcelas 3 a 6 (vencem depois) saíram.
        $formasC = $this->formasDe($c);
        EncerramentoArrendamento::create([
            'fazenda_id' => $this->fazenda, 'arrendamento_id' => $c->id, 'data' => '2026-12-05', 'como_terminou' => 'retomada',
            'observacao' => 'O dono pediu a terra de volta', 'usuario_id' => $this->usuario,
            'forma_pagamento_ids' => [$formasC[3], $formasC[4], $formasC[5], $formasC[6]], 'chave_idempotencia' => 'encerrou-c',
        ]);
        DB::table('formas_pagamento')->whereIn('id', [$formasC[3], $formasC[4], $formasC[5], $formasC[6]])->update(['cancelada_em' => now()]);

        $r = $this->auth()->getJson("/api/arrendamentos?fazenda_id={$this->fazenda}")->assertOk();
        $lista = collect($r->json('arrendamentos'))->keyBy('id');
        $this->assertSame([$c->id, $a->id, $b->id, $d->id], array_column($r->json('arrendamentos'), 'id'), 'pela data de início, a mais nova primeiro');

        $la = $lista[$a->id];
        $this->assertSame('em_vigor', $la['situacao']);
        $this->assertSame(['id' => $this->fornecedor, 'nome' => 'João Pereira'], $la['fornecedor']);
        $this->assertSame('1234.56', $la['valor_parcela']);
        $this->assertSame('7407.36', $la['valor_total']);
        $this->assertSame(6, $la['numero_parcelas']);
        $this->assertSame(2, $la['parcelas_antes']);
        $this->assertSame(1, $la['pagas']);
        $this->assertSame(['numero_parcela' => 4, 'vencimento' => '2026-12-01', 'valor' => '1234.56', 'vencida' => true], $la['proxima']);
        $this->assertSame(['2026-08-01', '2027-01-31', '2026-09-01'], [$la['data_inicio'], $la['data_fim'], $la['primeiro_vencimento']]);
        $this->assertNull($la['desfeito']);
        $this->assertNull($la['encerramento']);
        $this->assertArrayNotHasKey('parcelas', $la);

        $lb = $lista[$b->id];
        $this->assertSame('desfeito', $lb['situacao']);
        $this->assertSame(['em' => '2026-12-10', 'por' => 'José'], $lb['desfeito']);
        $this->assertNull($lb['proxima']);
        $this->assertSame('6752.25', $lb['valor_total']);

        $lc = $lista[$c->id];
        $this->assertSame('encerrado', $lc['situacao']);
        $this->assertSame(['id' => EncerramentoArrendamento::where('arrendamento_id', $c->id)->value('id'), 'data' => '2026-12-05', 'como_terminou' => 'retomada', 'observacao' => 'O dono pediu a terra de volta', 'por' => 'José'], $lc['encerramento']);
        $this->assertSame(['numero_parcela' => 1, 'vencimento' => '2026-11-01', 'valor' => '987.65', 'vencida' => true], $lc['proxima']);
        $this->assertSame(0, $lc['pagas']);

        $ld = $lista[$d->id];
        $this->assertSame('terminou', $ld['situacao']);
        $this->assertSame('36800.20', $ld['valor_total']);
        $this->assertSame(['numero_parcela' => 1, 'vencimento' => '2025-01-01', 'valor' => '18400.10', 'vencida' => true], $ld['proxima']);
    }

    public function test_o_contrato_aberto_traz_as_parcelas_o_motivo_do_cancelamento_e_quem_registrou(): void
    {
        [$a, $b, $c] = $this->pontoDePartida();
        DB::table('formas_pagamento')->where('id', $this->formasDe($a)[3])->update(['pago_em' => '2026-11-03']);

        $formasC = $this->formasDe($c);
        EncerramentoArrendamento::create([
            'fazenda_id' => $this->fazenda, 'arrendamento_id' => $c->id, 'data' => '2026-12-05', 'como_terminou' => 'acordo',
            'usuario_id' => $this->usuario, 'forma_pagamento_ids' => [$formasC[3], $formasC[4], $formasC[5], $formasC[6]], 'chave_idempotencia' => 'encerrou-c',
        ]);
        DB::table('formas_pagamento')->whereIn('id', [$formasC[3], $formasC[4], $formasC[5], $formasC[6]])->update(['cancelada_em' => '2026-12-10 15:00:00']);

        $aberto = $this->auth()->getJson("/api/arrendamentos/{$a->id}?fazenda_id={$this->fazenda}")->assertOk();
        $aberto->assertJsonPath('registrado_por', 'José');
        $aberto->assertJsonPath('arrendamento.id', $a->id);
        $parcelas = $aberto->json('arrendamento.parcelas');
        $this->assertSame([3, 4, 5, 6], array_column($parcelas, 'numero_parcela'), 'as pagas antes do Bovino não têm linha');
        $this->assertSame(['2026-11-01', '2026-12-01', '2027-01-01', '2027-02-01'], array_column($parcelas, 'vencimento'));
        $this->assertSame($this->formasDe($a)[3], $parcelas[0]['forma_pagamento_id']);
        $this->assertSame('2026-11-03', $parcelas[0]['pago_em']);
        $this->assertFalse($parcelas[0]['vencida']);
        $this->assertTrue($parcelas[1]['vencida']);
        $this->assertFalse($parcelas[2]['vencida']);
        $this->assertNull($parcelas[1]['pago_em']);
        $this->assertNull($parcelas[1]['cancelada_em']);
        $this->assertNull($parcelas[1]['motivo_cancelamento']);

        $encerrado = $this->auth()->getJson("/api/arrendamentos/{$c->id}?fazenda_id={$this->fazenda}")->assertOk()->json('arrendamento.parcelas');
        $this->assertSame([null, null, 'encerramento', 'encerramento', 'encerramento', 'encerramento'], array_column($encerrado, 'motivo_cancelamento'));
        $this->assertSame([null, null, '2026-12-10', '2026-12-10', '2026-12-10', '2026-12-10'], array_column($encerrado, 'cancelada_em'));
        $this->assertFalse($encerrado[2]['vencida'], 'a parcela cancelada não é vencida');

        // O desfazer do contrato: todas as parcelas saíram com o desfazer.
        DB::table('desfazeres')->insert(['fazenda_id' => $this->fazenda, 'tipo' => 'arrendamento', 'registro_id' => $b->id, 'ocorrencia' => 1, 'usuario_id' => $this->usuario, 'chave_idempotencia' => 'desfez-b', 'created_at' => now()]);
        DB::table('formas_pagamento')->whereIn('id', $this->formasDe($b))->update(['cancelada_em' => now()]);
        $desfeito = $this->auth()->getJson("/api/arrendamentos/{$b->id}?fazenda_id={$this->fazenda}")->assertOk();
        $this->assertSame(['desfazer', 'desfazer', 'desfazer'], array_column($desfeito->json('arrendamento.parcelas'), 'motivo_cancelamento'));
        $desfeito->assertJsonPath('arrendamento.situacao', 'desfeito');
    }

    public function test_o_encerramento_desfeito_nao_conta_e_o_contrato_volta_a_estar_em_vigor(): void
    {
        [, , $c] = $this->pontoDePartida();
        $encerramento = EncerramentoArrendamento::create([
            'fazenda_id' => $this->fazenda, 'arrendamento_id' => $c->id, 'data' => '2026-12-05', 'como_terminou' => 'outro',
            'usuario_id' => $this->usuario, 'forma_pagamento_ids' => [], 'chave_idempotencia' => 'encerrou-c',
        ]);
        DB::table('desfazeres')->insert(['fazenda_id' => $this->fazenda, 'tipo' => 'arrendamento_encerramento', 'registro_id' => $encerramento->id, 'ocorrencia' => 1, 'usuario_id' => $this->usuario, 'chave_idempotencia' => 'desfez-enc', 'created_at' => now()]);

        $this->auth()->getJson("/api/arrendamentos/{$c->id}?fazenda_id={$this->fazenda}")->assertOk()
            ->assertJsonPath('arrendamento.situacao', 'em_vigor')
            ->assertJsonPath('arrendamento.encerramento', null);
    }

    public function test_a_lista_nao_faz_consulta_por_linha(): void
    {
        $encerrar = function (Arrendamento $c, string $chave): void {
            EncerramentoArrendamento::create([
                'fazenda_id' => $this->fazenda, 'arrendamento_id' => $c->id, 'data' => '2026-12-05', 'como_terminou' => 'acordo',
                'usuario_id' => $this->usuario, 'forma_pagamento_ids' => [], 'chave_idempotencia' => $chave,
            ]);
        };
        $consultas = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->auth()->getJson("/api/arrendamentos?fazenda_id={$this->fazenda}")->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $encerrar($this->registrar('consulta-1', 1111.11, 'mensal', '2026-10-01', '2026-12-31'), 'enc-1');
        $consultas(); // a primeira chamada abre a sessão do token
        $comUm = $consultas();

        $this->registrar('consulta-2', 2222.22, 'mensal', '2026-09-01', '2026-11-30');
        $this->registrar('consulta-3', 3333.33, 'anual', '2025-01-01', '2026-12-31');
        $encerrar($this->registrar('consulta-4', 4444.44, 'mensal', '2026-11-01', '2027-04-30'), 'enc-4');

        $this->assertSame($comUm, $consultas(), 'quatro contratos fazem o mesmo número de consultas que um');
    }

    public function test_o_contrato_de_outra_fazenda_ou_que_nao_existe_recebe_a_mesma_recusa(): void
    {
        $a = $this->registrar('outra-a', 1500.00, 'mensal', '2026-10-01', '2026-12-31');
        $outra = Fazenda::create(['nome' => 'Outra Fazenda'])->id;
        Papel::create(['usuario_id' => $this->usuario, 'fazenda_id' => $outra, 'papel' => 'dono']);

        $de_outra = $this->auth()->getJson("/api/arrendamentos/{$a->id}?fazenda_id={$outra}")->assertStatus(422);
        $this->assertSame("Arrendamento #{$a->id} não encontrado nesta fazenda.", $de_outra->json('mensagem'));
        $this->auth()->getJson("/api/arrendamentos/987654?fazenda_id={$this->fazenda}")->assertStatus(422)
            ->assertJsonPath('mensagem', 'Arrendamento #987654 não encontrado nesta fazenda.');
        $this->auth()->getJson("/api/arrendamentos/{$a->id}?fazenda_id=9999999")->assertStatus(422);
    }

    public function test_a_previa_diz_o_que_o_registro_vai_gravar(): void
    {
        // 12 parcelas de R$ 1.234,56 desde 01/10/2026; até 10/12 venceram 2 (01/11 e 01/12), e 1 foi paga antes do Bovino.
        $r = $this->auth()->getJson('/api/arrendamentos/previa?'.http_build_query([
            'fazenda_id' => $this->fazenda, 'periodicidade' => 'mensal', 'valor_parcela' => 1234.56,
            'inicio' => '2026-10-01', 'fim' => '2027-09-30', 'parcelas_antes' => 1,
        ]))->assertOk();

        $this->assertSame([
            'numero_parcelas' => 12,
            'valor_parcela' => '1234.56',
            'valor_total' => '14814.72',
            'primeiro_vencimento' => '2026-11-01',
            'ultimo_vencimento' => '2027-10-01',
            'parcelas_antes' => 1,
            'vencidas_ate_hoje' => 2,
            'a_pagar' => 11,
            'valor_a_pagar' => '13580.16',
            'proxima' => ['numero_parcela' => 2, 'vencimento' => '2026-12-01', 'valor' => '1234.56', 'vencida' => true],
        ], $r->json('previa'));

        // Com o 1º vencimento escolhido e sem pagas antes: a próxima é a 1ª, e ainda não venceu.
        $r = $this->auth()->getJson('/api/arrendamentos/previa?'.http_build_query([
            'fazenda_id' => $this->fazenda, 'periodicidade' => 'anual', 'valor_parcela' => 18250.5,
            'inicio' => '2026-12-20', 'fim' => '2028-12-19', 'primeiro_vencimento' => '2027-03-15',
        ]))->assertOk();
        $this->assertSame(2, $r->json('previa.numero_parcelas'));
        $this->assertSame('36501.00', $r->json('previa.valor_total'));
        $this->assertSame('2028-03-15', $r->json('previa.ultimo_vencimento'));
        $this->assertSame(0, $r->json('previa.vencidas_ate_hoje'));
        $this->assertSame(['numero_parcela' => 1, 'vencimento' => '2027-03-15', 'valor' => '18250.50', 'vencida' => false], $r->json('previa.proxima'));
    }

    public function test_a_previa_recusa_com_as_frases_da_fa1(): void
    {
        $base = ['fazenda_id' => $this->fazenda, 'periodicidade' => 'mensal', 'valor_parcela' => 1234.56, 'inicio' => '2026-10-01', 'fim' => '2027-09-30'];
        $pedir = fn (array $troca) => $this->auth()->getJson('/api/arrendamentos/previa?'.http_build_query(array_replace($base, $troca)));

        $pedir(['fim' => '2027-09-15'])->assertStatus(422)
            ->assertJsonPath('mensagem', 'Com parcelas mensais, o contrato tem de fechar meses inteiros: termine em 31/08/2027 (11 meses) ou em 30/09/2027 (12 meses).');
        $pedir(['parcelas_antes' => 3])->assertStatus(422)
            ->assertJsonPath('mensagem', 'Só 2 parcelas venceram até hoje: as pagas antes do Bovino podem ser no máximo 2.');
        $pedir(['primeiro_vencimento' => '2026-12-01'])->assertStatus(422)
            ->assertJsonPath('mensagem', 'O 1º vencimento tem de ficar entre 01/10/2026, o início do contrato, e 01/11/2026.');
        $pedir(['valor_parcela' => 0])->assertStatus(422)
            ->assertJsonPath('mensagem', 'O valor de cada parcela tem de ser maior que zero.');
        $pedir(['fim' => '2037-09-30'])->assertStatus(422)
            ->assertJsonPath('mensagem', 'O contrato pode ter no máximo 120 parcelas.');
        $pedir(['inicio' => '01/10/2026'])->assertStatus(422);
    }

    public function test_a_previa_nao_grava_nada_e_so_vale_para_quem_opera_a_fazenda(): void
    {
        $contratos = Arrendamento::count();
        $eventos = DB::table('eventos_dominio')->count();
        $pedido = ['fazenda_id' => $this->fazenda, 'periodicidade' => 'mensal', 'valor_parcela' => 1234.56, 'inicio' => '2026-10-01', 'fim' => '2027-09-30'];
        $this->getJson('/api/arrendamentos/previa?'.http_build_query($pedido))->assertStatus(401);
        $this->auth()->getJson('/api/arrendamentos/previa?'.http_build_query($pedido))->assertOk();
        $this->assertSame($contratos, Arrendamento::count());
        $this->assertSame($eventos, DB::table('eventos_dominio')->count());

        $outra = Fazenda::create(['nome' => 'Outra Fazenda'])->id;
        $this->auth()->getJson('/api/arrendamentos/previa?'.http_build_query(['fazenda_id' => $outra] + $pedido))->assertStatus(422);
    }
}
