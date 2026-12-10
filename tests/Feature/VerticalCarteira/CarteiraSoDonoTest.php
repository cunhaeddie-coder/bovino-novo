<?php

namespace Tests\Feature\VerticalCarteira;

use App\Exceptions\FazendaNaoEncontrada;
use App\Models\Conta;
use App\Models\Fazenda;
use App\Models\Lancamento;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\ContaService;
use App\Services\LancamentoService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * R17 (item 4, T35): a Carteira é só do dono. O dono de uma fazenda do titular busca e cria a conta externa e lança;
 * o gerente e quem foi tirado recebem a recusa uniforme da DA12, sem número e sem efeito.
 */
class CarteiraSoDonoTest extends TestCase
{
    use RefreshDatabase;

    private int $titularId;

    private int $fazendaId;

    private Usuario $dona;

    private Usuario $gerente;

    private Usuario $tirado;

    private Usuario $deOutroTitular;

    private int $contaId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->titularId = Titular::create(['documento' => '11222333000181', 'tipo_documento' => 'cnpj'])->id;
        $this->fazendaId = Fazenda::create(['nome' => 'Fazenda Alegria', 'estado' => 'GO', 'titular_id' => $this->titularId])->id;
        $this->dona = Usuario::create(['nome' => 'Ana Dona', 'email' => 'ana@carteira.test']);
        $this->gerente = Usuario::create(['nome' => 'Beto Gerente', 'email' => 'beto@carteira.test']);
        $this->tirado = Usuario::create(['nome' => 'Carla Tirada', 'email' => 'carla@carteira.test']);
        $this->deOutroTitular = Usuario::create(['nome' => 'Davi Outro', 'email' => 'davi@carteira.test']);

        Papel::create(['usuario_id' => $this->dona->id, 'fazenda_id' => $this->fazendaId, 'papel' => 'dono']);
        Papel::create(['usuario_id' => $this->gerente->id, 'fazenda_id' => $this->fazendaId, 'papel' => 'gerente']);
        Papel::create([
            'usuario_id' => $this->tirado->id, 'fazenda_id' => $this->fazendaId, 'papel' => 'dono',
            'ativo' => null, 'encerrado_em' => now(), 'motivo_encerramento' => 'tirado',
        ]);
        $outro = Titular::create(['documento' => '52998224725', 'tipo_documento' => 'cpf']);
        $deOutro = Fazenda::create(['nome' => 'Fazenda Distante', 'estado' => 'MT', 'titular_id' => $outro->id]);
        Papel::create(['usuario_id' => $this->deOutroTitular->id, 'fazenda_id' => $deOutro->id, 'papel' => 'dono']);

        $this->contaId = Conta::create(['titular_id' => $this->titularId, 'tipo' => 'externa', 'nome' => 'Banco do Cerrado', 'chave_idempotencia' => 'conta-base'])->id;
    }

    /** A recusa uniforme: a mesma frase, sem número de fazenda nem de titular. */
    private function recusada(Closure $acao, string $quem): void
    {
        try {
            $acao();
        } catch (FazendaNaoEncontrada $e) {
            $this->assertSame('Fazenda não encontrada.', $e->getMessage(), $quem);

            return;
        }
        $this->fail("{$quem}: esperava a recusa de fazenda não encontrada, nenhuma foi lançada.");
    }

    public function test_o_dono_busca_cria_a_conta_externa_e_lanca(): void
    {
        $contas = app(ContaService::class);
        $lancamentos = app(LancamentoService::class);

        $this->assertSame($this->contaId, $contas->buscar($this->dona->id, $this->contaId)?->id);

        $criada = $contas->criarExterna($this->dona->id, $this->titularId, 'Cooperativa do Vale', 'carteira-dono-1');
        $this->assertFalse($criada['reenvio_detectado']);
        $this->assertSame('Cooperativa do Vale', $criada['conta']->nome);

        $lancamento = $lancamentos->lancarManual($this->dona->id, $this->contaId, 'entrada', 1875.40, '2026-10-05', 'Venda de bezerro', 'carteira-dono-2');
        $this->assertFalse($lancamento['reenvio_detectado']);
        $this->assertSame(1, Lancamento::where('conta_id', $this->contaId)->count());
    }

    public function test_o_dono_de_outra_fazenda_do_mesmo_titular_tambem_passa(): void
    {
        $segunda = Fazenda::create(['nome' => 'Fazenda Segunda', 'estado' => 'MS', 'titular_id' => $this->titularId]);
        $socio = Usuario::create(['nome' => 'Eva Sócia', 'email' => 'eva@carteira.test']);
        Papel::create(['usuario_id' => $socio->id, 'fazenda_id' => $segunda->id, 'papel' => 'dono']);

        $conta = app(ContaService::class)->criarExterna($socio->id, $this->titularId, 'Conta da sócia', 'carteira-socia')['conta'];

        $this->assertSame($this->titularId, $conta->titular_id);
    }

    public function test_o_gerente_recebe_a_recusa_uniforme_em_buscar_criar_e_lancar_e_nada_muda(): void
    {
        $contas = app(ContaService::class);
        $lancamentos = app(LancamentoService::class);

        $this->recusada(fn () => $contas->buscar($this->gerente->id, $this->contaId), 'buscar');
        $this->recusada(fn () => $contas->criarExterna($this->gerente->id, $this->titularId, 'Conta do gerente', 'carteira-gerente-1'), 'criar conta externa');
        $this->recusada(fn () => $lancamentos->lancarManual($this->gerente->id, $this->contaId, 'saida', 642.15, '2026-10-06', 'Despesa do gerente', 'carteira-gerente-2'), 'lançar');

        $this->assertSame(1, Conta::count(), 'nenhuma conta nova');
        $this->assertSame(0, Lancamento::count(), 'nenhum lançamento');
    }

    public function test_quem_foi_tirado_e_quem_e_de_outro_titular_recebem_a_mesma_recusa(): void
    {
        $contas = app(ContaService::class);
        $lancamentos = app(LancamentoService::class);

        foreach ([[$this->tirado, 'dono tirado'], [$this->deOutroTitular, 'dono de outro titular']] as [$pessoa, $quem]) {
            $this->recusada(fn () => $contas->buscar($pessoa->id, $this->contaId), "{$quem}: buscar");
            $this->recusada(fn () => $contas->criarExterna($pessoa->id, $this->titularId, 'Conta de '.$pessoa->nome, 'carteira-'.$pessoa->id), "{$quem}: criar");
            $this->recusada(fn () => $lancamentos->lancarManual($pessoa->id, $this->contaId, 'entrada', 99.90 + $pessoa->id, '2026-10-07', 'Tentativa', 'carteira-l-'.$pessoa->id), "{$quem}: lançar");
        }

        $this->assertSame(1, Conta::count());
        $this->assertSame(0, Lancamento::count());
    }

    public function test_dono_cuja_unica_fazenda_do_titular_foi_apagada_e_recusado(): void
    {
        Fazenda::findOrFail($this->fazendaId)->forceFill(['apagada_em' => now()])->save();

        $this->recusada(fn () => app(ContaService::class)->criarExterna($this->dona->id, $this->titularId, 'Conta depois de apagar', 'carteira-apagada'), 'dono da fazenda apagada');
        $this->assertSame(1, Conta::count());
    }
}
