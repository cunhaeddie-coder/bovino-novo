<?php

namespace Tests\Feature\Operacao;

use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * fazenda:criar — o cadastro só cria o Usuario; sem este comando, a
 * homologação não tem como dar uma Fazenda a ninguém.
 */
class CriarFazendaComandoTest extends TestCase
{
    use RefreshDatabase;

    public function test_cria_fazenda_e_liga_o_usuario_como_dono(): void
    {
        $usuario = app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');

        $this->artisan('fazenda:criar', ['identificador' => 'jose@fazenda.com', 'nome' => 'Fazenda Alegria', '--estado' => 'mt'])
            ->expectsOutputToContain('"Fazenda Alegria" criada; José é dono.')
            ->assertSuccessful();

        $fazenda = Fazenda::sole();
        $this->assertSame('Fazenda Alegria', $fazenda->nome);
        $this->assertSame('MT', $fazenda->estado);
        $this->assertFalse((bool) $fazenda->ativo, 'Fazenda nova nasce despublicada');
        $this->assertTrue($usuario->temRelacaoComFazenda($fazenda->id));
        $this->assertSame('dono', Papel::sole()->papel);
    }

    public function test_acha_o_usuario_pelo_celular(): void
    {
        $usuario = app(AuthService::class)->registrar('Maria', null, '65999990000', 'senha123');

        $this->artisan('fazenda:criar', ['identificador' => '65999990000', 'nome' => 'Sítio Boa Vista'])
            ->assertSuccessful();

        $this->assertTrue($usuario->temRelacaoComFazenda(Fazenda::sole()->id));
        $this->assertNull(Fazenda::sole()->estado);
    }

    /** Prova de ponta a ponta: depois do comando, o login já devolve a Fazenda pro frontend. */
    public function test_login_depois_do_comando_traz_a_fazenda(): void
    {
        app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        $this->artisan('fazenda:criar', ['identificador' => 'jose@fazenda.com', 'nome' => 'Fazenda Alegria']);

        $this->withHeader('Origin', 'https://homolog.bovino.agr.br')->postJson('/api/auth/login', ['identificador' => 'jose@fazenda.com', 'senha' => 'senha123'])
            ->assertStatus(200)
            ->assertJsonPath('usuario.papeis.0.fazenda.nome', 'Fazenda Alegria');
    }

    public function test_usuario_inexistente_falha_sem_criar_nada(): void
    {
        $this->artisan('fazenda:criar', ['identificador' => 'ninguem@fazenda.com', 'nome' => 'Fazenda Fantasma'])
            ->expectsOutputToContain('Nenhum usuário com o identificador ninguem@fazenda.com')
            ->assertFailed();

        $this->assertSame(0, Fazenda::count());
    }

    public function test_nome_vazio_e_estado_invalido_sao_recusados(): void
    {
        app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');

        $this->artisan('fazenda:criar', ['identificador' => 'jose@fazenda.com', 'nome' => '   '])->assertFailed();
        $this->artisan('fazenda:criar', ['identificador' => 'jose@fazenda.com', 'nome' => 'Fazenda Alegria', '--estado' => 'Mato Grosso'])->assertFailed();

        $this->assertSame(0, Fazenda::count());
        $this->assertSame(0, Papel::count());
    }

    public function test_segunda_fazenda_do_mesmo_usuario_avisa(): void
    {
        app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        $this->artisan('fazenda:criar', ['identificador' => 'jose@fazenda.com', 'nome' => 'Fazenda Alegria']);

        $this->artisan('fazenda:criar', ['identificador' => 'jose@fazenda.com', 'nome' => 'Fazenda Esperança'])
            ->expectsOutputToContain('já tinha 1 outra(s) Fazenda(s)')
            ->assertSuccessful();

        $this->assertSame(2, Papel::count());
    }

    public function test_estado_grava_o_horario_dele(): void
    {
        app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');

        $this->artisan('fazenda:criar', ['identificador' => 'jose@fazenda.com', 'nome' => 'Fazenda Sul', '--estado' => 'MS'])->assertSuccessful();

        $this->assertSame('America/Campo_Grande', Fazenda::sole()->fuso);
    }

    public function test_sem_estado_o_horario_e_o_de_brasilia(): void
    {
        app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');

        $this->artisan('fazenda:criar', ['identificador' => 'jose@fazenda.com', 'nome' => 'Sítio'])->assertSuccessful();

        $this->assertSame('America/Sao_Paulo', Fazenda::sole()->fuso);
    }

    public function test_amazonas_com_horario_grava_a_escolha(): void
    {
        app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');

        $this->artisan('fazenda:criar', ['identificador' => 'jose@fazenda.com', 'nome' => 'Fazenda Oeste', '--estado' => 'AM', '--horario' => 'oeste'])->assertSuccessful();
        $this->artisan('fazenda:criar', ['identificador' => 'jose@fazenda.com', 'nome' => 'Fazenda Capital', '--estado' => 'AM', '--horario' => 'manaus'])->assertSuccessful();

        $this->assertSame('America/Eirunepe', Fazenda::where('nome', 'Fazenda Oeste')->sole()->fuso);
        $this->assertSame('America/Manaus', Fazenda::where('nome', 'Fazenda Capital')->sole()->fuso);
    }

    public function test_amazonas_sem_horario_falha_sem_criar_nada(): void
    {
        app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');

        $this->artisan('fazenda:criar', ['identificador' => 'jose@fazenda.com', 'nome' => 'Fazenda Oeste', '--estado' => 'AM'])
            ->expectsOutputToContain('No Amazonas, diga o horário: --horario=manaus ou --horario=oeste.')
            ->assertFailed();

        $this->assertSame(0, Fazenda::count());
        $this->assertSame(0, Papel::count());
    }

    public function test_uf_que_nao_existe_falha_sem_criar_nada(): void
    {
        app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');

        $this->artisan('fazenda:criar', ['identificador' => 'jose@fazenda.com', 'nome' => 'Fazenda X', '--estado' => 'XX'])
            ->expectsOutputToContain('Escolha o estado.')
            ->assertFailed();

        $this->assertSame(0, Fazenda::count());
        $this->assertSame(0, Papel::count());
    }

    /** DA10: o comando passa pelo serviço, sem exigir o e-mail confirmado (ferramenta da agência). */
    public function test_com_documento_liga_o_titular_e_nao_exige_o_email_confirmado(): void
    {
        $usuario = app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        $this->assertNull(Usuario::findOrFail($usuario->id)->email_confirmado_em);

        $this->artisan('fazenda:criar', ['identificador' => 'jose@fazenda.com', 'nome' => 'Fazenda Titular', '--estado' => 'GO', '--documento' => '529.982.247-25'])
            ->assertSuccessful();

        $fazenda = Fazenda::sole();
        $titular = Titular::sole();
        $this->assertSame('52998224725', $titular->documento);
        $this->assertSame('cpf', $titular->tipo_documento);
        $this->assertSame($titular->id, $fazenda->titular_id);
        $this->assertDatabaseHas('fazendas', ['id' => $fazenda->id, 'criada_por_id' => $usuario->id]);
        $this->assertSame(1, EventoDominio::where('tipo', 'fazenda_criada')->where('fazenda_id', $fazenda->id)->count());
    }

    public function test_sem_documento_a_fazenda_nasce_sem_titular_e_com_o_evento(): void
    {
        app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');

        $this->artisan('fazenda:criar', ['identificador' => 'jose@fazenda.com', 'nome' => 'Fazenda Sem Titular'])->assertSuccessful();

        $this->assertNull(Fazenda::sole()->titular_id);
        $this->assertSame(0, Titular::count());
        $this->assertSame(1, EventoDominio::where('tipo', 'fazenda_criada')->count());
    }

    public function test_documento_com_digito_errado_falha_sem_criar_nada(): void
    {
        app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');

        $this->artisan('fazenda:criar', ['identificador' => 'jose@fazenda.com', 'nome' => 'Fazenda X', '--documento' => '39053344706'])
            ->expectsOutputToContain('CPF ou CNPJ inválido.')
            ->assertFailed();

        $this->assertSame(0, Fazenda::count());
        $this->assertSame(0, Papel::count());
        $this->assertSame(0, Titular::count());
    }

    public function test_documento_de_titular_de_outra_conta_ou_com_kyc_falha_como_na_api(): void
    {
        config(['bovino.email.suporte' => 'ajuda@bovino.test']);
        $maria = app(AuthService::class)->registrar('Maria', 'maria@fazenda.com', null, 'senha123');
        app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');

        $this->artisan('fazenda:criar', ['identificador' => 'maria@fazenda.com', 'nome' => 'Fazenda da Maria', '--documento' => '86288366757'])->assertSuccessful();
        $comKyc = Titular::create(['documento' => '12345678909', 'tipo_documento' => 'cpf']);
        Kyc::create(['titular_id' => $comKyc->id, 'status' => 'aprovado', 'verificado_em' => now()]);

        foreach (['86288366757', '12345678909'] as $documento) {
            $this->artisan('fazenda:criar', ['identificador' => 'jose@fazenda.com', 'nome' => 'Fazenda do José', '--documento' => $documento])
                ->expectsOutputToContain('Este CPF ou CNPJ já é titular de uma fazenda de outra conta. Para usar este documento, fale com o suporte: ajuda@bovino.test.')
                ->assertFailed();
        }

        $this->assertSame(1, Fazenda::count());
        $this->assertSame($maria->id, Papel::sole()->usuario_id);
    }
}
