<?php

namespace Tests\Feature\VerticalConfiguracoes;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalConfiguracoes\Concerns\PreparaConfiguracoes;
use Tests\TestCase;

/**
 * DAp4: os tipos de pastagem da fazenda (criar, renomear, arquivar, reativar),
 * cada ação com histórico e evento. Escritos antes do código (PG01).
 */
class TiposDePastagemTest extends TestCase
{
    use PreparaConfiguracoes;
    use RefreshDatabase;

    private function criar(string $nome, string $chave, ?int $fazenda = null, ?string $token = null)
    {
        return $this->como($token ?? $this->token)->postJson('/api/configuracoes/tipos-pastagem', [
            'fazenda_id' => $fazenda ?? $this->fazenda, 'nome' => $nome, 'chave_idempotencia' => $chave,
        ]);
    }

    private function renomear(int $tipo, string $nome, string $chave, ?int $fazenda = null, ?string $token = null)
    {
        return $this->como($token ?? $this->token)->putJson("/api/configuracoes/tipos-pastagem/{$tipo}", [
            'fazenda_id' => $fazenda ?? $this->fazenda, 'nome' => $nome, 'chave_idempotencia' => $chave,
        ]);
    }

    private function acao(int $tipo, string $acao, string $chave, ?int $fazenda = null, ?string $token = null)
    {
        return $this->como($token ?? $this->token)->postJson("/api/configuracoes/tipos-pastagem/{$tipo}/{$acao}", [
            'fazenda_id' => $fazenda ?? $this->fazenda, 'chave_idempotencia' => $chave,
        ]);
    }

    private function idDo(string $nome, ?int $fazenda = null): int
    {
        return (int) DB::table('tipos_pastagem')->where('fazenda_id', $fazenda ?? $this->fazenda)->where('nome', $nome)->value('id');
    }

    private function eventos(string $tipo, ?int $fazenda = null): int
    {
        return DB::table('eventos_dominio')->where('tipo', $tipo)->where('fazenda_id', $fazenda ?? $this->fazenda)->count();
    }

    private function historicoDeTipos(?int $fazenda = null)
    {
        return DB::table('configuracao_fazenda_historico')
            ->where('fazenda_id', $fazenda ?? $this->fazenda)->where('assunto', 'tipo_pastagem')->orderBy('id')->get();
    }

    public function test_criar_um_tipo_grava_com_historico_e_evento_e_aparece_na_lista(): void
    {
        $this->criar('Marandu', 'tp-1')->assertSuccessful();

        $tipo = DB::table('tipos_pastagem')->where('fazenda_id', $this->fazenda)->first();
        $this->assertSame('Marandu', $tipo->nome);
        $this->assertNull($tipo->arquivado_em);

        $historico = $this->historicoDeTipos();
        $this->assertCount(1, $historico);
        $this->assertSame($this->usuario, (int) $historico[0]->usuario_id);
        $this->assertSame((int) $tipo->id, json_decode($historico[0]->alteracoes, true)['tipo_pastagem_id']);
        $this->assertSame(1, $this->eventos('tipo_pastagem_criado'));

        $lista = $this->ler()->json('tipos_pastagem');
        $this->assertCount(1, $lista);
        $this->assertSame($tipo->id, $lista[0]['id']);
        $this->assertSame('Marandu', $lista[0]['nome']);
        $this->assertFalse($lista[0]['arquivado']);
        $this->assertSame(0, $lista[0]['piquetes']);
    }

    public function test_nome_repetido_na_mesma_fazenda_e_recusado_sem_efeito(): void
    {
        $this->criar('Mombaça', 'rep-1')->assertSuccessful();

        $this->criar('Mombaça', 'rep-2')->assertStatus(422)->assertJsonPath('mensagem', 'Já existe um tipo com este nome.');
        $this->assertSame(1, DB::table('tipos_pastagem')->where('fazenda_id', $this->fazenda)->count());
        $this->assertSame(1, $this->eventos('tipo_pastagem_criado'));
        $this->assertCount(1, $this->historicoDeTipos());
    }

    public function test_nome_repetido_vale_tambem_para_o_arquivado(): void
    {
        $this->criar('Tifton', 'arq-1')->assertSuccessful();
        $this->acao($this->idDo('Tifton'), 'arquivar', 'arq-2')->assertSuccessful();

        $this->criar('Tifton', 'arq-3')->assertStatus(422)->assertJsonPath('mensagem', 'Já existe um tipo com este nome.');
    }

    public function test_o_mesmo_nome_em_outra_fazenda_e_aceito(): void
    {
        $this->criar('Brachiaria', 'ou-1')->assertSuccessful();
        $this->criar('Brachiaria', 'ou-2', $this->outraFazenda, $this->outroToken)->assertSuccessful();

        $this->assertSame(1, DB::table('tipos_pastagem')->where('fazenda_id', $this->fazenda)->count());
        $this->assertSame(1, DB::table('tipos_pastagem')->where('fazenda_id', $this->outraFazenda)->count());
    }

    public function test_nome_vazio_e_recusado(): void
    {
        $this->criar('   ', 'vz-1')->assertStatus(422)->assertJsonPath('mensagem', 'Informe o nome.');
        $this->criar('', 'vz-2')->assertStatus(422)->assertJsonPath('mensagem', 'Informe o nome.');
        $this->assertSame(0, DB::table('tipos_pastagem')->count());
    }

    public function test_reenvio_do_criar_com_a_mesma_chave_nao_cria_outro(): void
    {
        $this->criar('Andropogon', 'dup')->assertSuccessful();
        $this->criar('Andropogon', 'dup')->assertSuccessful();
        $this->criar('Estrela', 'dup')->assertSuccessful();

        $this->assertSame(['Andropogon'], DB::table('tipos_pastagem')->where('fazenda_id', $this->fazenda)->pluck('nome')->all());
        $this->assertSame(1, $this->eventos('tipo_pastagem_criado'));
        $this->assertCount(1, $this->historicoDeTipos());
    }

    public function test_renomear_muda_o_nome_com_antes_e_depois_no_historico(): void
    {
        $this->criar('Humidicola', 'rn-1')->assertSuccessful();
        $id = $this->idDo('Humidicola');

        $this->renomear($id, 'Quicuio', 'rn-2')->assertSuccessful();

        $this->assertSame('Quicuio', DB::table('tipos_pastagem')->where('id', $id)->value('nome'));
        $this->assertSame(1, $this->eventos('tipo_pastagem_renomeado'));
        $historico = $this->historicoDeTipos();
        $this->assertCount(2, $historico);
        $alteracoes = json_decode($historico[1]->alteracoes, true);
        $this->assertSame($id, $alteracoes['tipo_pastagem_id']);
        $this->assertSame(['Humidicola', 'Quicuio'], $alteracoes['nome']);
    }

    public function test_renomear_para_nome_de_outro_tipo_da_fazenda_e_recusado(): void
    {
        $this->criar('Piatã', 'rr-1')->assertSuccessful();
        $this->criar('Paiaguás', 'rr-2')->assertSuccessful();

        $this->renomear($this->idDo('Paiaguás'), 'Piatã', 'rr-3')->assertStatus(422)->assertJsonPath('mensagem', 'Já existe um tipo com este nome.');

        $this->assertSame('Paiaguás', DB::table('tipos_pastagem')->where('id', $this->idDo('Paiaguás'))->value('nome'));
        $this->assertSame(0, $this->eventos('tipo_pastagem_renomeado'));
    }

    public function test_arquivar_e_reativar_marcam_o_tipo_com_historico_e_evento(): void
    {
        $this->criar('Massai', 'ar-1')->assertSuccessful();
        $id = $this->idDo('Massai');

        $this->acao($id, 'arquivar', 'ar-2')->assertSuccessful();
        $this->assertNotNull(DB::table('tipos_pastagem')->where('id', $id)->value('arquivado_em'));
        $this->assertSame(1, $this->eventos('tipo_pastagem_arquivado'));
        $lista = $this->ler()->json('tipos_pastagem');
        $this->assertTrue($lista[0]['arquivado']);
        $this->assertSame('Massai', $lista[0]['nome'], 'o arquivado continua na lista, marcado');

        $this->acao($id, 'reativar', 'ar-3')->assertSuccessful();
        $this->assertNull(DB::table('tipos_pastagem')->where('id', $id)->value('arquivado_em'));
        $this->assertSame(1, $this->eventos('tipo_pastagem_reativado'));
        $this->assertFalse($this->ler()->json('tipos_pastagem.0.arquivado'));

        $this->assertCount(3, $this->historicoDeTipos());
    }

    public function test_arquivar_um_arquivado_ou_reativar_um_ativo_e_recusado_sem_efeito(): void
    {
        $this->criar('Decumbens', 'dr-1')->assertSuccessful();
        $id = $this->idDo('Decumbens');

        $this->acao($id, 'reativar', 'dr-2')->assertStatus(422)->assertJsonPath('mensagem', 'Este tipo não está arquivado.');
        $this->acao($id, 'arquivar', 'dr-3')->assertSuccessful();
        $this->acao($id, 'arquivar', 'dr-4')->assertStatus(422)->assertJsonPath('mensagem', 'Este tipo já está arquivado.');

        $this->assertSame(1, $this->eventos('tipo_pastagem_arquivado'));
        $this->assertSame(0, $this->eventos('tipo_pastagem_reativado'));
        $this->assertCount(2, $this->historicoDeTipos());
    }

    public function test_reenvio_de_arquivar_com_a_mesma_chave_nao_repete_o_efeito(): void
    {
        $this->criar('Xaraés', 'rea-1')->assertSuccessful();
        $id = $this->idDo('Xaraés');

        $this->acao($id, 'arquivar', 'rea-2')->assertSuccessful();
        $this->acao($id, 'arquivar', 'rea-2')->assertSuccessful();

        $this->assertSame(1, $this->eventos('tipo_pastagem_arquivado'));
        $this->assertCount(2, $this->historicoDeTipos());
    }

    public function test_tipo_de_outra_fazenda_e_recusado_em_toda_acao_e_nada_muda(): void
    {
        $this->criar('Do Sítio', 'ot-1', $this->outraFazenda, $this->outroToken)->assertSuccessful();
        $alheio = $this->idDo('Do Sítio', $this->outraFazenda);

        // Criar na fazenda dos outros.
        $this->criar('Intruso', 'ot-2', $this->outraFazenda, $this->token)->assertStatus(422);
        // Agir, na própria fazenda, sobre o id do tipo dos outros.
        $naoAchou = 'Tipo de pastagem não encontrado.';
        $this->renomear($alheio, 'Roubado', 'ot-3')->assertStatus(422)->assertJsonPath('mensagem', $naoAchou);
        $this->acao($alheio, 'arquivar', 'ot-4')->assertStatus(422)->assertJsonPath('mensagem', $naoAchou);
        $this->acao($alheio, 'reativar', 'ot-5')->assertStatus(422)->assertJsonPath('mensagem', $naoAchou);

        $tipo = DB::table('tipos_pastagem')->where('id', $alheio)->first();
        $this->assertSame('Do Sítio', $tipo->nome);
        $this->assertNull($tipo->arquivado_em);
        $this->assertSame(1, DB::table('tipos_pastagem')->count());
        $this->assertSame(0, $this->eventos('tipo_pastagem_renomeado'));
        $this->assertSame(0, $this->eventos('tipo_pastagem_arquivado', $this->outraFazenda));
    }

    public function test_a_lista_de_cada_fazenda_traz_so_os_tipos_dela(): void
    {
        $this->criar('Marandu', 'ls-1')->assertSuccessful();
        $this->criar('Mombaça', 'ls-2')->assertSuccessful();
        $this->criar('Tanzânia', 'ls-3', $this->outraFazenda, $this->outroToken)->assertSuccessful();

        $minha = array_column($this->ler()->json('tipos_pastagem'), 'nome');
        sort($minha);
        $this->assertSame(['Marandu', 'Mombaça'], $minha);
        $this->assertSame(['Tanzânia'], array_column($this->ler($this->outraFazenda, $this->outroToken)->json('tipos_pastagem'), 'nome'));
    }

    public function test_criar_responde_201_com_o_tipo_e_o_reenvio_200_com_o_mesmo_tipo(): void
    {
        $r = $this->criar('Panicum', 'resp-1')->assertStatus(201);

        $id = $this->idDo('Panicum');
        $this->assertFalse($r->json('reenvio_detectado'));
        $this->assertSame(['id' => $id, 'nome' => 'Panicum', 'arquivado' => false, 'piquetes' => 0], $r->json('tipo'));

        $reenvio = $this->criar('Panicum', 'resp-1')->assertStatus(200);
        $this->assertTrue($reenvio->json('reenvio_detectado'));
        $this->assertSame($r->json('tipo'), $reenvio->json('tipo'));
    }

    public function test_o_nome_do_tipo_perde_os_espacos_das_pontas_e_passa_de_60_letras_e_recusado(): void
    {
        $this->criar('  Capim-elefante  ', 'ap-1')->assertStatus(201)->assertJsonPath('tipo.nome', 'Capim-elefante');

        $this->criar(str_repeat('b', 61), 'ap-2')->assertStatus(422)->assertJsonPath('mensagem', 'Use até 60 letras no nome.');
        $this->criar(str_repeat('b', 60), 'ap-3')->assertStatus(201);

        $this->assertSame(2, DB::table('tipos_pastagem')->where('fazenda_id', $this->fazenda)->count());
    }

    public function test_renomear_para_o_mesmo_nome_responde_200_sem_linha_nem_evento(): void
    {
        $this->criar('Brizantha', 'mm-1')->assertSuccessful();
        $id = $this->idDo('Brizantha');
        $linhasAntes = $this->historicoDeTipos()->count();

        $r = $this->renomear($id, 'Brizantha', 'mm-2')->assertStatus(200);

        $this->assertFalse($r->json('reenvio_detectado'));
        $this->assertSame('Brizantha', $r->json('tipo.nome'));
        $this->assertSame($linhasAntes, $this->historicoDeTipos()->count());
        $this->assertSame(0, $this->eventos('tipo_pastagem_renomeado'));
    }

    public function test_arquivar_e_reativar_respondem_com_o_tipo_e_o_historico_leva_o_arquivado(): void
    {
        $this->criar('Jaraguá', 'ra-1')->assertSuccessful();
        $id = $this->idDo('Jaraguá');

        $arquivado = $this->acao($id, 'arquivar', 'ra-2')->assertStatus(200);
        $this->assertFalse($arquivado->json('reenvio_detectado'));
        $this->assertTrue($arquivado->json('tipo.arquivado'));
        $this->acao($id, 'reativar', 'ra-3')->assertStatus(200)->assertJsonPath('tipo.arquivado', false);

        $historico = $this->historicoDeTipos();
        $this->assertSame(['tipo_pastagem_id' => $id, 'arquivado' => [false, true]], json_decode($historico[1]->alteracoes, true));
        $this->assertSame(['tipo_pastagem_id' => $id, 'arquivado' => [true, false]], json_decode($historico[2]->alteracoes, true));
    }

    public function test_o_historico_de_criar_guarda_o_nome_de_nulo_para_o_nome_dado(): void
    {
        $this->criar('Gordura', 'hc-1')->assertSuccessful();
        $id = $this->idDo('Gordura');

        $this->assertSame(['tipo_pastagem_id' => $id, 'nome' => [null, 'Gordura']], json_decode($this->historicoDeTipos()[0]->alteracoes, true));
    }

    public function test_piquetes_conta_so_os_piquetes_nao_arquivados_que_usam_o_tipo(): void
    {
        $this->criar('Marandu', 'pq-1')->assertSuccessful();
        $this->criar('Mombaça', 'pq-2')->assertSuccessful();
        $marandu = $this->idDo('Marandu');
        foreach ([['Açude', null], ['Grota', null], ['Brejo', now()]] as [$nome, $arquivado]) {
            DB::table('piquetes')->insert([
                'fazenda_id' => $this->fazenda, 'nome' => $nome, 'tipo_pastagem_id' => $marandu, 'arquivado_em' => $arquivado,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $lista = collect($this->ler()->json('tipos_pastagem'))->keyBy('nome');

        $this->assertSame(2, $lista['Marandu']['piquetes'], 'o piquete arquivado não conta');
        $this->assertSame(0, $lista['Mombaça']['piquetes']);
    }

    public function test_a_lista_vem_por_nome_com_os_arquivados_inclusive(): void
    {
        $this->criar('Tanzânia', 'pn-1')->assertSuccessful();
        $this->criar('Andropogon', 'pn-2')->assertSuccessful();
        $this->criar('Marandu', 'pn-3')->assertSuccessful();
        $this->acao($this->idDo('Marandu'), 'arquivar', 'pn-4')->assertSuccessful();

        $this->assertSame(['Andropogon', 'Marandu', 'Tanzânia'], array_column($this->ler()->json('tipos_pastagem'), 'nome'));
    }

    public function test_sem_login_e_401(): void
    {
        app('auth')->forgetGuards();
        $this->postJson('/api/configuracoes/tipos-pastagem', ['fazenda_id' => $this->fazenda, 'nome' => 'X', 'chave_idempotencia' => 'k'])->assertStatus(401);
        $this->postJson('/api/configuracoes/tipos-pastagem/1/arquivar', ['fazenda_id' => $this->fazenda])->assertStatus(401);
    }
}
