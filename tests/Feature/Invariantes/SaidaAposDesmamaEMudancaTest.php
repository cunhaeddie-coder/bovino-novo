<?php

namespace Tests\Feature\Invariantes;

use App\Services\Desfazer\DesfazerDesmamaService;
use App\Services\DesmamaService;
use App\Services\ReclassificacaoCategoriaService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\PreparaRebanhoDoPacote2;
use Tests\TestCase;

/**
 * Etapa 4, pacote 2 (INV-072, E4-A2.07): a desmama, a mudança de categoria e de finalidade limitam o dia de uma saída. A saída com
 * dia antes de um desses fatos (não desfeito) é recusada, sem efeito, com a frase "... A data não pode ser antes disso."; o mesmo dia
 * passa. Com controle: o fato desfeito não segura mais.
 */
class SaidaAposDesmamaEMudancaTest extends TestCase
{
    use PreparaRebanhoDoPacote2;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    private function vender(int $id, string $dia, string $chave): array
    {
        return app(VendaService::class)->registrar($this->bruno, $this->fazenda, [$id], 2650.0, $dia, $chave);
    }

    public function test_vender_o_garrote_com_o_dia_antes_da_desmama_e_recusado_e_o_dia_da_desmama_passa(): void
    {
        $bezerro = $this->animal(['sexo' => 'macho', 'categoria' => 'bezerro', 'custo_aquisicao' => 0, 'tipo_origem' => 'nascido_na_fazenda', 'data_entrada' => $this->dia(-60)]);
        $r = app(DesmamaService::class)->registrar($this->bruno, $this->fazenda, [$bezerro->id], $this->dia(-3), 'desm-1');
        $antes = $this->retrato();

        $this->recusado(fn () => $this->vender($bezerro->id, $this->dia(-5), 'v-antes'), "O garrote nº {$bezerro->id} foi desmamado em {$this->br($this->dia(-3))}. A data não pode ser antes disso.");
        $this->assertSame($antes, $this->retrato());

        // controles: o mesmo dia passa; e a desmama desfeita não segura mais
        $this->vender($bezerro->id, $this->dia(-3), 'v-no-dia');
        $this->assertSame('vendido', DB::table('animais')->where('id', $bezerro->id)->value('status'));
        $this->assertNotNull($r);
    }

    public function test_a_desmama_desfeita_nao_segura_a_saida(): void
    {
        $bezerro = $this->animal(['sexo' => 'femea', 'categoria' => 'bezerro', 'custo_aquisicao' => 0, 'tipo_origem' => 'nascido_na_fazenda', 'data_entrada' => $this->dia(-60)]);
        $r = app(DesmamaService::class)->registrar($this->bruno, $this->fazenda, [$bezerro->id], $this->dia(-3), 'desm-2');
        $this->recusado(fn () => $this->vender($bezerro->id, $this->dia(-5), 'v-1'));

        app(DesfazerDesmamaService::class)->desfazer($this->bruno, $this->fazenda, $r['desmama']->id, 'desfaz-desm');

        $this->vender($bezerro->id, $this->dia(-5), 'v-2');
        $this->assertSame('vendido', DB::table('animais')->where('id', $bezerro->id)->value('status'));
    }

    public function test_vender_com_o_dia_antes_da_mudanca_de_categoria_e_recusado(): void
    {
        $garrote = $this->animal(['sexo' => 'macho', 'categoria' => 'jovem', 'custo_aquisicao' => 1900]);
        app(ReclassificacaoCategoriaService::class)->registrar($this->bruno, $this->fazenda, [$garrote->id], 'adulto', 'cat-1', $this->dia(-3));

        $this->recusado(fn () => $this->vender($garrote->id, $this->dia(-4), 'v-antes'), "O boi nº {$garrote->id} mudou de categoria em {$this->br($this->dia(-3))}. A data não pode ser antes disso.");
        $this->vender($garrote->id, $this->dia(-3), 'v-no-dia');
        $this->assertSame('vendido', DB::table('animais')->where('id', $garrote->id)->value('status'));
    }
}
