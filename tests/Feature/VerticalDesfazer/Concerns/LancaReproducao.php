<?php

namespace Tests\Feature\VerticalDesfazer\Concerns;

use App\Models\Animal;
use App\Models\ConfirmacaoPrenhez;
use App\Models\MarcacaoCio;
use App\Models\ProducaoLeiteira;
use App\Models\ProtocoloReprodutivo;
use App\Services\ConfirmacaoPrenhezService;
use App\Services\MarcacaoCioService;
use App\Services\ProducaoLeiteiraService;
use App\Services\ProtocoloReprodutivoService;
use Illuminate\Testing\TestResponse;

/**
 * Os lançamentos da reprodução e do leite para os testes do desfazer (pacote 2b, DE21). Usa o `PreparaCompraDesfazivel`
 * (`fazenda`, `usuarioId`, `auth()`) da classe que o traz.
 */
trait LancaReproducao
{
    private function vaca(float $custo = 4120.0, array $extra = []): Animal
    {
        return Animal::create($extra + [
            'fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo', 'sexo' => 'femea', 'categoria' => 'adulto',
        ]);
    }

    private function rufiao(float $custo = 8730.0): Animal
    {
        return Animal::create([
            'fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo', 'sexo' => 'macho', 'categoria' => 'reprodutor',
        ]);
    }

    private function cio(int $vaca, int $rufiao, string $dia, string $chave): MarcacaoCio
    {
        return app(MarcacaoCioService::class)->registrar($this->usuarioId, $this->fazenda, $vaca, $rufiao, "{$dia} 06:00:00", $chave)['marcacao'];
    }

    private function exame(int $vaca, string $dia, string $chave, string $resultado = 'positivo'): ConfirmacaoPrenhez
    {
        return app(ConfirmacaoPrenhezService::class)->registrar($this->usuarioId, $this->fazenda, $vaca, $resultado, 'ultrassom', $dia, $chave)['confirmacao'];
    }

    /** @param list<int> $vacas */
    private function protocolo(array $vacas, string $inicio, string $chave): ProtocoloReprodutivo
    {
        return app(ProtocoloReprodutivoService::class)->iniciar($this->usuarioId, $this->fazenda, $vacas, $inicio, $chave)['protocolo'];
    }

    private function cumprir(int $protocolo, string $etapa, string $dia): void
    {
        app(ProtocoloReprodutivoService::class)->cumprirEtapa($this->usuarioId, $protocolo, $etapa, "{$dia} 00:00:00");
    }

    private function leite(?int $vaca, string $dia, float $total, float $vendido, string $chave): ProducaoLeiteira
    {
        return app(ProducaoLeiteiraService::class)->registrar($this->usuarioId, $this->fazenda, $vaca, $dia, $total, $vendido, $chave)['producao'];
    }

    private function desfazerPelaRota(string $rota, int $id, string $chave, array $extra = [], ?int $fazenda = null): TestResponse
    {
        return $this->auth()->postJson("/api/{$rota}/{$id}/desfazer", ['fazenda_id' => $fazenda ?? $this->fazenda, 'chave_idempotencia' => $chave] + $extra);
    }
}
