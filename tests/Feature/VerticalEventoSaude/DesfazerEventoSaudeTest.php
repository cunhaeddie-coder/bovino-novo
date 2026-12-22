<?php

namespace Tests\Feature\VerticalEventoSaude;

use App\Models\Animal;
use App\Models\ConsumoInsumo;
use App\Models\EventoSaude;
use App\Models\Fazenda;
use App\Models\Insumo;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AuthService;
use App\Services\EstoqueDoInsumo;
use App\Services\EventoSaudeService;
use App\Services\GtaService;
use App\Services\PesagemService;
use App\Services\VendaService;
use App\Support\HojeDaFazenda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * E4-A1.04, DE12: desfazer o evento de saúde lançado por engano.
 *
 * Contrato escolhido (a E4-A1.11 segue): `POST /api/eventos-saude/{evento}/desfazer` com `fazenda_id` e
 * `chave_idempotencia` (e `motivo`, opcional), no molde de `POST /api/compras-insumo/{compra}/desfazer`:
 * 201 com `reenvio_detectado: false`, 200 com `true` no reenvio. Duas linhas em `desfazeres`: tipo `evento_saude`
 * (chave do pedido) e tipo `consumo_insumo` (chave + ":consumo"). O original fica (INV-026), o insumo volta ao
 * estoque, e o leitor do estoque e a lista de eventos (a que mostra a vacina e o certificado) marcam o desfeito:
 * o estoque deixa de listar o uso, e a lista traz `desfeito: {em, por}` (nulo se não foi desfeito, LC23).
 *
 * Cenário: 100 doses; o evento 1 usa 30 em 3 animais (vacina com certificado), o evento 2 usa 12,5 em 2.
 */
class DesfazerEventoSaudeTest extends TestCase
{
    use RefreshDatabase;

    private int $fazenda;

    private int $usuario;

    private string $token;

    private int $insumo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $jose = app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        $this->usuario = $jose->id;
        Papel::create(['usuario_id' => $this->usuario, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->token = Usuario::where('email', 'jose@fazenda.com')->firstOrFail()->createToken('teste')->plainTextToken;
        $this->insumo = Insumo::create(['fazenda_id' => $this->fazenda, 'nome' => 'Vacina Aftosa', 'quantidade' => 100])->id;
    }

    private function auth(): self
    {
        app('auth')->forgetGuards();

        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    /** @return int[] */
    private function animais(int $quantos): array
    {
        return collect(range(1, $quantos))->map(fn (int $i) => Animal::create([
            'fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => 1000 + $i * 137, 'status' => 'ativo',
        ])->id)->all();
    }

    private function vacinar(int $animais, float $quantidade, string $chave, bool $comCertificado = false): EventoSaude
    {
        return app(EventoSaudeService::class)->registrar(
            $this->usuario, $this->fazenda, $this->animais($animais), $this->insumo, $quantidade, 'Vacina aftosa', '2026-12-03 08:00:00', $chave,
            $comCertificado ? 'CERT-2026-0451' : null, $comCertificado ? 'aftosa' : null
        )['evento'];
    }

    private function desfazer(int $evento, string $chave, ?int $fazenda = null, ?string $motivo = null)
    {
        return $this->auth()->postJson("/api/eventos-saude/{$evento}/desfazer", array_filter([
            'fazenda_id' => $fazenda ?? $this->fazenda, 'chave_idempotencia' => $chave, 'motivo' => $motivo,
        ], fn ($v) => $v !== null));
    }

    private function estoque(): float
    {
        return (float) Insumo::find($this->insumo)->quantidade;
    }

    public function test_desfazer_devolve_o_insumo_e_grava_as_duas_linhas_em_desfazeres(): void
    {
        $evento = $this->vacinar(3, 30.0, 'saude-1', comCertificado: true);
        $this->assertEqualsWithDelta(70.0, $this->estoque(), 0.001);

        $resposta = $this->desfazer($evento->id, 'desfaz-1', motivo: 'Lançada no lote errado');

        $resposta->assertStatus(201);
        $resposta->assertJsonPath('reenvio_detectado', false);
        $this->assertEqualsWithDelta(100.0, $this->estoque(), 0.001);

        $doEvento = DB::table('desfazeres')->where('tipo', 'evento_saude')->sole();
        $this->assertSame($evento->id, (int) $doEvento->registro_id);
        $this->assertSame(1, (int) $doEvento->ocorrencia);
        $this->assertSame($this->usuario, (int) $doEvento->usuario_id);
        $this->assertSame($this->fazenda, (int) $doEvento->fazenda_id);
        $this->assertSame('desfaz-1', $doEvento->chave_idempotencia);
        $this->assertSame('Lançada no lote errado', $doEvento->motivo);

        $doConsumo = DB::table('desfazeres')->where('tipo', 'consumo_insumo')->sole();
        $this->assertSame($evento->consumo_insumo_id, (int) $doConsumo->registro_id);
        $this->assertSame('desfaz-1:consumo', $doConsumo->chave_idempotencia);
        $this->assertSame(2, DB::table('desfazeres')->count());
    }

    /** DE12: nada segura o desfazer da saúde; nem a pesagem, nem a venda, nem a GTA emitida depois da vacina (LC23). */
    public function test_nada_segura_o_desfazer_nem_a_pesagem_nem_a_venda_nem_a_gta_depois_da_vacina(): void
    {
        $evento = $this->vacinar(3, 27.5, 'saude-nada-segura');
        $animais = EventoSaude::findOrFail($evento->id)->animal_ids;
        $this->assertCount(3, $animais);
        app(PesagemService::class)->registrar($this->usuario, $this->fazenda, $animais[0], 431.5, '2026-12-05', 'pesagem-depois');
        app(GtaService::class)->registrar($this->usuario, $this->fazenda, [$animais[1]], 'Frigorífico Pantanal', 1, 4720.00, '2026-12-06 08:00:00', 'gta-depois');
        app(VendaService::class)->registrar($this->usuario, $this->fazenda, [$animais[2]], 3890.00, '2026-12-07 10:00:00', 'venda-depois');
        $this->assertEqualsWithDelta(72.5, $this->estoque(), 0.001);

        $this->desfazer($evento->id, 'desfaz-com-fatos-depois')->assertStatus(201);

        $this->assertEqualsWithDelta(100.0, $this->estoque(), 0.001, 'o insumo volta ao estoque');
        $this->assertSame(1, DB::table('desfazeres')->where('tipo', 'evento_saude')->count());
        $this->assertSame(['ativo', 'ativo', 'vendido'], Animal::whereIn('id', $animais)->orderBy('id')->pluck('status')->all(), 'os fatos de depois ficam como estavam');
    }

    /** INV-026: o fato original não muda nem some. */
    public function test_o_evento_e_o_consumo_originais_ficam_como_eram(): void
    {
        $evento = $this->vacinar(2, 12.5, 'saude-2');
        $consumoAntes = (array) DB::table('consumos_insumo')->where('id', $evento->consumo_insumo_id)->first();
        $eventoAntes = (array) DB::table('eventos_saude')->where('id', $evento->id)->first();

        $this->desfazer($evento->id, 'desfaz-2')->assertStatus(201);

        $this->assertSame($eventoAntes, (array) DB::table('eventos_saude')->where('id', $evento->id)->first());
        $this->assertSame($consumoAntes, (array) DB::table('consumos_insumo')->where('id', $evento->consumo_insumo_id)->first());
        $this->assertSame(1, ConsumoInsumo::count());
    }

    public function test_o_reenvio_com_a_mesma_chave_devolve_200_e_nao_devolve_o_insumo_duas_vezes(): void
    {
        $evento = $this->vacinar(3, 30.0, 'saude-3');
        $this->desfazer($evento->id, 'desfaz-3')->assertStatus(201);

        $reenvio = $this->desfazer($evento->id, 'desfaz-3');

        $reenvio->assertStatus(200);
        $reenvio->assertJsonPath('reenvio_detectado', true);
        $this->assertEqualsWithDelta(100.0, $this->estoque(), 0.001);
        $this->assertSame(2, DB::table('desfazeres')->count());
    }

    /** DE3: o "uma vez" é do banco. Outra chave no mesmo evento é recusada, sem efeito. */
    public function test_desfazer_de_novo_com_outra_chave_e_recusado_sem_efeito(): void
    {
        $evento = $this->vacinar(3, 30.0, 'saude-4');
        $this->desfazer($evento->id, 'desfaz-4a')->assertStatus(201);

        $this->desfazer($evento->id, 'desfaz-4b')->assertStatus(422);

        $this->assertEqualsWithDelta(100.0, $this->estoque(), 0.001);
        $this->assertSame(2, DB::table('desfazeres')->count());
    }

    public function test_so_o_evento_desfeito_volta_ao_estoque(): void
    {
        $primeiro = $this->vacinar(3, 30.0, 'saude-5a');
        $this->vacinar(2, 12.5, 'saude-5b');
        $this->assertEqualsWithDelta(57.5, $this->estoque(), 0.001);

        $this->desfazer($primeiro->id, 'desfaz-5')->assertStatus(201);

        $this->assertEqualsWithDelta(87.5, $this->estoque(), 0.001);
    }

    /** DE12: o leitor do estoque ignora o consumo desfeito; o outro uso segue na lista. */
    public function test_o_leitor_do_estoque_ignora_o_uso_desfeito(): void
    {
        $desfeito = $this->vacinar(3, 30.0, 'saude-6a');
        $mantido = $this->vacinar(2, 12.5, 'saude-6b');

        $this->desfazer($desfeito->id, 'desfaz-6')->assertStatus(201);

        $leitura = app(EstoqueDoInsumo::class)->ler($this->usuario, $this->fazenda, $this->insumo);
        $usos = collect($leitura['movimentos'])->where('tipo', 'uso');
        $this->assertSame([$mantido->id], $usos->pluck('evento_saude_id')->all());
        $this->assertEquals(-12.5, (float) $leitura['soma_dos_movimentos']);
    }

    /** DE12: a lista (a vacina e o certificado) marca o desfeito, e o outro evento segue contando. */
    public function test_a_lista_de_eventos_marca_o_desfeito(): void
    {
        $desfeito = $this->vacinar(3, 30.0, 'saude-7a', comCertificado: true);
        $mantido = $this->vacinar(2, 12.5, 'saude-7b', comCertificado: true);

        $this->desfazer($desfeito->id, 'desfaz-7')->assertStatus(201);

        $lista = collect($this->auth()->getJson("/api/eventos-saude?fazenda_id={$this->fazenda}")->assertOk()->json('eventos'))->keyBy('id');
        $this->assertSame('José', $lista[$desfeito->id]['desfeito']['por']);
        $this->assertSame(HojeDaFazenda::de($this->fazenda)->data(), $lista[$desfeito->id]['desfeito']['em']);
        $this->assertNull($lista[$mantido->id]['desfeito']);
    }

    /** DE12 (LC23): a ficha do animal tira o evento desfeito do histórico e mantém o outro. */
    public function test_a_ficha_do_animal_nao_traz_o_evento_desfeito(): void
    {
        $desfeito = $this->vacinar(3, 30.0, 'saude-11a');
        $mantido = app(EventoSaudeService::class)->registrar(
            $this->usuario, $this->fazenda, [Animal::orderBy('id')->first()->id], $this->insumo, 4.0, 'Vermífugo', '2026-12-04 08:00:00', 'saude-11b'
        )['evento'];
        $animal = Animal::orderBy('id')->first()->id;

        $antes = collect($this->auth()->getJson("/api/animais/{$animal}?fazenda_id={$this->fazenda}")->assertOk()->json('historico'))->where('tipo', 'saude');
        $this->assertSame([$desfeito->id, $mantido->id], $antes->pluck('evento_saude_id')->sort()->values()->all());

        $this->desfazer($desfeito->id, 'desfaz-11')->assertStatus(201);

        $depois = collect($this->auth()->getJson("/api/animais/{$animal}?fazenda_id={$this->fazenda}")->assertOk()->json('historico'))->where('tipo', 'saude');
        $this->assertSame([$mantido->id], $depois->pluck('evento_saude_id')->values()->all());
    }

    public function test_evento_de_outra_fazenda_e_recusado_sem_efeito(): void
    {
        $evento = $this->vacinar(3, 30.0, 'saude-8');
        $outra = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        Papel::create(['usuario_id' => $this->usuario, 'fazenda_id' => $outra, 'papel' => 'dono']);

        $this->desfazer($evento->id, 'desfaz-8', fazenda: $outra)->assertStatus(422);

        $this->assertEqualsWithDelta(70.0, $this->estoque(), 0.001);
        $this->assertSame(0, DB::table('desfazeres')->count());
    }

    public function test_quem_nao_e_da_fazenda_nao_desfaz(): void
    {
        $evento = $this->vacinar(3, 30.0, 'saude-9');
        $mariazinha = app(AuthService::class)->registrar('Mariazinha', 'maria@outra.com', null, 'senha123');
        $token = Usuario::find($mariazinha->id)->createToken('teste')->plainTextToken;
        app('auth')->forgetGuards();

        $this->withHeader('Authorization', "Bearer {$token}")->postJson("/api/eventos-saude/{$evento->id}/desfazer", [
            'fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'desfaz-9',
        ])->assertStatus(422);

        $this->assertEqualsWithDelta(70.0, $this->estoque(), 0.001);
        $this->assertSame(0, DB::table('desfazeres')->count());
    }

    /** DE13: o desfazer é de quem opera (dono e gerente); o vaqueiro, não. Aqui, só dono e gerente existem (DA11). */
    public function test_o_gerente_desfaz(): void
    {
        $evento = $this->vacinar(2, 12.5, 'saude-10');
        $gerente = app(AuthService::class)->registrar('Eddie', 'eddie@fazenda.com', null, 'senha123');
        Papel::create(['usuario_id' => $gerente->id, 'fazenda_id' => $this->fazenda, 'papel' => 'gerente']);
        $token = Usuario::find($gerente->id)->createToken('teste')->plainTextToken;
        app('auth')->forgetGuards();

        $this->withHeader('Authorization', "Bearer {$token}")->postJson("/api/eventos-saude/{$evento->id}/desfazer", [
            'fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'desfaz-10',
        ])->assertStatus(201);

        $this->assertSame($gerente->id, (int) DB::table('desfazeres')->where('tipo', 'evento_saude')->value('usuario_id'));
    }

    // ---- E4-A4.02 (LP24, LP27): a unidade conferida na Saúde e o desfazer de antes da conversão ----------

    private function aplicar(int $insumo, float $quantidade, ?string $unidade, string $chave)
    {
        return $this->auth()->postJson('/api/eventos-saude', array_filter([
            'fazenda_id' => $this->fazenda, 'animal_ids' => $this->animais(2), 'insumo_id' => $insumo, 'quantidade' => $quantidade, 'unidade' => $unidade,
            'descricao' => 'Vacina aftosa', 'data_aplicacao' => '2026-12-03 08:00:00', 'chave_idempotencia' => $chave,
        ], fn ($v) => $v !== null));
    }

    public function test_a_saude_confere_a_unidade_que_a_tela_mostrou_e_sem_ela_vale_a_do_insumo(): void
    {
        $dose = Insumo::create(['fazenda_id' => $this->fazenda, 'nome' => 'Vacina contra aftosa', 'quantidade' => 83, 'unidade' => 'dose'])->id;

        $this->aplicar($dose, 4, 'frasco', 'unid-1')->assertStatus(422)
            ->assertJsonPath('mensagem', 'A unidade de Vacina contra aftosa mudou para dose. Confira a quantidade.');
        $this->assertEqualsWithDelta(83.0, (float) Insumo::find($dose)->quantidade, 0.001);
        $this->assertSame(0, EventoSaude::count());

        $this->aplicar($dose, 4, 'dose', 'unid-2')->assertStatus(201);
        $this->aplicar($dose, 6.5, null, 'unid-3')->assertStatus(201);

        $this->assertEqualsWithDelta(72.5, (float) Insumo::find($dose)->quantidade, 0.001);
    }

    public function test_desfazer_a_vacina_de_antes_da_conversao_devolve_a_quantidade_vezes_o_fator(): void
    {
        $frasco = Insumo::create(['fazenda_id' => $this->fazenda, 'nome' => 'Vermífugo Ivermax', 'quantidade' => 40, 'unidade' => 'frasco', 'valor_referencia' => 100])->id;
        $evento = $this->aplicar($frasco, 5, 'frasco', 'fator-1')->assertStatus(201)->json('evento.id');
        $outro = $this->aplicar($frasco, 3, 'frasco', 'fator-2')->assertStatus(201)->json('evento.id');
        $this->auth()->postJson("/api/insumos/{$frasco}/conversao", [
            'fazenda_id' => $this->fazenda, 'unidade_nova' => 'dose', 'quantidade_por_embalagem' => 30,
            'embalagem' => 'frasco', 'embalagem_plural' => 'frascos', 'chave_idempotencia' => 'fator-conv',
        ])->assertStatus(201);
        $this->assertEqualsWithDelta(960.0, (float) Insumo::find($frasco)->quantidade, 0.001, '(40 - 5 - 3) frascos x 30 doses');

        $this->desfazer($evento, 'fator-desfaz-1')->assertStatus(201);

        $this->assertEqualsWithDelta(1110.0, (float) Insumo::find($frasco)->quantidade, 0.001, '5 frascos x 30 doses voltam');
        $this->aplicar($frasco, 12.5, 'dose', 'fator-3')->assertStatus(201);
        $this->assertEqualsWithDelta(1097.5, (float) Insumo::find($frasco)->quantidade, 0.001);
        $this->assertNotSame($evento, $outro);
    }
}
