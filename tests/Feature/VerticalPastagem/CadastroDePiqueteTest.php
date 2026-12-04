<?php

namespace Tests\Feature\VerticalPastagem;

use App\Models\EventoDominio;
use App\Models\Incendio;
use App\Models\Lote;
use App\Models\TrocaPiquete;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\VerticalPastagem\Concerns\PreparaPiquetes;
use Tests\TestCase;

/**
 * Cadastro dos piquetes (DAp5 do PLAN.md, etapa 2, itens 6 e 7): criar,
 * alterar, arquivar, reativar, excluir, com histórico e evento. A situação à
 * mão está em SituacaoManualTest. O molde é o do fornecedor.
 */
class CadastroDePiqueteTest extends TestCase
{
    use PreparaPiquetes;
    use RefreshDatabase;

    private int $fazenda;

    private int $dono;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->fazenda, $this->dono, $this->token] = $this->fazendaComDono('Fazenda Alegria', 'jose@alegria.com');
    }

    private function criar(string $nome, array $extra = [], string $chave = 'cad-x'): TestResponse
    {
        return $this->como($this->token)->postJson('/api/piquetes', array_merge([
            'fazenda_id' => $this->fazenda, 'nome' => $nome, 'chave_idempotencia' => $chave,
        ], $extra));
    }

    private function alterar(int $piquete, array $extra, string $chave = 'alt-x'): TestResponse
    {
        return $this->como($this->token)->putJson("/api/piquetes/{$piquete}", array_merge([
            'fazenda_id' => $this->fazenda, 'chave_idempotencia' => $chave,
        ], $extra));
    }

    private function acao(int $piquete, string $acao, string $chave): TestResponse
    {
        return $this->como($this->token)->postJson("/api/piquetes/{$piquete}/{$acao}", [
            'fazenda_id' => $this->fazenda, 'chave_idempotencia' => $chave,
        ]);
    }

    private function linha(string $nome): ?object
    {
        return DB::table('piquetes')->where('fazenda_id', $this->fazenda)->where('nome', $nome)->first();
    }

    private function eventos(string $tipo): int
    {
        return EventoDominio::where('tipo', $tipo)->where('fazenda_id', $this->fazenda)->count();
    }

    private function historico(?int $piquete = null): array
    {
        $consulta = DB::table('piquete_historico')->where('fazenda_id', $this->fazenda)->orderBy('id');
        if ($piquete !== null) {
            $consulta->where('piquete_id', $piquete);
        }

        return $consulta->get()->map(fn ($h) => ['tipo' => $h->tipo, 'alteracoes' => json_decode($h->alteracoes, true), 'usuario_id' => (int) $h->usuario_id])->all();
    }

    // ------------------------------------------------------------- cadastrar

    public function test_cadastrar_so_com_o_nome_grava_o_piquete_vazio_o_historico_e_o_evento(): void
    {
        $resposta = $this->criar('Açude', [], 'cad-1');

        $resposta->assertStatus(201);
        $resposta->assertJsonPath('reenvio_detectado', false);
        $resposta->assertJsonPath('piquete.nome', 'Açude');
        $linha = $this->linha('Açude');
        $this->assertNotNull($linha);
        $this->assertNull($linha->tamanho);
        $this->assertNull($linha->tamanho_unidade);
        $this->assertNull($linha->tipo_pastagem_id);
        $this->assertNull($linha->capacidade_media);
        $this->assertNull($linha->dias_descanso);
        $this->assertNull($linha->dias_uso);
        $this->assertNull($linha->arquivado_em);
        $historico = $this->historico((int) $linha->id);
        $this->assertCount(1, $historico);
        $this->assertSame('cadastrado', $historico[0]['tipo']);
        $this->assertSame($this->dono, $historico[0]['usuario_id']);
        $this->assertSame(1, $this->eventos('piquete_cadastrado'));
    }

    public function test_cadastro_completo_grava_todos_os_campos(): void
    {
        $this->configurar($this->fazenda, ['unidade_area' => 'hectare', 'capacidade_estacao' => 'media_ano']);
        $tipo = $this->tipoDePastagem($this->fazenda, 'Braquiária');

        $this->criar('Brejo', [
            'tamanho' => 12.5, 'tipo_pastagem_id' => $tipo, 'capacidade_media' => 30,
            'dias_descanso' => 25, 'dias_uso' => 7, 'observacao' => 'Cerca nova no fundo',
        ], 'cad-2')->assertStatus(201);

        $linha = $this->linha('Brejo');
        $this->assertEqualsWithDelta(12.5, (float) $linha->tamanho, 0.001);
        $this->assertSame($tipo, (int) $linha->tipo_pastagem_id);
        $this->assertSame(30, (int) $linha->capacidade_media);
        $this->assertSame(25, (int) $linha->dias_descanso);
        $this->assertSame(7, (int) $linha->dias_uso);
        $this->assertSame('Cerca nova no fundo', $linha->observacao);
    }

    public function test_reenvio_do_cadastro_com_a_mesma_chave_devolve_200_sem_duplicar(): void
    {
        $primeira = $this->criar('Mangueira', ['dias_descanso' => 18], 'cad-3');
        $segunda = $this->criar('Mangueira', ['dias_descanso' => 18], 'cad-3');

        $primeira->assertStatus(201);
        $segunda->assertStatus(200);
        $segunda->assertJsonPath('reenvio_detectado', true);
        $segunda->assertJsonPath('piquete.id', $primeira->json('piquete.id'));
        $this->assertSame(1, DB::table('piquetes')->where('fazenda_id', $this->fazenda)->count());
        $this->assertCount(1, $this->historico());
        $this->assertSame(1, $this->eventos('piquete_cadastrado'));
    }

    public function test_nome_vazio_ou_com_mais_de_60_caracteres_e_recusado(): void
    {
        $this->criar('   ', [], 'cad-4a')->assertStatus(422);
        $this->criar(str_repeat('P', 61), [], 'cad-4b')->assertStatus(422);
        $this->como($this->token)->postJson('/api/piquetes', ['fazenda_id' => $this->fazenda, 'nome' => 'Sem chave'])->assertStatus(422);
        $this->assertSame(0, DB::table('piquetes')->where('fazenda_id', $this->fazenda)->count());

        $this->criar(str_repeat('Q', 60), [], 'cad-4c')->assertStatus(201);
        $this->assertSame(1, DB::table('piquetes')->where('fazenda_id', $this->fazenda)->count());
    }

    public function test_nome_repetido_e_recusado_tambem_contra_o_arquivado_mas_vale_em_outra_fazenda(): void
    {
        $this->piquete($this->fazenda, 'Pasto da Sede');
        $this->piquete($this->fazenda, 'Pasto Velho', ['arquivado_em' => now()]);
        [$outraFazenda] = $this->fazendaComDono('Chácara da Mariazinha', 'maria@chacara.com');
        $this->piquete($outraFazenda, 'Pasto do Fundo');

        $repetido = $this->criar('Pasto da Sede', [], 'cad-5a');
        $repetido->assertStatus(422);
        $this->assertSame('Já existe um piquete com este nome.', $repetido->json('mensagem'));
        $contraArquivado = $this->criar('Pasto Velho', [], 'cad-5b');
        $contraArquivado->assertStatus(422);
        $this->assertSame('Já existe um piquete com este nome.', $contraArquivado->json('mensagem'));
        $this->assertSame(2, DB::table('piquetes')->where('fazenda_id', $this->fazenda)->count());

        $this->criar('Pasto do Fundo', [], 'cad-5c')->assertStatus(201);
        $this->assertSame(3, DB::table('piquetes')->where('fazenda_id', $this->fazenda)->count());
    }

    // --------------------------------------------------------------- tamanho

    public function test_tamanho_sem_a_unidade_escolhida_na_fazenda_e_recusado(): void
    {
        $resposta = $this->criar('Lagoa', ['tamanho' => 8], 'tam-1');

        $resposta->assertStatus(422);
        $this->assertSame('Escolha antes a unidade de área da fazenda.', $resposta->json('mensagem'));
        $this->assertNull($this->linha('Lagoa'));
        $this->assertSame(0, $this->eventos('piquete_cadastrado'));
    }

    public function test_tamanho_zero_ou_negativo_e_recusado(): void
    {
        $this->configurar($this->fazenda, ['unidade_area' => 'hectare']);

        $this->criar('Zero', ['tamanho' => 0], 'tam-2a')->assertStatus(422);
        $this->criar('Negativo', ['tamanho' => -3], 'tam-2b')->assertStatus(422);
        $this->assertSame(0, DB::table('piquetes')->where('fazenda_id', $this->fazenda)->count());
    }

    public function test_tamanho_grava_a_unidade_e_os_hectares_por_unidade_daquele_dia(): void
    {
        $this->configurar($this->fazenda, ['unidade_area' => 'alqueire_paulista']);
        $this->criar('Paulista', ['tamanho' => 8], 'tam-3a')->assertStatus(201);
        $this->configurar($this->fazenda, ['unidade_area' => 'alqueire_mineiro']);
        $this->criar('Mineiro', ['tamanho' => 5.5], 'tam-3b')->assertStatus(201);
        $this->configurar($this->fazenda, ['unidade_area' => 'outra', 'unidade_area_nome' => 'Quarta', 'unidade_area_hectares' => 3.5]);
        $this->criar('Quarta', ['tamanho' => 4], 'tam-3c')->assertStatus(201);

        $paulista = $this->linha('Paulista');
        $this->assertSame('alqueire_paulista', $paulista->tamanho_unidade);
        $this->assertEqualsWithDelta(2.42, (float) $paulista->tamanho_hectares_por_unidade, 0.0001);
        $this->assertEqualsWithDelta(8.0, (float) $paulista->tamanho, 0.001);
        $mineiro = $this->linha('Mineiro');
        $this->assertSame('alqueire_mineiro', $mineiro->tamanho_unidade);
        $this->assertEqualsWithDelta(4.84, (float) $mineiro->tamanho_hectares_por_unidade, 0.0001);
        $quarta = $this->linha('Quarta');
        $this->assertSame('outra', $quarta->tamanho_unidade);
        $this->assertEqualsWithDelta(3.5, (float) $quarta->tamanho_hectares_por_unidade, 0.0001);
    }

    public function test_a_unidade_mudada_depois_nao_mexe_no_tamanho_gravado_e_alterar_o_tamanho_grava_a_do_dia(): void
    {
        $this->configurar($this->fazenda, ['unidade_area' => 'alqueire_paulista']);
        $this->criar('Antigo', ['tamanho' => 6], 'tam-4a')->assertStatus(201);
        $antigoId = (int) $this->linha('Antigo')->id;

        $this->configurar($this->fazenda, ['unidade_area' => 'hectare']);
        $this->criar('Novo', ['tamanho' => 6], 'tam-4b')->assertStatus(201);

        $antigo = $this->linha('Antigo');
        $this->assertSame('alqueire_paulista', $antigo->tamanho_unidade);
        $this->assertEqualsWithDelta(2.42, (float) $antigo->tamanho_hectares_por_unidade, 0.0001);
        $this->assertEqualsWithDelta(6.0, (float) $antigo->tamanho, 0.001);
        $novo = $this->linha('Novo');
        $this->assertSame('hectare', $novo->tamanho_unidade);
        $this->assertEqualsWithDelta(1.0, (float) $novo->tamanho_hectares_por_unidade, 0.0001);

        $this->alterar($antigoId, ['nome' => 'Antigo', 'tamanho' => 9], 'tam-4c')->assertOk();
        $depois = $this->linha('Antigo');
        $this->assertEqualsWithDelta(9.0, (float) $depois->tamanho, 0.001);
        $this->assertSame('hectare', $depois->tamanho_unidade);
        $this->assertEqualsWithDelta(1.0, (float) $depois->tamanho_hectares_por_unidade, 0.0001);
    }

    // ------------------------------------------------------------ capacidade

    public function test_capacidade_sem_a_estacao_escolhida_e_recusada(): void
    {
        $resposta = $this->criar('Sem Estação', ['capacidade_media' => 40], 'cap-1');

        $resposta->assertStatus(422);
        $this->assertSame('Escolha antes se a fazenda trabalha com a média do ano ou com águas e seca.', $resposta->json('mensagem'));
        $this->assertNull($this->linha('Sem Estação'));
    }

    public function test_com_a_media_do_ano_so_vale_a_capacidade_media(): void
    {
        $this->configurar($this->fazenda, ['capacidade_estacao' => 'media_ano']);

        $this->criar('Só Média', ['capacidade_media' => 45], 'cap-2a')->assertStatus(201);
        $this->criar('Com Águas', ['capacidade_aguas' => 60], 'cap-2b')->assertStatus(422);
        $this->criar('Com Seca', ['capacidade_media' => 45, 'capacidade_seca' => 20], 'cap-2c')->assertStatus(422);

        $this->assertSame(45, (int) $this->linha('Só Média')->capacidade_media);
        $this->assertNull($this->linha('Com Águas'));
        $this->assertNull($this->linha('Com Seca'));
    }

    public function test_com_aguas_e_seca_so_valem_a_capacidade_das_aguas_e_a_da_seca(): void
    {
        $this->configurar($this->fazenda, ['capacidade_estacao' => 'aguas_seca', 'meses_seca' => [6, 7, 8, 9]]);

        $this->criar('Duas Estações', ['capacidade_aguas' => 70, 'capacidade_seca' => 35], 'cap-3a')->assertStatus(201);
        $this->criar('Com Média', ['capacidade_media' => 50], 'cap-3b')->assertStatus(422);

        $linha = $this->linha('Duas Estações');
        $this->assertSame(70, (int) $linha->capacidade_aguas);
        $this->assertSame(35, (int) $linha->capacidade_seca);
        $this->assertNull($linha->capacidade_media);
        $this->assertNull($this->linha('Com Média'));
    }

    public function test_capacidade_e_prazos_precisam_ser_inteiros_maiores_que_zero(): void
    {
        $this->configurar($this->fazenda, ['capacidade_estacao' => 'media_ano']);

        $this->criar('Cap Zero', ['capacidade_media' => 0], 'ppz-1')->assertStatus(422);
        $this->criar('Cap Quebrada', ['capacidade_media' => 12.5], 'ppz-2')->assertStatus(422);
        $this->criar('Descanso Zero', ['dias_descanso' => 0], 'ppz-3')->assertStatus(422);
        $this->criar('Descanso Negativo', ['dias_descanso' => -4], 'ppz-4')->assertStatus(422);
        $this->criar('Uso Zero', ['dias_uso' => 0], 'ppz-5')->assertStatus(422);
        $this->criar('Uso Quebrado', ['dias_uso' => 3.5], 'ppz-6')->assertStatus(422);

        $this->assertSame(0, DB::table('piquetes')->where('fazenda_id', $this->fazenda)->count());
    }

    // ------------------------------------------------------------------ tipo

    public function test_tipo_arquivado_ou_de_outra_fazenda_e_recusado_e_o_ativo_vale(): void
    {
        [$outraFazenda] = $this->fazendaComDono('Sítio Esperança', 'rita@esperanca.com');
        $ativo = $this->tipoDePastagem($this->fazenda, 'Mombaça');
        $arquivado = $this->tipoDePastagem($this->fazenda, 'Tifton', true);
        $alheio = $this->tipoDePastagem($outraFazenda, 'Brachiaria Humidicola');

        $this->criar('Com Arquivado', ['tipo_pastagem_id' => $arquivado], 'tip-1')->assertStatus(422);
        $this->criar('Com Alheio', ['tipo_pastagem_id' => $alheio], 'tip-2')->assertStatus(422);
        $this->criar('Com Inexistente', ['tipo_pastagem_id' => 987654], 'tip-3')->assertStatus(422);
        $this->criar('Com Ativo', ['tipo_pastagem_id' => $ativo], 'tip-4')->assertStatus(201);

        $this->assertSame($ativo, (int) $this->linha('Com Ativo')->tipo_pastagem_id);
        $this->assertNull($this->linha('Com Arquivado'));
        $this->assertNull($this->linha('Com Alheio'));
    }

    // -------------------------------------------------------------- alterar

    public function test_alterar_grava_uma_linha_so_com_os_campos_que_mudaram_e_o_evento(): void
    {
        $this->criar('Curral Velho', ['dias_descanso' => 25, 'dias_uso' => 6, 'observacao' => 'Tem sombra'], 'alt-1a')->assertStatus(201);
        $id = (int) $this->linha('Curral Velho')->id;

        $resposta = $this->alterar($id, ['nome' => 'Curral Velho', 'dias_descanso' => 30, 'dias_uso' => 6, 'observacao' => 'Tem sombra e água'], 'alt-1b');

        $resposta->assertOk();
        $resposta->assertJsonPath('piquete.id', $id);
        $linha = $this->linha('Curral Velho');
        $this->assertSame(30, (int) $linha->dias_descanso);
        $this->assertSame('Tem sombra e água', $linha->observacao);
        $historico = $this->historico($id);
        $this->assertSame(['cadastrado', 'alterado'], array_column($historico, 'tipo'));
        $this->assertEquals(['dias_descanso' => [25, 30], 'observacao' => ['Tem sombra', 'Tem sombra e água']], $historico[1]['alteracoes']);
        $this->assertSame(1, $this->eventos('piquete_alterado'));
    }

    public function test_alterar_para_um_nome_ja_usado_ou_com_dado_invalido_e_recusado_sem_efeito(): void
    {
        $this->criar('Pasto Um', ['dias_descanso' => 20], 'alt-2a')->assertStatus(201);
        $this->criar('Pasto Dois', ['dias_descanso' => 22], 'alt-2b')->assertStatus(201);
        $id = (int) $this->linha('Pasto Dois')->id;

        $this->alterar($id, ['nome' => 'Pasto Um'], 'alt-2c')->assertStatus(422);
        $this->alterar($id, ['nome' => 'Pasto Dois', 'dias_descanso' => 0], 'alt-2d')->assertStatus(422);

        $this->assertSame(22, (int) $this->linha('Pasto Dois')->dias_descanso);
        $this->assertSame(0, $this->eventos('piquete_alterado'));
        $this->assertSame(['cadastrado', 'cadastrado'], array_column($this->historico(), 'tipo'));
    }

    // ------------------------------------------------- arquivar e reativar

    public function test_arquivar_com_animal_ativo_dentro_e_recusado_com_o_nome_do_piquete(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Açude');
        $this->animalEm($this->fazenda, $piquete);

        $resposta = $this->acao($piquete, 'arquivar', 'arq-1');

        $resposta->assertStatus(422);
        $this->assertSame('Tire os animais do Açude antes de arquivar.', $resposta->json('mensagem'));
        $this->assertNull(DB::table('piquetes')->where('id', $piquete)->value('arquivado_em'));
        $this->assertSame(0, $this->eventos('piquete_arquivado'));
    }

    public function test_arquivar_sem_animal_ativo_arquiva_e_reativar_volta(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Baixada');
        $vendido = $this->animalEm($this->fazenda, $piquete);
        $this->sairDaFazenda([$vendido], '2026-11-20');

        $this->acao($piquete, 'arquivar', 'arq-2a')->assertOk();
        $this->assertNotNull(DB::table('piquetes')->where('id', $piquete)->value('arquivado_em'));
        $this->assertSame(1, $this->eventos('piquete_arquivado'));

        $this->acao($piquete, 'reativar', 'arq-2b')->assertOk();
        $this->assertNull(DB::table('piquetes')->where('id', $piquete)->value('arquivado_em'));
        $this->assertSame(1, $this->eventos('piquete_reativado'));
        $this->assertSame(['arquivado', 'reativado'], array_column($this->historico($piquete), 'tipo'));
    }

    public function test_reenvio_do_arquivar_com_a_mesma_chave_nao_grava_de_novo(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Cerrado');

        $this->acao($piquete, 'arquivar', 'arq-3')->assertOk();
        $this->acao($piquete, 'arquivar', 'arq-3')->assertOk();

        $this->assertSame(1, $this->eventos('piquete_arquivado'));
        $this->assertCount(1, $this->historico($piquete));
    }

    public function test_reativar_o_que_nao_esta_arquivado_e_recusado(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Capoeira');

        $this->acao($piquete, 'reativar', 'arq-4')->assertStatus(422);

        $this->assertSame(0, $this->eventos('piquete_reativado'));
    }

    public function test_a_lista_esconde_os_arquivados_e_o_filtro_arquivados_mostra_so_eles(): void
    {
        $this->piquete($this->fazenda, 'Ativo Um');
        $this->piquete($this->fazenda, 'Ativo Dois');
        $this->piquete($this->fazenda, 'Guardado', ['arquivado_em' => now()]);

        $padrao = $this->como($this->token)->getJson("/api/piquetes?fazenda_id={$this->fazenda}")->assertOk();
        $this->assertSame(['Ativo Dois', 'Ativo Um'], collect($padrao->json('piquetes'))->pluck('nome')->sort()->values()->all());

        $arquivados = $this->como($this->token)->getJson("/api/piquetes?fazenda_id={$this->fazenda}&arquivados=1")->assertOk();
        $this->assertSame(['Guardado'], collect($arquivados->json('piquetes'))->pluck('nome')->all());
    }

    public function test_a_lista_traz_o_cadastro_o_tipo_e_o_tamanho_em_hectares_calculado(): void
    {
        $tipo = $this->tipoDePastagem($this->fazenda, 'Braquiária Marandu');
        $this->piquete($this->fazenda, 'Pasto Grande', [
            'tamanho' => 10, 'tamanho_unidade' => 'alqueire_paulista', 'tamanho_hectares_por_unidade' => 2.42,
            'tipo_pastagem_id' => $tipo, 'dias_descanso' => 28, 'observacao' => 'Perto da sede',
        ]);
        $this->piquete($this->fazenda, 'Pasto Pequeno', [
            'tamanho' => 3.5, 'tamanho_unidade' => 'hectare', 'tamanho_hectares_por_unidade' => 1,
        ]);

        $lista = $this->como($this->token)->getJson("/api/piquetes?fazenda_id={$this->fazenda}")->assertOk();

        $porNome = collect($lista->json('piquetes'))->keyBy('nome');
        $this->assertEqualsWithDelta(24.2, (float) $porNome['Pasto Grande']['tamanho_hectares'], 0.001);
        $this->assertSame('Braquiária Marandu', $porNome['Pasto Grande']['tipo']['nome']);
        $this->assertSame(28, $porNome['Pasto Grande']['dias_descanso']);
        $this->assertSame('Perto da sede', $porNome['Pasto Grande']['observacao']);
        $this->assertEqualsWithDelta(3.5, (float) $porNome['Pasto Pequeno']['tamanho_hectares'], 0.001);
        $this->assertNull($porNome['Pasto Pequeno']['tipo']);
    }

    // --------------------------------------------------------------- excluir

    public function test_excluir_o_nunca_usado_apaga_o_piquete_e_a_linha_do_historico_fica_com_o_nome(): void
    {
        $this->criar('Cadastro por Engano', ['dias_descanso' => 15], 'exc-1a')->assertStatus(201);
        $id = (int) $this->linha('Cadastro por Engano')->id;

        $resposta = $this->acao($id, 'excluir', 'exc-1b');

        $resposta->assertOk();
        $resposta->assertExactJson(['excluido' => true]);
        $this->assertNull(DB::table('piquetes')->where('id', $id)->first());
        $this->assertSame(1, $this->eventos('piquete_excluido'));
        $linhas = DB::table('piquete_historico')->where('fazenda_id', $this->fazenda)->orderBy('id')->get();
        $this->assertSame(['cadastrado', 'excluido'], $linhas->pluck('tipo')->all());
        $this->assertNull($linhas[1]->piquete_id);
        $this->assertNull($linhas[0]->piquete_id);
        $this->assertStringContainsString('Cadastro por Engano', $linhas[1]->alteracoes);
    }

    public function test_excluir_recusa_o_piquete_que_ja_foi_destino_de_um_movimento(): void
    {
        $destino = $this->piquete($this->fazenda, 'Recebeu');
        $animais = $this->animaisEm($this->fazenda, null, 2);
        $this->mover($this->fazenda, $this->dono, '2026-11-10', $destino, $animais);

        $resposta = $this->acao($destino, 'excluir', 'exc-2');

        $resposta->assertStatus(422);
        $this->assertSame('Este piquete já recebeu gado: arquive em vez de excluir.', $resposta->json('mensagem'));
        $this->assertNotNull(DB::table('piquetes')->where('id', $destino)->first());
        $this->assertSame(0, $this->eventos('piquete_excluido'));
    }

    public function test_excluir_recusa_o_piquete_que_ja_foi_origem_de_um_movimento(): void
    {
        $origem = $this->piquete($this->fazenda, 'Cedeu');
        $destino = $this->piquete($this->fazenda, 'Ganhou');
        $animais = $this->animaisEm($this->fazenda, $origem, 3);
        $this->mover($this->fazenda, $this->dono, '2026-11-12', $destino, $animais, $origem);

        $this->acao($origem, 'excluir', 'exc-3')->assertStatus(422);

        $this->assertNotNull(DB::table('piquetes')->where('id', $origem)->first());
    }

    public function test_excluir_recusa_o_piquete_com_troca_antiga(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Troca Antiga');
        $lote = Lote::create(['fazenda_id' => $this->fazenda, 'nome' => 'Lote da troca'])->id;
        TrocaPiquete::create([
            'fazenda_id' => $this->fazenda, 'lote_id' => $lote, 'piquete_origem_id' => null, 'piquete_destino_id' => $piquete,
            'data_troca' => '2026-10-05 08:00:00', 'descanso_interrompido' => false, 'chave_idempotencia' => 'troca-velha',
        ]);

        $resposta = $this->acao($piquete, 'excluir', 'exc-4');

        $resposta->assertStatus(422);
        $this->assertStringContainsString('arquive em vez de excluir', $resposta->json('mensagem'));
        $this->assertNotNull(DB::table('piquetes')->where('id', $piquete)->first());
    }

    public function test_excluir_recusa_o_piquete_com_incendio(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Queimou');
        Incendio::create(['fazenda_id' => $this->fazenda, 'piquete_id' => $piquete, 'data_incendio' => '2026-09-20 15:00:00', 'chave_idempotencia' => 'inc-1']);

        $resposta = $this->acao($piquete, 'excluir', 'exc-5');

        $resposta->assertStatus(422);
        $this->assertStringContainsString('arquive em vez de excluir', $resposta->json('mensagem'));
        $this->assertNotNull(DB::table('piquetes')->where('id', $piquete)->first());
    }

    // ------------------------------------------------------- outra fazenda

    public function test_piquete_de_outra_fazenda_nao_se_altera_arquiva_nem_exclui(): void
    {
        [$outraFazenda] = $this->fazendaComDono('Chácara Boa Vista', 'paulo@boavista.com');
        $alheio = $this->piquete($outraFazenda, 'Alheio', ['dias_descanso' => 40]);

        $this->alterar($alheio, ['nome' => 'Invadido'], 'out-1')->assertStatus(422);
        $this->acao($alheio, 'arquivar', 'out-2')->assertStatus(422);
        $this->acao($alheio, 'excluir', 'out-3')->assertStatus(422);

        $linha = DB::table('piquetes')->where('id', $alheio)->first();
        $this->assertSame('Alheio', $linha->nome);
        $this->assertNull($linha->arquivado_em);
        $this->assertSame(0, DB::table('piquete_historico')->count());
    }

    public function test_usuario_sem_relacao_com_a_fazenda_nao_cadastra_nem_le(): void
    {
        [$outraFazenda, , $tokenAlheio] = $this->fazendaComDono('Sítio do Vizinho', 'vizinho@sitio.com');

        $this->como($tokenAlheio)->postJson('/api/piquetes', [
            'fazenda_id' => $this->fazenda, 'nome' => 'Intruso', 'chave_idempotencia' => 'rel-1',
        ])->assertStatus(422);
        $this->como($tokenAlheio)->getJson("/api/piquetes?fazenda_id={$this->fazenda}")->assertStatus(422);

        $this->assertNull($this->linha('Intruso'));
        $this->assertSame(0, DB::table('piquetes')->where('fazenda_id', $outraFazenda)->count());
    }

    public function test_as_rotas_do_cadastro_sem_token_retornam_401(): void
    {
        $this->postJson('/api/piquetes', ['fazenda_id' => $this->fazenda])->assertStatus(401);
        $this->putJson('/api/piquetes/1', ['fazenda_id' => $this->fazenda])->assertStatus(401);
        $this->postJson('/api/piquetes/1/arquivar', ['fazenda_id' => $this->fazenda])->assertStatus(401);
        $this->postJson('/api/piquetes/1/reativar', ['fazenda_id' => $this->fazenda])->assertStatus(401);
        $this->postJson('/api/piquetes/1/excluir', ['fazenda_id' => $this->fazenda])->assertStatus(401);
        $this->postJson('/api/piquetes/1/situacao', ['fazenda_id' => $this->fazenda])->assertStatus(401);
    }
}
