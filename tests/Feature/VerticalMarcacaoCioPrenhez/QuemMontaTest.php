<?php

namespace Tests\Feature\VerticalMarcacaoCioPrenhez;

use App\Models\Animal;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\MarcacaoCio;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\MarcacaoCioService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * DAc5 (P3, aprovada em 03/12/2026): quem monta na marcação de cio. Ativo,
 * macho e (categoria reprodutor, ou marca rufião com categoria adulto ou
 * reprodutor). O garrote marcado (futuro rufião ou futuro touro) só entra
 * quando virar adulto. Recusa não grava nada.
 */
class QuemMontaTest extends TestCase
{
    use RefreshDatabase;

    private int $fazenda;

    private int $jose;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $this->jose = Usuario::create(['nome' => 'José'])->id;
        Papel::create(['usuario_id' => $this->jose, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
    }

    private function animal(array $extra = []): Animal
    {
        return Animal::create($extra + [
            'fazenda_id' => $this->fazenda, 'custo_aquisicao' => 1850, 'status' => 'ativo',
            'sexo' => 'macho', 'categoria' => 'adulto',
        ]);
    }

    private function vaca(array $extra = []): Animal
    {
        return $this->animal($extra + ['sexo' => 'femea']);
    }

    private function marcar(Animal $vaca, Animal $quemMontou, string $chave)
    {
        return app(MarcacaoCioService::class)->registrar($this->jose, $this->fazenda, $vaca->id, $quemMontou->id, '2026-10-05 06:00:00', $chave);
    }

    private function aceito(Animal $vaca, Animal $quemMontou, string $chave): void
    {
        $r = $this->marcar($vaca, $quemMontou, $chave);
        $this->assertFalse($r['reenvio_detectado']);
        $this->assertSame($quemMontou->id, $r['marcacao']->fresh()->rufiao_id);
    }

    private function recusado(Animal $vaca, Animal $quemMontou, string $chave, string $mensagem): void
    {
        $marcacoes = MarcacaoCio::count();
        $eventos = EventoDominio::count();
        try {
            $this->marcar($vaca, $quemMontou, $chave);
            $this->fail('Deveria ter recusado.');
        } catch (DomainException $e) {
            $this->assertStringContainsString($mensagem, $e->getMessage());
        }
        $this->assertSame($marcacoes, MarcacaoCio::count(), 'nada_gravado');
        $this->assertSame($eventos, EventoDominio::count(), 'nenhum_evento');
    }

    public function test_macho_sem_categoria_e_recusado_sem_parenteses_vazios(): void
    {
        $semCategoria = $this->animal(['categoria' => null]);
        $this->recusado($this->vaca(), $semCategoria, 'qm-sem-categoria', "O nº {$semCategoria->id} não é rufião nem touro. Marque o rufião na ficha do animal.");
    }

    public function test_rufiao_adulto_marcado_monta(): void
    {
        $this->aceito($this->vaca(), $this->animal(['funcao_reprodutiva' => 'rufiao']), 'qm-rufiao');
    }

    public function test_touro_monta_sem_marca_nenhuma(): void
    {
        $this->aceito($this->vaca(), $this->animal(['categoria' => 'reprodutor']), 'qm-touro');
    }

    public function test_touro_que_foi_rufiado_tambem_monta(): void
    {
        $this->aceito($this->vaca(), $this->animal(['categoria' => 'reprodutor', 'funcao_reprodutiva' => 'rufiao']), 'qm-touro-rufiao');
    }

    public function test_boi_adulto_sem_marca_e_recusado(): void
    {
        $boi = $this->animal();
        $this->recusado($this->vaca(), $boi, 'qm-boi', "O nº {$boi->id} (Boi) não é rufião nem touro. Marque o rufião na ficha do animal.");
    }

    public function test_bezerro_e_recusado_o_caso_do_teste(): void
    {
        $bezerro = $this->animal(['categoria' => 'bezerro']);
        $this->recusado($this->vaca(), $bezerro, 'qm-bezerro', "O nº {$bezerro->id} (Bezerro) não é rufião nem touro. Marque o rufião na ficha do animal.");
    }

    public function test_garrote_futuro_rufiao_e_futuro_touro_so_montam_quando_virarem_adultos(): void
    {
        $futuroRufiao = $this->animal(['categoria' => 'jovem', 'funcao_reprodutiva' => 'rufiao']);
        $futuroTouro = $this->animal(['categoria' => 'jovem', 'funcao_reprodutiva' => 'touro']);

        $this->recusado($this->vaca(), $futuroRufiao, 'qm-futuro-rufiao',
            "O garrote nº {$futuroRufiao->id} é futuro rufião: ele entra em 'Quem montou' quando virar adulto.");
        $this->recusado($this->vaca(), $futuroTouro, 'qm-futuro-touro',
            "O garrote nº {$futuroTouro->id} é futuro touro: ele entra em 'Quem montou' quando virar adulto.");

        // Virou adulto: o garrote que era futuro rufião passa a montar.
        $futuroRufiao->update(['categoria' => 'adulto']);
        $this->aceito($this->vaca(), $futuroRufiao, 'qm-virou-adulto');
    }

    public function test_marca_tirada_volta_a_ser_recusada(): void
    {
        $boi = $this->animal(['funcao_reprodutiva' => 'rufiao']);
        $this->aceito($this->vaca(), $boi, 'qm-antes');

        $boi->update(['funcao_reprodutiva' => null]);

        $this->recusado($this->vaca(), $boi, 'qm-depois', 'não é rufião nem touro');
    }

    public function test_vaca_vendida_e_recusada(): void
    {
        $vaca = $this->vaca(['status' => 'vendido']);
        $this->recusado($vaca, $this->animal(['funcao_reprodutiva' => 'rufiao']), 'qm-vaca-vendida', "A vaca nº {$vaca->id} não está no rebanho.");
    }

    public function test_quem_montou_vendido_ou_morto_e_recusado(): void
    {
        $vendido = $this->animal(['funcao_reprodutiva' => 'rufiao', 'status' => 'vendido']);
        $morto = $this->animal(['categoria' => 'reprodutor', 'status' => 'morto']);

        $this->recusado($this->vaca(), $vendido, 'qm-vendido', "O nº {$vendido->id} não está no rebanho.");
        $this->recusado($this->vaca(), $morto, 'qm-morto', "O nº {$morto->id} não está no rebanho.");
    }
}
