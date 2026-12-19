<?php

namespace Tests\Feature\VerticalCampo;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalCampo\Concerns\PreparaCampo;
use Tests\TestCase;

/**
 * Pacote 7 (E4-A7.02, VC4 = A, LVQ9): a validação feita por engano volta para "A validar". O desfazer de cada fato vindo de um envio
 * devolve o envio (rodada + 1, evento `envio_reaberto`); relato, juntado e descartado voltam por "Voltar para A validar"; a nova
 * validação grava outra sessão, com a chave da nova rodada.
 */
class VoltaParaAValidarTest extends TestCase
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

    private function rodada(int $envio): int
    {
        return (int) DB::table('envios_campo')->where('id', $envio)->value('rodada');
    }

    public function test_desfazer_a_pesagem_validada_devolve_o_envio_e_a_nova_validacao_tem_outra_rodada(): void
    {
        [$a, $b, $c] = $this->bovinos(3);
        $this->como('vaqueiro')->enviarPesagem([$a => 312.5, $b => 480, $c => 341.25], 'volta-pes')->assertStatus(201);
        $envio = $this->envioAberto('volta-pes');
        $this->como('dono')->validar($envio, 'validar')->assertOk();
        $sessao = (int) DB::table('sessoes_pesagem')->value('id');

        $this->como('dono')->desfazerSessao($sessao, 'desfaz-1')->assertStatus(201);

        $linha = DB::table('envios_campo')->find($envio);
        $this->assertSame(['a_validar', 2, null, null, null], [$linha->situacao, (int) $linha->rodada, $linha->resolvido_por, $linha->fato_tipo, $linha->fato_id]);
        $this->assertSame(1, DB::table('eventos_dominio')->where('tipo', 'envio_reaberto')->count());
        $this->assertSame('fato_desfeito', json_decode((string) DB::table('eventos_dominio')->where('tipo', 'envio_reaberto')->value('payload'), true)['motivo']);

        $this->como('dono')->validar($envio, 'validar', ['tirar' => [$b]])->assertOk();
        $this->assertSame(2, DB::table('sessoes_pesagem')->count());
        $this->assertSame("envio-{$envio}:pesagem-2", DB::table('sessoes_pesagem')->orderByDesc('id')->value('chave_idempotencia'));
        $this->assertSame("envio-{$envio}:validado-2:evento", DB::table('eventos_dominio')->where('tipo', 'envio_validado')->orderByDesc('id')->value('chave_idempotencia'));
        $this->assertSame('validado', DB::table('envios_campo')->where('id', $envio)->value('situacao'));
    }

    public function test_desfazer_o_fato_lancado_de_cada_tipo_devolve_o_envio(): void
    {
        $vaca = $this->bovino(['sexo' => 'femea', 'categoria' => 'vaca']);
        [$b] = $this->bovinos(1);
        $insumo = $this->comprarVacina();
        $this->como('vaqueiro')->contar('v-saude', ['alvo_tipo' => 'animal', 'alvo_id' => $b])->assertStatus(201);
        $this->como('vaqueiro')->contar('v-parto', ['alvo_tipo' => 'animal', 'alvo_id' => $vaca->id])->assertStatus(201);
        $this->como('vaqueiro')->contar('v-morte', ['alvo_tipo' => 'animal', 'alvo_id' => $b])->assertStatus(201);
        $dono = fn () => $this->como('dono')->auth();

        $dono()->postJson('/api/eventos-saude', ['fazenda_id' => $this->fazenda, 'animal_ids' => [$b], 'insumo_id' => $insumo, 'quantidade' => 1, 'descricao' => 'Vacina', 'data_aplicacao' => $this->diaAtras(0).' 10:00:00', 'chave_idempotencia' => 'f-saude', 'envio_id' => $this->envioAberto('v-saude')])->assertStatus(201);
        $dono()->postJson('/api/nascimentos', ['fazenda_id' => $this->fazenda, 'modo' => 'um_a_um', 'data' => $this->diaAtras(0), 'chave_idempotencia' => 'f-parto', 'envio_id' => $this->envioAberto('v-parto'), 'filhotes' => [['mae_id' => $vaca->id, 'sexo' => 'femea']]])->assertStatus(201);
        $dono()->postJson('/api/mortes', ['fazenda_id' => $this->fazenda, 'tipo' => 'morte', 'causa' => 'doença', 'animal_ids' => [$b], 'data' => $this->diaAtras(0), 'chave_idempotencia' => 'f-morte', 'envio_id' => $this->envioAberto('v-morte')])->assertStatus(201);

        $dono()->postJson('/api/mortes/'.DB::table('mortes')->value('id').'/desfazer', ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'd-morte'])->assertStatus(201);
        $dono()->postJson('/api/nascimentos/'.DB::table('nascimentos')->value('id').'/desfazer', ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'd-parto'])->assertStatus(201);
        $dono()->postJson('/api/eventos-saude/'.DB::table('eventos_saude')->value('id').'/desfazer', ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'd-saude'])->assertStatus(201);

        foreach (['v-saude', 'v-parto', 'v-morte'] as $chave) {
            $linha = DB::table('envios_campo')->where('chave_idempotencia', $chave)->first();
            $this->assertSame(['a_validar', 2, null], [$linha->situacao, (int) $linha->rodada, $linha->fato_tipo], $chave);
        }
        $this->assertSame(3, DB::table('eventos_dominio')->where('tipo', 'envio_reaberto')->count());
    }

    public function test_voltar_para_a_validar_vale_para_relato_juntado_e_descartado_e_recusa_os_outros(): void
    {
        foreach (['b1', 'b2', 'b3', 'b4'] as $chave) {
            $this->como('vaqueiro')->contar($chave, ['texto' => "Texto {$chave}"])->assertStatus(201);
        }
        [$b1, $b2, $b3, $b4] = array_map(fn ($c) => $this->envioAberto($c), ['b1', 'b2', 'b3', 'b4']);
        $this->como('dono')->validar($b1, 'relato')->assertOk();
        $this->como('dono')->validar($b2, 'juntar', ['destino_id' => $b4])->assertOk();
        $this->como('dono')->validar($b3, 'descartar', ['motivo' => 'Por engano'])->assertOk();

        $this->como('dono')->validar($b4, 'voltar')->assertStatus(422)->assertJsonPath('mensagem', 'Este envio ainda espera validação.');
        foreach ([$b1, $b2, $b3] as $envio) {
            $r = $this->como('gerente')->validar($envio, 'voltar')->assertOk()->assertJsonPath('envio.situacao', 'a_validar');
            $this->assertSame(2, $this->rodada($envio));
            $linha = DB::table('envios_campo')->find($envio);
            $this->assertSame([null, null, null, null, null], [$linha->resolvido_por, $linha->resolvido_em, $linha->motivo_descarte, $linha->juntado_a_id, $linha->fato_tipo]);
            $r->assertJsonPath('envio.rodada', 2);
        }
        $this->assertSame(3, DB::table('eventos_dominio')->where('tipo', 'envio_reaberto')->count());

        // Depois da volta, o vaqueiro volta a ver "esperando validação".
        $meus = $this->como('vaqueiro')->auth()->getJson("/api/campo/envios?fazenda_id={$this->fazenda}")->assertOk();
        $this->assertSame(['a_validar'], array_values(array_unique(array_column($meus->json('envios'), 'situacao'))));
    }

    public function test_o_desfazer_de_pesagem_sem_envio_continua_como_antes(): void
    {
        [$a] = $this->bovinos(1);
        $this->como('dono')->pesar([$a => 300], $this->diaAtras(1), null, 'sem-envio')->assertStatus(201);
        $sessao = (int) DB::table('sessoes_pesagem')->value('id');

        $this->como('dono')->desfazerSessao($sessao, 'desfaz-sem-envio')->assertStatus(201);

        $this->assertSame(0, DB::table('eventos_dominio')->where('tipo', 'envio_reaberto')->count());
    }
}
