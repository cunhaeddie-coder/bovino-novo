<?php

namespace Tests\Feature\VerticalCampo;

use App\Models\Fazenda;
use App\Models\Lote;
use App\Models\Papel;
use App\Models\Piquete;
use App\Models\Usuario;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalCampo\Concerns\PreparaCampo;
use Tests\TestCase;

/**
 * Pacote 7 (E4-A7.02, DE16, LVQ5, LVQ6, VC5): o envio do campo. A chave do aparelho, o reenvio que vale um só, a mesma chave com outro
 * conteúdo, o alvo da fazenda, o animal vendido depois, o dia, o vaqueiro tirado da equipe e a pesagem direta do dono e do gerente.
 */
class EnvioDoCampoTest extends TestCase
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

    public function test_a_ocorrencia_do_vaqueiro_nasce_a_validar_com_o_evento_e_o_autor(): void
    {
        [$a] = $this->bovinos(1);

        $resposta = $this->como('vaqueiro')->contar('11111111-aaaa-4000-8000-000000000001', ['alvo_tipo' => 'animal', 'alvo_id' => $a, 'texto' => 'Mancando da pata de trás']);

        $resposta->assertStatus(201)->assertJsonPath('reenvio_detectado', false)->assertJsonPath('envio.situacao', 'a_validar')->assertJsonPath('envio.tipo', 'ocorrencia');
        $envio = DB::table('envios_campo')->sole();
        $this->assertSame([$this->fazenda, $this->vaqueiroId, 'a_validar', 1, 'animal', $a, 'Mancando da pata de trás'], [(int) $envio->fazenda_id, (int) $envio->usuario_id, $envio->situacao, (int) $envio->rodada, $envio->alvo_tipo, (int) $envio->alvo_id, $envio->texto]);
        $this->assertSame('2026-12-07', substr((string) $envio->dia, 0, 10));
        $this->assertSame('2026-12-07 17:05:00', substr((string) $envio->terminado_em, 0, 19));

        $evento = DB::table('eventos_dominio')->where('tipo', 'envio_recebido')->sole();
        $this->assertSame($this->vaqueiroId, (int) $evento->usuario_id);
        $this->assertSame('11111111-aaaa-4000-8000-000000000001:evento', $evento->chave_idempotencia);
    }

    public function test_o_reenvio_vale_um_so_e_a_resposta_diz_ja_recebido(): void
    {
        $this->como('vaqueiro')->contar('chave-reenvio', [], [$this->foto('a.jpg')])->assertStatus(201);
        $antes = $this->retratoDoCampo();

        $this->como('vaqueiro')->contar('chave-reenvio', [], [$this->foto('a.jpg')])->assertStatus(200)->assertJsonPath('reenvio_detectado', true);

        $this->assertSame($antes, $this->retratoDoCampo(), 'o reenvio não grava nada de novo, nem foto');
        $this->assertSame(1, DB::table('envio_fotos')->count());
    }

    public function test_a_mesma_chave_com_outro_conteudo_recusa_sem_efeito(): void
    {
        $this->como('vaqueiro')->contar('chave-igual', ['texto' => 'Cocho vazio'])->assertStatus(201);
        $antes = $this->retratoDoCampo();

        $this->como('vaqueiro')->contar('chave-igual', ['texto' => 'Cerca caída'])
            ->assertStatus(422)->assertJsonPath('mensagem', 'A chave de reenvio já pertence a outro envio: nenhum efeito aplicado.');

        $this->assertSame($antes, $this->retratoDoCampo());
        $this->assertSame('Cocho vazio', DB::table('envios_campo')->sole()->texto);
    }

    // LVQ5 (cada um só vê o seu; revisão do PR #140): a chave e o conteúdo iguais, mas de outra pessoa da mesma fazenda, não devolvem
    // o envio dela nem gravam a foto nele.
    public function test_a_chave_de_um_envio_de_outra_pessoa_recusa_sem_devolver_o_envio(): void
    {
        $this->como('vaqueiro')->contar('chave-do-jose', ['texto' => 'Cocho vazio'])->assertStatus(201);
        $antes = $this->retratoDoCampo();

        $resposta = $this->como('gerente')->contar('chave-do-jose', ['texto' => 'Cocho vazio'], [$this->foto('b.jpg')]);

        $resposta->assertStatus(422)->assertJsonPath('mensagem', 'A chave de reenvio já pertence a outro envio: nenhum efeito aplicado.')
            ->assertJsonMissingPath('envio');
        $this->assertSame($antes, $this->retratoDoCampo());
        $this->assertSame(0, DB::table('envio_fotos')->count());
        $this->assertSame($this->vaqueiroId, (int) DB::table('envios_campo')->sole()->usuario_id);
    }

    public function test_a_chave_e_por_fazenda_e_a_mesma_chave_em_outra_fazenda_nao_e_reenvio(): void
    {
        $outra = $this->outraFazendaDoTitular();
        Papel::create(['usuario_id' => $this->vaqueiroId, 'fazenda_id' => $outra, 'papel' => 'vaqueiro']);

        $this->como('vaqueiro')->contar('chave-viajante')->assertStatus(201);
        $this->como('vaqueiro')->contar('chave-viajante', ['fazenda_id' => $outra])->assertStatus(201)->assertJsonPath('reenvio_detectado', false);

        $this->assertSame(2, DB::table('envios_campo')->count());
    }

    public function test_o_alvo_e_da_fazenda_em_qualquer_situacao_e_o_de_outra_fazenda_recusa(): void
    {
        [$a] = $this->bovinos(1);
        $lote = $this->lote('Novilhas', [$a]);
        $piquete = Piquete::create(['fazenda_id' => $this->fazenda, 'nome' => 'Sede'])->id;
        $outra = Fazenda::create(['nome' => 'Fazenda Alheia', 'titular_id' => $this->titularId])->id;
        $alheio = DB::table('animais')->insertGetId(['fazenda_id' => $outra, 'custo_aquisicao' => 1, 'status' => 'ativo', 'created_at' => now(), 'updated_at' => now()]);
        $loteAlheio = Lote::create(['fazenda_id' => $outra, 'nome' => 'Alheio'])->id;
        $piqueteAlheio = Piquete::create(['fazenda_id' => $outra, 'nome' => 'Alheio'])->id;

        // O animal vendido depois da ocorrência ainda recebe o envio.
        DB::table('animais')->where('id', $a)->update(['status' => 'vendido', 'data_saida' => $this->diaAtras(0)]);
        foreach ([['animal', $a], ['lote', $lote], ['piquete', $piquete], ['outro', null]] as $i => [$tipo, $id]) {
            $this->como('vaqueiro')->contar("alvo-{$i}", ['alvo_tipo' => $tipo, 'alvo_id' => $id])->assertStatus(201);
        }
        $this->assertSame(4, DB::table('envios_campo')->count());

        $antes = $this->retratoDoCampo();
        foreach ([['animal', $alheio], ['lote', $loteAlheio], ['piquete', $piqueteAlheio], ['animal', 999999]] as $i => [$tipo, $id]) {
            $r = $this->como('vaqueiro')->contar("alheio-{$i}", ['alvo_tipo' => $tipo, 'alvo_id' => $id]);
            $r->assertStatus(422);
            $this->assertMatchesRegularExpression('/não encontrad/u', (string) $r->json('mensagem'));
        }
        $this->assertSame($antes, $this->retratoDoCampo());
    }

    public function test_as_frases_da_forma_do_envio(): void
    {
        $casos = [
            'sem alvo' => [['alvo_tipo' => 'planeta'], 'Escolha sobre o quê: um animal, um lote, um piquete ou outra coisa.'],
            'animal sem id' => [['alvo_tipo' => 'animal', 'alvo_id' => null], 'Escolha sobre o quê: um animal, um lote, um piquete ou outra coisa.'],
            'sem texto' => [['texto' => '   '], 'Escreva o que você viu.'],
            'texto longo' => [['texto' => str_repeat('a', 501)], 'O texto tem até 500 letras.'],
            'dia futuro' => [['dia' => $this->diaAtras(-1)], 'A data não pode ser depois de hoje.'],
        ];
        $antes = $this->retratoDoCampo();
        foreach ($casos as $nome => [$troca, $frase]) {
            $this->como('vaqueiro')->contar("forma-{$nome}", $troca)->assertStatus(422)->assertJsonPath('mensagem', $frase);
        }
        $this->assertSame($antes, $this->retratoDoCampo());

        $quatro = [$this->foto('1.jpg'), $this->foto('2.jpg'), $this->foto('3.jpg'), $this->foto('4.jpg')];
        $this->como('vaqueiro')->contar('fotos-demais', [], $quatro)->assertStatus(422)->assertJsonPath('mensagem', 'São no máximo 3 fotos.');
        $this->como('vaqueiro')->contar('foto-grande', [], [$this->foto('grande.jpg', 2049)])->assertStatus(422)->assertJsonPath('mensagem', 'Cada foto tem até 2 MB.');
        $this->assertSame($antes, $this->retratoDoCampo());
    }

    public function test_a_pesagem_do_vaqueiro_guarda_os_pesos_e_nao_cria_sessao_nem_pesagem(): void
    {
        [$a, $b, $c] = $this->bovinos(3);
        $antes = $this->retratoDaPesagem();

        $this->como('vaqueiro')->enviarPesagem([$a => 312.5, $b => 287.25, $c => 341], 'pesagem-1')
            ->assertStatus(201)->assertJsonPath('envio.tipo', 'pesagem')->assertJsonPath('envio.situacao', 'a_validar');

        $depois = $this->retratoDaPesagem();
        $this->assertSame($antes['pesagens'], $depois['pesagens'], 'nenhuma pesagem antes da validação');
        $this->assertSame($antes['sessoes_pesagem'], $depois['sessoes_pesagem']);
        $conteudo = json_decode((string) DB::table('envios_campo')->sole()->conteudo, true);
        $this->assertSame([[$a, 312.5], [$b, 287.25], [$c, 341.0]], array_map(fn ($p) => [$p['animal_id'], (float) $p['peso']], $conteudo['pesagens']));
    }

    public function test_a_pesagem_e_conferida_na_forma_como_no_curral(): void
    {
        [$a, $b] = $this->bovinos(2);
        $outra = Fazenda::create(['nome' => 'Fazenda Alheia', 'titular_id' => $this->titularId])->id;
        $alheio = DB::table('animais')->insertGetId(['fazenda_id' => $outra, 'custo_aquisicao' => 1, 'status' => 'ativo', 'created_at' => now(), 'updated_at' => now()]);
        $antes = $this->retratoDoCampo();

        $this->como('vaqueiro')->enviarPesagem([$a => 0], 'peso-zero')->assertStatus(422)->assertJsonPath('mensagem', 'O peso tem de ser maior que zero e no máximo 2.000 kg.');
        $this->como('vaqueiro')->enviarPesagem([$a => 2000.5], 'peso-alto')->assertStatus(422)->assertJsonPath('mensagem', 'O peso tem de ser maior que zero e no máximo 2.000 kg.');
        $this->como('vaqueiro')->enviarPesagem([], 'sem-pesos')->assertStatus(422)->assertJsonPath('mensagem', 'Pese ao menos um animal antes de terminar.');
        $this->como('vaqueiro')->enviarPesagem([$a => 300, $alheio => 310], 'com-alheio')->assertStatus(422);
        $repetido = $this->como('vaqueiro')->auth()->postJson('/api/campo/envios', [
            'fazenda_id' => $this->fazenda, 'tipo' => 'pesagem', 'chave_idempotencia' => 'repetido', 'dia' => $this->diaAtras(1),
            'pesagens' => [['animal_id' => $a, 'peso' => 300], ['animal_id' => $a, 'peso' => 310], ['animal_id' => $b, 'peso' => 320]],
        ]);
        $repetido->assertStatus(422);
        $this->assertMatchesRegularExpression('/aparece duas vezes/u', (string) $repetido->json('mensagem'));

        $this->assertSame($antes, $this->retratoDoCampo());
    }

    public function test_a_ocorrencia_do_dono_e_do_gerente_tambem_entra_em_a_validar(): void
    {
        $this->como('dono')->contar('do-dono')->assertStatus(201)->assertJsonPath('envio.situacao', 'a_validar');
        $this->como('gerente')->contar('do-gerente')->assertStatus(201)->assertJsonPath('envio.situacao', 'a_validar');

        $this->assertEqualsCanonicalizing([$this->usuarioId, $this->gerenteId], DB::table('envios_campo')->pluck('usuario_id')->map(fn ($i) => (int) $i)->all());
    }

    public function test_a_pesagem_do_dono_e_do_gerente_vai_direto_para_as_pesagens_com_a_hora_do_aparelho(): void
    {
        [$a, $b] = $this->bovinos(2);

        $this->como('gerente')->pesar([$a => 301.5, $b => 322.25], $this->diaAtras(1), null, 'direta-1', ['terminado_em' => $this->diaAtras(1).' 07:15:00'])->assertStatus(201);

        $this->assertSame(1, DB::table('sessoes_pesagem')->count());
        $this->assertSame(0, DB::table('envios_campo')->count(), 'a pesagem de quem opera não passa pela validação');
        $this->assertSame($this->diaAtras(1).' 07:15:00', substr((string) DB::table('pesagens')->where('animal_id', $a)->value('data_pesagem'), 0, 19));
        $this->assertNull(DB::table('sessoes_pesagem')->value('validado_por'));

        // O reenvio da mesma chave do aparelho vale uma só.
        $this->como('gerente')->pesar([$a => 301.5, $b => 322.25], $this->diaAtras(1), null, 'direta-1', ['terminado_em' => $this->diaAtras(1).' 07:15:00'])->assertStatus(200)->assertJsonPath('reenvio_detectado', true);
        $this->assertSame(1, DB::table('sessoes_pesagem')->count());
    }

    public function test_o_terminado_em_depois_do_agora_ou_de_outro_dia_recusa_na_pesagem_direta(): void
    {
        [$a] = $this->bovinos(1);
        $antes = $this->retratoDaPesagem();

        $this->como('dono')->pesar([$a => 301.5], $this->diaAtras(1), null, 'hora-futura', ['terminado_em' => '2026-12-08 16:30:00'])->assertStatus(422);
        $this->como('dono')->pesar([$a => 301.5], $this->diaAtras(1), null, 'hora-outro-dia', ['terminado_em' => $this->diaAtras(2).' 07:15:00'])->assertStatus(422);

        $this->assertSame($antes, $this->retratoDaPesagem());
    }

    /** VC5 = A: quem saiu da equipe recebe a recusa uniforme, sem efeito, no envio que estava guardado no celular. */
    public function test_o_envio_do_vaqueiro_tirado_da_equipe_recebe_a_recusa_uniforme(): void
    {
        [$a] = $this->bovinos(1);
        $this->como('vaqueiro')->contar('antes-de-sair')->assertStatus(201);
        DB::table('papeis')->where('usuario_id', $this->vaqueiroId)->update(['ativo' => null, 'encerrado_em' => now(), 'motivo_encerramento' => 'tirado']);
        $antes = $this->retratoDoCampo();

        foreach ([$this->como('vaqueiro')->contar('depois-de-sair'), $this->como('vaqueiro')->enviarPesagem([$a => 300], 'pesagem-depois')] as $resposta) {
            $resposta->assertStatus(422)->assertExactJson(['mensagem' => 'Fazenda não encontrada.', 'codigo' => 'fazenda_nao_encontrada']);
        }
        $this->assertSame($antes, $this->retratoDoCampo());
    }

    public function test_o_forasteiro_e_o_motorista_recebem_a_recusa_uniforme(): void
    {
        $forasteiro = app(AuthService::class)->registrar('Fora Silva', 'fora@fazenda.com', null, 'senha123');
        $this->token = Usuario::findOrFail($forasteiro->id)->createToken('t')->plainTextToken;
        $antes = $this->retratoDoCampo();

        $this->contar('forasteiro')->assertStatus(422)->assertJsonPath('codigo', 'fazenda_nao_encontrada');
        $this->assertSame($antes, $this->retratoDoCampo());
    }
}
