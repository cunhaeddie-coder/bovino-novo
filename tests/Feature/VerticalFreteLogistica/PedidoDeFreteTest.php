<?php

namespace Tests\Feature\VerticalFreteLogistica;

use App\Models\Fazenda;
use App\Models\OrdemFrete;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\LeiturasDoFrete;
use App\Services\OrdemFreteService;
use App\Services\PropostaFreteService;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MontaFrete;
use Tests\TestCase;

/**
 * O pedido de frete completo (FFR1, FM3 = A): o que se pede, as frases de recusa, o dia da fazenda (Acre) e o pedido antigo, que não aparece
 * na lista do motorista. R3: os valores e as datas de cada pedido são diferentes entre si.
 */
class PedidoDeFreteTest extends TestCase
{
    use MontaFrete, RefreshDatabase;

    private int $fazenda;

    private int $dono;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria', 'estado' => 'MT'])->id;
        $this->dono = Usuario::create(['nome' => 'José'])->id;
        Papel::create(['usuario_id' => $this->dono, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
    }

    private function pedir(array $troca = [], string $chave = 'pedido-1'): array
    {
        return app(OrdemFreteService::class)->solicitar($this->dono, $this->fazenda, $chave, $this->pedidoDeFrete($troca));
    }

    public function test_o_pedido_completo_grava_o_que_foi_pedido_e_o_evento(): void
    {
        $r = $this->pedir(['cabecas' => 41, 'sexo' => 'femea', 'categoria' => 'jovem', 'telefone_contato' => '(67) 99123-4567']);

        $o = $r['ordem_frete']->fresh();
        $this->assertSame('aguardando_lance', $o->status);
        $this->assertSame(41, $o->cabecas);
        $this->assertSame('femea', $o->sexo);
        $this->assertSame('MS', $o->origem_uf);
        $this->assertSame('Frigorífico Pantanal', $o->destino_nome);
        $this->assertSame('67991234567', $o->telefone_contato, 'o telefone fica só com os números');
        $this->assertDatabaseHas('eventos_dominio', ['tipo' => 'ordem_frete_solicitada', 'fazenda_id' => $this->fazenda, 'usuario_id' => $this->dono]);
    }

    public function test_o_mesmo_pedido_com_a_mesma_chave_e_o_reenvio_e_nao_cria_outro(): void
    {
        $this->pedir([], 'mesma');
        $r = $this->pedir([], 'mesma');

        $this->assertTrue($r['reenvio_detectado']);
        $this->assertSame(1, OrdemFrete::count());
    }

    public function test_cada_recusa_diz_o_que_falta_e_nada_nasce(): void
    {
        $casos = [
            ['Informe a cidade de saída e a de destino.', ['origem_cidade' => '']],
            ['Informe a cidade de saída e a de destino.', ['destino_uf' => '']],
            ['Informe quantos animais vão.', ['cabecas' => 0]],
            ['Escolha o tipo de animal que vai no frete.', ['sexo' => null, 'categoria' => 'adulto']],
            ['Informe a data em que o frete deve acontecer.', ['data_desejada' => null]],
            ['A data não pode ser antes de hoje.', ['data_desejada' => '2020-01-01']],
            ['Informe onde embarcar.', ['embarque' => ' ']],
            ['O telefone precisa ter o DDD e o número.', ['telefone_contato' => '9981-23']],
        ];
        foreach ($casos as $i => [$frase, $troca]) {
            try {
                $this->pedir($troca, "ruim-{$i}");
                $this->fail("o pedido deveria recusar: {$frase}");
            } catch (DomainException $e) {
                $this->assertSame($frase, $e->getMessage());
            }
        }
        $this->assertSame(0, OrdemFrete::count());
    }

    public function test_animais_misturados_e_sexo_e_categoria_juntos_nulos(): void
    {
        $r = $this->pedir(['sexo' => null, 'categoria' => null, 'cabecas' => 17], 'misturado');

        $this->assertNull($r['ordem_frete']->fresh()->sexo);
        $this->assertNull($r['ordem_frete']->fresh()->categoria);
    }

    public function test_so_o_dono_da_fazenda_pede_e_cancela_e_o_cancelamento_recusa_os_lances_pendentes(): void
    {
        $motorista = $this->motoristaAprovado();
        $ordem = $this->pedir()['ordem_frete'];
        $lance = app(PropostaFreteService::class)->darLance($motorista->usuario_id, $ordem->id, 4900.00, 'lance-a')['proposta'];

        app(OrdemFreteService::class)->cancelar($this->dono, $ordem->id);

        $this->assertSame('cancelada', $ordem->fresh()->status);
        $this->assertSame('recusada', $lance->fresh()->status);
        $this->assertDatabaseHas('eventos_dominio', ['tipo' => 'ordem_frete_cancelada', 'fazenda_id' => $this->fazenda]);
        // o cancelamento repetido é o mesmo estado: não grava outro evento
        app(OrdemFreteService::class)->cancelar($this->dono, $ordem->id);
        $this->assertSame(1, DB::table('eventos_dominio')->where('tipo', 'ordem_frete_cancelada')->count());
    }

    public function test_concluir_pede_o_dia_do_feito_nao_aceita_o_futuro_nem_antes_da_contratacao(): void
    {
        $motorista = $this->motoristaAprovado();
        $ordem = $this->freteContratado($this->dono, $this->fazenda, $motorista, 5300.00, 'contratado');
        $hoje = HojeDaFazenda::de($this->fazenda)->data();

        foreach ([['ontem', 'Informe o dia em que o frete foi feito.'], [Carbon::parse($hoje)->addDays(3)->format('Y-m-d'), 'A data não pode ser depois de hoje.']] as [$dia, $frase]) {
            try {
                app(OrdemFreteService::class)->concluir($this->dono, $ordem->id, $dia);
                $this->fail('deveria recusar');
            } catch (DomainException $e) {
                $this->assertSame($frase, $e->getMessage());
            }
        }

        app(OrdemFreteService::class)->concluir($this->dono, $ordem->id, $hoje);
        $o = $ordem->fresh();
        $this->assertSame('concluida', $o->status);
        $this->assertSame($hoje, $o->feito_em->format('Y-m-d'));
        $this->assertDatabaseHas('eventos_dominio', ['tipo' => 'ordem_frete_concluida', 'fazenda_id' => $this->fazenda]);
    }

    public function test_o_pedido_da_fazenda_do_acre_na_virada_de_brasilia_ainda_mostra_o_dia_dela(): void
    {
        // Na virada de Brasília (01h30 do dia 20) o Acre (UTC-5) ainda está às 23h30 do dia 19: o pedido com a data de hoje do Acre segue aberto.
        $acre = Fazenda::create(['nome' => 'Fazenda do Acre', 'estado' => 'AC', 'fuso' => 'America/Rio_Branco'])->id;
        $donoAcre = Usuario::create(['nome' => 'Rui'])->id;
        Papel::create(['usuario_id' => $donoAcre, 'fazenda_id' => $acre, 'papel' => 'dono']);
        $motorista = $this->motoristaAprovado();

        Carbon::setTestNow(Carbon::parse('2026-12-20 01:30:00', 'America/Sao_Paulo'));
        try {
            $diaDoAcre = HojeDaFazenda::de($acre)->data();
            $this->assertSame('2026-12-19', $diaDoAcre, 'no Acre ainda é o dia 19');
            $pedido = app(OrdemFreteService::class)->solicitar($donoAcre, $acre, 'acre-1', $this->pedidoDeFrete(['data_desejada' => $diaDoAcre]))['ordem_frete'];

            $abertos = collect(app(LeiturasDoFrete::class)->fretesAbertos($motorista->usuario_id))->pluck('id')->all();
            $this->assertContains($pedido->id, $abertos, 'o pedido com a data de hoje do Acre continua aberto');

            Carbon::setTestNow(Carbon::parse('2026-12-20 12:00:00', 'America/Sao_Paulo'));
            $abertos = collect(app(LeiturasDoFrete::class)->fretesAbertos($motorista->usuario_id))->pluck('id')->all();
            $this->assertNotContains($pedido->id, $abertos, 'no dia seguinte do Acre o pedido fechou');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_o_pedido_antigo_sem_os_campos_novos_nao_aparece_para_o_motorista_nem_recebe_lance(): void
    {
        $motorista = $this->motoristaAprovado();
        $antigo = OrdemFrete::create(['fazenda_id' => $this->fazenda, 'status' => 'aguardando_lance', 'chave_idempotencia' => 'antigo']);
        $novo = $this->pedir([], 'novo')['ordem_frete'];

        $abertos = collect(app(LeiturasDoFrete::class)->fretesAbertos($motorista->usuario_id))->pluck('id')->all();

        $this->assertSame([$novo->id], $abertos);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Este pedido não está mais aberto.');
        app(PropostaFreteService::class)->darLance($motorista->usuario_id, $antigo->id, 4800.00, 'lance-no-antigo');
    }
}
