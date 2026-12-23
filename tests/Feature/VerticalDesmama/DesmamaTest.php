<?php

namespace Tests\Feature\VerticalDesmama;

use App\Exceptions\RecusaPorFato;
use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\ConfiguracaoFazendaService;
use App\Services\Desfazer\DesfazerDesmamaService;
use App\Services\DesmamaService;
use App\Services\PesagemService;
use App\Services\Rebanho\PendenciasDoRebanho;
use App\Services\ReclassificacaoCategoriaService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\PreparaRebanhoDoPacote2;
use Tests\TestCase;

/**
 * Etapa 4, pacote 2 (RB2, INV-017, INV-021, INV-018, desenho 6): a desmama, o valor do bezerro nascido na fazenda e o
 * desfazer. Escrito antes do código (E4-A2.01), tem de falhar no código de hoje.
 *
 * Contrato escolhido (a E4-A2.06 segue):
 *  - `DesmamaService::registrar($usuarioId, $fazendaId, array $animalIds, string $dia, string $chave)` devolve `reenvio_detectado`
 *    e `desmama` (a linha de `desmamas`). Os bezerros viram `jovem` (garrote ou novilha). O nascido na fazenda ganha o valor das
 *    Configurações (`valor_desmama_macho` ou `valor_desmama_femea`) em `custo_aquisicao`, com `custo_e_estimativa` verdadeiro;
 *    o comprado fica com o custo da compra; sem o valor, o custo fica zero e o animal entra nas pendências.
 *  - `DesmamaService::usarValorDasConfiguracoes($usuarioId, $fazendaId, array $animalIds, string $chave)`: o atalho da pendência.
 *  - `ConfiguracaoFazendaService::gravarDesmama($usuarioId, $fazendaId, array $campos, string $chave)` com os campos
 *    `valor_desmama_macho` e `valor_desmama_femea`; a leitura (`ler`) ganha a chave `desmama` com `valor_macho`, `valor_femea`,
 *    `media_vendas_macho` e `media_vendas_femea`.
 *  - `PendenciasDoRebanho::de($usuarioId, $fazendaId)` devolve `valor_de_desmama` (os ids) e `sugestoes`.
 *  - `DesfazerDesmamaService::desfazer($usuarioId, $fazendaId, $desmamaId, $chave, ?$motivo)`, tipo `desmama` em `desfazeres`.
 * Valores diferentes entre si (R3): macho R$ 1.950,00, fêmea R$ 1.780,00, comprado R$ 1.400,00.
 */
class DesmamaTest extends TestCase
{
    use PreparaRebanhoDoPacote2;
    use RefreshDatabase;

    private DesmamaService $desmamas;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
        $this->desmamas = app(DesmamaService::class);
    }

    private function bezerro(string $sexo = 'macho', array $extra = []): Animal
    {
        return $this->animal($extra + [
            'sexo' => $sexo, 'categoria' => 'bezerro', 'custo_aquisicao' => 0, 'tipo_origem' => 'nascido_na_fazenda',
            'raca' => 'Nelore', 'data_entrada' => $this->dia(-60),
        ]);
    }

    private function valores(?float $macho, ?float $femea, string $chave = 'cfg-1'): void
    {
        app(ConfiguracaoFazendaService::class)->gravarDesmama($this->bruno, $this->fazenda, [
            'valor_desmama_macho' => $macho, 'valor_desmama_femea' => $femea,
        ], $chave);
    }

    private function desmamar(array $ids, ?string $dia = null, string $chave = 'desmama-1'): array
    {
        return $this->desmamas->registrar($this->bruno, $this->fazenda, $ids, $dia ?? $this->hoje(), $chave, confirmaCedo: true);
    }

    private function animalDb(int $id): object
    {
        return DB::table('animais')->where('id', $id)->first();
    }

    // ---- o valor e a categoria -------------------------------------------------------------

    public function test_a_desmama_vira_garrote_e_novilha_com_o_valor_estimado_das_configuracoes(): void
    {
        $this->valores(1950.0, 1780.0);
        $piquete = $this->piquete('Cria');
        $machos = [$this->bezerro('macho', ['piquete_id' => $piquete])->id, $this->bezerro('macho')->id, $this->bezerro('macho')->id];
        $femeas = [$this->bezerro('femea')->id, $this->bezerro('femea', ['piquete_id' => $piquete])->id];
        $dia = $this->dia(-1);
        $antes = $this->retrato();

        $r = $this->desmamar([...$machos, ...$femeas], $dia);

        $this->assertFalse($r['reenvio_detectado']);
        foreach ($machos as $id) {
            $a = $this->animalDb($id);
            $this->assertSame('jovem', $a->categoria);
            $this->assertSame('macho', $a->sexo);
            $this->assertEquals(1950, $a->custo_aquisicao);
            $this->assertEquals(1, $a->custo_e_estimativa, 'marcado estimado (INV-021)');
            $this->assertSame('ativo', $a->status);
        }
        foreach ($femeas as $id) {
            $a = $this->animalDb($id);
            $this->assertSame('jovem', $a->categoria);
            $this->assertEquals(1780, $a->custo_aquisicao);
            $this->assertEquals(1, $a->custo_e_estimativa);
        }
        $this->assertSame($piquete, (int) $this->animalDb($machos[0])->piquete_id, 'o piquete não muda');

        $linha = DB::table('desmamas')->sole();
        $this->assertSame($dia, $this->diaDe($linha->dia));
        $this->assertSame([...$machos, ...$femeas], array_map('intval', json_decode($linha->animal_ids, true)));
        $this->assertSame($this->bruno, (int) $linha->usuario_id);
        $this->assertSame($this->bruno, (int) $this->eventos('desmama_registrada')->sole()->usuario_id, 'LC2.1: o nome do evento');

        // o rebanho passa a valer a mais: 3 x 1.950 + 2 x 1.780
        $this->assertEquals(9410, DB::table('animais')->whereIn('id', [...$machos, ...$femeas])->sum('custo_aquisicao'));
        $depois = $this->retrato();
        $this->assertSame($antes['desmamas'] + 1, $depois['desmamas']);
        $this->assertSame($antes['animais'], $depois['animais']);
        $this->assertSame([], app(PendenciasDoRebanho::class)->de($this->bruno, $this->fazenda)['valor_de_desmama']);
    }

    public function test_o_comprado_guarda_o_custo_da_compra_junto_com_o_nascido_na_fazenda(): void
    {
        $this->valores(1950.0, 1780.0);
        $nascido = $this->bezerro('macho');
        $comprado = $this->bezerro('macho', ['tipo_origem' => 'comprado', 'custo_aquisicao' => 1400]);

        $this->desmamar([$nascido->id, $comprado->id]);

        $this->assertEquals(1950, $this->animalDb($nascido->id)->custo_aquisicao);
        $this->assertEquals(1, $this->animalDb($nascido->id)->custo_e_estimativa);
        $this->assertEquals(1400, $this->animalDb($comprado->id)->custo_aquisicao, 'o custo da compra fica');
        $this->assertEquals(0, $this->animalDb($comprado->id)->custo_e_estimativa);
        $this->assertSame('jovem', $this->animalDb($comprado->id)->categoria);
    }

    public function test_mudar_o_valor_nas_configuracoes_nao_muda_os_desmamados(): void
    {
        $this->valores(1950.0, 1780.0);
        $primeiro = $this->bezerro('macho');
        $this->desmamar([$primeiro->id], null, 'desmama-a');

        $this->valores(2100.0, 1900.0, 'cfg-2');
        $segundo = $this->bezerro('femea');
        $this->desmamar([$segundo->id], null, 'desmama-b');

        $this->assertEquals(1950, $this->animalDb($primeiro->id)->custo_aquisicao);
        $this->assertEquals(1900, $this->animalDb($segundo->id)->custo_aquisicao);
    }

    // ---- sem o valor: a pendência ----------------------------------------------------------

    /** LC2.1 e LC2.12: o `valor_de_desmama` de `PendenciasDoRebanho::de()` traz os ids. */
    public function test_sem_o_valor_a_desmama_vale_e_o_valor_fica_pendente(): void
    {
        $a = $this->bezerro('macho');
        $b = $this->bezerro('femea');

        $this->desmamar([$a->id, $b->id]);

        foreach ([$a->id, $b->id] as $id) {
            $animal = $this->animalDb($id);
            $this->assertSame('jovem', $animal->categoria);
            $this->assertEquals(0, $animal->custo_aquisicao);
            $this->assertEquals(0, $animal->custo_e_estimativa);
        }
        $this->assertEqualsCanonicalizing([$a->id, $b->id], app(PendenciasDoRebanho::class)->de($this->bruno, $this->fazenda)['valor_de_desmama']);
    }

    public function test_so_o_sexo_sem_valor_fica_pendente(): void
    {
        $this->valores(1950.0, null);
        $macho = $this->bezerro('macho');
        $femea = $this->bezerro('femea');

        $this->desmamar([$macho->id, $femea->id]);

        $this->assertEquals(1950, $this->animalDb($macho->id)->custo_aquisicao);
        $this->assertEquals(0, $this->animalDb($femea->id)->custo_aquisicao);
        $this->assertSame([$femea->id], app(PendenciasDoRebanho::class)->de($this->bruno, $this->fazenda)['valor_de_desmama']);
    }

    public function test_usar_o_valor_das_configuracoes_resolve_so_a_pendencia(): void
    {
        $this->valores(1950.0, null);
        $macho = $this->bezerro('macho');
        $femea = $this->bezerro('femea');
        $this->desmamar([$macho->id, $femea->id]);
        $this->valores(1950.0, 1780.0, 'cfg-2');

        $r = $this->desmamas->usarValorDasConfiguracoes($this->bruno, $this->fazenda, [$femea->id], 'usar-1');

        $this->assertFalse($r['reenvio_detectado']);
        $this->assertEquals(1780, $this->animalDb($femea->id)->custo_aquisicao);
        $this->assertEquals(1, $this->animalDb($femea->id)->custo_e_estimativa);
        $this->assertEquals(1950, $this->animalDb($macho->id)->custo_aquisicao, 'o que já tinha valor não muda');
        $this->assertSame([], app(PendenciasDoRebanho::class)->de($this->bruno, $this->fazenda)['valor_de_desmama']);
        $this->assertCount(1, $this->eventos('valor_de_desmama_aplicado'), 'LC2.1: o nome do evento');
    }

    /** LC2.13: as duas recusas (sem o valor do sexo; o animal não pendente), com as frases da FR1. */
    public function test_usar_o_valor_recusa_sem_valor_nas_configuracoes_e_o_animal_que_nao_esta_pendente(): void
    {
        $semValor = $this->bezerro('femea');
        $this->desmamar([$semValor->id]);
        $antes = $this->retrato();

        $this->recusado(fn () => $this->desmamas->usarValorDasConfiguracoes($this->bruno, $this->fazenda, [$semValor->id], 'usar-sem-valor'), 'O valor de desmama da fêmea não está nas Configurações. Informe o valor lá antes.');
        $this->assertSame($antes, $this->retrato());

        $this->valores(1950.0, 1780.0);
        $comValor = $this->bezerro('macho');
        $this->desmamar([$comValor->id], null, 'desmama-2');
        $antes = $this->retrato();
        $this->recusado(fn () => $this->desmamas->usarValorDasConfiguracoes($this->bruno, $this->fazenda, [$comValor->id], 'usar-sem-pendencia'), "O garrote nº {$comValor->id} não está com o valor pendente.");
        $this->assertSame($antes, $this->retrato());
    }

    // ---- as recusas ------------------------------------------------------------------------

    public function test_a_data_antes_do_nascimento_e_depois_de_hoje_recusam_com_a_frase(): void
    {
        $this->valores(1950.0, 1780.0);
        $nascida = $this->bezerro('femea', ['data_entrada' => $this->dia(-10)]);
        $antes = $this->retrato();

        $this->recusado(fn () => $this->desmamar([$nascida->id], $this->dia(-12), 'antes'), "A bezerra nº {$nascida->id} chegou à fazenda em {$this->br($this->dia(-10))}. A data não pode ser antes disso.");
        $this->recusado(fn () => $this->desmamar([$nascida->id], $this->dia(1), 'amanha'), 'A data não pode ser depois de hoje.');

        $this->assertSame($antes, $this->retrato());
        $this->desmamar([$nascida->id], $this->dia(-10), 'no-dia'); // controle: o dia da chegada passa
        $this->assertSame('jovem', $this->animalDb($nascida->id)->categoria);
    }

    /** LC2.14: sob a trava, `bezerro`, sexo informado e no rebanho; a frase do que não é bezerro é a da FR1 (com o gênero certo). */
    public function test_so_o_bezerro_ativo_e_com_sexo_desmama_e_nada_muda_se_um_falha(): void
    {
        $this->valores(1950.0, 1780.0);
        $bom = $this->bezerro('macho');
        $garrote = $this->animal(['sexo' => 'macho', 'categoria' => 'jovem', 'custo_aquisicao' => 1900]);
        $aSexar = $this->bezerro('a_sexar');
        $vendido = $this->bezerro('femea', ['status' => 'vendido', 'data_saida' => $this->dia(-3)]);
        $novilha = $this->animal(['sexo' => 'femea', 'categoria' => 'jovem', 'custo_aquisicao' => 1710]);
        $antes = $this->retrato();

        foreach ([[$garrote->id, 'jovem'], [$novilha->id, 'novilha'], [$aSexar->id, 'a-sexar'], [$vendido->id, 'vendido']] as [$id, $chave]) {
            $this->recusado(fn () => $this->desmamar([$bom->id, $id], null, "recusa-{$chave}"), match ($chave) {
                'jovem' => "O garrote nº {$id} não é bezerro: só se desmama bezerro ou bezerra.",
                'novilha' => "A novilha nº {$id} não é bezerra: só se desmama bezerro ou bezerra.",
                default => null,
            });
        }

        $this->assertSame($antes, $this->retrato(), 'nenhum efeito parcial: o bom também fica como estava');
    }

    public function test_o_bezerro_de_outra_fazenda_e_recusado(): void
    {
        $outra = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        $alheio = Animal::create(['fazenda_id' => $outra, 'custo_aquisicao' => 0, 'status' => 'ativo', 'sexo' => 'macho', 'categoria' => 'bezerro']);
        $antes = $this->retrato();

        $this->recusado(fn () => $this->desmamar([$alheio->id]));

        $this->assertSame($antes, $this->retrato());
    }

    public function test_o_reenvio_com_a_mesma_chave_nao_desmama_de_novo(): void
    {
        $this->valores(1950.0, 1780.0);
        $a = $this->bezerro('macho');
        $primeiro = $this->desmamar([$a->id], null, 'mesma');
        $antes = $this->retrato();

        $segundo = $this->desmamar([$a->id], null, 'mesma');

        $this->assertTrue($segundo['reenvio_detectado']);
        $this->assertSame($primeiro['desmama']->id, $segundo['desmama']->id);
        $this->assertSame($antes, $this->retrato());
    }

    public function test_o_mesmo_bezerro_desmamado_de_novo_com_outra_chave_e_recusado(): void
    {
        $this->valores(1950.0, 1780.0);
        $a = $this->bezerro('macho');
        $this->desmamar([$a->id], null, 'chave-a');
        $antes = $this->retrato();

        $this->recusado(fn () => $this->desmamar([$a->id], null, 'chave-b'));

        $this->assertSame($antes, $this->retrato(), 'um custo só');
    }

    // ---- as Configurações: o valor e a média das vendas ------------------------------------

    /** LC2.1 e LC2.11: o formato da leitura (`desmama.*`) e a média das vendas (soma dos valores sobre as cabeças, só garrote e novilha). */
    public function test_a_leitura_traz_a_media_das_vendas_de_garrotes_e_novilhas_ao_lado_do_valor(): void
    {
        $configuracoes = app(ConfiguracaoFazendaService::class);
        $vazia = $configuracoes->ler($this->bruno, $this->fazenda)['desmama'];
        $this->assertNull($vazia['valor_macho']);
        $this->assertNull($vazia['media_vendas_macho'], 'sem venda, sem média');
        $this->assertNull($vazia['media_vendas_femea']);

        $this->valores(1950.0, 1780.0);
        $vendas = app(VendaService::class);
        $venda = fn (Animal $a, float $valor, string $chave) => $vendas->registrar($this->bruno, $this->fazenda, [$a->id], $valor, $this->dia(-3), $chave);
        $venda($this->animal(['sexo' => 'macho', 'categoria' => 'jovem']), 3100.0, 'v-garrote-1');
        $venda($this->animal(['sexo' => 'macho', 'categoria' => 'jovem']), 3500.0, 'v-garrote-2');
        $venda($this->animal(['sexo' => 'femea', 'categoria' => 'jovem']), 2700.0, 'v-novilha-1');
        $venda($this->animal(['sexo' => 'femea', 'categoria' => 'jovem']), 2900.0, 'v-novilha-2');
        $venda($this->animal(['sexo' => 'macho', 'categoria' => 'adulto']), 6000.0, 'v-boi');

        $outra = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        $vizinho = Usuario::create(['nome' => 'Vizinho']);
        Papel::create(['usuario_id' => $vizinho->id, 'fazenda_id' => $outra, 'papel' => 'dono']);
        $alheio = Animal::create(['fazenda_id' => $outra, 'custo_aquisicao' => 1000, 'status' => 'ativo', 'sexo' => 'macho', 'categoria' => 'jovem']);
        $vendas->registrar($vizinho->id, $outra, [$alheio->id], 9000.0, $this->dia(-3), 'v-alheio');

        $d = $configuracoes->ler($this->bruno, $this->fazenda)['desmama'];

        $this->assertEquals(1950, $d['valor_macho']);
        $this->assertEquals(1780, $d['valor_femea']);
        $this->assertEquals(3300, $d['media_vendas_macho'], '(3.100 + 3.500) / 2, sem o boi nem a fazenda vizinha');
        $this->assertEquals(2800, $d['media_vendas_femea'], '(2.700 + 2.900) / 2');
    }

    // ---- o desfazer da desmama -------------------------------------------------------------

    private function desfazer(int $desmama, string $chave = 'desfaz-1', ?string $motivo = null): array
    {
        return app(DesfazerDesmamaService::class)->desfazer($this->bruno, $this->fazenda, $desmama, $chave, $motivo);
    }

    public function test_desfazer_a_desmama_devolve_a_categoria_e_o_custo_de_cada_um(): void
    {
        $this->valores(1950.0, null);
        $nascido = $this->bezerro('macho');
        $pendente = $this->bezerro('femea');
        $comprado = $this->bezerro('macho', ['tipo_origem' => 'comprado', 'custo_aquisicao' => 1400]);
        $r = $this->desmamar([$nascido->id, $pendente->id, $comprado->id], $this->dia(-2));
        $this->valores(2200.0, 2000.0, 'cfg-2'); // mudar depois não interfere no desfazer
        $antes = $this->retrato();

        $resposta = $this->desfazer($r['desmama']->id, 'desfaz-a', 'foi engano');

        $this->assertFalse($resposta['reenvio_detectado']);
        foreach ([$nascido, $pendente, $comprado] as $animal) {
            $a = $this->animalDb($animal->id);
            $this->assertSame('bezerro', $a->categoria);
            $this->assertSame('ativo', $a->status);
        }
        $this->assertEquals(0, $this->animalDb($nascido->id)->custo_aquisicao);
        $this->assertEquals(0, $this->animalDb($nascido->id)->custo_e_estimativa);
        $this->assertEquals(1400, $this->animalDb($comprado->id)->custo_aquisicao);
        $linha = DB::table('desfazeres')->sole();
        $this->assertSame('desmama', $linha->tipo);
        $this->assertSame($r['desmama']->id, (int) $linha->registro_id);
        $this->assertSame('foi engano', $linha->motivo);
        $this->assertSame($this->bruno, (int) $this->eventos('desmama_desfeita')->sole()->usuario_id, 'LC2.1: o nome do evento');
        $depois = $this->retrato();
        $this->assertSame($antes['desmamas'], $depois['desmamas'], 'a desmama não muda (INV-026)');
        $this->assertSame($antes['desfazeres'] + 1, $depois['desfazeres']);
        $this->assertSame([], app(PendenciasDoRebanho::class)->de($this->bruno, $this->fazenda)['valor_de_desmama']);
    }

    public function test_uma_mudanca_de_categoria_depois_segura_o_desfazer_com_a_frase(): void
    {
        $this->valores(1950.0, 1780.0);
        $a = $this->bezerro('macho');
        $r = $this->desmamar([$a->id], $this->dia(-5));
        app(ReclassificacaoCategoriaService::class)->registrar($this->bruno, $this->fazenda, [$a->id], 'adulto', 'reclass-1', $this->dia(-2));
        $antes = $this->retrato();

        try {
            $this->desfazer($r['desmama']->id);
            $this->fail('a mudança de categoria devia segurar');
        } catch (RecusaPorFato $e) {
            $this->assertSame("Não dá para desfazer: o boi nº {$a->id} mudou de categoria em {$this->br($this->dia(-2))}. Desfaça a mudança antes.", $e->getMessage());
            $this->assertSame('reclassificacao_categoria', $e->fato['tipo']);
        }
        $this->assertSame($antes, $this->retrato());
    }

    public function test_a_venda_e_a_pesagem_depois_seguram_o_desfazer(): void
    {
        $this->valores(1950.0, 1780.0);
        $vendido = $this->bezerro('macho');
        $pesado = $this->bezerro('femea');
        $r = $this->desmamar([$vendido->id, $pesado->id], $this->dia(-6));
        $venda = app(VendaService::class)->registrar($this->bruno, $this->fazenda, [$vendido->id], 2650.0, $this->dia(-3), 'venda-g')['venda'];

        try {
            $this->desfazer($r['desmama']->id, 'tenta-1');
            $this->fail('a venda devia segurar');
        } catch (RecusaPorFato $e) {
            $this->assertSame("Não dá para desfazer: o garrote nº {$vendido->id} foi vendido em {$this->br($this->dia(-3))}. Anule a venda antes.", $e->getMessage());
            $this->assertSame($venda->id, $e->fato['id']);
        }

        // controle: sem a venda, a pesagem do outro bezerro segura
        app(VendaService::class)->anular($this->bruno, $venda->id, 'anula-g');
        $pesagem = app(PesagemService::class)->registrar($this->bruno, $this->fazenda, $pesado->id, 212.5, $this->dia(-2), 'pesa-n')['pesagem'];
        try {
            $this->desfazer($r['desmama']->id, 'tenta-2');
            $this->fail('a pesagem devia segurar');
        } catch (RecusaPorFato $e) {
            $this->assertSame("Não dá para desfazer: a novilha nº {$pesado->id} foi pesada em {$this->br($this->dia(-2))}. Desfaça a pesagem antes.", $e->getMessage());
            $this->assertSame($pesagem->id, $e->fato['id']);
        }
    }

    public function test_desfazer_duas_vezes_e_recusado(): void
    {
        $this->valores(1950.0, 1780.0);
        $a = $this->bezerro('macho');
        $r = $this->desmamar([$a->id]);
        $this->desfazer($r['desmama']->id, 'primeira');
        $antes = $this->retrato();

        $mensagem = $this->recusado(fn () => $this->desfazer($r['desmama']->id, 'segunda'));

        $this->assertStringContainsString('já foi desfeita', $mensagem, 'LC2.4: a frase do já desfeito');
        $this->assertSame($antes, $this->retrato());
        $this->assertTrue($this->desfazer($r['desmama']->id, 'primeira')['reenvio_detectado']);
    }
}
