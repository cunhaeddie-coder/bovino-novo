<?php

namespace Tests\Feature\Invariantes;

use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Titular;
use App\Services\ConfiguracaoFazendaService;
use App\Services\Desfazer\DesfazerDesmamaService;
use App\Services\DesmamaService;
use App\Services\MorteService;
use App\Services\ReclassificacaoCategoriaService;
use App\Services\TransferenciaFazendaService;
use App\Services\TrocaAnimaisService;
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

    /** CV1: o bezerro desmamado sem o valor das Configurações ficaria pendente e a venda o recusaria antes da data; com o valor, o custo é próprio. */
    private function valorDeDesmama(): void
    {
        app(ConfiguracaoFazendaService::class)->gravarDesmama($this->bruno, $this->fazenda, ['valor_desmama_macho' => 1740.0, 'valor_desmama_femea' => 1610.0], 'cfg-cv1');
    }

    private function vender(int $id, string $dia, string $chave): array
    {
        return app(VendaService::class)->registrar($this->bruno, $this->fazenda, [$id], 2650.0, $dia, $chave);
    }

    public function test_vender_o_garrote_com_o_dia_antes_da_desmama_e_recusado_e_o_dia_da_desmama_passa(): void
    {
        $this->valorDeDesmama();
        $bezerro = $this->animal(['sexo' => 'macho', 'categoria' => 'bezerro', 'custo_aquisicao' => 0, 'tipo_origem' => 'nascido_na_fazenda', 'data_entrada' => $this->dia(-60)]);
        $r = app(DesmamaService::class)->registrar($this->bruno, $this->fazenda, [$bezerro->id], $this->dia(-3), 'desm-1', confirmaCedo: true);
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
        $this->valorDeDesmama();
        $bezerro = $this->animal(['sexo' => 'femea', 'categoria' => 'bezerro', 'custo_aquisicao' => 0, 'tipo_origem' => 'nascido_na_fazenda', 'data_entrada' => $this->dia(-60)]);
        $r = app(DesmamaService::class)->registrar($this->bruno, $this->fazenda, [$bezerro->id], $this->dia(-3), 'desm-2', confirmaCedo: true);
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

    // ---- a morte, a transferência e a troca também respeitam o dia (INV-072, `conferirSaida`) ---------------------

    private function morrer(int $id, string $dia, string $chave): array
    {
        return app(MorteService::class)->registrar($this->bruno, $this->fazenda, [$id], 'doença', $dia, $chave);
    }

    private function transferir(int $id, string $dia, string $chave): array
    {
        $titular = Titular::firstOrCreate(['documento' => '55666777000188'], ['tipo_documento' => 'cnpj']);
        Fazenda::where('id', $this->fazenda)->update(['titular_id' => $titular->id]);
        $destino = Fazenda::firstWhere('nome', 'Fazenda Santa Luzia')
            ?? Fazenda::create(['nome' => 'Fazenda Santa Luzia', 'titular_id' => $titular->id]);
        Papel::firstOrCreate(['usuario_id' => $this->bruno, 'fazenda_id' => $destino->id], ['papel' => 'dono']);

        return app(TransferenciaFazendaService::class)->transferir($this->bruno, $this->fazenda, $destino->id, [$id], $chave, $dia);
    }

    private function trocar(int $id, string $dia, string $chave): array
    {
        return app(TrocaAnimaisService::class)->trocar($this->bruno, $this->fazenda, 'João Batista', null, [$id],
            [['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'adulto', 'raca' => 'Nelore']], 3875.50, $dia, $chave);
    }

    /** @return array{0: int, 1: string} o bezerro desmamado e a frase da recusa */
    private function desmamado(int $diasAtras): array
    {
        $bezerro = $this->animal(['sexo' => 'macho', 'categoria' => 'bezerro', 'custo_aquisicao' => 0, 'tipo_origem' => 'nascido_na_fazenda', 'data_entrada' => $this->dia(-60)]);
        app(DesmamaService::class)->registrar($this->bruno, $this->fazenda, [$bezerro->id], $this->dia(-$diasAtras), 'desm-'.$bezerro->id, confirmaCedo: true);

        return [$bezerro->id, "O garrote nº {$bezerro->id} foi desmamado em {$this->br($this->dia(-$diasAtras))}. A data não pode ser antes disso."];
    }

    /** @return array{0: int, 1: string} o animal com a categoria mudada e a frase da recusa */
    private function reclassificado(int $diasAtras): array
    {
        $animal = $this->animal(['sexo' => 'macho', 'categoria' => 'jovem', 'custo_aquisicao' => 2150]);
        app(ReclassificacaoCategoriaService::class)->registrar($this->bruno, $this->fazenda, [$animal->id], 'adulto', 'cat-'.$animal->id, $this->dia(-$diasAtras));

        return [$animal->id, "O boi nº {$animal->id} mudou de categoria em {$this->br($this->dia(-$diasAtras))}. A data não pode ser antes disso."];
    }

    public function test_a_morte_com_o_dia_antes_da_desmama_ou_da_mudanca_de_categoria_e_recusada_e_o_mesmo_dia_passa(): void
    {
        [$bezerro, $frase] = $this->desmamado(4);
        $antes = $this->retrato();
        $this->recusado(fn () => $this->morrer($bezerro, $this->dia(-6), 'm-antes-desmama'), $frase);
        $this->assertSame($antes, $this->retrato());
        $this->morrer($bezerro, $this->dia(-4), 'm-no-dia-desmama');
        $this->assertSame('morto', DB::table('animais')->where('id', $bezerro)->value('status'));

        [$animal, $fraseCategoria] = $this->reclassificado(5);
        $antes = $this->retrato();
        $this->recusado(fn () => $this->morrer($animal, $this->dia(-7), 'm-antes-cat'), $fraseCategoria);
        $this->assertSame($antes, $this->retrato());
        $this->morrer($animal, $this->dia(-3), 'm-depois-cat');
        $this->assertSame('morto', DB::table('animais')->where('id', $animal)->value('status'));
    }

    public function test_a_transferencia_com_o_dia_antes_da_desmama_ou_da_mudanca_de_categoria_e_recusada_e_o_mesmo_dia_passa(): void
    {
        [$bezerro, $frase] = $this->desmamado(3);
        $antes = $this->retrato();
        $this->recusado(fn () => $this->transferir($bezerro, $this->dia(-5), 't-antes-desmama'), $frase);
        $this->assertSame($antes, $this->retrato());
        $this->transferir($bezerro, $this->dia(-3), 't-no-dia-desmama');
        $this->assertSame('transferido', DB::table('animais')->where('id', $bezerro)->value('status'));

        [$animal, $fraseCategoria] = $this->reclassificado(6);
        $antes = $this->retrato();
        $this->recusado(fn () => $this->transferir($animal, $this->dia(-8), 't-antes-cat'), $fraseCategoria);
        $this->assertSame($antes, $this->retrato());
        $this->transferir($animal, $this->dia(-2), 't-depois-cat');
        $this->assertSame('transferido', DB::table('animais')->where('id', $animal)->value('status'));
    }

    public function test_a_troca_com_o_dia_antes_da_desmama_ou_da_mudanca_de_categoria_e_recusada_e_o_mesmo_dia_passa(): void
    {
        [$bezerro, $frase] = $this->desmamado(5);
        $antes = $this->retrato();
        $this->recusado(fn () => $this->trocar($bezerro, $this->dia(-7), 'x-antes-desmama'), $frase);
        $this->assertSame($antes, $this->retrato());
        $this->trocar($bezerro, $this->dia(-5), 'x-no-dia-desmama');
        $this->assertSame('trocado', DB::table('animais')->where('id', $bezerro)->value('status'));

        [$animal, $fraseCategoria] = $this->reclassificado(4);
        $antes = $this->retrato();
        $this->recusado(fn () => $this->trocar($animal, $this->dia(-6), 'x-antes-cat'), $fraseCategoria);
        $this->assertSame($antes, $this->retrato());
        $this->trocar($animal, $this->dia(-1), 'x-depois-cat');
        $this->assertSame('trocado', DB::table('animais')->where('id', $animal)->value('status'));
    }
}
