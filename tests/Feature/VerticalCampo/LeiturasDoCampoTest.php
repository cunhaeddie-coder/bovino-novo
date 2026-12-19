<?php

namespace Tests\Feature\VerticalCampo;

use App\Models\Animal;
use App\Models\Piquete;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalCampo\Concerns\PreparaCampo;
use Tests\TestCase;

/**
 * Pacote 7 (E4-A7.02, LVQ10, VQ1): o que a tela de campo lê. A lista de animais com a lista fechada dos campos e nenhum valor, os lotes,
 * os piquetes, "Meus envios" (só os da conta, 30 dias), "A validar" e "Resolvidos", e o aviso do Painel.
 */
class LeiturasDoCampoTest extends TestCase
{
    use PreparaCampo;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararCampo();
        Carbon::setTestNow('2026-12-08 15:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function ler(string $caminho, array $consulta = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer {$this->token}", 'Accept' => 'application/json'])
            ->getJson($caminho.'?'.http_build_query($consulta + ['fazenda_id' => $this->fazenda]));
    }

    public function test_a_lista_de_animais_tem_so_os_campos_fechados_sem_nenhum_valor_e_traz_o_ultimo_peso(): void
    {
        [$a, $b, $c] = $this->bovinos(3, ['identificacao' => null]);
        Animal::where('id', $a)->update(['identificacao' => 'B-101', 'nome' => 'Mimosa', 'custo_aquisicao' => 4321.5]);
        $lote = $this->lote('Novilhas', [$a, $b]);
        $piquete = Piquete::create(['fazenda_id' => $this->fazenda, 'nome' => 'Sede'])->id;
        Piquete::create(['fazenda_id' => $this->fazenda, 'nome' => 'Vazio']);
        Animal::where('id', $a)->update(['piquete_id' => $piquete]);
        DB::table('animais')->where('id', $c)->update(['status' => 'vendido', 'data_saida' => $this->diaAtras(3)]);
        $this->pesar([$a => 301.5, $b => 288.25], $this->diaAtras(10), null, 'peso-antigo')->assertStatus(201);
        $this->pesar([$a => 330.75], $this->diaAtras(2), null, 'peso-novo')->assertStatus(201);

        foreach (['vaqueiro', 'gerente', 'dono'] as $quem) {
            $r = $this->como($quem)->ler('/api/campo/animais')->assertOk();

            $this->assertEqualsCanonicalizing(['animais', 'gerado_em', 'lotes', 'piquetes'], array_keys($r->json()));
            $this->assertCount(2, $r->json('animais'), 'só os ativos');
            foreach ($r->json('animais') as $animal) {
                $chaves = array_keys($animal);
                sort($chaves);
                $this->assertSame(['categoria', 'id', 'identificacao', 'lote', 'nome', 'piquete', 'raca', 'sexo', 'ultimo_peso'], $chaves, 'a lista fechada dos campos');
            }
            $this->assertDoesNotMatchRegularExpression('/custo|valor|preco|preço|4321/u', (string) $r->getContent(), 'nenhum valor em dinheiro');
        }

        $r = $this->como('vaqueiro')->ler('/api/campo/animais');
        $dela = collect($r->json('animais'))->firstWhere('id', $a);
        $this->assertSame(['B-101', 'Mimosa', ['id' => $lote, 'nome' => 'Novilhas'], ['id' => $piquete, 'nome' => 'Sede']], [$dela['identificacao'], $dela['nome'], $dela['lote'], $dela['piquete']]);
        $this->assertEquals(['peso' => 330.75, 'dia' => $this->diaAtras(2), 'media' => false], $dela['ultimo_peso']);
        $this->assertEquals(288.25, collect($r->json('animais'))->firstWhere('id', $b)['ultimo_peso']['peso']);
        $this->assertSame([['id' => $lote, 'nome' => 'Novilhas', 'animais' => 2]], $r->json('lotes'));
        $this->assertEqualsCanonicalizing(['Sede', 'Vazio'], array_column($r->json('piquetes'), 'nome'), 'os piquetes todos, também o sem animal');
        $this->assertNotEmpty($r->json('gerado_em'));
    }

    public function test_a_lista_de_animais_recusa_o_forasteiro_e_o_vaqueiro_de_outra_fazenda(): void
    {
        $outra = $this->outraFazendaDoTitular();
        $this->como('vaqueiro')->ler('/api/campo/animais', ['fazenda_id' => $outra])->assertStatus(422)->assertExactJson(['mensagem' => 'Fazenda não encontrada.', 'codigo' => 'fazenda_nao_encontrada']);
    }

    public function test_meus_envios_traz_so_os_da_conta_dos_ultimos_30_dias_do_mais_novo_ao_mais_antigo(): void
    {
        $this->como('vaqueiro')->contar('antigo', ['texto' => 'Cocho vazio'])->assertStatus(201);
        DB::table('envios_campo')->where('chave_idempotencia', 'antigo')->update(['created_at' => '2026-10-20 10:00:00']);
        Carbon::setTestNow('2026-12-08 15:00:00');
        $this->como('vaqueiro')->contar('ontem', ['texto' => 'Cerca caída'])->assertStatus(201);
        $this->como('vaqueiro')->contar('hoje', ['texto' => 'Bomba parou'])->assertStatus(201);
        $this->como('gerente')->contar('do-gerente', ['texto' => 'Do gerente'])->assertStatus(201);
        DB::table('envios_campo')->where('chave_idempotencia', 'ontem')->update(['created_at' => '2026-12-07 10:00:00']);

        $r = $this->como('vaqueiro')->ler('/api/campo/envios')->assertOk();

        $this->assertSame(['Bomba parou', 'Cerca caída'], array_column($r->json('envios'), 'texto'));
        $this->assertSame(['a_validar', 'a_validar'], array_column($r->json('envios'), 'situacao'));
        $this->assertSame([], $this->como('vaqueiro')->ler('/api/campo/envios')->json('envios.0.fotos'));
    }

    public function test_a_validacao_lista_a_validar_e_resolvidos_e_so_quem_opera_a_le(): void
    {
        $this->como('vaqueiro')->contar('um', ['texto' => 'Primeira'])->assertStatus(201);
        $this->como('vaqueiro')->contar('dois', ['texto' => 'Segunda'])->assertStatus(201);
        $this->como('vaqueiro')->contar('tres', ['texto' => 'Terceira'])->assertStatus(201);
        $this->como('gerente')->validar($this->envioAberto('dois'), 'relato')->assertOk();

        $abertos = $this->como('dono')->ler('/api/validar', ['pilula' => 'a_validar'])->assertOk();
        $this->assertEqualsCanonicalizing(['Primeira', 'Terceira'], array_column($abertos->json('envios'), 'texto'));
        $resolvidos = $this->como('gerente')->ler('/api/validar', ['pilula' => 'resolvidos'])->assertOk();
        $this->assertSame(['Segunda'], array_column($resolvidos->json('envios'), 'texto'));
        $this->assertSame('relato', $resolvidos->json('envios.0.situacao'));
        $this->assertSame('Beto Lima', $resolvidos->json('envios.0.resolvido.por.nome'));

        $um = $this->como('dono')->ler('/api/validar/'.$this->envioAberto('um'))->assertOk();
        $this->assertSame('Primeira', $um->json('envio.texto'));
        $this->assertSame('José Pereira', $um->json('envio.usuario.nome'));

        foreach (['/api/validar', '/api/validar/'.$this->envioAberto('um')] as $caminho) {
            $this->como('vaqueiro')->ler($caminho)->assertStatus(422)->assertExactJson(['mensagem' => 'Fazenda não encontrada.', 'codigo' => 'fazenda_nao_encontrada']);
        }
        $this->como('dono')->ler('/api/validar/999999')->assertStatus(422)->assertJsonPath('mensagem', 'Envio não encontrado.');
    }

    public function test_o_painel_traz_a_contagem_a_validar_e_some_quando_zera(): void
    {
        $this->como('dono')->ler('/api/painel')->assertOk();
        $this->assertNotContains('envios_a_validar', array_column($this->ler('/api/painel')->json('avisos'), 'tipo'));

        $this->como('vaqueiro')->contar('p1')->assertStatus(201);
        $this->como('vaqueiro')->contar('p2')->assertStatus(201);
        $this->como('gerente')->contar('p3')->assertStatus(201);
        $aviso = collect($this->como('dono')->ler('/api/painel')->json('avisos'))->firstWhere('tipo', 'envios_a_validar');
        $this->assertSame(3, $aviso['quantidade']);

        $this->como('dono')->validar($this->envioAberto('p1'), 'descartar', ['motivo' => 'Já consertada'])->assertOk();
        $aviso = collect($this->como('dono')->ler('/api/painel')->json('avisos'))->firstWhere('tipo', 'envios_a_validar');
        $this->assertSame(2, $aviso['quantidade']);
    }
}
