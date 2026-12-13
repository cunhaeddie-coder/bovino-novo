<?php

namespace Tests\Feature\VerticalCarteira;

use App\Models\EventoDominio;
use App\Services\Concerns\RegistraEventoDominio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\Feature\VerticalFormaPagamento\Concerns\PreparaTroca;
use Tests\TestCase;

/**
 * O evento `forma_pagamento_liquidada` só nasce com o próprio pagamento (número, dia e valor): a Carteira o lê do
 * evento, porque a parcela pode ter sido desfeita antes da varredura (E4-A1.08). Um emissor que esqueça o
 * `FormaPagamento::payloadDaLiquidacao` para no registro, antes de gravar.
 */
class EventoDaLiquidacaoTest extends TestCase
{
    use PreparaTroca;
    use RefreshDatabase;

    private function emissor(): object
    {
        return new class
        {
            use RegistraEventoDominio;

            public function emitir(string $tipo, int $fazendaId, array $payload): EventoDominio
            {
                return $this->registrarEvento($tipo, $fazendaId, 'teste-'.uniqid(), $payload, null);
            }
        };
    }

    public function test_a_liquidacao_sem_o_pagamento_no_payload_para_antes_de_gravar(): void
    {
        [$fazenda] = $this->fazendaComDono('jose@x.com');
        $completo = ['tipo' => 'forma_pagamento_liquidada', 'forma_pagamento_id' => 7, 'numero_pagamento' => 2, 'pago_em' => '2026-12-05', 'valor_em_reais' => '3140.20'];

        foreach (['numero_pagamento', 'pago_em', 'valor_em_reais'] as $falta) {
            $payload = $completo;
            unset($payload[$falta]);
            try {
                $this->emissor()->emitir('forma_pagamento_liquidada', $fazenda, $payload);
                $this->fail("sem {$falta}, o evento não podia nascer");
            } catch (LogicException $e) {
                $this->assertStringContainsString($falta, $e->getMessage());
            }
        }
        $this->assertSame(0, EventoDominio::where('tipo', 'forma_pagamento_liquidada')->count());

        // controle: com o pagamento inteiro, nasce; e outro tipo de evento não é conferido
        $this->emissor()->emitir('forma_pagamento_liquidada', $fazenda, $completo);
        $this->emissor()->emitir('compra_registrada', $fazenda, ['tipo' => 'compra_registrada']);
        $this->assertSame(1, EventoDominio::where('tipo', 'forma_pagamento_liquidada')->count());
        $this->assertSame(1, EventoDominio::where('tipo', 'compra_registrada')->count());
    }
}
