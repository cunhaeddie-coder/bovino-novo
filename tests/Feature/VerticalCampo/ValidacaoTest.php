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
 * Pacote 7 (E4-A7.02, DE16, DE17, LVQ7 a LVQ9): a validação do que a tela de campo manda. A pesagem validada (com "Tirar esta"), o
 * "Lançar como…" (saúde, nascimento, morte e sumiço), o relato por alvo, o juntar e o descartar. Pesos diferentes entre si (R3).
 */
class ValidacaoTest extends TestCase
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

    // ---- a pesagem ----------------------------------------------------------------------------

    public function test_validar_a_pesagem_cria_a_sessao_com_quem_pesou_quem_validou_e_a_hora_do_aparelho(): void
    {
        [$a, $b, $c] = $this->bovinos(3);
        $lote = $this->lote('Garrotes pesados', [$a, $b, $c]);
        $this->como('vaqueiro')->enviarPesagem([$a => 312.5, $b => 287.25, $c => 341], 'pes-1', ['lote_id' => $lote])->assertStatus(201);
        $envio = $this->envioAberto('pes-1');

        $r = $this->como('dono')->validar($envio, 'validar')->assertOk();

        $sessao = DB::table('sessoes_pesagem')->sole();
        $this->assertSame([$this->vaqueiroId, $this->usuarioId, $this->diaAtras(1), 'curral', $lote, "envio-{$envio}:pesagem-1"], [(int) $sessao->usuario_id, (int) $sessao->validado_por, substr((string) $sessao->data, 0, 10), $sessao->modo, (int) $sessao->lote_id, $sessao->chave_idempotencia]);
        $pesos = DB::table('pesagens')->orderBy('animal_id')->get();
        $this->assertSame([312.5, 287.25, 341.0], $pesos->pluck('peso')->map(fn ($p) => (float) $p)->values()->all());
        $this->assertSame($this->diaAtras(1).' 07:15:00', substr((string) $pesos->first()->data_pesagem, 0, 19), 'a hora do aparelho, não a de quem validou (15:00)');

        $linha = DB::table('envios_campo')->find($envio);
        $this->assertSame(['validado', $this->usuarioId, 'sessao_pesagem', (int) $sessao->id], [$linha->situacao, (int) $linha->resolvido_por, $linha->fato_tipo, (int) $linha->fato_id]);
        $this->assertSame('envio-'.$envio.':validado-1:evento', DB::table('eventos_dominio')->where('tipo', 'envio_validado')->sole()->chave_idempotencia);
        $r->assertJsonPath('envio.situacao', 'validado')->assertJsonPath('envio.tirados', [])->assertJsonPath('sessao.id', (int) $sessao->id);
        $this->assertSame(3, DB::table('eventos_dominio')->where('tipo', 'pesagem_registrada')->count());
    }

    public function test_tirar_esta_deixa_o_peso_fora_e_diz_quais_foram_tirados(): void
    {
        [$a, $b, $c] = $this->bovinos(3);
        $this->como('vaqueiro')->enviarPesagem([$a => 312.5, $b => 480, $c => 341.25], 'pes-2')->assertStatus(201);
        $envio = $this->envioAberto('pes-2');

        $r = $this->como('gerente')->validar($envio, 'validar', ['tirar' => [$b]])->assertOk();

        $this->assertEqualsCanonicalizing([$a, $c], DB::table('pesagens')->pluck('animal_id')->map(fn ($i) => (int) $i)->all());
        $r->assertJsonPath('envio.tirados', [$b]);
        $this->assertSame($this->gerenteId, (int) DB::table('sessoes_pesagem')->value('validado_por'));
    }

    public function test_com_todos_os_pesos_tirados_recusa_com_a_frase_da_fvl1(): void
    {
        [$a, $b] = $this->bovinos(2);
        $this->como('vaqueiro')->enviarPesagem([$a => 312.5, $b => 290], 'pes-3')->assertStatus(201);
        $antes = $this->retratoDoCampo();

        $this->como('dono')->validar($this->envioAberto('pes-3'), 'validar', ['tirar' => [$a, $b]])
            ->assertStatus(422)->assertJsonPath('mensagem', 'Todos os pesos foram tirados. Para não validar nenhum, descarte a pesagem.');

        $this->assertSame($antes, $this->retratoDoCampo());
    }

    public function test_o_animal_que_nao_estava_no_rebanho_no_dia_recusa_com_a_frase_e_o_resto_entra_tirando_o_peso(): void
    {
        [$a] = $this->bovinos(1);
        $novo = $this->bovino(['data_entrada' => $this->diaAtras(0)]);
        $this->como('vaqueiro')->enviarPesagem([$a => 312.5, $novo->id => 150.75], 'pes-4')->assertStatus(201);
        $envio = $this->envioAberto('pes-4');
        $antes = $this->retratoDoCampo();

        $r = $this->como('dono')->validar($envio, 'validar')->assertStatus(422);
        $this->assertMatchesRegularExpression('/chegou à fazenda em .*A data não pode ser antes disso\. Tire este peso para validar o resto\.$/u', (string) $r->json('mensagem'));
        $this->assertSame($antes, $this->retratoDoCampo());

        $this->como('dono')->validar($envio, 'validar', ['tirar' => [$novo->id]])->assertOk();
        $this->assertSame([$a], DB::table('pesagens')->pluck('animal_id')->map(fn ($i) => (int) $i)->all());
    }

    public function test_o_lote_desfeito_entre_a_pesagem_e_a_validacao_entra_sem_lote(): void
    {
        [$a, $b] = $this->bovinos(2);
        $lote = $this->lote('Garrotes pesados', [$a, $b]);
        $this->como('vaqueiro')->enviarPesagem([$a => 312.5, $b => 290.25], 'pes-5', ['lote_id' => $lote])->assertStatus(201);
        $this->desfazerOLote($lote);

        $this->como('dono')->validar($this->envioAberto('pes-5'), 'validar')->assertOk();

        $this->assertNull(DB::table('sessoes_pesagem')->value('lote_id'));
        $this->assertSame(2, DB::table('pesagens')->count());
    }

    public function test_o_envio_ja_validado_por_outra_pessoa_recusa_e_a_frase_diz_quem_e_quando(): void
    {
        [$a] = $this->bovinos(1);
        $this->como('vaqueiro')->enviarPesagem([$a => 312.5], 'pes-6')->assertStatus(201);
        $envio = $this->envioAberto('pes-6');
        $this->como('dono')->validar($envio, 'validar')->assertOk();
        $antes = $this->retratoDoCampo();

        $this->como('gerente')->validar($envio, 'validar')->assertStatus(422)->assertJsonPath('mensagem', 'Este envio já foi validado por Bruno Costa em 08/12/2026.');
        $this->como('gerente')->validar($envio, 'descartar', ['motivo' => 'x'])->assertStatus(422)->assertJsonPath('mensagem', 'Este envio já foi validado por Bruno Costa em 08/12/2026.');

        $this->assertSame($antes, $this->retratoDoCampo());
    }

    public function test_o_vaqueiro_recebe_a_recusa_uniforme_em_toda_acao_de_validar(): void
    {
        $this->como('vaqueiro')->contar('v1')->assertStatus(201);
        $envio = $this->envioAberto('v1');
        $antes = $this->retratoDoCampo();

        $corpos = ['validar' => [], 'relato' => [], 'juntar' => ['destino_id' => $envio], 'descartar' => ['motivo' => 'x'], 'voltar' => []];
        foreach ($corpos as $acao => $corpo) {
            $this->como('vaqueiro')->validar($envio, $acao, $corpo)->assertStatus(422)->assertExactJson(['mensagem' => 'Fazenda não encontrada.', 'codigo' => 'fazenda_nao_encontrada']);
        }
        $this->assertSame($antes, $this->retratoDoCampo());
    }

    // ---- lançar como… ---------------------------------------------------------------------------

    public function test_lancar_como_evento_de_saude_liga_o_envio_ao_fato_e_o_autor_e_quem_lancou(): void
    {
        [$a, $b] = $this->bovinos(2);
        $lote = $this->lote('Novilhas', [$a, $b]);
        $insumo = $this->comprarVacina();
        $this->como('vaqueiro')->contar('saude-1', ['alvo_tipo' => 'lote', 'alvo_id' => $lote, 'texto' => 'Todas mancando'])->assertStatus(201);
        $envio = $this->envioAberto('saude-1');

        $this->como('dono')->auth()->postJson('/api/eventos-saude', [
            'fazenda_id' => $this->fazenda, 'animal_ids' => [$a, $b], 'insumo_id' => $insumo, 'quantidade' => 2, 'descricao' => 'Antibiótico',
            'data_aplicacao' => $this->diaAtras(0).' 10:00:00', 'chave_idempotencia' => 'saude-do-envio', 'envio_id' => $envio,
        ])->assertStatus(201);

        $linha = DB::table('envios_campo')->find($envio);
        $eventoId = (int) DB::table('eventos_saude')->value('id');
        $this->assertSame(['lancado', 'evento_saude', $eventoId, $this->usuarioId], [$linha->situacao, $linha->fato_tipo, (int) $linha->fato_id, (int) $linha->resolvido_por]);
        $this->assertSame($this->usuarioId, (int) DB::table('eventos_dominio')->where('tipo', 'evento_saude_registrado')->sole()->usuario_id, 'o autor do fato é quem lançou');
        $this->assertSame(1, DB::table('eventos_dominio')->where('tipo', 'envio_lancado')->count());
    }

    public function test_lancar_como_nascimento_e_como_morte_e_sumico(): void
    {
        $vaca = $this->bovino(['sexo' => 'femea', 'categoria' => 'vaca']);
        [$b, $c] = $this->bovinos(2);
        $this->como('vaqueiro')->contar('parto', ['alvo_tipo' => 'animal', 'alvo_id' => $vaca->id, 'texto' => 'Bezerro novo'])->assertStatus(201);
        $this->como('vaqueiro')->contar('morte', ['alvo_tipo' => 'animal', 'alvo_id' => $b, 'texto' => 'Encontrado morto'])->assertStatus(201);
        $this->como('vaqueiro')->contar('sumiu', ['alvo_tipo' => 'animal', 'alvo_id' => $c, 'texto' => 'Não aparece'])->assertStatus(201);

        $this->como('gerente')->auth()->postJson('/api/nascimentos', [
            'fazenda_id' => $this->fazenda, 'modo' => 'um_a_um', 'data' => $this->diaAtras(0), 'chave_idempotencia' => 'parto-do-envio', 'envio_id' => $this->envioAberto('parto'),
            'filhotes' => [['mae_id' => $vaca->id, 'sexo' => 'macho', 'peso_nascimento' => 31.5]],
        ])->assertStatus(201);
        $this->como('gerente')->auth()->postJson('/api/mortes', [
            'fazenda_id' => $this->fazenda, 'tipo' => 'morte', 'causa' => 'doença', 'animal_ids' => [$b], 'data' => $this->diaAtras(0), 'chave_idempotencia' => 'morte-do-envio', 'envio_id' => $this->envioAberto('morte'),
        ])->assertStatus(201);
        $this->como('gerente')->auth()->postJson('/api/mortes', [
            'fazenda_id' => $this->fazenda, 'tipo' => 'sumico', 'causa' => 'desaparecido', 'animal_ids' => [$c], 'data' => $this->diaAtras(0), 'chave_idempotencia' => 'sumico-do-envio', 'envio_id' => $this->envioAberto('sumiu'),
        ])->assertStatus(201);

        $fatos = DB::table('envios_campo')->orderBy('id')->get(['situacao', 'fato_tipo', 'fato_id', 'resolvido_por'])->map(fn ($e) => [$e->situacao, $e->fato_tipo, (int) $e->resolvido_por])->all();
        $this->assertSame([['lancado', 'nascimento', $this->gerenteId], ['lancado', 'morte', $this->gerenteId], ['lancado', 'morte', $this->gerenteId]], $fatos);
        $this->assertEquals(DB::table('nascimentos')->value('id'), DB::table('envios_campo')->where('fato_tipo', 'nascimento')->value('fato_id'));
    }

    public function test_o_envio_ja_resolvido_recusa_o_fato_inteiro_e_nunca_nasce_fato_sem_a_ligacao(): void
    {
        [$a] = $this->bovinos(1);
        $this->como('vaqueiro')->contar('resolvida', ['alvo_tipo' => 'animal', 'alvo_id' => $a])->assertStatus(201);
        $envio = $this->envioAberto('resolvida');
        $this->como('gerente')->validar($envio, 'descartar', ['motivo' => 'Já consertada'])->assertOk();
        $antes = $this->retratoDoCampo();

        $this->como('dono')->auth()->postJson('/api/mortes', [
            'fazenda_id' => $this->fazenda, 'tipo' => 'morte', 'causa' => 'doença', 'animal_ids' => [$a], 'data' => $this->diaAtras(0), 'chave_idempotencia' => 'morte-tarde', 'envio_id' => $envio,
        ])->assertStatus(422)->assertJsonPath('mensagem', 'Este envio já foi descartado por Beto Lima em 08/12/2026.');

        $this->assertSame($antes, $this->retratoDoCampo());
        $this->assertSame('ativo', Animal::find($a)->status);
    }

    public function test_o_envio_que_nao_existe_ou_e_de_pesagem_nao_serve_para_lancar(): void
    {
        [$a] = $this->bovinos(1);
        $this->como('vaqueiro')->enviarPesagem([$a => 300], 'so-pesagem')->assertStatus(201);
        $antes = $this->retratoDoCampo();

        foreach ([$this->envioAberto('so-pesagem'), 999999] as $envio) {
            $this->como('dono')->auth()->postJson('/api/mortes', [
                'fazenda_id' => $this->fazenda, 'tipo' => 'morte', 'causa' => 'doença', 'animal_ids' => [$a], 'data' => $this->diaAtras(0), 'chave_idempotencia' => "morte-{$envio}", 'envio_id' => $envio,
            ])->assertStatus(422)->assertJsonPath('mensagem', 'Envio não encontrado.');
        }
        $this->assertSame($antes, $this->retratoDoCampo());
    }

    // ---- relato, juntar e descartar -------------------------------------------------------------

    public function test_o_relato_vale_para_o_animal_o_lote_o_piquete_e_outra_coisa_e_aparece_onde_ele_e(): void
    {
        [$a, $b] = $this->bovinos(2);
        $lote = $this->lote('Novilhas', [$a, $b]);
        $piquete = Piquete::create(['fazenda_id' => $this->fazenda, 'nome' => 'Sede'])->id;
        $this->como('vaqueiro')->contar('r-animal', ['alvo_tipo' => 'animal', 'alvo_id' => $a, 'texto' => 'Mancando'])->assertStatus(201);
        $this->como('vaqueiro')->contar('r-lote', ['alvo_tipo' => 'lote', 'alvo_id' => $lote, 'texto' => 'Cocho vazio'])->assertStatus(201);
        $this->como('vaqueiro')->contar('r-piquete', ['alvo_tipo' => 'piquete', 'alvo_id' => $piquete, 'texto' => 'Cerca caída'])->assertStatus(201);
        $this->como('vaqueiro')->contar('r-outro', ['alvo_tipo' => 'outro', 'texto' => 'Bomba do poço parou'])->assertStatus(201);

        foreach (['r-animal', 'r-lote', 'r-piquete', 'r-outro'] as $chave) {
            $this->como('dono')->validar($this->envioAberto($chave), 'relato')->assertOk()->assertJsonPath('envio.situacao', 'relato');
        }
        $this->assertSame(4, DB::table('eventos_dominio')->where('tipo', 'envio_relato')->count());

        $ficha = $this->como('dono')->auth()->getJson("/api/animais/{$a}?fazenda_id={$this->fazenda}")->assertOk();
        $relato = collect($ficha->json('historico'))->firstWhere('tipo', 'relato');
        $this->assertSame(['Mancando', 'José Pereira', 'Bruno Costa'], [$relato['texto'], $relato['relato_de'], $relato['guardado_por']]);
        $this->assertNull(collect($this->como('dono')->auth()->getJson("/api/animais/{$b}?fazenda_id={$this->fazenda}")->json('historico'))->firstWhere('tipo', 'relato'), 'o relato do lote não vai para a ficha de cada animal');

        $doLote = collect($this->como('dono')->auth()->getJson("/api/lotes/{$lote}?fazenda_id={$this->fazenda}")->json('lote.historico'))->firstWhere('tipo', 'relato');
        $this->assertSame(['Cocho vazio', 'José Pereira'], [$doLote['texto'], $doLote['relato_de']]);
        $doPiquete = collect($this->como('dono')->auth()->getJson("/api/piquetes/{$piquete}?fazenda_id={$this->fazenda}")->json('piquete.historico'))->firstWhere('tipo', 'relato');
        $this->assertSame(['Cerca caída', 'José Pereira'], [$doPiquete['texto'], $doPiquete['relato_de']]);
    }

    public function test_juntar_aceita_uma_ocorrencia_da_fazenda_que_nao_seja_ela_mesma_nem_ja_juntada(): void
    {
        $this->como('vaqueiro')->contar('j1', ['texto' => 'Bezerro novo junto'])->assertStatus(201);
        $this->como('gerente')->contar('j2', ['texto' => 'Bezerro novo junto, igual'])->assertStatus(201);
        $this->como('vaqueiro')->contar('j3', ['texto' => 'Terceira'])->assertStatus(201);
        [$j1, $j2, $j3] = [$this->envioAberto('j1'), $this->envioAberto('j2'), $this->envioAberto('j3')];
        $antes = $this->retratoDoCampo();

        $this->como('dono')->validar($j1, 'juntar', ['destino_id' => $j1])->assertStatus(422)->assertJsonPath('mensagem', 'Uma ocorrência não se junta com ela mesma.');
        $this->como('dono')->validar($j1, 'juntar', ['destino_id' => 999999])->assertStatus(422)->assertJsonPath('mensagem', 'Escolha a ocorrência igual.');
        $this->assertSame($antes, $this->retratoDoCampo());

        $this->como('dono')->validar($j1, 'juntar', ['destino_id' => $j2])->assertOk()->assertJsonPath('envio.situacao', 'juntado')->assertJsonPath('envio.juntado_a_id', $j2);
        $this->assertSame(1, DB::table('eventos_dominio')->where('tipo', 'envio_juntado')->count());

        $this->como('dono')->validar($j3, 'juntar', ['destino_id' => $j1])->assertStatus(422)->assertJsonPath('mensagem', 'Esta ocorrência já foi juntada com outra.');
    }

    public function test_descartar_pede_o_motivo_de_ate_200_letras_e_o_vaqueiro_o_ve(): void
    {
        $this->como('vaqueiro')->contar('d1', ['texto' => 'Cerca caída'])->assertStatus(201);
        $envio = $this->envioAberto('d1');
        $antes = $this->retratoDoCampo();

        $this->como('dono')->validar($envio, 'descartar', ['motivo' => '  '])->assertStatus(422)->assertJsonPath('mensagem', 'Informe o motivo.');
        $this->como('dono')->validar($envio, 'descartar', ['motivo' => str_repeat('m', 201)])->assertStatus(422)->assertJsonPath('mensagem', 'O motivo tem até 200 letras.');
        $this->assertSame($antes, $this->retratoDoCampo());

        $this->como('dono')->validar($envio, 'descartar', ['motivo' => 'Já estava lançado'])->assertOk()->assertJsonPath('envio.situacao', 'descartado');
        $linha = DB::table('envios_campo')->find($envio);
        $this->assertSame(['Já estava lançado', $this->usuarioId], [$linha->motivo_descarte, (int) $linha->resolvido_por]);

        $meus = $this->como('vaqueiro')->auth()->getJson("/api/campo/envios?fazenda_id={$this->fazenda}")->assertOk();
        $this->assertSame(['descartado', 'Já estava lançado'], [$meus->json('envios.0.situacao'), $meus->json('envios.0.motivo_descarte')]);
    }

    public function test_a_acao_sobre_envio_que_nao_existe_tem_a_frase_do_envio_nao_encontrado(): void
    {
        $this->como('dono')->validar(999999, 'relato')->assertStatus(422)->assertJsonPath('mensagem', 'Envio não encontrado.');
    }
}
