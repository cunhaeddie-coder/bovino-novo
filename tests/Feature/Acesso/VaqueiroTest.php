<?php

namespace Tests\Feature\Acesso;

use App\Exceptions\FazendaNaoEncontrada;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\Acesso;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\Feature\VerticalEquipe\Apoio\ApoioDaEquipe;
use Tests\TestCase;

/**
 * Pacote 7 (LVQ1): o papel vaqueiro. A guarda do `Papel` o aceita, `Papel::NO_CAMPO` e `garantirCampo` o incluem, e o `QUEM_OPERA` não
 * (o vaqueiro fica fora do `garantirOperar`). O `fazendasDe` e o `eu` mostram o papel.
 */
class VaqueiroTest extends TestCase
{
    use ApoioDaEquipe, RefreshDatabase;

    public function test_a_guarda_do_papel_aceita_o_vaqueiro_e_diz_a_frase_nova(): void
    {
        $ana = $this->gente('Ana Ribeiro', 'ana.ribeiro@exemplo.test');
        $zeca = $this->gente('José Pereira', 'jose.pereira@exemplo.test');
        $fazenda = $this->fazendaDaDona($ana);

        $papel = Papel::create(['usuario_id' => $zeca->id, 'fazenda_id' => $fazenda->id, 'papel' => 'vaqueiro']);
        $this->assertSame('vaqueiro', $papel->fresh()->papel);

        try {
            Papel::create(['usuario_id' => $ana->id, 'fazenda_id' => $fazenda->id + 1, 'papel' => 'peao']);
            $this->fail('o papel desconhecido deveria recusar');
        } catch (LogicException $erro) {
            $this->assertSame('O papel na fazenda é dono, gerente ou vaqueiro.', $erro->getMessage());
        }
    }

    public function test_as_listas_de_papel_do_vaqueiro(): void
    {
        $this->assertSame(['dono', 'gerente', 'vaqueiro'], Papel::NO_CAMPO);
        $this->assertSame(['dono', 'gerente'], Papel::QUEM_OPERA);
    }

    public function test_o_acesso_do_campo_passa_o_vaqueiro_e_o_operar_nao(): void
    {
        $ana = $this->gente('Ana Ribeiro', 'ana.ribeiro@exemplo.test');
        $beto = $this->gente('Beto Lima', 'beto.lima@exemplo.test');
        $zeca = $this->gente('José Pereira', 'jose.pereira@exemplo.test');
        $fora = $this->gente('Fora Silva', 'fora.silva@exemplo.test');
        $fazenda = $this->fazendaDaDona($ana);
        $this->papelDe($beto, $fazenda, 'gerente');
        $papelDoZeca = $this->papelDe($zeca, $fazenda, 'vaqueiro');
        $acesso = app(Acesso::class);

        foreach ([$ana, $beto, $zeca] as $quem) {
            $acesso->garantirCampo($quem->id, $fazenda->id);
        }
        $this->assertTrue($acesso->temPapel($zeca->id, $fazenda->id, ['vaqueiro']));
        $this->assertFalse($zeca->temRelacaoComFazenda($fazenda->id), 'o vaqueiro não opera');

        foreach ([fn () => $acesso->garantirOperar($zeca->id, $fazenda->id), fn () => $acesso->garantirDono($zeca->id, $fazenda->id), fn () => $acesso->garantirCampo($fora->id, $fazenda->id)] as $chama) {
            $this->assertThrows($chama, FazendaNaoEncontrada::class);
        }

        // O vaqueiro tirado perde o campo na hora.
        $this->encerrar($papelDoZeca);
        $this->assertThrows(fn () => $acesso->garantirCampo($zeca->id, $fazenda->id), FazendaNaoEncontrada::class);
    }

    public function test_o_vaqueiro_em_duas_fazendas_aparece_no_fazendas_de_e_no_eu_com_o_papel(): void
    {
        $ana = $this->gente('Ana Ribeiro', 'ana.ribeiro@exemplo.test');
        $rui = $this->gente('Rui Alves', 'rui.alves@exemplo.test');
        $zeca = $this->gente('José Pereira', 'jose.pereira@exemplo.test');
        $boa = $this->fazendaDaDona($ana, 'Fazenda Boa Esperança');
        $santa = $this->fazendaDaDona($rui, 'Fazenda Santa Rita', 'MT', '11144477735');
        $this->papelDe($zeca, $boa, 'vaqueiro');
        $this->papelDe($zeca, $santa, 'vaqueiro');

        $this->assertSame(
            [['id' => $boa->id, 'nome' => 'Fazenda Boa Esperança', 'estado' => 'GO', 'papel' => 'vaqueiro'], ['id' => $santa->id, 'nome' => 'Fazenda Santa Rita', 'estado' => 'MT', 'papel' => 'vaqueiro']],
            app(Acesso::class)->fazendasDe($zeca->id)->all(),
        );

        $this->como($zeca);
        $eu = $this->getJson('/api/auth/eu')->assertOk();
        $this->assertSame(['vaqueiro', 'vaqueiro'], collect($eu->json('usuario.papeis'))->pluck('papel')->all());
        $this->assertEqualsCanonicalizing([$boa->id, $santa->id], collect($eu->json('fazendas'))->pluck('id')->all());
    }

    public function test_o_vaqueiro_tem_a_recusa_uniforme_nas_rotas_de_operar(): void
    {
        $ana = $this->gente('Ana Ribeiro', 'ana.ribeiro@exemplo.test');
        $zeca = $this->gente('José Pereira', 'jose.pereira@exemplo.test');
        $fazenda = $this->fazendaDaDona($ana);
        $this->papelDe($zeca, $fazenda, 'vaqueiro');

        $this->como($zeca);
        $this->assertRecusaUniforme($this->getJson("/api/fornecedores?fazenda_id={$fazenda->id}"), 'o vaqueiro na lista de fornecedores');
        $this->assertRecusaUniforme($this->getJson("/api/fazendas/{$fazenda->id}/equipe"), 'o vaqueiro na equipe');
    }

    public function test_o_usuario_nasce_sem_papel_de_vaqueiro_quando_nao_ha_convite(): void
    {
        $this->assertSame(0, Papel::where('papel', 'vaqueiro')->count());
        $this->assertInstanceOf(Usuario::class, $this->gente('Sem Papel', 'sem.papel@exemplo.test'));
    }
}
