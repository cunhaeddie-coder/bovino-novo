<?php

namespace Tests\Feature\VerticalLote;

use App\Models\Animal;
use App\Models\Lote;
use App\Services\MorteService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalLote\Concerns\PreparaLote;
use Tests\TestCase;

/**
 * DA11: as colunas lotes.qtd_animais e lotes.custo_aquisicao ficam no banco
 * até o 4b, mas o código novo não as lê nem grava. O teste as deixa com
 * números errados de propósito (9 animais, R$ 99.999,00): se algum código as
 * usar, o número errado aparece.
 */
class ColunasAntigasDoLoteTest extends TestCase
{
    use PreparaLote;
    use RefreshDatabase;

    private int $fazenda;

    private int $dono;

    private string $token;

    private int $lote;

    /** @var int[] */
    private array $animais;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->fazenda, $this->dono, $this->token] = $this->fazendaComDono('Sítio Primavera', 'ana@x.com', true);
        [$this->lote, $this->animais] = $this->loteComAnimais($this->fazenda, [1850.00, 3420.00, 2710.00], 'Garrotes');
        DB::table('lotes')->where('id', $this->lote)->update(['qtd_animais' => 9, 'custo_aquisicao' => 99999.00]);
    }

    private function colunasAntigas(): array
    {
        $l = DB::table('lotes')->where('id', $this->lote)->first();

        return [(int) $l->qtd_animais, round((float) $l->custo_aquisicao, 2)];
    }

    public function test_lista_e_leitura_usam_so_os_animais_e_nao_trazem_as_colunas(): void
    {
        $lista = $this->como($this->token)->getJson("/api/lotes?fazenda_id={$this->fazenda}")->assertOk();
        $leitura = $this->como($this->token)->getJson("/api/lotes/{$this->lote}?fazenda_id={$this->fazenda}")->assertOk();

        $linha = $lista->json('lotes.0');
        $this->assertSame(3, $linha['qtd_animais']);
        $this->assertSame('7980.00', $linha['custo_total']);
        $this->assertSame('2660.00', $linha['custo_medio']);
        $this->assertSame('7980.00', $linha['custo_aquisicao'], 'campo_de_transicao_e_a_soma_dos_ativos_nao_a_coluna_antiga');
        $leitura->assertJsonPath('lote.qtd_animais', 3);
        $leitura->assertJsonPath('lote.custo_total', '7980.00');
        $this->assertArrayNotHasKey('custo_aquisicao', $leitura->json('lote'));
        $this->assertStringNotContainsString('99999', $lista->getContent().$leitura->getContent());
    }

    public function test_venda_correcao_e_morte_usam_o_custo_do_animal_e_nao_mexem_nas_colunas(): void
    {
        $vendas = app(VendaService::class);
        $venda = $vendas->registrar($this->dono, $this->fazenda, [$this->animais[0], $this->animais[1]], 7000.00, '2026-12-05 10:00:00', 'v1')['venda'];
        $this->assertEqualsWithDelta(5270.00, (float) $venda->cpv, 0.001);

        $correcao = $vendas->corrigir($this->dono, $venda->id, [$this->animais[1]], 4000.00, 'c1')['correcao'];
        $this->assertEqualsWithDelta(3420.00, (float) $correcao->cpv, 0.001);

        app(MorteService::class)->registrar($this->dono, $this->fazenda, [$this->animais[2]], 'doença', '2026-12-06 08:00:00', 'm1');

        $this->assertSame([9, 99999.00], $this->colunasAntigas(), 'as_colunas_ficam_como_estavam');
        $this->assertSame('1850.00', $this->como($this->token)->getJson("/api/lotes?fazenda_id={$this->fazenda}")->json('lotes.0.custo_total'));
    }

    public function test_criar_colocar_tirar_e_desfazer_nao_gravam_as_colunas_e_lote_novo_nasce_sem_elas(): void
    {
        $livres = array_map(fn (float $c) => $this->animalSemLote($this->fazenda, $c)->id, [500.00, 640.00]);

        $this->como($this->token)->postJson("/api/lotes/{$this->lote}/colocar", ['fazenda_id' => $this->fazenda, 'animal_ids' => [$livres[0]], 'chave_idempotencia' => 'c1'])->assertOk();
        $this->como($this->token)->postJson("/api/lotes/{$this->lote}/tirar", ['fazenda_id' => $this->fazenda, 'animal_ids' => [$this->animais[0]], 'chave_idempotencia' => 't1'])->assertOk();
        $this->como($this->token)->postJson("/api/lotes/{$this->lote}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'd1'])->assertOk();
        $novo = $this->como($this->token)->postJson('/api/lotes', ['fazenda_id' => $this->fazenda, 'nome' => 'Novo', 'animal_ids' => [$livres[1]], 'chave_idempotencia' => 'n1'])->assertCreated();

        $this->assertSame([9, 99999.00], $this->colunasAntigas());
        $linhaNova = DB::table('lotes')->where('id', $novo->json('lote.id'))->first();
        $this->assertNull($linhaNova->qtd_animais);
        $this->assertNull($linhaNova->custo_aquisicao);
    }

    public function test_o_modelo_nao_aceita_nem_mostra_as_colunas(): void
    {
        $lote = Lote::create(['fazenda_id' => $this->fazenda, 'nome' => 'X', 'qtd_animais' => 5, 'custo_aquisicao' => 1]);

        $this->assertNull(DB::table('lotes')->where('id', $lote->id)->value('qtd_animais'), 'fora_do_fillable');
        $this->assertArrayNotHasKey('qtd_animais', Lote::find($this->lote)->toArray());
        $this->assertArrayNotHasKey('custo_aquisicao', Lote::find($this->lote)->toArray());
        $this->assertSame(3, Animal::where('lote_id', $this->lote)->count());
    }
}
