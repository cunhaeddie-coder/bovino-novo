<?php

namespace Tests\Feature\VerticalGta;

use App\Models\Animal;
use App\Models\Gta;
use App\Models\Venda;
use App\Services\GtaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PreparaRebanhoDoPacote2;
use Tests\TestCase;

/**
 * Etapa 4, pacote 5 (E4-A5.01, DE8, LSV5): "Concluída em" e a data da emissão. O dia não pode ser depois de hoje nem antes da
 * emissão; a venda e a saída ficam no dia escolhido, e a conclusão fica no instante do toque. Sem o dia, vale o dia de hoje da fazenda.
 */
class ConcluirComODiaTest extends TestCase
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

    /** @return array{0: Gta, 1: list<int>} */
    private function gta(string $emitidaEm, string $chave = 'gta-dia', float $valor = 66000.00): array
    {
        $ids = [];
        foreach ([2100.0, 2237.5, 2310.25] as $custo) {
            $ids[] = $this->animal(['sexo' => 'macho', 'categoria' => 'adulto', 'custo_aquisicao' => $custo])->id;
        }
        $gta = app(GtaService::class)->registrar($this->bruno, $this->fazenda, $ids, 'Frigorífico Pantanal', 3, $valor, $emitidaEm.' 00:00:00', $chave)['gta'];

        return [$gta, $ids];
    }

    public function test_concluir_com_o_dia_grava_a_venda_e_a_saida_no_dia_escolhido_e_a_conclusao_no_instante(): void
    {
        [$gta, $ids] = $this->gta($this->dia(-9));

        $resultado = app(GtaService::class)->concluir($this->bruno, $gta->id, $this->dia(-3));

        $this->assertFalse($resultado['reenvio_detectado']);
        $venda = Venda::findOrFail($gta->fresh()->venda_id);
        $this->assertSame($this->dia(-3), $this->diaDe($venda->data_venda));
        $this->assertSame('66000.00', (string) $venda->valor_bruto);
        foreach ($ids as $id) {
            $this->assertSame($this->dia(-3), $this->diaDe(Animal::findOrFail($id)->data_saida));
        }
        $conclusao = $gta->fresh()->data_conclusao;
        $this->assertTrue($conclusao->diffInSeconds(now()) < 120, 'a conclusão é o instante do toque, não o dia escolhido');
        $this->assertSame($this->dia(-3), $this->eventos('gta_concluida')->first()->payload['dia']);
    }

    public function test_concluir_sem_o_dia_continua_no_dia_de_hoje_da_fazenda(): void
    {
        [$gta, $ids] = $this->gta($this->dia(-9));

        app(GtaService::class)->concluir($this->bruno, $gta->id);

        $this->assertSame($this->hoje(), $this->diaDe(Venda::findOrFail($gta->fresh()->venda_id)->data_venda));
        $this->assertSame($this->hoje(), $this->diaDe(Animal::findOrFail($ids[0])->data_saida));
    }

    public function test_o_dia_depois_de_hoje_ou_antes_da_emissao_e_recusado_sem_efeito_e_o_limite_passa(): void
    {
        [$gta, $ids] = $this->gta($this->dia(-9));
        $antes = $this->retrato();

        $this->recusado(fn () => app(GtaService::class)->concluir($this->bruno, $gta->id, $this->dia(1)), 'A data não pode ser depois de hoje.');
        $this->recusado(fn () => app(GtaService::class)->concluir($this->bruno, $gta->id, $this->dia(-10)), 'A data não pode ser antes da emissão da GTA ('.$this->br($this->dia(-9)).').');
        $this->recusado(fn () => app(GtaService::class)->concluir($this->bruno, $gta->id, '03/12/2026'), 'Informe a data.');
        $this->assertSame($antes, $this->retrato());
        $this->assertSame('emitida', $gta->fresh()->status);

        // O controle: o dia da emissão, o limite, passa.
        app(GtaService::class)->concluir($this->bruno, $gta->id, $this->dia(-9));
        $this->assertSame('concluida', $gta->fresh()->status);
        $this->assertSame($this->dia(-9), $this->diaDe(Animal::findOrFail($ids[0])->data_saida));
    }

    public function test_a_data_da_emissao_depois_de_hoje_e_recusada_e_a_com_hora_grava_o_dia_as_zero_horas(): void
    {
        $id = $this->animal(['sexo' => 'macho', 'categoria' => 'adulto'])->id;

        $this->recusado(fn () => app(GtaService::class)->registrar($this->bruno, $this->fazenda, [$id], 'Frigorífico Pantanal', 1, 6600.00, $this->dia(1).' 00:00:00', 'gta-futura'), 'A data não pode ser depois de hoje.');
        $this->assertSame(0, Gta::count());

        $gta = app(GtaService::class)->registrar($this->bruno, $this->fazenda, [$id], 'Frigorífico Pantanal', 1, 6600.00, $this->dia(-2).' 13:45:10', 'gta-hoje')['gta'];
        $this->assertSame($this->dia(-2).' 00:00:00', $gta->fresh()->data_emissao->format('Y-m-d H:i:s'), 'o dia às 00:00:00, sem a hora digitada');
    }

    public function test_pelo_http_a_emissao_aceita_so_o_dia_e_recusa_texto_livre_e_o_concluir_leva_o_dia(): void
    {
        $id = $this->animal(['sexo' => 'macho', 'categoria' => 'adulto'])->id;
        $corpo = ['fazenda_id' => $this->fazenda, 'animal_ids' => [$id], 'destino' => 'Frigorífico Pantanal', 'valor_bruto' => 6600.00, 'chave_idempotencia' => 'http-gta'];

        $this->auth()->postJson('/api/gtas', $corpo + ['data_emissao' => 'ontem de manhã'])->assertStatus(422);
        $this->auth()->postJson('/api/gtas', $corpo + ['data_emissao' => $this->dia(1)])->assertStatus(422)->assertJsonPath('mensagem', 'A data não pode ser depois de hoje.');
        $gta = $this->auth()->postJson('/api/gtas', $corpo + ['data_emissao' => $this->dia(-6)])->assertStatus(201)->json('gta');
        $this->assertSame($this->dia(-6).' 00:00:00', Gta::findOrFail($gta['id'])->data_emissao->format('Y-m-d H:i:s'));

        $this->auth()->postJson("/api/gtas/{$gta['id']}/concluir", ['data' => $this->dia(-7)])->assertStatus(422)
            ->assertJsonPath('mensagem', 'A data não pode ser antes da emissão da GTA ('.$this->br($this->dia(-6)).').');
        $this->auth()->postJson("/api/gtas/{$gta['id']}/concluir", ['data' => $this->dia(-4)])->assertOk()->assertJsonPath('gta.status', 'concluida');
        $this->assertSame($this->dia(-4), $this->diaDe(Venda::findOrFail(Gta::findOrFail($gta['id'])->venda_id)->data_venda));

        $lido = $this->auth()->getJson("/api/gtas/{$gta['id']}")->assertOk()->json('gta');
        $this->assertSame($this->dia(-4), $lido['concluida_no_dia']);
        $this->assertSame('1 boi', $lido['resumo']);
    }
}
