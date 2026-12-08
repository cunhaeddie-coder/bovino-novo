<?php

namespace Tests\Feature\Operacao;

use App\Models\Fornecedor;
use App\Models\Funcionario;
use App\Models\Usuario;
use App\Services\ArrendamentoService;
use App\Services\ConfiguracaoPlataformaService;
use App\Services\FolhaPagamentoService;
use App\Services\FuncionarioService;
use App\Services\MotoristaService;
use App\Services\OrdemFreteService;
use App\Services\Painel\PainelDaFazenda;
use App\Services\PropostaFreteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\TresHorarios;
use Tests\Concerns\VigiaOHorarioForaDaTransacao;
use Tests\TestCase;

/**
 * DAr13 (FZ2): as contas que nascem no servidor (arrendamento, folha, desligamento, frete) e o
 * Painel falam do dia de cada fazenda, no horário do estado dela: Goiás, Mato Grosso do Sul e
 * Acre no mesmo teste, nos quatro relógios.
 */
class HorarioNasContasTest extends TestCase
{
    use RefreshDatabase;
    use TresHorarios;
    use VigiaOHorarioForaDaTransacao;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function dia(mixed $valor): string
    {
        return substr((string) $valor, 0, 10);
    }

    /** @return array<string, string> o dia esperado de cada fazenda */
    private function esperados(string $relogio, string $goias, string $ms, string $acre): array
    {
        Carbon::setTestNow(Carbon::parse($relogio, 'UTC'));

        return ['goias' => $goias, 'ms' => $ms, 'acre' => $acre];
    }

    #[DataProvider('osQuatroRelogios')]
    public function test_a_parcela_do_arrendamento_nasce_com_o_dia_de_cada_fazenda(string $relogio, string $goias, string $ms, string $acre): void
    {
        $f = $this->tresFazendas();
        $esperados = $this->esperados($relogio, $goias, $ms, $acre);
        $valores = ['goias' => 1840.00, 'ms' => 2315.50, 'acre' => 975.25];

        foreach ($valores as $chave => $valor) {
            $dono = $f['donos'][$chave]->id;
            $fornecedor = Fornecedor::create(['nome' => "Arrendador {$chave}"])->id;
            $registro = app(ArrendamentoService::class)->registrar($dono, $f[$chave]->id, $fornecedor, $valor, 'mensal', '2026-01-01', '2026-02-01', "arr-{$chave}");
            $parcela = app(ArrendamentoService::class)->gerarProximaParcela($dono, $registro['arrendamento']->id)['parcela'];

            $forma = DB::table('formas_pagamento')
                ->join('obrigacoes_financeiras', 'obrigacoes_financeiras.id', '=', 'formas_pagamento.obrigacao_financeira_id')
                ->where('obrigacoes_financeiras.parcela_arrendamento_id', $parcela->id)
                ->first();
            $this->assertEquals($valor, (float) $forma->valor);
            $this->assertSame($esperados[$chave], $this->dia($forma->data), "arrendamento da fazenda {$chave}");
        }
    }

    #[DataProvider('osQuatroRelogios')]
    public function test_a_conta_da_folha_nasce_com_o_dia_da_fazenda_do_funcionario(string $relogio, string $goias, string $ms, string $acre): void
    {
        $f = $this->tresFazendas();
        $esperados = $this->esperados($relogio, $goias, $ms, $acre);
        $salarios = ['goias' => 2100.00, 'ms' => 2650.75, 'acre' => 1980.40];

        foreach ($salarios as $chave => $salario) {
            Funcionario::create([
                'fazenda_id' => $f[$chave]->id, 'nome' => "Peão {$chave}", 'salario' => $salario, 'status' => 'ativo',
                'data_contratacao' => '2026-01-01 08:00:00', 'chave_idempotencia' => "func-{$chave}",
            ]);
            app(FolhaPagamentoService::class)->gerarMes($f['donos'][$chave]->id, $f[$chave]->id, '2026-12');

            $forma = DB::table('formas_pagamento')->where('valor', $salario)->first();
            $this->assertNotNull($forma, "folha da fazenda {$chave}");
            $this->assertSame($esperados[$chave], $this->dia($forma->data), "folha da fazenda {$chave}");
        }
    }

    #[DataProvider('osQuatroRelogios')]
    public function test_o_custo_do_desligamento_nasce_com_o_dia_da_fazenda(string $relogio, string $goias, string $ms, string $acre): void
    {
        $f = $this->tresFazendas();
        $esperados = $this->esperados($relogio, $goias, $ms, $acre);
        $custos = ['goias' => 3120.00, 'ms' => 4875.30, 'acre' => 1260.15];

        foreach ($custos as $chave => $custo) {
            $funcionario = Funcionario::create([
                'fazenda_id' => $f[$chave]->id, 'nome' => "Peão {$chave}", 'salario' => 2000, 'status' => 'desligado',
                'data_contratacao' => '2026-01-01 08:00:00', 'data_desligamento' => '2026-07-01 08:00:00',
                'chave_idempotencia' => "func-{$chave}",
            ]);
            $resultado = app(FuncionarioService::class)->registrarCustoDesligamento($f['donos'][$chave]->id, $funcionario->id, [
                ['nome' => "Aviso {$chave}", 'valor' => $custo, 'vencimento' => '2026-12-30'],
            ], "acerto-{$chave}");

            $forma = DB::table('formas_pagamento')->where('nome', "Aviso {$chave}")->first();
            $this->assertEquals($custo, (float) $forma->valor);
            $this->assertSame($esperados[$chave], $this->dia($forma->data), "desligamento da fazenda {$chave}");
            $this->assertCount(1, $resultado['itens']);
        }
    }

    private function motoristaAprovado(): Usuario
    {
        $admin = Usuario::create(['nome' => 'Admin', 'eh_administrador' => true]);
        app(ConfiguracaoPlataformaService::class)->definirComissaoFrete($admin->id, 10.0);
        $usuario = Usuario::create(['nome' => 'Carlos']);
        $motorista = app(MotoristaService::class)->cadastrar($usuario->id, 'CNH 1');
        app(MotoristaService::class)->aprovar($admin->id, $motorista->id);

        return $usuario;
    }

    #[DataProvider('osQuatroRelogios')]
    public function test_o_frete_aceito_nasce_com_o_dia_da_fazenda_pelos_dois_caminhos(string $relogio, string $goias, string $ms, string $acre): void
    {
        $f = $this->tresFazendas();
        $esperados = $this->esperados($relogio, $goias, $ms, $acre);
        $motorista = $this->motoristaAprovado();
        $motoristaId = $motorista->motorista->id ?? DB::table('motoristas')->where('usuario_id', $motorista->id)->value('id');
        $diretos = ['goias' => 1237.50, 'ms' => 2410.10, 'acre' => 865.35];
        $propostas = ['goias' => 1501.20, 'ms' => 3302.45, 'acre' => 700.05];

        foreach ($diretos as $chave => $valor) {
            $dono = $f['donos'][$chave]->id;
            $ordem = app(OrdemFreteService::class)->contratarDireto($dono, $f[$chave]->id, $motoristaId, $valor, "direto-{$chave}", '2026-12-30')['ordem_frete'];
            $forma = DB::table('formas_pagamento')->where('nome', "Frete #{$ordem->id}")->first();
            $this->assertEquals($valor, (float) $forma->valor);
            $this->assertSame($esperados[$chave], $this->dia($forma->data), "frete direto da fazenda {$chave}");
        }

        foreach ($propostas as $chave => $valor) {
            $dono = $f['donos'][$chave]->id;
            $ordem = app(OrdemFreteService::class)->solicitar($dono, $f[$chave]->id, "leilao-{$chave}")['ordem_frete'];
            $proposta = app(PropostaFreteService::class)->darLance($motorista->id, $ordem->id, $valor);
            app(PropostaFreteService::class)->aceitarProposta($dono, $ordem->id, $proposta->id, '2026-12-30');
            $forma = DB::table('formas_pagamento')->where('nome', "Frete #{$ordem->id}")->first();
            $this->assertEquals($valor, (float) $forma->valor);
            $this->assertSame($esperados[$chave], $this->dia($forma->data), "frete por proposta da fazenda {$chave}");
        }
    }

    #[DataProvider('osQuatroRelogios')]
    public function test_o_painel_conta_como_vencida_pelo_dia_da_fazenda(string $relogio, string $goias, string $ms, string $acre): void
    {
        $f = $this->tresFazendas();
        $esperados = $this->esperados($relogio, $goias, $ms, $acre);
        $salarios = ['goias' => 2100.00, 'ms' => 2650.75, 'acre' => 1980.40];

        foreach ($salarios as $chave => $salario) {
            Funcionario::create([
                'fazenda_id' => $f[$chave]->id, 'nome' => "Peão {$chave}", 'salario' => $salario, 'status' => 'ativo',
                'data_contratacao' => '2026-01-01 08:00:00', 'chave_idempotencia' => "func-{$chave}",
            ]);
            app(FolhaPagamentoService::class)->gerarMes($f['donos'][$chave]->id, $f[$chave]->id, '2026-12');
        }
        DB::table('formas_pagamento')->update(['vencimento' => '2026-12-07']);

        foreach ($esperados as $chave => $dia) {
            $avisos = app(PainelDaFazenda::class)->de($f['donos'][$chave]->id, $f[$chave]->id)['avisos'];
            $conta = collect($avisos)->firstWhere('tipo', 'contas_pendentes');
            $this->assertSame($dia === '2026-12-08' ? 1 : 0, $conta['vencidas'], "painel da fazenda {$chave}");
            $this->assertSame(1, $conta['quantidade']);
        }
    }
}
