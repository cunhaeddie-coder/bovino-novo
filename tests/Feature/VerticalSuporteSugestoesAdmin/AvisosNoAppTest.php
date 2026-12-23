<?php

namespace Tests\Feature\VerticalSuporteSugestoesAdmin;

use App\Models\Fazenda;
use App\Models\Notificacao;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\Avisos;
use App\Services\ConversaSuporteService;
use App\Services\OutboxService;
use App\Services\SugestaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** E5-A3.08 (AVI1, AS1, AP1): o sino. */
class AvisosNoAppTest extends TestCase
{
    use RefreshDatabase;

    private Usuario $ana;

    private Usuario $joao;

    private Usuario $vaqueiro;

    private Fazenda $cachoeira;

    private Avisos $avisos;

    protected function setUp(): void
    {
        parent::setUp();
        $this->avisos = app(Avisos::class);
        $this->ana = $this->pessoa('Ana');
        $this->joao = $this->pessoa('João');
        $this->vaqueiro = $this->pessoa('Zeca');
        $this->cachoeira = Fazenda::create(['nome' => 'Cachoeira', 'estado' => 'GO']);
        $this->papel($this->ana, $this->cachoeira, 'dono');
        $this->papel($this->joao, $this->cachoeira, 'gerente');
        $this->papel($this->vaqueiro, $this->cachoeira, 'vaqueiro');
    }

    private function pessoa(string $nome): Usuario
    {
        return Usuario::create(['nome' => $nome, 'eh_administrador' => false]);
    }

    private function papel(Usuario $pessoa, Fazenda $fazenda, string $papel): void
    {
        Papel::create(['usuario_id' => $pessoa->id, 'fazenda_id' => $fazenda->id, 'papel' => $papel]);
    }

    private function aviso(Usuario $pessoa, string $fato, ?int $fazendaId = null): Notificacao
    {
        $this->avisos->criar([$pessoa->id], $fato, 'teste', "Aviso {$fato}", '/titular?titular=1', $fazendaId);

        return Notificacao::where('chave_do_aviso', "{$fato}:u{$pessoa->id}")->sole();
    }

    private function ler(Usuario $pessoa, string $consulta = ''): array
    {
        app('auth')->forgetGuards();

        return $this->actingAs($pessoa, 'sanctum')->getJson('/api/avisos'.$consulta)->assertOk()->json();
    }

    private function mensagens(array $resposta): array
    {
        return array_column($resposta['avisos'], 'mensagem');
    }

    public function test_cada_pessoa_ve_so_os_seus_do_mais_novo_ao_mais_antigo_e_nao_marca_o_de_outra(): void
    {
        $this->aviso($this->ana, 'um');
        $doJoao = $this->aviso($this->joao, 'dois');
        $this->aviso($this->ana, 'tres');

        $da = $this->ler($this->ana);
        $this->assertSame(['Aviso tres', 'Aviso um'], $this->mensagens($da));
        $this->assertSame(2, $da['nao_vistos']);
        $this->assertNull($da['proximo']);

        $this->actingAs($this->ana, 'sanctum')->postJson("/api/avisos/{$doJoao->id}/visto")->assertNotFound();
        $this->actingAs($this->ana, 'sanctum')->postJson('/api/avisos/999999/visto')->assertNotFound();
        $this->actingAs($this->ana, 'sanctum')->postJson('/api/avisos/marcar-vistos')->assertOk()->assertExactJson(['nao_vistos' => 0]);
        $this->assertNull($doJoao->fresh()->lida_em);
    }

    public function test_de_20_em_20_sem_repetir_quando_chega_um_novo_no_meio(): void
    {
        foreach (range(1, 23) as $n) {
            $this->aviso($this->ana, "n{$n}");
        }

        $primeira = $this->ler($this->ana);
        $this->assertCount(20, $primeira['avisos']);
        $this->assertSame('Aviso n23', $primeira['avisos'][0]['mensagem']);
        $this->aviso($this->ana, 'n24');

        $segunda = $this->ler($this->ana, '?antes_de='.$primeira['proximo']);

        $this->assertSame(['Aviso n3', 'Aviso n2', 'Aviso n1'], $this->mensagens($segunda));
        $this->assertNull($segunda['proximo']);
        $this->assertSame(24, $segunda['nao_vistos']);
    }

    public function test_marcar_todos_zera_e_eles_continuam_na_lista_e_o_visto_guarda_o_primeiro_instante(): void
    {
        $um = $this->aviso($this->ana, 'um');
        $this->aviso($this->ana, 'dois');
        $this->travelTo(now()->startOfSecond());
        $this->actingAs($this->ana, 'sanctum')->postJson("/api/avisos/{$um->id}/visto")->assertOk()->assertExactJson(['nao_vistos' => 1]);
        $primeiro = $um->fresh()->lida_em->toIso8601String();

        $this->travelTo(now()->addHour());
        $this->actingAs($this->ana, 'sanctum')->postJson("/api/avisos/{$um->id}/visto")->assertOk();
        $this->actingAs($this->ana, 'sanctum')->postJson('/api/avisos/marcar-vistos')->assertOk();

        $this->assertSame($primeiro, $um->fresh()->lida_em->toIso8601String());
        $depois = $this->ler($this->ana);
        $this->assertSame(0, $depois['nao_vistos']);
        $this->assertCount(2, $depois['avisos']);
        $this->assertNotNull($depois['avisos'][0]['visto_em']);
    }

    public function test_o_visto_ha_91_dias_sai_o_ha_89_fica_e_o_nao_visto_de_200_fica_sem_apagar_nada(): void
    {
        $hoje = now()->startOfSecond();
        $this->travelTo($hoje->copy()->subDays(200));
        $this->aviso($this->ana, 'nao-visto-200');
        $velho = $this->aviso($this->ana, 'visto-91');
        $novo = $this->aviso($this->ana, 'visto-89');
        $velho->forceFill(['lida_em' => $hoje->copy()->subDays(91)])->save();
        $novo->forceFill(['lida_em' => $hoje->copy()->subDays(89)])->save();
        $this->travelTo($hoje);

        $resposta = $this->ler($this->ana);

        $this->assertSame(['Aviso visto-89', 'Aviso nao-visto-200'], $this->mensagens($resposta));
        $this->assertSame(1, $resposta['nao_vistos']);
        $this->assertSame(3, Notificacao::count());
    }

    public function test_o_mesmo_fato_reprocessado_nao_cria_outro_aviso(): void
    {
        $this->assertSame(2, $this->avisos->criar([$this->ana->id, $this->joao->id, $this->ana->id], 'fato-5', 't', 'm', '/x'));
        $this->assertSame(0, $this->avisos->criar([$this->ana->id, $this->joao->id], 'fato-5', 't', 'm', '/x'));
        $this->assertSame(2, Notificacao::count());
    }

    public function test_o_vaqueiro_nao_recebe_aviso_do_marketplace_e_o_aviso_traz_o_nome_da_fazenda(): void
    {
        $this->assertSame(2, $this->avisos->aosQueOperam($this->cachoeira->id, 'proposta-9', 'proposta', 'Proposta nova', '/marketplace'));

        $this->assertSame(0, Notificacao::where('usuario_id', $this->vaqueiro->id)->count());
        $aviso = $this->ler($this->joao)['avisos'][0];
        $this->assertSame($this->cachoeira->id, $aviso['fazenda_id']);
        $this->assertSame('Cachoeira', $aviso['fazenda_nome']);
        $this->assertSame('/marketplace', $aviso['link']);
    }

    public function test_os_donos_do_titular_recebem_um_so_sem_fazenda_e_o_gerente_nenhum(): void
    {
        $titular = Titular::create(['tipo_documento' => 'cpf', 'documento' => '12345678909']);
        $paulo = $this->pessoa('Paulo');
        $barreiro = Fazenda::create(['nome' => 'Barreiro', 'estado' => 'GO', 'titular_id' => $titular->id]);
        $this->cachoeira->update(['titular_id' => $titular->id]);
        $this->papel($this->ana, $barreiro, 'dono');
        $this->papel($paulo, $barreiro, 'dono');

        $this->assertSame(2, $this->avisos->aosDonosDoTitular($titular->id, 'suspensao-1', 'verificacao', 'Suspensa', '/titular?titular=1'));

        $this->assertSame(0, Notificacao::where('usuario_id', $this->joao->id)->count());
        $aviso = $this->ler($paulo)['avisos'][0];
        $this->assertNull($aviso['fazenda_id']);
        $this->assertNull($aviso['fazenda_nome']);
    }

    public function test_suporte_e_sugestao_gravam_o_link_e_o_do_administrador_nao_aparece_no_sino(): void
    {
        $admin = Usuario::create(['nome' => 'Agência', 'eh_administrador' => true]);
        $sugestao = app(SugestaoService::class)->criar($this->ana->id, $this->cachoeira->id, 'Uma ideia', 'sug-1')['sugestao'];
        $conversa = app(ConversaSuporteService::class)->abrir($this->ana->id, $this->cachoeira->id, 'Uma dúvida', 'conv-1')['conversa'];
        app(SugestaoService::class)->responder($admin->id, $sugestao->id, 'Anotado');
        app(ConversaSuporteService::class)->responder($admin->id, $conversa->id, 'Resolvido');
        app(OutboxService::class)->processarPendentes();

        $this->assertSame(2, Notificacao::where('para_administrador', true)->count());
        $this->assertEmpty($this->ler($admin)['avisos']);
        $links = array_column($this->ler($this->ana)['avisos'], 'link');
        $this->assertEqualsCanonicalizing(["/suporte?sugestao={$sugestao->id}", "/suporte?conversa={$conversa->id}"], $links);
        $this->assertSame([$this->cachoeira->id, $this->cachoeira->id], array_column($this->ler($this->ana)['avisos'], 'fazenda_id'));
    }
}
