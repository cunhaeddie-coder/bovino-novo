<?php

namespace Tests\Feature\VerticalCampo;

use App\Services\Campo\LigacaoDoEnvio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalCampo\Concerns\PreparaCampo;
use Tests\TestCase;

/**
 * Pacote 7 (E4-A7.10, LVQ10, FVL1): o que o fato lançado ou validado diz do envio que o originou. `do_campo` (o "a partir do relato de" e a
 * linha da confirmação do desfazer) e `validada_por` nas leituras da pesagem, da saúde, do nascimento, da morte e da ficha; a morte separada
 * do sumiço no envio lançado. Só nomes, nunca e-mail, e só da fazenda da leitura (INV-029).
 */
class LigacaoDoEnvioTest extends TestCase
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

    private function ler(string $caminho, ?int $fazenda = null)
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer {$this->token}", 'Accept' => 'application/json'])
            ->getJson($caminho.(str_contains($caminho, '?') ? '&' : '?').'fazenda_id='.($fazenda ?? $this->fazenda));
    }

    private function lancar(string $rota, array $corpo)
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer {$this->token}", 'Accept' => 'application/json'])
            ->postJson($rota, $corpo + ['fazenda_id' => $this->fazenda]);
    }

    public function test_a_pesagem_validada_traz_registrada_por_validada_por_e_a_linha_do_desfazer_na_sessao_e_nos_pesos(): void
    {
        [$a, $b] = $this->bovinos(2);
        $this->como('vaqueiro')->enviarPesagem([$a => 312.5, $b => 480], 'lig-pes')->assertStatus(201);
        $envio = $this->envioAberto('lig-pes');
        $this->como('gerente')->validar($envio, 'validar')->assertOk();
        $sessao = (int) DB::table('sessoes_pesagem')->value('id');
        // Uma pesagem comum do dono, sem envio: sem a marca.
        $this->como('dono')->pesar([$a => 330], $this->diaAtras(0), null, 'comum')->assertStatus(201);
        $comum = (int) DB::table('sessoes_pesagem')->where('chave_idempotencia', 'comum')->value('id');

        $aberta = $this->como('dono')->ler("/api/pesagens/{$sessao}")->assertOk();
        $aberta->assertJsonPath('sessao.registrado_por', 'José Pereira')->assertJsonPath('sessao.validada_por', 'Beto Lima');
        $aberta->assertJsonPath('sessao.do_campo.envio_id', $envio)->assertJsonPath('sessao.do_campo.relato_de', 'José Pereira');
        $aberta->assertJsonPath('sessao.do_campo.linha_do_desfazer', 'A pesagem de José Pereira volta para A validar.');

        $lista = collect($this->como('dono')->ler('/api/pesagens')->assertOk()->json('sessoes'))->keyBy('id');
        $this->assertSame('Beto Lima', $lista[$sessao]['validada_por']);
        $this->assertSame('A pesagem de José Pereira volta para A validar.', $lista[$sessao]['do_campo']['linha_do_desfazer']);
        $this->assertNull($lista[$comum]['validada_por']);
        $this->assertNull($lista[$comum]['do_campo']);

        $ficha = $this->como('dono')->ler("/api/animais/{$a}")->assertOk();
        $pesos = collect($ficha->json('pesos'));
        $doCampo = $pesos->firstWhere('sessao_pesagem_id', $sessao);
        $this->assertSame(['José Pereira', 'Beto Lima'], [$doCampo['registrada_por'], $doCampo['validada_por']]);
        $this->assertSame($envio, $doCampo['do_campo']['envio_id']);
        $dono = $pesos->firstWhere('sessao_pesagem_id', $comum);
        $this->assertSame([null, null, null], [$dono['registrada_por'], $dono['validada_por'], $dono['do_campo']]);
        $this->assertStringNotContainsString('jose@fazenda.com', (string) $ficha->getContent());
    }

    public function test_o_fato_lancado_traz_do_campo_na_ficha_e_na_lista_de_saude_e_outra_fazenda_nao_ve(): void
    {
        $vaca = $this->bovino(['sexo' => 'femea', 'categoria' => 'vaca']);
        [$b, $c] = $this->bovinos(2);
        $insumo = $this->comprarVacina();
        $this->como('vaqueiro')->contar('l-saude', ['alvo_tipo' => 'animal', 'alvo_id' => $b])->assertStatus(201);
        $this->como('vaqueiro')->contar('l-parto', ['alvo_tipo' => 'animal', 'alvo_id' => $vaca->id])->assertStatus(201);
        $this->como('vaqueiro')->contar('l-morte', ['alvo_tipo' => 'animal', 'alvo_id' => $c])->assertStatus(201);
        $this->como('gerente');
        $this->lancar('/api/eventos-saude', ['animal_ids' => [$b], 'insumo_id' => $insumo, 'quantidade' => 1, 'descricao' => 'Vacina', 'data_aplicacao' => $this->diaAtras(0).' 10:00:00', 'chave_idempotencia' => 'f-saude', 'envio_id' => $this->envioAberto('l-saude')])->assertStatus(201);
        $this->lancar('/api/nascimentos', ['modo' => 'um_a_um', 'data' => $this->diaAtras(0), 'chave_idempotencia' => 'f-parto', 'envio_id' => $this->envioAberto('l-parto'), 'filhotes' => [['mae_id' => $vaca->id, 'sexo' => 'femea']]])->assertStatus(201);
        $this->lancar('/api/mortes', ['tipo' => 'sumico', 'causa' => 'roubado', 'animal_ids' => [$c], 'data' => $this->diaAtras(0), 'chave_idempotencia' => 'f-morte', 'envio_id' => $this->envioAberto('l-morte')])->assertStatus(201);
        // Um evento de saúde comum, sem envio.
        $this->como('dono')->lancar('/api/eventos-saude', ['animal_ids' => [$b], 'insumo_id' => $insumo, 'quantidade' => 1, 'descricao' => 'Outra', 'data_aplicacao' => $this->diaAtras(0).' 11:00:00', 'chave_idempotencia' => 'f-comum'])->assertStatus(201);

        $linha = 'A ocorrência de José Pereira volta para A validar.';
        $eventos = collect($this->ler('/api/eventos-saude')->assertOk()->json('eventos'));
        $doEnvio = $eventos->firstWhere('descricao', 'Vacina');
        $this->assertSame([$this->envioAberto('l-saude'), 'José Pereira', 'Beto Lima', $linha], [$doEnvio['do_campo']['envio_id'], $doEnvio['do_campo']['relato_de'], $doEnvio['do_campo']['registrado_por'], $doEnvio['do_campo']['linha_do_desfazer']]);
        $this->assertNull($eventos->firstWhere('descricao', 'Outra')['do_campo']);

        $fichaB = collect($this->ler("/api/animais/{$b}")->assertOk()->json('historico'));
        $this->assertSame($linha, $fichaB->firstWhere('descricao', 'Vacina')['do_campo']['linha_do_desfazer'] ?? null, 'a ficha traz o do envio');
        $this->assertContains(null, $fichaB->where('tipo', 'saude')->pluck('do_campo')->all(), 'e o comum sem a marca');
        $partoDaVaca = collect($this->ler("/api/animais/{$vaca->id}")->assertOk()->json('historico'))->firstWhere('tipo', 'parto');
        $this->assertSame(['José Pereira', $linha, '2026-12-07'], [$partoDaVaca['do_campo']['relato_de'], $partoDaVaca['do_campo']['linha_do_desfazer'], $partoDaVaca['do_campo']['dia']]);
        $saiu = collect($this->ler("/api/animais/{$c}")->assertOk()->json('historico'))->firstWhere('tipo', 'sumiu');
        $this->assertSame('José Pereira', $saiu['do_campo']['relato_de']);

        // Outra fazenda do mesmo dono: nada do campo, nem pela leitura nem pela ligação direta (INV-029).
        $outra = $this->outraFazendaDoTitular();
        $this->assertSame([], $this->como('dono')->ler('/api/eventos-saude', $outra)->assertOk()->json('eventos'));
        $this->assertSame([], LigacaoDoEnvio::dos($outra, 'evento_saude', DB::table('eventos_saude')->pluck('id')));
        $this->assertSame([], LigacaoDoEnvio::dos($outra, 'morte', DB::table('mortes')->pluck('id')));
    }

    public function test_o_envio_lancado_diz_se_a_saida_foi_morte_ou_sumico(): void
    {
        [$a, $b] = $this->bovinos(2);
        $this->como('vaqueiro')->contar('s-morte', ['alvo_tipo' => 'animal', 'alvo_id' => $a])->assertStatus(201);
        $this->como('vaqueiro')->contar('s-sumico', ['alvo_tipo' => 'animal', 'alvo_id' => $b])->assertStatus(201);
        $this->como('vaqueiro')->contar('s-outro')->assertStatus(201);
        $this->como('dono');
        $this->lancar('/api/mortes', ['tipo' => 'morte', 'causa' => 'doença', 'animal_ids' => [$a], 'data' => $this->diaAtras(0), 'chave_idempotencia' => 'm1', 'envio_id' => $this->envioAberto('s-morte')])->assertStatus(201);
        $this->lancar('/api/mortes', ['tipo' => 'sumico', 'causa' => 'desaparecido', 'animal_ids' => [$b], 'data' => $this->diaAtras(0), 'chave_idempotencia' => 'm2', 'envio_id' => $this->envioAberto('s-sumico')])->assertStatus(201);
        $this->como('dono')->validar($this->envioAberto('s-outro'), 'relato')->assertOk();

        $resolvidos = collect($this->ler('/api/validar?pilula=resolvidos')->assertOk()->json('envios'))->keyBy('id');
        $this->assertSame('morte', $resolvidos[$this->envioAberto('s-morte')]['fato']['saida']);
        $this->assertSame('sumico', $resolvidos[$this->envioAberto('s-sumico')]['fato']['saida']);
        $this->assertSame('relato', $resolvidos[$this->envioAberto('s-outro')]['situacao']);
        $this->assertNull($resolvidos[$this->envioAberto('s-outro')]['fato']);

        $um = $this->ler('/api/validar/'.$this->envioAberto('s-sumico'))->assertOk();
        $um->assertJsonPath('envio.fato.tipo', 'morte')->assertJsonPath('envio.fato.saida', 'sumico');
        $meus = collect($this->como('vaqueiro')->ler('/api/campo/envios')->assertOk()->json('envios'))->keyBy('id');
        $this->assertSame('sumico', $meus[$this->envioAberto('s-sumico')]['fato']['saida']);
        $this->assertSame('morte', $meus[$this->envioAberto('s-morte')]['fato']['saida']);
    }
}
