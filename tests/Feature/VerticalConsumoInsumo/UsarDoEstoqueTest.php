<?php

namespace Tests\Feature\VerticalConsumoInsumo;

use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Support\HojeDaFazenda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalCompraInsumo\PreparaFazendaDeInsumo;
use Tests\TestCase;

/**
 * Etapa 4, pacote 4 (E4-A4.02; LP24, LP29, LP30, DE17): usar do estoque sem passar pela Saúde (o arame da cerca, o sal), com a
 * unidade conferida e o "Para quê", e o desfazer do uso. Escritos antes do código: hoje falham porque as rotas
 * `POST /api/insumos/{insumo}/usos` e `POST /api/insumos/usos/{consumo}/desfazer` não existem.
 *
 * Contrato fixado aqui (a E4-A4.06 e a E4-A4.07 seguem):
 * - o uso manda `fazenda_id`, `data` (AAAA-MM-DD), `quantidade`, `unidade` (opcional), `finalidade` (opcional) e `chave_idempotencia`;
 *   responde 201 com `reenvio_detectado: false` (200 e `true` no reenvio), `consumo: {id, quantidade, data_consumo, finalidade}` e
 *   `insumo` (o saldo de agora);
 * - o desfazer manda `fazenda_id` e `chave_idempotencia` (e `motivo`, opcional) e responde 201/200 com `consumo.id`,
 *   `desfeito: {em, por}` e `insumo`;
 * - o movimento `uso` da leitura do estoque traz `consumo_insumo_id`, `finalidade`, `unidade` e `desfeito` (nulo, ou `{em, por}`).
 *
 * Valores diferentes em tudo (R3): 8.350 m no estoque, usos de 650, 120 e 75,5.
 */
class UsarDoEstoqueTest extends TestCase
{
    use PreparaFazendaDeInsumo;
    use RefreshDatabase;

    private int $arame;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazendaDeInsumo();
        $this->comprarOk([['insumo_novo' => ['nome' => 'Arame ovalado 16x14', 'unidade' => 'm'], 'quantidade' => 8350, 'valor_unitario' => 0.62]], '2026-12-01', 'arame-compra');
        $this->arame = $this->insumoDe('Arame ovalado 16x14')->id;
    }

    private function usar(array $campos, string $chave, ?int $insumo = null, ?int $fazenda = null)
    {
        return $this->auth()->postJson('/api/insumos/'.($insumo ?? $this->arame).'/usos', array_merge([
            'fazenda_id' => $fazenda ?? $this->fazenda, 'data' => '2026-12-04', 'quantidade' => 650, 'unidade' => 'm', 'chave_idempotencia' => $chave,
        ], $campos));
    }

    private function desfazerUso(int $consumo, string $chave, ?int $fazenda = null)
    {
        return $this->auth()->postJson("/api/insumos/usos/{$consumo}/desfazer", ['fazenda_id' => $fazenda ?? $this->fazenda, 'chave_idempotencia' => $chave]);
    }

    private function saldo(?int $insumo = null): float
    {
        return (float) DB::table('insumos')->where('id', $insumo ?? $this->arame)->value('quantidade');
    }

    /** @return array<string, mixed> */
    private function estoque(?int $insumo = null): array
    {
        return $this->auth()->getJson('/api/insumos/'.($insumo ?? $this->arame)."?fazenda_id={$this->fazenda}")->assertOk()->json();
    }

    // ---- usar ------------------------------------------------------------------------------------

    public function test_usar_tira_do_estoque_grava_a_data_e_o_para_que_e_vira_evento(): void
    {
        $r = $this->usar(['finalidade' => 'Cerca do piquete Açude'], 'uso-1')->assertStatus(201);

        $r->assertJsonPath('reenvio_detectado', false);
        $r->assertJsonPath('consumo.finalidade', 'Cerca do piquete Açude');
        $this->assertEquals(650, $r->json('consumo.quantidade'));
        $this->assertEquals(7700, $r->json('insumo.quantidade'));
        $this->assertEquals(7700, $this->saldo());
        $consumo = DB::table('consumos_insumo')->sole();
        $this->assertSame($this->fazenda, (int) $consumo->fazenda_id);
        $this->assertSame($this->arame, (int) $consumo->insumo_id);
        $this->assertSame('2026-12-04', substr((string) $consumo->data_consumo, 0, 10));
        $this->assertSame('Cerca do piquete Açude', $consumo->finalidade);
        $this->assertSame('uso-1', $consumo->chave_idempotencia);
        $this->assertSame(1, EventoDominio::where('tipo', 'consumo_insumo_registrado')->where('chave_idempotencia', 'uso-1:evento')->count());
        $this->assertSame(0, DB::table('eventos_saude')->count(), 'o uso direto não é evento de saúde');
    }

    public function test_o_para_que_e_opcional_e_a_unidade_tambem_porque_o_site_velho_nao_a_manda(): void
    {
        $this->usar(['unidade' => null], 'uso-2')->assertStatus(201);
        $this->usar(['quantidade' => 120, 'finalidade' => null], 'uso-3')->assertStatus(201);
        $this->usar(['quantidade' => 75.5, 'finalidade' => ''], 'uso-4')->assertStatus(201);

        $this->assertEquals(8350 - 650 - 120 - 75.5, $this->saldo());
        $this->assertSame([null, null, null], DB::table('consumos_insumo')->orderBy('id')->pluck('finalidade')->map(fn ($f) => $f === '' ? null : $f)->all());
    }

    public function test_o_reenvio_do_uso_devolve_o_mesmo_e_nao_tira_duas_vezes(): void
    {
        $primeiro = $this->usar([], 'uso-5')->assertStatus(201);

        $reenvio = $this->usar([], 'uso-5')->assertOk();

        $reenvio->assertJsonPath('reenvio_detectado', true);
        $reenvio->assertJsonPath('consumo.id', $primeiro->json('consumo.id'));
        $this->assertEquals(7700, $this->saldo());
        $this->assertSame(1, DB::table('consumos_insumo')->count());
    }

    public function test_o_para_que_tem_no_maximo_120_letras(): void
    {
        $this->usar(['finalidade' => str_repeat('a', 120)], 'uso-6')->assertStatus(201);

        $this->usar(['finalidade' => str_repeat('a', 121)], 'uso-7')->assertStatus(422)
            ->assertJsonPath('mensagem', 'O "Para quê" pode ter no máximo 120 letras.');

        $this->assertSame(1, DB::table('consumos_insumo')->count());
        $this->assertEquals(7700, $this->saldo());
    }

    public function test_a_unidade_que_a_tela_mostrou_tem_de_ser_a_do_insumo(): void
    {
        $this->usar(['unidade' => 'saco'], 'uso-8')->assertStatus(422)
            ->assertJsonPath('mensagem', 'A unidade de Arame ovalado 16x14 mudou para m. Confira a quantidade.');
        $this->usar(['unidade' => 'dose'], 'uso-9')->assertStatus(422);

        $this->assertSame(0, DB::table('consumos_insumo')->count());
        $this->assertEquals(8350, $this->saldo());
    }

    public function test_so_se_usa_o_que_ha_no_estoque_e_a_recusa_diz_quanto_ha(): void
    {
        $this->usar(['quantidade' => 8350.5], 'uso-10')->assertStatus(422)
            ->assertJsonPath('mensagem', 'Só há 8.350 m de Arame ovalado 16x14 no estoque.');
        $this->usar(['quantidade' => 8350], 'uso-11')->assertStatus(201);

        $this->assertEquals(0, $this->saldo());
        $this->assertSame(1, DB::table('consumos_insumo')->count());
    }

    public function test_a_data_nao_pode_ser_depois_de_hoje_e_o_passado_vale(): void
    {
        $amanha = Carbon::parse(HojeDaFazenda::de($this->fazenda)->data())->addDay()->toDateString();

        $this->usar(['data' => $amanha], 'uso-12')->assertStatus(422)->assertJsonPath('mensagem', 'A data não pode ser depois de hoje.');
        $this->usar(['data' => '2026-12-02', 'quantidade' => 75.5], 'uso-13')->assertStatus(201);
        $this->usar(['data' => HojeDaFazenda::de($this->fazenda)->data(), 'quantidade' => 120], 'uso-14')->assertStatus(201);

        $this->assertSame(2, DB::table('consumos_insumo')->count());
        $this->assertEquals(8350 - 75.5 - 120, $this->saldo());
    }

    public function test_a_data_nao_pode_ser_antes_da_primeira_compra_e_no_dia_dela_vale(): void
    {
        // A segunda compra lançada é de um dia anterior: a primeira é a da data mais antiga, não a do registro.
        $this->comprarOk([['insumo_id' => $this->arame, 'quantidade' => 240, 'valor_unitario' => 0.71]], '2026-11-25', 'arame-de-antes');

        $this->usar(['data' => '2026-11-24', 'quantidade' => 75.5], 'uso-antes')->assertStatus(422)
            ->assertJsonPath('mensagem', 'A data não pode ser antes da primeira compra (25/11/2026).');
        $this->assertEquals(8590, $this->saldo());
        $this->assertSame(0, DB::table('consumos_insumo')->count());

        $this->usar(['data' => '2026-11-25', 'quantidade' => 120], 'uso-no-dia')->assertStatus(201);
        $this->assertEquals(8470, $this->saldo());
    }

    public function test_a_compra_desfeita_nao_conta_como_a_primeira(): void
    {
        $antiga = $this->comprarOk([['insumo_id' => $this->arame, 'quantidade' => 240, 'valor_unitario' => 0.71]], '2026-11-25', 'arame-desfeito');
        $this->auth()->postJson("/api/compras-insumo/{$antiga}/desfazer", ['fazenda_id' => $this->fazenda, 'motivo' => 'engano', 'chave_idempotencia' => 'desfaz-antiga'])->assertSuccessful();

        $this->usar(['data' => '2026-11-28', 'quantidade' => 75.5], 'uso-entre')->assertStatus(422)
            ->assertJsonPath('mensagem', 'A data não pode ser antes da primeira compra (01/12/2026).');
        $this->assertEquals(8350, $this->saldo());
    }

    public function test_as_recusas_de_formato_e_de_fazenda_nao_deixam_efeito(): void
    {
        $vizinha = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;

        $this->usar(['quantidade' => 0], 'uso-15')->assertStatus(422);
        $this->usar(['quantidade' => -20], 'uso-16')->assertStatus(422);
        $this->usar(['data' => null], 'uso-17')->assertStatus(422);
        $this->usar(['data' => 'ontem'], 'uso-18')->assertStatus(422);
        $this->auth()->postJson("/api/insumos/{$this->arame}/usos", ['fazenda_id' => $this->fazenda, 'data' => '2026-12-04', 'quantidade' => 10])->assertStatus(422);
        $this->usar([], 'uso-19', null, $vizinha)->assertStatus(422);
        $this->usar([], 'uso-20', 999999)->assertStatus(422);

        $this->assertSame(0, DB::table('consumos_insumo')->count());
        $this->assertEquals(8350, $this->saldo());
    }

    // ---- desfazer o uso --------------------------------------------------------------------------

    public function test_desfazer_o_uso_devolve_o_estoque_e_marca_o_uso_desfeito(): void
    {
        $consumo = (int) $this->usar(['finalidade' => 'Cerca do piquete Açude'], 'uso-21')->assertStatus(201)->json('consumo.id');
        $original = (array) DB::table('consumos_insumo')->where('id', $consumo)->first();

        $r = $this->desfazerUso($consumo, 'desfaz-uso-1')->assertStatus(201);

        $r->assertJsonPath('reenvio_detectado', false);
        $r->assertJsonPath('consumo.id', $consumo);
        $r->assertJsonPath('desfeito.por', 'Marta');
        $r->assertJsonPath('desfeito.em', HojeDaFazenda::de($this->fazenda)->data());
        $this->assertEquals(8350, $r->json('insumo.quantidade'));
        $this->assertEquals(8350, $this->saldo());
        $desfeito = DB::table('desfazeres')->where('tipo', 'consumo_insumo')->sole();
        $this->assertSame($consumo, (int) $desfeito->registro_id);
        $this->assertSame($this->usuarioId, (int) $desfeito->usuario_id);
        $this->assertSame('desfaz-uso-1', $desfeito->chave_idempotencia);
        $this->assertSame($this->fazenda, (int) EventoDominio::where('tipo', 'uso_de_insumo_desfeito')->sole()->fazenda_id);
        $this->assertSame($original, (array) DB::table('consumos_insumo')->where('id', $consumo)->first(), 'o uso original não muda (INV-026)');
    }

    public function test_o_reenvio_do_desfazer_o_uso_e_outra_chave_nao_devolvem_duas_vezes(): void
    {
        $consumo = (int) $this->usar([], 'uso-22')->assertStatus(201)->json('consumo.id');
        $this->desfazerUso($consumo, 'desfaz-uso-2')->assertStatus(201);

        $this->desfazerUso($consumo, 'desfaz-uso-2')->assertOk()->assertJsonPath('reenvio_detectado', true);
        $this->desfazerUso($consumo, 'desfaz-uso-2-outra')->assertStatus(422);

        $this->assertEquals(8350, $this->saldo());
        $this->assertSame(1, DB::table('desfazeres')->where('tipo', 'consumo_insumo')->count());
    }

    public function test_o_uso_que_veio_da_saude_nao_se_desfaz_por_aqui(): void
    {
        $this->comprarOk([['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'dose'], 'quantidade' => 100, 'valor_unitario' => 3.9]], '2026-12-02', 'vac-compra');
        $vacina = $this->insumoDe('Vacina contra aftosa')->id;
        $this->usarNaSaude($vacina, 30, 'saude-1', 3)->assertStatus(201);
        $consumo = (int) DB::table('consumos_insumo')->where('insumo_id', $vacina)->value('id');

        $this->desfazerUso($consumo, 'desfaz-saude')->assertStatus(422)
            ->assertJsonPath('mensagem', 'Este uso veio da Saúde. Para desfazer, abra a vacina na Saúde.');

        $this->assertEquals(70, $this->saldo($vacina));
        $this->assertSame(0, DB::table('desfazeres')->count());
    }

    public function test_desfazer_o_uso_de_outra_fazenda_ou_que_nao_existe_e_recusado(): void
    {
        $consumo = (int) $this->usar([], 'uso-23')->assertStatus(201)->json('consumo.id');
        $vizinha = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;

        $this->desfazerUso($consumo, 'desfaz-alheio', $vizinha)->assertStatus(422);
        $this->desfazerUso(999999, 'desfaz-inexistente')->assertStatus(422);
        $this->auth()->postJson("/api/insumos/usos/{$consumo}/desfazer", ['fazenda_id' => $this->fazenda])->assertStatus(422);

        $this->assertEquals(7700, $this->saldo());
        $this->assertSame(0, DB::table('desfazeres')->count());
    }

    // ---- a leitura do estoque --------------------------------------------------------------------

    public function test_o_uso_direto_aparece_na_lista_com_o_para_que_e_a_unidade(): void
    {
        $consumo = (int) $this->usar(['finalidade' => 'Cerca do piquete Açude'], 'uso-24')->assertStatus(201)->json('consumo.id');

        $leitura = $this->estoque();

        $uso = collect($leitura['movimentos'])->where('tipo', 'uso')->sole();
        $this->assertSame($consumo, $uso['consumo_insumo_id']);
        $this->assertSame('Cerca do piquete Açude', $uso['finalidade']);
        $this->assertSame('m', $uso['unidade']);
        $this->assertSame('2026-12-04', $uso['data']);
        $this->assertEquals(-650, $uso['quantidade']);
        $this->assertNull($uso['desfeito']);
        $this->assertNull($uso['evento_saude_id']);
        $this->assertEquals(7700, $leitura['soma_dos_movimentos']);
    }

    public function test_o_uso_direto_desfeito_fica_na_lista_marcado_e_nao_conta_na_soma(): void
    {
        $desfeito = (int) $this->usar(['finalidade' => 'Cerca do piquete Açude'], 'uso-25')->assertStatus(201)->json('consumo.id');
        $mantido = (int) $this->usar(['quantidade' => 120, 'finalidade' => 'Curral novo'], 'uso-26')->assertStatus(201)->json('consumo.id');
        $this->desfazerUso($desfeito, 'desfaz-uso-3')->assertStatus(201);

        $leitura = $this->estoque();

        $usos = collect($leitura['movimentos'])->where('tipo', 'uso')->keyBy('consumo_insumo_id');
        $this->assertCount(2, $usos, 'o uso direto desfeito não sai da lista');
        $this->assertSame(['em' => HojeDaFazenda::de($this->fazenda)->data(), 'por' => 'Marta'], $usos[$desfeito]['desfeito']);
        $this->assertEquals(-650, $usos[$desfeito]['quantidade']);
        $this->assertNull($usos[$mantido]['desfeito']);
        $this->assertEquals(8350 - 120, $leitura['soma_dos_movimentos']);
        $this->assertEquals($this->saldo(), $leitura['soma_dos_movimentos']);
    }

    public function test_o_uso_da_saude_desfeito_continua_saindo_da_lista(): void
    {
        $this->comprarOk([['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'dose'], 'quantidade' => 100, 'valor_unitario' => 3.9]], '2026-12-02', 'vac-compra');
        $vacina = $this->insumoDe('Vacina contra aftosa')->id;
        $evento = (int) $this->usarNaSaude($vacina, 30, 'saude-2', 3)->assertStatus(201)->json('evento.id');
        $this->usar(['quantidade' => 12], 'uso-27', $vacina)->assertStatus(422); // unidade 'm' num insumo em dose
        $this->usar(['quantidade' => 12, 'unidade' => 'dose'], 'uso-28', $vacina)->assertStatus(201);
        $this->auth()->postJson("/api/eventos-saude/{$evento}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'desfaz-saude-2'])->assertStatus(201);

        $leitura = $this->estoque($vacina);

        $usos = collect($leitura['movimentos'])->where('tipo', 'uso');
        $this->assertCount(1, $usos, 'só o uso direto; o da Saúde desfeita sai (LC23)');
        $this->assertEquals(-12, $usos->first()['quantidade']);
        $this->assertEquals(88, $leitura['soma_dos_movimentos']);
    }
}
