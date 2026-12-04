<?php

namespace Tests\Feature\VerticalMarcacaoCioPrenhez;

use App\Models\Animal;
use App\Models\ConfirmacaoPrenhez;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\MarcacaoCio;
use App\Models\Papel;
use App\Models\ProtocoloReprodutivo;
use App\Models\Usuario;
use App\Services\ConfirmacaoPrenhezService;
use App\Services\MarcacaoCioService;
use App\Services\ProtocoloReprodutivoService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Etapa 2 (P5, INV-018): a Reprodução só aceita fêmea na vaca e macho no
 * rufião; "a sexar" é recusado pedindo o sexo em Animais; recusa não grava nada.
 */
class SexoNaReproducaoTest extends TestCase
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

    private function animal(string $sexo): int
    {
        return Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => 1000, 'status' => 'ativo', 'sexo' => $sexo, 'categoria' => $sexo === 'macho' ? 'reprodutor' : 'adulto'])->id;
    }

    private function semEfeito(callable $acao, string $mensagem): void
    {
        $eventos = EventoDominio::count();
        try {
            $acao();
            $this->fail('Deveria ter recusado.');
        } catch (DomainException $e) {
            $this->assertStringContainsString($mensagem, $e->getMessage());
        }
        $this->assertSame(0, MarcacaoCio::count());
        $this->assertSame(0, ConfirmacaoPrenhez::count());
        $this->assertSame(0, ProtocoloReprodutivo::count());
        $this->assertSame($eventos, EventoDominio::count());
    }

    public function test_marcacao_aceita_femea_e_rufiao_macho(): void
    {
        $r = app(MarcacaoCioService::class)->registrar($this->jose, $this->fazenda, $this->animal('femea'), $this->animal('macho'), '2026-03-04 06:00:00', 'm-ok');
        $this->assertFalse($r['reenvio_detectado']);
    }

    public function test_marcacao_recusa_vaca_macho(): void
    {
        $this->semEfeito(fn () => app(MarcacaoCioService::class)->registrar($this->jose, $this->fazenda, $this->animal('macho'), $this->animal('macho'), '2026-03-05 06:00:00', 'm-1'), 'não é fêmea');
    }

    public function test_marcacao_recusa_vaca_a_sexar_pedindo_o_sexo(): void
    {
        $this->semEfeito(fn () => app(MarcacaoCioService::class)->registrar($this->jose, $this->fazenda, $this->animal('a_sexar'), $this->animal('macho'), '2026-03-06 06:00:00', 'm-2'), 'informe o sexo em Animais');
    }

    public function test_marcacao_recusa_rufiao_femea(): void
    {
        $this->semEfeito(fn () => app(MarcacaoCioService::class)->registrar($this->jose, $this->fazenda, $this->animal('femea'), $this->animal('femea'), '2026-03-07 06:00:00', 'm-3'), 'não é macho');
    }

    public function test_marcacao_recusa_rufiao_a_sexar_pedindo_o_sexo(): void
    {
        $this->semEfeito(fn () => app(MarcacaoCioService::class)->registrar($this->jose, $this->fazenda, $this->animal('femea'), $this->animal('a_sexar'), '2026-03-08 06:00:00', 'm-4'), 'informe o sexo em Animais');
    }

    public function test_prenhez_aceita_femea(): void
    {
        $r = app(ConfirmacaoPrenhezService::class)->registrar($this->jose, $this->fazenda, $this->animal('femea'), 'positivo', 'toque', '2026-04-10', 'p-ok');
        $this->assertFalse($r['reenvio_detectado']);
    }

    public function test_prenhez_recusa_macho(): void
    {
        $this->semEfeito(fn () => app(ConfirmacaoPrenhezService::class)->registrar($this->jose, $this->fazenda, $this->animal('macho'), 'positivo', 'toque', '2026-04-11', 'p-1'), 'não é fêmea');
    }

    public function test_prenhez_recusa_a_sexar_pedindo_o_sexo(): void
    {
        $this->semEfeito(fn () => app(ConfirmacaoPrenhezService::class)->registrar($this->jose, $this->fazenda, $this->animal('a_sexar'), 'negativo', 'ultrassom', '2026-04-12', 'p-2'), 'informe o sexo em Animais');
    }

    public function test_protocolo_aceita_so_femeas(): void
    {
        $r = app(ProtocoloReprodutivoService::class)->iniciar($this->jose, $this->fazenda, [$this->animal('femea'), $this->animal('femea')], '2026-05-01', 'pr-ok');
        $this->assertFalse($r['reenvio_detectado']);
    }

    public function test_protocolo_recusa_se_um_animal_for_macho(): void
    {
        $this->semEfeito(fn () => app(ProtocoloReprodutivoService::class)->iniciar($this->jose, $this->fazenda, [$this->animal('femea'), $this->animal('macho')], '2026-05-02', 'pr-1'), 'não é fêmea');
    }

    public function test_protocolo_recusa_se_um_animal_for_a_sexar(): void
    {
        $this->semEfeito(fn () => app(ProtocoloReprodutivoService::class)->iniciar($this->jose, $this->fazenda, [$this->animal('a_sexar'), $this->animal('femea')], '2026-05-03', 'pr-2'), 'informe o sexo em Animais');
    }
}
