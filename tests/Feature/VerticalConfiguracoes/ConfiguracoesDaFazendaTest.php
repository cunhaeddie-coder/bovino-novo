<?php

namespace Tests\Feature\VerticalConfiguracoes;

use App\Models\Papel;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalConfiguracoes\Concerns\PreparaConfiguracoes;
use Tests\TestCase;

/**
 * DAp4 (etapa 2, itens 6 e 7): a parte da Pastagem das Configurações da
 * fazenda: unidade de área, capacidade e como cada categoria conta (P2 = a:
 * um número de 0 a 1, com até duas casas). Escritos antes do código (PG01).
 */
class ConfiguracoesDaFazendaTest extends TestCase
{
    use PreparaConfiguracoes;
    use RefreshDatabase;

    private function linha(?int $fazenda = null): ?object
    {
        return DB::table('configuracoes_fazenda')->where('fazenda_id', $fazenda ?? $this->fazenda)->first();
    }

    private function historico(?int $fazenda = null)
    {
        return DB::table('configuracao_fazenda_historico')->where('fazenda_id', $fazenda ?? $this->fazenda)->orderBy('id')->get();
    }

    private function eventos(string $tipo, ?int $fazenda = null): int
    {
        return DB::table('eventos_dominio')->where('tipo', $tipo)->where('fazenda_id', $fazenda ?? $this->fazenda)->count();
    }

    public function test_fazenda_nova_vem_tudo_em_branco_com_as_faltas(): void
    {
        $r = $this->ler();

        $r->assertOk();
        foreach (['unidade_area', 'unidade_area_nome', 'unidade_area_hectares', 'capacidade_estacao', 'conta_bezerro', 'conta_jovem'] as $campo) {
            $this->assertNull($r->json("pastagem.{$campo}"), $campo);
        }
        $this->assertSame([], $r->json('pastagem.meses_seca'), 'meses_seca sai sempre como lista');
        $this->assertSame([], $r->json('tipos_pastagem'));
        $this->assertSame(['unidade_area', 'capacidade', 'categorias'], $r->json('faltam'));
        $this->assertNull($this->linha(), 'ler não cria a linha: ela nasce na primeira gravação');
        $this->assertSame(0, $this->historico()->count());
    }

    public function test_cada_unidade_fixa_grava_a_escolha_sem_nome_nem_hectares(): void
    {
        foreach (['alqueire_paulista', 'alqueire_mineiro', 'hectare'] as $i => $unidade) {
            $this->salvar(['unidade_area' => $unidade], "un-{$i}")->assertOk();
            $linha = $this->linha();
            $this->assertSame($unidade, $linha->unidade_area);
            $this->assertNull($linha->unidade_area_nome);
            $this->assertNull($linha->unidade_area_hectares);
            $this->assertSame($unidade, $this->ler()->json('pastagem.unidade_area'));
        }

        $this->assertSame(1, DB::table('configuracoes_fazenda')->where('fazenda_id', $this->fazenda)->count());
        $this->assertSame(3, $this->historico()->count());
        $this->assertSame(3, $this->eventos('configuracao_fazenda_alterada'));
    }

    public function test_unidade_outra_grava_o_nome_e_os_hectares(): void
    {
        $this->salvar(['unidade_area' => 'outra', 'unidade_area_nome' => 'Tarefa baiana', 'unidade_area_hectares' => 0.4356], 'outra-1')->assertOk();

        $linha = $this->linha();
        $this->assertSame('outra', $linha->unidade_area);
        $this->assertSame('Tarefa baiana', $linha->unidade_area_nome);
        $this->assertEqualsWithDelta(0.4356, (float) $linha->unidade_area_hectares, 0.00001);

        $leitura = $this->ler();
        $this->assertSame('Tarefa baiana', $leitura->json('pastagem.unidade_area_nome'));
        $this->assertEqualsWithDelta(0.4356, (float) $leitura->json('pastagem.unidade_area_hectares'), 0.00001);
        $this->assertNotContains('unidade_area', $leitura->json('faltam'));
    }

    public function test_outra_sem_nome_ou_sem_hectares_e_recusada_sem_efeito(): void
    {
        $mensagem = 'Informe o nome da unidade e quantos hectares ela tem.';

        $this->salvar(['unidade_area' => 'outra', 'unidade_area_hectares' => 0.4356], 'o-1')->assertStatus(422)->assertJsonPath('mensagem', $mensagem);
        $this->salvar(['unidade_area' => 'outra', 'unidade_area_nome' => 'Tarefa baiana'], 'o-2')->assertStatus(422)->assertJsonPath('mensagem', $mensagem);
        $this->salvar(['unidade_area' => 'outra', 'unidade_area_nome' => '  ', 'unidade_area_hectares' => 2], 'o-3')->assertStatus(422)->assertJsonPath('mensagem', $mensagem);
        $this->salvar(['unidade_area' => 'outra', 'unidade_area_nome' => 'Tarefa baiana', 'unidade_area_hectares' => 0], 'o-4')->assertStatus(422)->assertJsonPath('mensagem', $mensagem);

        $this->assertNull($this->linha());
        $this->assertSame(0, $this->historico()->count());
        $this->assertSame(0, $this->eventos('configuracao_fazenda_alterada'));
    }

    public function test_media_do_ano_grava_sem_meses_de_seca(): void
    {
        $this->salvar(['capacidade_estacao' => 'aguas_seca', 'meses_seca' => [5, 6, 7]], 'cap-0')->assertOk();
        $this->salvar(['capacidade_estacao' => 'media_ano'], 'cap-1')->assertOk();

        $linha = $this->linha();
        $this->assertSame('media_ano', $linha->capacidade_estacao);
        $this->assertNull($linha->meses_seca, 'media_ano exige meses_seca vazio');
        $this->assertEmpty($this->ler()->json('pastagem.meses_seca'));
    }

    public function test_aguas_e_seca_grava_de_1_a_11_meses(): void
    {
        $this->salvar(['capacidade_estacao' => 'aguas_seca', 'meses_seca' => [5, 6, 7, 8, 9]], 'cap-a')->assertOk();
        $this->assertSame([5, 6, 7, 8, 9], $this->ler()->json('pastagem.meses_seca'));
        $this->assertSame('aguas_seca', $this->ler()->json('pastagem.capacidade_estacao'));

        $onze = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11];
        $this->salvar(['capacidade_estacao' => 'aguas_seca', 'meses_seca' => $onze], 'cap-b')->assertOk();
        $this->assertSame($onze, $this->ler()->json('pastagem.meses_seca'));

        $this->salvar(['capacidade_estacao' => 'aguas_seca', 'meses_seca' => [12]], 'cap-c')->assertOk();
        $this->assertSame([12], $this->ler()->json('pastagem.meses_seca'));
    }

    public function test_aguas_e_seca_com_0_12_ou_meses_repetidos_e_recusada_sem_efeito(): void
    {
        $this->salvar(['capacidade_estacao' => 'aguas_seca', 'meses_seca' => [4, 10]], 'ok-1')->assertOk();
        $historicoAntes = $this->historico()->count();
        $mensagem = 'Marque de 1 a 11 meses de seca.';

        $this->salvar(['capacidade_estacao' => 'aguas_seca', 'meses_seca' => []], 'r-0')->assertStatus(422)->assertJsonPath('mensagem', $mensagem);
        $this->salvar(['capacidade_estacao' => 'aguas_seca'], 'r-0b')->assertStatus(422)->assertJsonPath('mensagem', $mensagem);
        $this->salvar(['capacidade_estacao' => 'aguas_seca', 'meses_seca' => range(1, 12)], 'r-12')->assertStatus(422)->assertJsonPath('mensagem', $mensagem);
        $this->salvar(['capacidade_estacao' => 'aguas_seca', 'meses_seca' => [3, 7, 3]], 'r-rep')->assertStatus(422)->assertJsonPath('mensagem', $mensagem);

        $this->assertSame([4, 10], $this->ler()->json('pastagem.meses_seca'));
        $this->assertSame($historicoAntes, $this->historico()->count());
    }

    public function test_as_contas_das_categorias_gravam_de_0_a_1_com_duas_casas(): void
    {
        $this->salvar(['conta_bezerro' => 0.25, 'conta_jovem' => 0.75], 'c-1')->assertOk();
        $linha = $this->linha();
        $this->assertEqualsWithDelta(0.25, (float) $linha->conta_bezerro, 0.001);
        $this->assertEqualsWithDelta(0.75, (float) $linha->conta_jovem, 0.001);

        $this->salvar(['conta_bezerro' => 0.33, 'conta_jovem' => 1], 'c-2')->assertOk();
        $this->assertEqualsWithDelta(0.33, (float) $this->linha()->conta_bezerro, 0.001);
        $this->assertEqualsWithDelta(1.0, (float) $this->linha()->conta_jovem, 0.001);

        $this->salvar(['conta_bezerro' => 0, 'conta_jovem' => 0.5], 'c-3')->assertOk();
        $this->assertEqualsWithDelta(0.0, (float) $this->linha()->conta_bezerro, 0.001);

        $leitura = $this->ler();
        $this->assertEqualsWithDelta(0.0, (float) $leitura->json('pastagem.conta_bezerro'), 0.001);
        $this->assertEqualsWithDelta(0.5, (float) $leitura->json('pastagem.conta_jovem'), 0.001);
        $this->assertNotContains('categorias', $leitura->json('faltam'));
    }

    public function test_conta_fora_de_0_a_1_ou_com_mais_de_duas_casas_e_recusada_sem_efeito(): void
    {
        $mensagem = 'Use um número de 0 a 1, como 0,5.';

        foreach ([1.5, -0.1, 0.255, 2, 'abc'] as $i => $valor) {
            $this->salvar(['conta_bezerro' => $valor], "ruim-b{$i}")->assertStatus(422)->assertJsonPath('mensagem', $mensagem);
            $this->salvar(['conta_jovem' => $valor], "ruim-j{$i}")->assertStatus(422)->assertJsonPath('mensagem', $mensagem);
        }

        $this->assertNull($this->linha());
        $this->assertSame(0, $this->historico()->count());
    }

    public function test_grava_so_o_assunto_mandado_e_uma_linha_de_historico_por_assunto(): void
    {
        $this->salvar(['unidade_area' => 'hectare'], 'a-1')->assertOk();
        $this->salvar(['capacidade_estacao' => 'aguas_seca', 'meses_seca' => [6, 7, 8]], 'a-2')->assertOk();
        $this->salvar(['conta_bezerro' => 0.4, 'conta_jovem' => 0.8], 'a-3')->assertOk();
        $this->salvar(['unidade_area' => 'alqueire_mineiro'], 'a-4')->assertOk();

        $linha = $this->linha();
        $this->assertSame('alqueire_mineiro', $linha->unidade_area);
        $this->assertSame('aguas_seca', $linha->capacidade_estacao);
        $this->assertEqualsWithDelta(0.4, (float) $linha->conta_bezerro, 0.001);

        $this->assertSame(['unidade_area', 'capacidade', 'categorias', 'unidade_area'], $this->historico()->pluck('assunto')->all());
        $this->assertSame(4, $this->eventos('configuracao_fazenda_alterada'));
    }

    public function test_o_historico_guarda_o_antes_e_o_depois_e_quem_fez(): void
    {
        $this->salvar(['unidade_area' => 'alqueire_paulista'], 'h-1')->assertOk();
        $this->salvar(['unidade_area' => 'outra', 'unidade_area_nome' => 'Tarefa baiana', 'unidade_area_hectares' => 0.4356], 'h-2')->assertOk();

        $linhas = $this->historico();
        $this->assertCount(2, $linhas);
        $primeira = json_decode($linhas[0]->alteracoes, true);
        $this->assertSame([null, 'alqueire_paulista'], $primeira['unidade_area']);
        $segunda = json_decode($linhas[1]->alteracoes, true);
        $this->assertSame(['alqueire_paulista', 'outra'], $segunda['unidade_area']);
        $this->assertSame([null, 'Tarefa baiana'], $segunda['unidade_area_nome']);
        $this->assertSame($this->usuario, (int) $linhas[1]->usuario_id);
        $this->assertSame('unidade_area', $linhas[1]->assunto);
        $this->assertNotNull($linhas[1]->created_at);
    }

    public function test_a_lista_do_historico_vem_da_mais_nova_com_o_nome_de_quem_fez(): void
    {
        // Um segundo dono na mesma fazenda, para o nome de quem fez aparecer diferente.
        $segundo = app(AuthService::class)->registrar('Beatriz Lima', 'beatriz@boaesperanca.com', null, 'senha123');
        Papel::create(['usuario_id' => $segundo->id, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $tokenBeatriz = $segundo->createToken('teste')->plainTextToken;

        $this->salvar(['unidade_area' => 'hectare'], 'q-1')->assertOk();
        $this->salvar(['conta_bezerro' => 0.3, 'conta_jovem' => 0.6], 'q-2', null, $tokenBeatriz)->assertOk();

        $r = $this->dono()->getJson('/api/configuracoes/historico?fazenda_id='.$this->fazenda)->assertOk();

        $this->assertSame(['categorias', 'unidade_area'], array_column($r->json('historico'), 'assunto'));
        $this->assertSame(['Beatriz Lima', 'Ana Ribeiro'], array_column($r->json('historico'), 'usuario'));
        $this->assertSame([0.3, 0.6], array_map('floatval', [$r->json('historico.0.alteracoes.conta_bezerro.1'), $r->json('historico.0.alteracoes.conta_jovem.1')]));
        $this->assertSame([null, 'hectare'], $r->json('historico.1.alteracoes.unidade_area'));
    }

    public function test_a_resposta_da_gravacao_traz_reenvio_detectado_a_pastagem_e_as_faltas(): void
    {
        $r = $this->salvar(['unidade_area' => 'alqueire_mineiro'], 'resp-1')->assertOk();

        $this->assertSame(['reenvio_detectado', 'pastagem', 'faltam'], array_keys($r->json()));
        $this->assertFalse($r->json('reenvio_detectado'));
        $this->assertSame('alqueire_mineiro', $r->json('pastagem.unidade_area'));
        $this->assertSame(['capacidade', 'categorias'], $r->json('faltam'));

        $r2 = $this->salvar(['capacidade_estacao' => 'aguas_seca', 'meses_seca' => [6, 7]], 'resp-2')->assertOk();
        $this->assertSame([6, 7], $r2->json('pastagem.meses_seca'));
        $this->assertSame(['categorias'], $r2->json('faltam'));
    }

    public function test_campos_de_dois_assuntos_no_mesmo_pedido_sao_recusados_sem_efeito(): void
    {
        $mensagem = 'Mande um assunto por vez.';

        $this->salvar(['unidade_area' => 'hectare', 'conta_bezerro' => 0.4], 'dois-1')->assertStatus(422)->assertJsonPath('mensagem', $mensagem);
        $this->salvar(['capacidade_estacao' => 'media_ano', 'conta_jovem' => 0.7], 'dois-2')->assertStatus(422)->assertJsonPath('mensagem', $mensagem);
        $this->salvar(['unidade_area' => 'alqueire_paulista', 'capacidade_estacao' => 'aguas_seca', 'meses_seca' => [8, 9]], 'dois-3')->assertStatus(422)->assertJsonPath('mensagem', $mensagem);

        $this->assertNull($this->linha());
        $this->assertSame(0, $this->historico()->count());
        $this->assertSame(0, $this->eventos('configuracao_fazenda_alterada'));
    }

    public function test_pedido_sem_nenhum_campo_de_assunto_e_recusado_sem_efeito(): void
    {
        $this->salvar([], 'vazio-1')->assertStatus(422)->assertJsonPath('mensagem', 'Informe o que mudar.');

        $this->assertNull($this->linha());
        $this->assertSame(0, $this->historico()->count());
        $this->assertSame(0, $this->eventos('configuracao_fazenda_alterada'));
    }

    public function test_conta_da_categoria_nula_e_recusada_sem_efeito(): void
    {
        $this->salvar(['conta_bezerro' => null], 'nulo-1')->assertStatus(422)->assertJsonPath('mensagem', 'Use um número de 0 a 1, como 0,5.');

        $this->assertNull($this->linha());
        $this->assertSame(0, $this->historico()->count());
    }

    public function test_unidade_fora_da_lista_e_recusada_com_a_frase(): void
    {
        $this->salvar(['unidade_area' => 'acre'], 'fora-u1')->assertStatus(422)->assertJsonPath('mensagem', 'Escolha uma unidade da lista.');
        $this->salvar(['unidade_area' => ''], 'fora-u2')->assertStatus(422)->assertJsonPath('mensagem', 'Escolha uma unidade da lista.');

        $this->assertNull($this->linha());
        $this->assertSame(0, $this->historico()->count());
    }

    public function test_estacao_fora_da_lista_e_recusada_com_a_frase(): void
    {
        $mensagem = 'Escolha a média do ano ou águas e seca.';

        $this->salvar(['capacidade_estacao' => 'inverno'], 'fora-e1')->assertStatus(422)->assertJsonPath('mensagem', $mensagem);
        $this->salvar(['capacidade_estacao' => ''], 'fora-e2')->assertStatus(422)->assertJsonPath('mensagem', $mensagem);

        $this->assertNull($this->linha());
        $this->assertSame(0, $this->historico()->count());
    }

    public function test_unidade_fixa_ignora_o_nome_e_os_hectares_que_vierem(): void
    {
        $this->salvar(['unidade_area' => 'hectare', 'unidade_area_nome' => 'Sobra', 'unidade_area_hectares' => 3.5], 'ig-1')->assertOk();

        $linha = $this->linha();
        $this->assertSame('hectare', $linha->unidade_area);
        $this->assertNull($linha->unidade_area_nome);
        $this->assertNull($linha->unidade_area_hectares);
        $this->assertSame(['unidade_area'], array_keys(json_decode($this->historico()[0]->alteracoes, true)));
    }

    public function test_outra_aparar_o_nome_e_recusa_nome_longo_e_hectares_acima_do_limite(): void
    {
        $this->salvar(['unidade_area' => 'outra', 'unidade_area_nome' => '  Braça quadrada  ', 'unidade_area_hectares' => 0.6], 'ap-1')->assertOk();
        $this->assertSame('Braça quadrada', $this->linha()->unidade_area_nome);

        $mensagem = 'Informe o nome da unidade e quantos hectares ela tem.';
        $this->salvar(['unidade_area' => 'outra', 'unidade_area_nome' => str_repeat('a', 41), 'unidade_area_hectares' => 1], 'ap-2')->assertStatus(422)->assertJsonPath('mensagem', $mensagem);
        $this->salvar(['unidade_area' => 'outra', 'unidade_area_nome' => 'Vara', 'unidade_area_hectares' => 10000], 'ap-3')->assertStatus(422)->assertJsonPath('mensagem', $mensagem);
        $this->salvar(['unidade_area' => 'outra', 'unidade_area_nome' => 'Vara', 'unidade_area_hectares' => 1.23456], 'ap-4')->assertStatus(422)->assertJsonPath('mensagem', $mensagem);

        $this->assertSame('Braça quadrada', $this->linha()->unidade_area_nome);
        $this->assertSame(1, $this->historico()->count());
    }

    public function test_os_meses_de_seca_saem_gravados_em_ordem_crescente(): void
    {
        $r = $this->salvar(['capacidade_estacao' => 'aguas_seca', 'meses_seca' => [9, 4, 7]], 'ord-1')->assertOk();

        $this->assertSame([4, 7, 9], $r->json('pastagem.meses_seca'));
        $this->assertSame([4, 7, 9], json_decode($this->linha()->meses_seca, true));
    }

    public function test_a_mesma_gravacao_de_novo_com_outra_chave_nao_grava_linha_nem_evento(): void
    {
        $this->salvar(['unidade_area' => 'alqueire_paulista'], 'igual-1')->assertOk();
        $this->salvar(['capacidade_estacao' => 'aguas_seca', 'meses_seca' => [5, 6, 7]], 'igual-2')->assertOk();
        $this->salvar(['conta_bezerro' => 0.35, 'conta_jovem' => 0.65], 'igual-3')->assertOk();
        $linhasAntes = $this->historico()->count();

        foreach ([
            ['unidade_area' => 'alqueire_paulista'],
            ['capacidade_estacao' => 'aguas_seca', 'meses_seca' => [7, 5, 6]],
            ['conta_bezerro' => 0.35, 'conta_jovem' => 0.65],
        ] as $i => $campos) {
            $r = $this->salvar($campos, "igual-n{$i}")->assertOk();
            $this->assertFalse($r->json('reenvio_detectado'), 'é outro pedido: não é reenvio');
        }

        $this->assertSame($linhasAntes, $this->historico()->count());
        $this->assertSame(3, $this->eventos('configuracao_fazenda_alterada'));
    }

    public function test_o_historico_leva_so_o_que_mudou_com_o_assunto_das_contas(): void
    {
        $this->salvar(['conta_bezerro' => 0.3, 'conta_jovem' => 0.6], 'so-1')->assertOk();
        $this->salvar(['conta_bezerro' => 0.3, 'conta_jovem' => 0.8], 'so-2')->assertOk();

        $segunda = json_decode($this->historico()[1]->alteracoes, true);
        $this->assertSame(['conta_jovem'], array_keys($segunda));
        $this->assertEqualsWithDelta(0.6, (float) $segunda['conta_jovem'][0], 0.001);
        $this->assertEqualsWithDelta(0.8, (float) $segunda['conta_jovem'][1], 0.001);
        $this->assertSame('categorias', $this->historico()[1]->assunto);
    }

    public function test_a_lista_do_historico_traz_em_em_iso_utc_e_tipo_pastagem_nulo_fora_dos_tipos(): void
    {
        $this->salvar(['unidade_area' => 'hectare'], 'em-1')->assertOk();

        $linha = $this->dono()->getJson('/api/configuracoes/historico?fazenda_id='.$this->fazenda)->assertOk()->json('historico.0');

        $this->assertSame(['id', 'assunto', 'alteracoes', 'usuario', 'em', 'tipo_pastagem'], array_keys($linha));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $linha['em']);
        $this->assertNull($linha['tipo_pastagem']);
    }

    public function test_o_historico_dos_tipos_traz_o_tipo_de_hoje_com_id_e_nome(): void
    {
        $tipo = $this->como($this->token)->postJson('/api/configuracoes/tipos-pastagem', [
            'fazenda_id' => $this->fazenda, 'nome' => 'Piatã', 'chave_idempotencia' => 'hist-t1',
        ])->assertSuccessful()->json('tipo.id');
        $this->como($this->token)->putJson("/api/configuracoes/tipos-pastagem/{$tipo}", [
            'fazenda_id' => $this->fazenda, 'nome' => 'Piatã Novo', 'chave_idempotencia' => 'hist-t2',
        ])->assertSuccessful();

        $historico = $this->dono()->getJson('/api/configuracoes/historico?fazenda_id='.$this->fazenda)->assertOk()->json('historico');

        $this->assertCount(2, $historico);
        foreach ($historico as $linha) {
            $this->assertSame('tipo_pastagem', $linha['assunto']);
            $this->assertSame(['id' => $tipo, 'nome' => 'Piatã Novo'], $linha['tipo_pastagem'], 'o nome de hoje, também na linha antiga');
        }
        $this->assertSame(['Piatã', 'Piatã Novo'], $historico[0]['alteracoes']['nome']);
        $this->assertSame([null, 'Piatã'], $historico[1]['alteracoes']['nome']);
    }

    public function test_reenvio_com_a_mesma_chave_nao_tem_efeito(): void
    {
        $this->salvar(['unidade_area' => 'hectare'], 'mesma')->assertOk();
        $this->salvar(['unidade_area' => 'alqueire_mineiro'], 'mesma')->assertOk();
        $this->salvar(['unidade_area' => 'hectare'], 'mesma')->assertOk();

        $this->assertSame('hectare', $this->linha()->unidade_area, 'o reenvio não aplica valor novo');
        $this->assertSame(1, $this->historico()->count());
        $this->assertSame(1, $this->eventos('configuracao_fazenda_alterada'));
    }

    public function test_a_mesma_chave_em_outra_fazenda_e_outro_pedido(): void
    {
        $this->salvar(['unidade_area' => 'hectare'], 'comum')->assertOk();
        $this->salvar(['unidade_area' => 'alqueire_paulista'], 'comum', $this->outraFazenda, $this->outroToken)->assertOk();

        $this->assertSame('hectare', $this->linha()->unidade_area);
        $this->assertSame('alqueire_paulista', $this->linha($this->outraFazenda)->unidade_area);
    }

    public function test_usuario_de_uma_fazenda_nao_le_nem_grava_na_outra(): void
    {
        $this->salvar(['unidade_area' => 'hectare'], 'minha')->assertOk();

        $this->ler($this->outraFazenda, $this->token)->assertStatus(422);
        $this->salvar(['unidade_area' => 'alqueire_paulista'], 'ataque', $this->outraFazenda, $this->token)->assertStatus(422);
        $this->como($this->token)->getJson('/api/configuracoes/historico?fazenda_id='.$this->outraFazenda)->assertStatus(422);

        $this->assertNull($this->linha($this->outraFazenda));
        $this->assertSame(0, $this->historico($this->outraFazenda)->count());
        $this->assertSame('hectare', $this->linha()->unidade_area);
    }

    public function test_a_leitura_de_uma_fazenda_nao_mostra_a_configuracao_da_outra(): void
    {
        $this->salvar(['unidade_area' => 'hectare'], 'x-1')->assertOk();
        $this->salvar(['conta_bezerro' => 0.45, 'conta_jovem' => 0.9], 'x-2', $this->outraFazenda, $this->outroToken)->assertOk();

        $minha = $this->ler();
        $this->assertSame('hectare', $minha->json('pastagem.unidade_area'));
        $this->assertNull($minha->json('pastagem.conta_bezerro'));

        $dela = $this->ler($this->outraFazenda, $this->outroToken);
        $this->assertNull($dela->json('pastagem.unidade_area'));
        $this->assertEqualsWithDelta(0.45, (float) $dela->json('pastagem.conta_bezerro'), 0.001);
    }

    public function test_sem_login_e_401(): void
    {
        app('auth')->forgetGuards();
        $this->getJson('/api/configuracoes?fazenda_id='.$this->fazenda)->assertStatus(401);
        $this->putJson('/api/configuracoes/pastagem', ['fazenda_id' => $this->fazenda])->assertStatus(401);
    }

    public function test_pedido_sem_fazenda_ou_sem_chave_e_422(): void
    {
        $this->dono()->getJson('/api/configuracoes')->assertStatus(422);
        $this->dono()->putJson('/api/configuracoes/pastagem', ['fazenda_id' => $this->fazenda, 'unidade_area' => 'hectare'])->assertStatus(422);
        $this->dono()->putJson('/api/configuracoes/pastagem', ['unidade_area' => 'hectare', 'chave_idempotencia' => 'z'])->assertStatus(422);
        $this->assertNull($this->linha());
    }
}
