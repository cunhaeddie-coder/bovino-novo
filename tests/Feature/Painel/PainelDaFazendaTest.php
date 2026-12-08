<?php

namespace Tests\Feature\Painel;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Funcionario;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AuthService;
use App\Services\FolhaPagamentoService;
use App\Support\HojeDaFazenda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CongelaNaNoiteDeBrasilia;
use Tests\TestCase;

/**
 * DAp2 — GET /api/painel?fazenda_id=: os avisos de cada módulo, só os que têm
 * quantidade maior que zero, na ordem dados_a_completar, contas_pendentes.
 */
class PainelDaFazendaTest extends TestCase
{
    use CongelaNaNoiteDeBrasilia;
    use RefreshDatabase;

    private int $fazenda;

    private int $outraFazenda;

    private int $usuario;

    private string $token;

    private int $custo = 3000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Boa Vista'])->id;
        $this->outraFazenda = Fazenda::create(['nome' => 'Fazenda do Vizinho'])->id;
        $usuario = app(AuthService::class)->registrar('Marta', 'marta@painel.com', null, 'senha123');
        $this->usuario = $usuario->id;
        Papel::create(['usuario_id' => $this->usuario, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->token = Usuario::findOrFail($this->usuario)->createToken('teste')->plainTextToken;
    }

    private function auth(): self
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    private function animal(array $extra = [], ?int $fazenda = null): Animal
    {
        $this->custo += 71;

        return Animal::create($extra + [
            'fazenda_id' => $fazenda ?? $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => $this->custo,
            'status' => 'ativo', 'sexo' => 'femea', 'categoria' => 'adulto',
        ]);
    }

    /** Cria contas pendentes na fazenda (folha de pagamento) e devolve os ids das formas de pagamento. */
    private function contasPendentes(int $fazenda, int $quantidade, string $mes): array
    {
        for ($i = 1; $i <= $quantidade; $i++) {
            Funcionario::create([
                'fazenda_id' => $fazenda, 'nome' => "Peão {$mes}-{$i}", 'salario' => 2000 + $i * 100, 'status' => 'ativo',
                'data_contratacao' => '2026-01-01 08:00:00', 'chave_idempotencia' => "func-painel-{$fazenda}-{$mes}-{$i}",
            ]);
        }
        $usuario = $fazenda === $this->fazenda ? $this->usuario : Usuario::findOrFail(app(AuthService::class)->registrar('Outro', "outro{$fazenda}@x.com", null, 'senha123')->id)->id;
        Papel::firstOrCreate(['usuario_id' => $usuario, 'fazenda_id' => $fazenda], ['papel' => 'dono']);
        app(FolhaPagamentoService::class)->gerarMes($usuario, $fazenda, $mes);

        return DB::table('formas_pagamento')
            ->join('obrigacoes_financeiras', 'obrigacoes_financeiras.id', '=', 'formas_pagamento.obrigacao_financeira_id')
            ->where('obrigacoes_financeiras.fazenda_id', $fazenda)->whereNull('formas_pagamento.pago_em')
            ->orderBy('formas_pagamento.id')->pluck('formas_pagamento.id')->all();
    }

    public function test_os_dois_avisos_com_quantidades_diferentes_na_ordem_da_dap2(): void
    {
        // Dados a completar: 2 a sexar + 1 sem categoria = 3 animais (um deles nos dois casos conta uma vez).
        $this->animal(['sexo' => 'a_sexar']);
        $this->animal(['sexo' => 'a_sexar']);
        $this->animal(['categoria' => null]);
        $this->animal(); // completo, não conta
        $this->animal(['sexo' => 'a_sexar', 'status' => 'vendido']); // inativo, não conta
        $this->animal(['sexo' => 'a_sexar'], $this->outraFazenda); // de outra fazenda, não conta

        // Contas: 4 pendentes, 1 vencida.
        $formas = $this->contasPendentes($this->fazenda, 4, '2026-09');
        $this->assertCount(4, $formas);
        $amanha = HojeDaFazenda::de($this->fazenda)->dia()->addDay()->toDateString();
        DB::table('formas_pagamento')->whereIn('id', $formas)->update(['vencimento' => $amanha]);
        DB::table('formas_pagamento')->where('id', $formas[0])->update(['vencimento' => HojeDaFazenda::de($this->fazenda)->dia()->subDay()->toDateString()]);

        $r = $this->auth()->getJson("/api/painel?fazenda_id={$this->fazenda}")->assertOk();

        $this->assertSame([
            ['tipo' => 'dados_a_completar', 'quantidade' => 3],
            ['tipo' => 'contas_pendentes', 'quantidade' => 4, 'vencidas' => 1],
        ], $r->json('avisos'));
    }

    public function test_conta_vence_hoje_nao_e_vencida_e_paga_nao_e_pendente(): void
    {
        $formas = $this->contasPendentes($this->fazenda, 3, '2026-10');
        DB::table('formas_pagamento')->where('id', $formas[0])->update(['vencimento' => HojeDaFazenda::de($this->fazenda)->data()]);
        DB::table('formas_pagamento')->where('id', $formas[1])->update(['vencimento' => HojeDaFazenda::de($this->fazenda)->dia()->subDays(10)->toDateString()]);
        DB::table('formas_pagamento')->where('id', $formas[2])->update(['vencimento' => HojeDaFazenda::de($this->fazenda)->dia()->subDays(3)->toDateString()]);
        // Uma paga some da conta, mesmo vencida.
        DB::table('formas_pagamento')->where('id', $formas[2])->update(['pago_em' => HojeDaFazenda::de($this->fazenda)->data()]);

        $r = $this->auth()->getJson("/api/painel?fazenda_id={$this->fazenda}")->assertOk();

        $this->assertSame([['tipo' => 'contas_pendentes', 'quantidade' => 2, 'vencidas' => 1]], $r->json('avisos'));
    }

    public function test_aviso_com_zero_nao_aparece(): void
    {
        // Só dados a completar: 2 animais; sem nenhuma conta.
        $this->animal(['categoria' => null]);
        $this->animal(['sexo' => 'a_sexar']);

        $r = $this->auth()->getJson("/api/painel?fazenda_id={$this->fazenda}")->assertOk();
        $this->assertSame([['tipo' => 'dados_a_completar', 'quantidade' => 2]], $r->json('avisos'));

        // Só contas: 1 pendente, nenhum animal a completar.
        Animal::where('fazenda_id', $this->fazenda)->delete();
        $this->animal();
        $formas = $this->contasPendentes($this->fazenda, 1, '2026-11');
        DB::table('formas_pagamento')->where('id', $formas[0])->update(['vencimento' => HojeDaFazenda::de($this->fazenda)->dia()->addDays(5)->toDateString()]);

        $r = $this->auth()->getJson("/api/painel?fazenda_id={$this->fazenda}")->assertOk();
        $this->assertSame([['tipo' => 'contas_pendentes', 'quantidade' => 1, 'vencidas' => 0]], $r->json('avisos'));
    }

    public function test_fazenda_sem_nada_devolve_lista_vazia(): void
    {
        $this->animal();

        $r = $this->auth()->getJson("/api/painel?fazenda_id={$this->fazenda}")->assertOk();

        $this->assertSame(['avisos' => []], $r->json());
    }

    public function test_fazenda_de_outra_pessoa_e_recusada(): void
    {
        $this->animal(['sexo' => 'a_sexar'], $this->outraFazenda);

        $this->auth()->getJson("/api/painel?fazenda_id={$this->outraFazenda}")->assertStatus(422);
        $this->auth()->getJson('/api/painel')->assertStatus(422);
    }

    public function test_sem_login_e_401(): void
    {
        $this->getJson("/api/painel?fazenda_id={$this->fazenda}")->assertStatus(401);
    }
}
