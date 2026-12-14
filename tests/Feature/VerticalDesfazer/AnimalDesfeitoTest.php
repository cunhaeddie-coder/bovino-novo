<?php

namespace Tests\Feature\VerticalDesfazer;

use App\Models\Animal;
use App\Services\MorteService;
use App\Services\TransferenciaFazendaService;
use App\Services\VendaService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Feature\VerticalDesfazer\Concerns\PreparaCompraDesfazivel;
use Tests\TestCase;

/**
 * Etapa 4, pacote 1 (DE4): o animal cuja entrada foi desfeita ganha o status `desfeito`. É terminal
 * pela guarda do `Animal` (como o `transferido`, INV-052) e não conta em nada: nem no rebanho, nem
 * no lote, nem no piquete, nem no Painel, nem nas saídas (não é venda nem morte). Guarda o lote e
 * o piquete, e o histórico deles mostra a saída. Valores diferentes em tudo (R3).
 */
class AnimalDesfeitoTest extends TestCase
{
    use PreparaCompraDesfazivel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
        Carbon::setTestNow('2026-12-08 15:00:00');
    }

    /** A compra desfeita de 3 animais "a sexar" (os que aparecem em "dados a completar"), no lote e no piquete. */
    private function compraDesfeitaDeTresAnimais(): array
    {
        $c = $this->comprarGarrotes('2026-12-03', 'compra-a-sexar', array_map(fn (string $preco) => [
            'quantidade' => 1, 'sexo' => 'a_sexar', 'categoria' => 'bezerro', 'raca' => 'Nelore', 'preco_por_cabeca' => $preco,
        ], ['1500.00', '1620.00', '1710.00']));
        $lugar = $this->porNoLoteENoPiquete($c['animais']);
        $this->desfazerCompra($c['compra'], 'desfaz-a-sexar')->assertStatus(201);

        return $c + $lugar;
    }

    public function test_o_status_desfeito_e_terminal_pela_guarda_do_animal(): void
    {
        $c = $this->comprarGarrotes();
        $this->desfazerCompra($c['compra'], 'desfaz-terminal')->assertStatus(201);
        $animal = Animal::findOrFail($c['animais'][0]);
        $this->assertSame('desfeito', $animal->status);

        try {
            $animal->update(['status' => 'ativo']);
            $this->fail('o animal desfeito não volta a ativo');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }
        try {
            Animal::findOrFail($c['animais'][1])->update(['nome' => 'Estrela']);
            $this->fail('nenhuma alteração é permitida num animal desfeito');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(['desfeito'], DB::table('animais')->whereIn('id', $c['animais'])->pluck('status')->unique()->all());
    }

    public function test_o_ativo_continua_podendo_mudar_o_controle_negativo_da_guarda(): void
    {
        $c = $this->comprarGarrotes();
        $outra = $this->comprarGarrotes('2026-12-04', 'compra-que-fica', [
            ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'preco_por_cabeca' => '3050.00'],
        ]);
        $this->desfazerCompra($c['compra'], 'desfaz-controle')->assertStatus(201);

        Animal::findOrFail($outra['animais'][0])->update(['nome' => 'Estrela']);

        $this->assertSame('Estrela', Animal::findOrFail($outra['animais'][0])->nome);
    }

    public function test_o_animal_desfeito_fica_fora_do_rebanho_e_dos_dados_a_completar(): void
    {
        $outra = $this->comprarGarrotes('2026-12-04', 'compra-que-fica', [
            ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'preco_por_cabeca' => '3050.00'],
        ]);
        $c = $this->comprarGarrotes('2026-12-03', 'compra-a-sexar', array_map(fn (string $preco) => [
            'quantidade' => 1, 'sexo' => 'a_sexar', 'categoria' => 'bezerro', 'raca' => 'Nelore', 'preco_por_cabeca' => $preco,
        ], ['1500.00', '1620.00', '1710.00']));
        $this->assertSame(3, $this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}")->json('pendencias.a_sexar'), 'antes: os 3 a sexar contam');

        $this->desfazerCompra($c['compra'], 'desfaz-rebanho')->assertStatus(201);

        $ativos = $this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}&status=ativo");
        $this->assertSame($outra['animais'], collect($ativos->json('animais'))->pluck('id')->all(), 'só o animal da outra compra está no rebanho');
        $ativos->assertJsonPath('pendencias.a_sexar', 0);
        $this->assertSame([], $this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}&pendente=1")->json('animais'));
        $desfeitos = $this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}&status=desfeito");
        // DC2: do mais novo ao mais antigo (mesma entrada: o maior id primeiro).
        $this->assertSame(array_reverse($c['animais']), collect($desfeitos->json('animais'))->pluck('id')->all(), 'a ficha ainda os acha pelo status');
        $this->auth()->getJson("/api/animais/{$c['animais'][0]}?fazenda_id={$this->fazenda}")->assertStatus(200)->assertJsonPath('animal.status', 'desfeito');
    }

    public function test_o_painel_nao_conta_o_animal_desfeito(): void
    {
        $c = $this->comprarGarrotes('2026-12-03', 'compra-a-sexar', array_map(fn (string $preco) => [
            'quantidade' => 1, 'sexo' => 'a_sexar', 'categoria' => 'bezerro', 'raca' => 'Nelore', 'preco_por_cabeca' => $preco,
        ], ['1500.00', '1620.00', '1710.00']));
        $this->porNoLoteENoPiquete($c['animais']);
        $antes = collect($this->auth()->getJson("/api/painel?fazenda_id={$this->fazenda}")->json('avisos'))->firstWhere('tipo', 'dados_a_completar');
        $this->assertSame(3, $antes['quantidade'], 'antes: os 3 a sexar avisam');

        $this->desfazerCompra($c['compra'], 'desfaz-painel')->assertStatus(201);

        $avisos = $this->auth()->getJson("/api/painel?fazenda_id={$this->fazenda}")->json('avisos');
        $this->assertSame([], array_values(array_filter($avisos, fn ($a) => in_array($a['tipo'], ['dados_a_completar', 'contas_pendentes'], true))));
    }

    public function test_o_lote_nao_conta_o_desfeito_e_o_historico_mostra_a_saida(): void
    {
        $c = $this->compraDesfeitaDeTresAnimais();

        $lote = $this->auth()->getJson("/api/lotes/{$c['lote']}?fazenda_id={$this->fazenda}");

        $lote->assertStatus(200);
        $lote->assertJsonPath('lote.qtd_animais', 0);
        $lote->assertJsonPath('lote.custo_total', '0.00');
        $lote->assertJsonPath('lote.custo_medio', null);
        $lote->assertJsonPath('lote.desfeito_em', null);
        $this->assertSame([], $lote->json('lote.animais'));
        $saidas = collect($lote->json('lote.sairam_do_rebanho'));
        $this->assertSame($c['animais'], $saidas->pluck('id')->all());
        $this->assertSame(['desfeito'], $saidas->pluck('status')->unique()->all());
        $this->assertSame(['2026-12-08'], $saidas->pluck('data_saida')->unique()->all());
        $lista = collect($this->auth()->getJson("/api/lotes?fazenda_id={$this->fazenda}")->json('lotes'))->firstWhere('id', $c['lote']);
        $this->assertSame(0, $lista['qtd_animais']);
    }

    public function test_o_piquete_nao_conta_o_desfeito_e_o_historico_mostra_a_saida(): void
    {
        $c = $this->compraDesfeitaDeTresAnimais();

        $piquete = $this->auth()->getJson("/api/piquetes/{$c['piquete']}?fazenda_id={$this->fazenda}");

        $piquete->assertStatus(200);
        $this->assertSame([], $piquete->json('piquete.animais'));
        $saida = collect($piquete->json('piquete.historico'))->firstWhere('tipo', 'saida_da_fazenda');
        $this->assertNotNull($saida, 'o histórico mostra a saída pelo mesmo caminho da venda e da morte');
        $this->assertSame('desfeito', $saida['motivo']);
        $this->assertSame(3, $saida['quantidade']);
        $this->assertSame('2026-12-08', $saida['data']);
    }

    public function test_o_desfeito_nao_e_venda_nem_morte_nem_transferencia_e_nao_entra_nas_saidas(): void
    {
        $c = $this->compraDesfeitaDeTresAnimais();

        $this->assertSame(0, DB::table('vendas')->count());
        $this->assertSame(0, DB::table('mortes')->count());
        $this->assertSame(0, DB::table('transferencias_fazenda')->count());
        $this->assertSame(0, DB::table('venda_animal')->count());
        $situacoes = collect($this->auth()->getJson("/api/compras/{$c['compra']}?fazenda_id={$this->fazenda}")->json('compra.animais'))->pluck('situacao');
        $this->assertSame(['desfeito'], $situacoes->pluck('tipo')->unique()->all());
        $this->assertSame([null], $situacoes->pluck('venda_id')->unique()->all());
        $this->assertSame([null], $situacoes->pluck('destino')->unique()->all());
    }

    public function test_o_animal_desfeito_nao_se_vende_nao_morre_nem_se_transfere(): void
    {
        $c = $this->compraDesfeitaDeTresAnimais();
        $destino = $this->outraFazendaDoTitular();
        $alvo = $c['animais'][0];

        foreach ([
            fn () => app(VendaService::class)->registrar($this->usuarioId, $this->fazenda, [$alvo], 2210.30, '2026-12-09', 'venda-desfeito'),
            fn () => app(MorteService::class)->registrar($this->usuarioId, $this->fazenda, [$alvo], 'raio', '2026-12-09', 'morte-desfeito'),
            fn () => app(TransferenciaFazendaService::class)->transferir($this->usuarioId, $this->fazenda, $destino, [$alvo], 'transferencia-desfeito'),
        ] as $acao) {
            try {
                $acao();
                $this->fail('o animal desfeito não sai por nenhum outro caminho');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame('desfeito', DB::table('animais')->where('id', $alvo)->value('status'));
    }
}
