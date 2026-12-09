<?php

namespace Tests\Feature\VerticalConta;

use App\Mail\PedidoDeExclusao;
use App\Models\EventoConta;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Usuario;
use App\Support\Genero;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\VerticalConta\Apoio\AjudaDaConta;
use Tests\TestCase;

/**
 * Pedido de exclusão dos dados (DA6 do PLAN.md da etapa 3, item 3): grava o pedido e o evento, avisa o suporte,
 * não duplica em 24 horas e não apaga nada (INV-025).
 */
class PedidoExclusaoTest extends TestCase
{
    use AjudaDaConta, RefreshDatabase;

    private const SUPORTE = 'suporte@bovino.exemplo.test';

    private Usuario $ana;

    private Usuario $bia;

    private Fazenda $fazenda;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['bovino.email.suporte' => self::SUPORTE]);
        $this->ana = $this->pessoa('Ana Ribeiro', 'ana.ribeiro@exemplo.test');
        $this->bia = $this->pessoa('Bia Campos', 'bia.campos@exemplo.test', 'senha-da-bia-9');
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Boa Esperança']);
        Papel::create(['usuario_id' => $this->ana->id, 'fazenda_id' => $this->fazenda->id, 'papel' => 'dono']);
        Sanctum::actingAs($this->ana, ['*']);
    }

    private function pedir(array $corpo = [])
    {
        return $this->postJson('/api/conta/pedido-exclusao', $corpo);
    }

    public function test_grava_o_pedido_o_evento_e_manda_o_e_mail_ao_suporte(): void
    {
        $this->pedir(['motivo' => 'Não uso mais o sistema.'])->assertSuccessful();

        $pedido = DB::table('pedidos_exclusao')->sole();
        $this->assertSame($this->ana->id, $pedido->usuario_id);
        $this->assertSame('Não uso mais o sistema.', $pedido->motivo);
        $this->assertSame('recebido', $pedido->situacao);

        $evento = EventoConta::where('usuario_id', $this->ana->id)->sole();
        $this->assertSame('exclusao_de_dados_pedida', $evento->tipo);
        $this->assertSame($this->ana->id, $evento->autor_id);

        Mail::assertSent(PedidoDeExclusao::class, 1);
        Mail::assertSent(PedidoDeExclusao::class, fn (PedidoDeExclusao $mail) => $mail->hasTo(self::SUPORTE));
        Mail::assertNotSent(PedidoDeExclusao::class, fn (PedidoDeExclusao $mail) => $mail->hasTo('ana.ribeiro@exemplo.test'));
    }

    public function test_o_motivo_e_opcional(): void
    {
        $this->pedir()->assertSuccessful();

        $pedido = DB::table('pedidos_exclusao')->sole();
        $this->assertNull($pedido->motivo);
        Mail::assertSent(PedidoDeExclusao::class, 1);
    }

    public function test_o_e_mail_diz_quem_pediu_e_o_motivo(): void
    {
        $this->pedir(['motivo' => 'Vendi a fazenda em outubro.'])->assertSuccessful();

        Mail::assertSent(PedidoDeExclusao::class, function (PedidoDeExclusao $mail) {
            $texto = $mail->render();

            return str_contains($texto, 'ana.ribeiro@exemplo.test')
                && str_contains($texto, 'Ana Ribeiro')
                && str_contains($texto, 'Vendi a fazenda em outubro.');
        });
    }

    public function test_o_e_mail_traz_o_papel_pelo_genero_da_conta(): void
    {
        $outra = Fazenda::create(['nome' => 'Fazenda do Vale']);
        Papel::create(['usuario_id' => $this->ana->id, 'fazenda_id' => $outra->id, 'papel' => 'gerente']);
        Papel::create(['usuario_id' => $this->bia->id, 'fazenda_id' => $this->fazenda->id, 'papel' => 'dono']);

        // Conta feminina.
        $this->ana->forceFill(['genero' => 'feminino'])->save();
        $this->pedir(['motivo' => 'Pedido da conta feminina.'])->assertSuccessful();
        $dona = mb_strtolower(Genero::papel('dono', 'feminino'));
        Mail::assertSent(PedidoDeExclusao::class, fn (PedidoDeExclusao $mail) => str_contains($mail->render(), "Fazenda Boa Esperança ({$dona})")
            && str_contains($mail->render(), 'Fazenda do Vale ('.mb_strtolower(Genero::papel('gerente', 'feminino')).')'));

        // Conta sem gênero.
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->bia, ['*']);
        $this->pedir(['motivo' => 'Pedido da conta sem gênero.'])->assertSuccessful();
        $semGenero = mb_strtolower(Genero::papel('dono', null));
        Mail::assertSent(PedidoDeExclusao::class, fn (PedidoDeExclusao $mail) => str_contains($mail->render(), "Fazenda Boa Esperança ({$semGenero})")
            && str_contains($mail->render(), 'Pedido da conta sem gênero.'));
        $this->assertNotSame($dona, $semGenero, 'o teste só vale se os dois nomes diferem');
    }

    public function test_o_segundo_pedido_em_24_horas_devolve_o_mesmo_sem_duplicar(): void
    {
        $primeiro = $this->pedir(['motivo' => 'Primeiro motivo.'])->assertSuccessful();

        $this->travel(23)->hours();
        $segundo = $this->pedir(['motivo' => 'Segundo motivo, diferente.'])->assertSuccessful();

        $this->assertSame($primeiro->json(), $segundo->json());
        $this->assertSame(1, DB::table('pedidos_exclusao')->count());
        $this->assertSame('Primeiro motivo.', DB::table('pedidos_exclusao')->value('motivo'));
        $this->assertSame(1, EventoConta::where('tipo', 'exclusao_de_dados_pedida')->count());
        Mail::assertSent(PedidoDeExclusao::class, 1);
    }

    public function test_passadas_as_24_horas_um_pedido_novo_nasce(): void
    {
        $this->pedir(['motivo' => 'Primeiro motivo.'])->assertSuccessful();

        $this->travel(25)->hours();
        $this->pedir(['motivo' => 'Segundo motivo, depois de um dia.'])->assertSuccessful();

        $this->assertSame(2, DB::table('pedidos_exclusao')->where('usuario_id', $this->ana->id)->count());
        $this->assertSame(2, EventoConta::where('tipo', 'exclusao_de_dados_pedida')->count());
        Mail::assertSent(PedidoDeExclusao::class, 2);
    }

    public function test_o_pedido_de_uma_pessoa_nao_segura_o_de_outra(): void
    {
        $this->pedir(['motivo' => 'Pedido da Ana.'])->assertSuccessful();

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->bia, ['*']);
        $this->pedir(['motivo' => 'Pedido da Bia.'])->assertSuccessful();

        $this->assertSame(2, DB::table('pedidos_exclusao')->count());
        $this->assertSame('Pedido da Bia.', DB::table('pedidos_exclusao')->where('usuario_id', $this->bia->id)->value('motivo'));
        $this->assertSame(1, EventoConta::where('usuario_id', $this->bia->id)->count());
        Mail::assertSent(PedidoDeExclusao::class, 2);
    }

    public function test_nenhuma_linha_da_conta_nem_da_fazenda_some(): void
    {
        $antes = [
            'usuarios' => DB::table('usuarios')->count(),
            'fazendas' => DB::table('fazendas')->count(),
            'papeis' => DB::table('papeis')->count(),
        ];
        $this->assertSame(['usuarios' => 2, 'fazendas' => 1, 'papeis' => 1], $antes);

        $this->pedir(['motivo' => 'Quero que apaguem tudo.'])->assertSuccessful();

        foreach ($antes as $tabela => $quantas) {
            $this->assertSame($quantas, DB::table($tabela)->count(), "A tabela {$tabela} não pode perder linha.");
        }
        $this->assertSame('Ana Ribeiro', $this->ana->fresh()->nome);
        $this->assertSame('ana.ribeiro@exemplo.test', $this->ana->fresh()->email);
        $this->assertSame('Fazenda Boa Esperança', $this->fazenda->fresh()->nome);
        $this->assertNotNull(Papel::where('usuario_id', $this->ana->id)->first());
    }

    public function test_pede_login_e_nada_nasce_sem_ele(): void
    {
        $this->app['auth']->forgetGuards();
        // Sanctum::actingAs deixa o usuário no guard; o forgetGuards acima basta, mas o container guarda o usuário resolvido.
        $this->app->forgetInstance('auth.driver');

        $this->withHeader('Authorization', '')->postJson('/api/conta/pedido-exclusao', ['motivo' => 'Sem login.'])->assertStatus(401);

        $this->assertSame(0, DB::table('pedidos_exclusao')->count());
        Mail::assertNothingSent();
    }

    public function test_um_usuario_id_no_corpo_e_ignorado(): void
    {
        $this->pedir(['motivo' => 'Só a minha conta.', 'usuario_id' => $this->bia->id])->assertSuccessful();

        $pedido = DB::table('pedidos_exclusao')->sole();
        $this->assertSame($this->ana->id, $pedido->usuario_id);
        $this->assertSame(0, EventoConta::where('usuario_id', $this->bia->id)->count());
        $this->assertSame(1, EventoConta::where('usuario_id', $this->ana->id)->count());
    }

    public function test_motivo_longo_demais_recusa_e_nada_nasce(): void
    {
        $this->pedir(['motivo' => str_repeat('a', 2001)])->assertStatus(422)->assertJsonValidationErrors('motivo');

        $this->assertSame(0, DB::table('pedidos_exclusao')->count());
        Mail::assertNothingSent();
    }

    public function test_o_pedido_aparece_no_historico_da_conta(): void
    {
        $this->pedir(['motivo' => 'Quero sair.'])->assertSuccessful();

        $this->getJson('/api/conta')->assertOk()
            ->assertJsonPath('historico.0.texto', 'Pedido de exclusão dos dados enviado')
            ->assertJsonPath('historico.0.pela_agencia', false);
    }
}
