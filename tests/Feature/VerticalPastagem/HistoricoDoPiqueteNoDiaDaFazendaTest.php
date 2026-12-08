<?php

namespace Tests\Feature\VerticalPastagem;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\VerticalPastagem\Concerns\PreparaPiquetes;
use Tests\TestCase;

/**
 * DAr12 (D2): as linhas do cadastro no histórico do piquete (`piquete_historico.created_at`,
 * gravado em UTC) caem no dia da fazenda, não no dia de UTC. A fazenda do `PreparaPiquetes` é de
 * Mato Grosso (`America/Cuiaba`, DAr13): a madrugada dela começa às 04:30 UTC. A hora vai em `em`, em UTC.
 */
class HistoricoDoPiqueteNoDiaDaFazendaTest extends TestCase
{
    use PreparaPiquetes;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, array{string, string, string}> */
    public static function relogios(): array
    {
        return [
            'noite' => ['2026-12-08 02:30:00', '2026-12-07', '2026-12-08T02:30:00Z'],
            'madrugada' => ['2026-12-08 04:30:00', '2026-12-08', '2026-12-08T04:30:00Z'],
            'meio-dia' => ['2026-12-08 15:00:00', '2026-12-08', '2026-12-08T15:00:00Z'],
        ];
    }

    #[DataProvider('relogios')]
    public function test_a_linha_alterado_fica_no_dia_da_fazenda(string $agora, string $dia, string $em): void
    {
        Carbon::setTestNow(Carbon::parse($agora, 'UTC'));
        [$fazenda, , $token] = $this->fazendaComDono('Pedra Branca', 'pedra@pedrabranca.com');
        $piquete = $this->piquete($fazenda, 'Curral Velho', ['dias_descanso' => 25]);

        $this->como($token)->putJson("/api/piquetes/{$piquete}", [
            'fazenda_id' => $fazenda, 'nome' => 'Curral Velho', 'dias_descanso' => 32, 'chave_idempotencia' => 'dia-1',
        ])->assertOk();

        $linha = collect($this->detalheDoPiquete($token, $fazenda, $piquete)['historico'])->firstWhere('tipo', 'alterado');
        $this->assertSame($dia, $linha['data']);
        $this->assertSame($em, $linha['em']);
        $this->assertEquals(['dias_descanso' => [25, 32]], $linha['alteracoes']);
    }
}
