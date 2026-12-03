<?php

namespace Tests\Feature\VerticalMarcacaoCioPrenhez;

use App\Models\Animal;
use App\Models\ConfirmacaoPrenhez;
use App\Models\Fazenda;
use App\Models\MarcacaoCio;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * DAc8 (B10) — GET /api/marcacoes-cio traz a vaca e quem montou inteiros;
 * GET /api/confirmacoes-prenhez traz a vaca inteira.
 */
class ListasDaReproducaoTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private int $fazenda;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $usuario = app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->token = Usuario::where('email', 'jose@fazenda.com')->firstOrFail()->createToken('teste')->plainTextToken;
    }

    private function animal(array $extra): Animal
    {
        static $custo = 2200;
        $custo += 149;

        return Animal::create($extra + ['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo']);
    }

    private function lista(string $caminho)
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}")->getJson("{$caminho}?fazenda_id={$this->fazenda}")->assertOk();
    }

    public function test_marcacoes_de_cio_trazem_a_vaca_e_quem_montou(): void
    {
        $mimosa = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Nelore', 'nome' => 'Mimosa']);
        $sem = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Gir']);
        $faisca = $this->animal(['sexo' => 'macho', 'categoria' => 'adulto', 'raca' => 'Tabapuã', 'nome' => 'Faísca', 'funcao_reprodutiva' => 'rufiao']);
        $touro = $this->animal(['sexo' => 'macho', 'categoria' => 'reprodutor', 'raca' => 'Angus']);
        $m1 = MarcacaoCio::create(['fazenda_id' => $this->fazenda, 'vaca_id' => $mimosa->id, 'rufiao_id' => $faisca->id, 'data_marcacao' => '2026-10-05 06:00:00', 'chave_idempotencia' => 'c-1']);
        $m2 = MarcacaoCio::create(['fazenda_id' => $this->fazenda, 'vaca_id' => $sem->id, 'rufiao_id' => $touro->id, 'data_marcacao' => '2026-10-07 06:00:00', 'chave_idempotencia' => 'c-2']);
        // depois da marcação, o rufião sai do rebanho: continua inteiro na lista
        $faisca->update(['status' => 'vendido', 'data_saida' => '2026-11-10']);

        $lista = collect($this->lista('/api/marcacoes-cio')->json('marcacoes'))->keyBy('id');

        $a = $lista[$m1->id];
        $this->assertSame($mimosa->id, $a['vaca']['id']);
        $this->assertSame('Mimosa', $a['vaca']['nome']);
        $this->assertSame('Nelore', $a['vaca']['raca']);
        $this->assertSame('femea', $a['vaca']['sexo']);
        $this->assertSame($faisca->id, $a['quem_montou']['id']);
        $this->assertSame('Faísca', $a['quem_montou']['nome']);
        $this->assertSame('rufiao', $a['quem_montou']['funcao_reprodutiva']);
        $this->assertSame('vendido', $a['quem_montou']['status']);

        $b = $lista[$m2->id];
        $this->assertNull($b['vaca']['nome']);
        $this->assertSame('Gir', $b['vaca']['raca']);
        $this->assertSame('reprodutor', $b['quem_montou']['categoria']);
        $this->assertSame('Angus', $b['quem_montou']['raca']);
        $this->assertNull($b['quem_montou']['funcao_reprodutiva']);
    }

    public function test_confirmacoes_de_prenhez_trazem_a_vaca(): void
    {
        $mimosa = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Nelore', 'nome' => 'Mimosa']);
        $jurema = $this->animal(['sexo' => 'femea', 'categoria' => 'jovem', 'raca' => 'Guzerá']);
        $c1 = ConfirmacaoPrenhez::create(['fazenda_id' => $this->fazenda, 'vaca_id' => $mimosa->id, 'resultado' => 'positivo', 'tipo_exame' => 'toque', 'data_confirmacao' => '2026-12-03 09:00:00', 'data_parto_estimada' => '2027-07-15', 'chave_idempotencia' => 'p-1']);
        $c2 = ConfirmacaoPrenhez::create(['fazenda_id' => $this->fazenda, 'vaca_id' => $jurema->id, 'resultado' => 'negativo', 'tipo_exame' => 'ultrassom', 'data_confirmacao' => '2026-12-01 09:00:00', 'chave_idempotencia' => 'p-2']);

        $lista = collect($this->lista('/api/confirmacoes-prenhez')->json('confirmacoes'))->keyBy('id');

        $this->assertSame($mimosa->id, $lista[$c1->id]['vaca']['id']);
        $this->assertSame('Mimosa', $lista[$c1->id]['vaca']['nome']);
        $this->assertSame('adulto', $lista[$c1->id]['vaca']['categoria']);
        $this->assertSame('Nelore', $lista[$c1->id]['vaca']['raca']);
        $this->assertSame($jurema->id, $lista[$c2->id]['vaca']['id']);
        $this->assertNull($lista[$c2->id]['vaca']['nome']);
        $this->assertSame('Guzerá', $lista[$c2->id]['vaca']['raca']);
        $this->assertSame('ativo', $lista[$c2->id]['vaca']['status']);
    }
}
