<?php

namespace Tests\Feature\VerticalSeparacaoVenda;

use App\Models\Animal;
use App\Models\Gta;
use App\Models\SeparacaoVenda;
use App\Services\GtaService;
use App\Services\SeparacaoVendaService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PreparaRebanhoDoPacote2;
use Tests\TestCase;

/**
 * Etapa 4, pacote 5 (E4-A5.09, SV1 = A): o "Emitir a GTA" da separação aberta. A emissão com `separacao_venda_id` fecha a separação como
 * `virou_gta`, com o `gta_id`, na mesma transação, e solta quem não entrou na GTA. 15 separadas, 14 na GTA; R$ 41.250,00 combinados
 * e R$ 40.100,00 na GTA (valores diferentes, R3).
 */
class SeparacaoViraGtaTest extends TestCase
{
    use PreparaRebanhoDoPacote2, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    private function auth(): self
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    /** @return array{0: SeparacaoVenda, 1: list<int>} */
    private function separacao(int $n = 15): array
    {
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $ids[] = $this->animal(['sexo' => 'femea', 'categoria' => 'jovem', 'custo_aquisicao' => 2000 + $i * 41.5])->id;
        }
        $s = app(SeparacaoVendaService::class)->registrar($this->bruno, $this->fazenda, $ids, 41250.00, $this->dia(-9).' 00:00:00', 'sep-1', 'João Pereira')['separacao'];

        return [$s, $ids];
    }

    private function emitir(SeparacaoVenda $s, array $ids, string $chave = 'gta-sep', float $valor = 40100.00): Gta
    {
        return app(GtaService::class)->registrar($this->bruno, $this->fazenda, $ids, 'João Pereira', count($ids), $valor, $this->dia(-2).' 00:00:00', $chave, $s->id)['gta'];
    }

    public function test_emitir_a_gta_da_separacao_fecha_a_separacao_e_solta_quem_ficou_de_fora(): void
    {
        [$s, $ids] = $this->separacao();
        $quemFica = $ids[7];
        $naGta = array_values(array_diff($ids, [$quemFica]));

        $gta = $this->emitir($s, $naGta);

        $separacao = $s->fresh();
        $this->assertSame('virou_gta', $separacao->status);
        $this->assertSame($gta->id, $separacao->gta_id);
        $this->assertSame(14, $gta->quantidade_declarada);
        $this->assertSame('40100.00', (string) $gta->fresh()->valor_bruto, 'o valor vem do pedido, não da separação');
        $this->assertSame('emitida', $gta->fresh()->status);
        // As 14 estão na GTA: outra venda não leva. A que ficou de fora voltou a ser livre.
        $this->recusado(fn () => app(VendaService::class)->registrar($this->bruno, $this->fazenda, [$ids[0]], 3000.00, $this->hoje().' 08:00:00', 'v-na-gta'), "A novilha nº {$ids[0]} está na GTA de ".$this->br($this->dia(-2)).' para João Pereira.');
        app(VendaService::class)->registrar($this->bruno, $this->fazenda, [$quemFica], 3000.00, $this->hoje().' 08:00:00', 'v-livre');
        $this->assertSame('vendido', Animal::findOrFail($quemFica)->status);

        $this->assertSame('gta_emitida', $this->eventos('gta_emitida')->first()->tipo);
        $this->assertSame($this->bruno, (int) $this->eventos('separacao_venda_virou_gta')->first()->usuario_id);
        // Leitura: a separação traz a GTA com o dia e o destino ("Virou a GTA de … para João Pereira.").
        $lida = $this->auth()->getJson("/api/separacoes-venda/{$s->id}")->assertOk()->json('separacao');
        $this->assertSame(['id' => $gta->id, 'data_emissao' => $this->dia(-2), 'destino' => 'João Pereira'], $lida['gta']);
        $daGta = $this->auth()->getJson("/api/gtas/{$gta->id}")->assertOk()->json('gta');
        $this->assertSame($s->id, $daGta['da_separacao']['id']);
    }

    public function test_a_gta_da_separacao_aceita_so_animais_dela_e_so_com_a_separacao_aberta(): void
    {
        [$s, $ids] = $this->separacao(3);
        $deFora = $this->animal(['sexo' => 'femea', 'categoria' => 'jovem'])->id;
        $antes = $this->retrato();

        $this->recusado(fn () => $this->emitir($s, [$ids[0], $deFora], 'gta-1'), 'A GTA da separação aceita só animais da separação: nenhum efeito aplicado.');
        $this->assertSame($antes, $this->retrato());
        $this->assertSame('aberta', $s->fresh()->status);

        $this->emitir($s, $ids, 'gta-2');
        // A separação já virou GTA: uma segunda GTA dela é recusada.
        $this->recusado(fn () => $this->emitir($s, [$ids[0]], 'gta-3'), 'A separação já não está aberta: nenhum efeito aplicado.');
        // E a separação cancelada também não emite.
        [$outra, $outros] = [null, null];
        $livres = [$this->animal(['sexo' => 'femea', 'categoria' => 'jovem'])->id];
        $cancelada = app(SeparacaoVendaService::class)->registrar($this->bruno, $this->fazenda, $livres, 3900.00, $this->dia(-3).' 00:00:00', 'sep-canc')['separacao'];
        app(SeparacaoVendaService::class)->cancelar($this->bruno, $cancelada->id, 'desistiu', 'canc-sep');
        $this->recusado(fn () => $this->emitir($cancelada, $livres, 'gta-4'), 'A separação já não está aberta: nenhum efeito aplicado.');
        $this->assertSame(1, Gta::count());
    }

    public function test_cancelar_a_gta_da_separacao_nao_reabre_a_separacao_e_os_animais_ficam_livres(): void
    {
        [$s, $ids] = $this->separacao(3);
        $gta = $this->emitir($s, $ids, 'gta-sep', 8800.00);

        app(GtaService::class)->cancelar($this->bruno, $gta->id, 'duplicada', 'canc-gta');

        $this->assertSame('virou_gta', $s->fresh()->status, 'a separação não volta');
        $this->assertSame(3, Animal::whereIn('id', $ids)->where('status', 'ativo')->count());
        $nova = app(SeparacaoVendaService::class)->registrar($this->bruno, $this->fazenda, $ids, 8700.00, $this->dia(-1).' 00:00:00', 'sep-de-novo')['separacao'];
        $this->assertSame('aberta', $nova->status);
    }

    public function test_pelo_http_a_emissao_com_separacao_venda_id(): void
    {
        [$s, $ids] = $this->separacao(4);

        $r = $this->auth()->postJson('/api/gtas', [
            'fazenda_id' => $this->fazenda, 'animal_ids' => array_slice($ids, 0, 3), 'destino' => 'João Pereira', 'valor_bruto' => 30900.00,
            'data_emissao' => $this->dia(-1), 'separacao_venda_id' => $s->id, 'chave_idempotencia' => 'http-gta-sep',
        ])->assertStatus(201);

        $this->assertSame('virou_gta', $s->fresh()->status);
        $this->assertSame($r->json('gta.id'), $s->fresh()->gta_id);
    }
}
