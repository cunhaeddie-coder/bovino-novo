<?php

namespace Tests\Feature\VerticalCarteira\Concerns;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\OutboxService;
use App\Services\VendaService;
use Illuminate\Testing\TestResponse;

/** A Ana, dona de uma fazenda com titular, com o gerente dela, em 28/02/2027 (o exemplo da CA1). */
trait MontaCarteira
{
    private int $titularId;

    private int $fazendaId;

    private Usuario $ana;

    private Usuario $gerente;

    private int $chaves = 0;

    private function montar(): void
    {
        $this->travelTo('2027-02-28 15:00:00');
        $this->titularId = Titular::create(['documento' => '52998224725', 'tipo_documento' => 'cpf'])->id;
        $this->fazendaId = Fazenda::create(['nome' => 'Fazenda Santa Luzia', 'estado' => 'GO', 'titular_id' => $this->titularId])->id;
        $this->ana = Usuario::create(['nome' => 'Ana Ribeiro', 'email' => 'ana@tela.test']);
        $this->gerente = Usuario::create(['nome' => 'Beto Gerente', 'email' => 'beto@tela.test']);
        Papel::create(['usuario_id' => $this->ana->id, 'fazenda_id' => $this->fazendaId, 'papel' => 'dono']);
        Papel::create(['usuario_id' => $this->gerente->id, 'fazenda_id' => $this->fazendaId, 'papel' => 'gerente']);
    }

    private function chave(): string
    {
        return 'carteira-teste-'.(++$this->chaves);
    }

    private function como(Usuario $usuario): static
    {
        app('auth')->forgetGuards();

        return $this->actingAs($usuario, 'sanctum');
    }

    private function criarConta(string $nome, float $saldo, string $dia, ?string $chave = null): TestResponse
    {
        return $this->como($this->ana)->postJson('/api/carteira/contas', [
            'titular_id' => $this->titularId, 'nome' => $nome, 'saldo_abertura' => $saldo, 'data_saldo' => $dia,
            'chave_idempotencia' => $chave ?? $this->chave(),
        ]);
    }

    private function lancar(int $contaId, string $tipo, float $valor, string $dia, string $descricao, ?string $chave = null): TestResponse
    {
        return $this->como($this->ana)->postJson('/api/carteira/lancamentos', [
            'conta_id' => $contaId, 'tipo' => $tipo, 'valor' => $valor, 'data' => $dia, 'descricao' => $descricao,
            'chave_idempotencia' => $chave ?? $this->chave(),
        ]);
    }

    private function desfazer(int $lancamentoId, ?string $chave = null): TestResponse
    {
        return $this->como($this->ana)->postJson("/api/lancamentos/{$lancamentoId}/desfazer", ['chave_idempotencia' => $chave ?? $this->chave()]);
    }

    private function carteira(): TestResponse
    {
        return $this->como($this->ana)->getJson("/api/carteira?titular_id={$this->titularId}");
    }

    private function aberta(int $contaId): TestResponse
    {
        return $this->como($this->ana)->getJson("/api/carteira/contas/{$contaId}");
    }

    private function animal(float $custo): int
    {
        return Animal::create(['fazenda_id' => $this->fazendaId, 'custo_aquisicao' => $custo, 'status' => 'ativo'])->id;
    }

    private function fornecedor(): int
    {
        return Fornecedor::create(['nome' => 'Sr. Antônio', 'fazenda_dona_id' => $this->fazendaId])->id;
    }

    private function vender(float $valor, string $dia): void
    {
        app(VendaService::class)->registrar($this->ana->id, $this->fazendaId, [$this->animal(1100)], $valor, "{$dia} 09:00:00", $this->chave());
        app(OutboxService::class)->processarPendentes();
    }
}
