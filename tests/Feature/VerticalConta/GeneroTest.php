<?php

namespace Tests\Feature\VerticalConta;

use App\Models\EventoConta;
use App\Models\Usuario;
use App\Support\Genero;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\Feature\VerticalConta\Apoio\AjudaDaConta;
use Tests\TestCase;

/**
 * O gênero da conta (DA8c, item 3): a troca na Minha conta, a leitura nas três respostas, a guarda do modelo e o
 * nome do papel. É o único teste da API com o nome do papel escrito (o resto usa `Genero::papel()`).
 */
class GeneroTest extends TestCase
{
    use AjudaDaConta, RefreshDatabase;

    private Usuario $ana;

    private Usuario $bia;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['sanctum.stateful' => ['homolog.bovino.agr.br']]);
        $this->ana = $this->pessoa('Ana Ribeiro', 'ana.ribeiro@exemplo.test', 'senha-antiga-1');
        $this->bia = $this->pessoa('Bia Campos', 'bia.campos@exemplo.test', 'senha-da-bia-9');
        Sanctum::actingAs($this->ana, ['*']);
    }

    public function test_troca_de_nulo_para_feminino_e_de_feminino_para_masculino_gravando_o_evento(): void
    {
        $this->putJson('/api/conta/genero', ['genero' => 'feminino'])
            ->assertOk()->assertExactJson(['usuario' => ['id' => $this->ana->id, 'genero' => 'feminino']]);
        $this->assertSame('feminino', $this->ana->fresh()->genero);

        $this->putJson('/api/conta/genero', ['genero' => 'masculino'])
            ->assertOk()->assertExactJson(['usuario' => ['id' => $this->ana->id, 'genero' => 'masculino']]);
        $this->assertSame('masculino', $this->ana->fresh()->genero);

        $eventos = EventoConta::where('usuario_id', $this->ana->id)->where('tipo', 'genero_trocado')->orderBy('id')->get();
        $this->assertCount(2, $eventos);
        $this->assertSame(['antes' => null, 'depois' => 'feminino'], $eventos[0]->dados);
        $this->assertSame(['antes' => 'feminino', 'depois' => 'masculino'], $eventos[1]->dados);
        $this->assertSame($this->ana->id, $eventos[0]->autor_id);

        $this->getJson('/api/conta')
            ->assertJsonPath('historico.0.texto', 'Gênero trocado para Masculino')
            ->assertJsonPath('historico.1.texto', 'Gênero trocado para Feminino');
    }

    public function test_o_mesmo_valor_responde_200_sem_gravar_evento(): void
    {
        $this->ana->forceFill(['genero' => 'feminino'])->save();

        $this->putJson('/api/conta/genero', ['genero' => 'feminino'])
            ->assertOk()->assertJsonPath('usuario.genero', 'feminino');

        $this->assertSame(0, EventoConta::where('tipo', 'genero_trocado')->count());
    }

    public function test_sem_valor_ou_com_outro_valor_recusa_sem_mudar_nada(): void
    {
        $this->ana->forceFill(['genero' => 'feminino'])->save();

        foreach ([[], ['genero' => 'outro'], ['genero' => ''], ['genero' => null], ['genero' => ['masculino']], ['genero' => 'Masculino']] as $corpo) {
            $this->putJson('/api/conta/genero', $corpo)->assertStatus(422)->assertExactJson(['mensagem' => 'Escolha o gênero.']);
        }

        $this->assertSame('feminino', $this->ana->fresh()->genero);
        $this->assertSame(0, EventoConta::where('tipo', 'genero_trocado')->count());
    }

    public function test_um_usuario_id_de_outra_conta_no_corpo_e_ignorado(): void
    {
        $this->putJson('/api/conta/genero', ['genero' => 'masculino', 'usuario_id' => $this->bia->id])->assertOk();

        $this->assertSame('masculino', $this->ana->fresh()->genero);
        $this->assertNull($this->bia->fresh()->genero);
        $this->assertSame(0, EventoConta::where('usuario_id', $this->bia->id)->count());
        $this->assertSame(1, EventoConta::where('usuario_id', $this->ana->id)->where('tipo', 'genero_trocado')->count());
    }

    public function test_sem_login_responde_401(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('auth.driver');

        $this->withHeader('Authorization', '')->putJson('/api/conta/genero', ['genero' => 'feminino'])->assertStatus(401);
        $this->assertNull($this->ana->fresh()->genero);
    }

    public function test_o_genero_sai_no_eu_no_login_e_na_conta_nos_tres_estados(): void
    {
        $estados = [
            'feminino' => $this->pessoa('Clara Dias', 'clara.dias@exemplo.test', 'senha-da-clara-5'),
            'masculino' => $this->pessoa('Davi Neves', 'davi.neves@exemplo.test', 'senha-do-davi-6'),
            'nulo' => $this->pessoa('Eva Costa', 'eva.costa@exemplo.test', 'senha-da-eva-8'),
        ];
        $estados['feminino']->forceFill(['genero' => 'feminino'])->save();
        $estados['masculino']->forceFill(['genero' => 'masculino'])->save();

        foreach ($estados as $esperado => $conta) {
            $esperado = $esperado === 'nulo' ? null : $esperado;
            $this->app['auth']->forgetGuards();
            Sanctum::actingAs($conta, ['*']);

            $this->getJson('/api/auth/eu')->assertOk()->assertJsonPath('usuario.genero', $esperado);
            $this->getJson('/api/conta')->assertOk()->assertJsonPath('usuario.genero', $esperado);
        }

        // O login do site vem depois: cada um começa sem sessão (comoSite zera o container).
        foreach ($estados as $esperado => $conta) {
            $esperado = $esperado === 'nulo' ? null : $esperado;
            $this->comoSite()->postJson('/api/auth/login', ['identificador' => $conta->email, 'senha' => $this->senhaDe($conta)])
                ->assertOk()->assertJsonPath('usuario.genero', $esperado);
        }
    }

    private function senhaDe(Usuario $conta): string
    {
        return ['clara.dias@exemplo.test' => 'senha-da-clara-5', 'davi.neves@exemplo.test' => 'senha-do-davi-6', 'eva.costa@exemplo.test' => 'senha-da-eva-8'][$conta->email];
    }

    public function test_o_modelo_recusa_um_valor_fora_dos_dois_ao_criar_e_ao_gravar(): void
    {
        try {
            Usuario::create(['nome' => 'Fabio Souza', 'email' => 'fabio.souza@exemplo.test', 'genero' => 'outro']);
            $this->fail('Devia recusar o gênero "outro" ao criar.');
        } catch (LogicException) {
            $this->assertSame(0, Usuario::where('email', 'fabio.souza@exemplo.test')->count());
        }

        $this->expectException(LogicException::class);
        try {
            $this->ana->forceFill(['genero' => 'Feminino'])->save();
        } finally {
            $this->assertNull($this->ana->fresh()->genero);
        }
    }

    public function test_o_modelo_aceita_nulo_masculino_e_feminino(): void
    {
        foreach ([null, 'masculino', 'feminino'] as $i => $valor) {
            $conta = Usuario::create(['nome' => 'Gil Rocha', 'email' => "gil{$i}.rocha@exemplo.test", 'genero' => $valor]);
            $this->assertSame($valor, $conta->fresh()->genero);
        }
    }

    public function test_a_mencao_geral_e_o_unico_do_papel_seguem_o_genero(): void
    {
        $this->assertSame('produtor', Genero::mencaoGeral('dono'));
        $this->assertSame('gerente', Genero::mencaoGeral('gerente'));

        $this->assertSame('o único produtor', Genero::unico('dono', 'masculino'));
        $this->assertSame('a única produtora', Genero::unico('dono', 'feminino'));
        $this->assertSame('o único produtor', Genero::unico('dono', null), 'sem gênero, o masculino');
        $this->assertSame('o único gerente', Genero::unico('gerente', 'masculino'));
    }

    public function test_o_nome_do_papel_e_o_rotulo(): void
    {
        $this->assertSame('Produtor', Genero::papel('dono', 'masculino'));
        $this->assertSame('Produtora', Genero::papel('dono', 'feminino'));
        $this->assertSame('Produtor', Genero::papel('dono', null));
        foreach (['masculino', 'feminino', null] as $genero) {
            $this->assertSame('Gerente', Genero::papel('gerente', $genero));
        }

        $this->assertSame('Masculino', Genero::rotulo('masculino'));
        $this->assertSame('Feminino', Genero::rotulo('feminino'));
        $this->assertSame('Não informado', Genero::rotulo(null));
    }

    public function test_o_vaqueiro_e_a_vaqueira_seguem_o_genero(): void
    {
        $this->assertSame('Vaqueiro', Genero::papel('vaqueiro', 'masculino'));
        $this->assertSame('Vaqueira', Genero::papel('vaqueiro', 'feminino'));
        $this->assertSame('Vaqueiro', Genero::papel('vaqueiro', null), 'sem gênero, o masculino');
        $this->assertSame('vaqueiro', Genero::mencaoGeral('vaqueiro'));
    }
}
