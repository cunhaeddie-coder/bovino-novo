<?php

namespace Tests\Feature\VerticalCompraInsumo;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Insumo;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\AuthService;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Apoio dos testes dos acertos da etapa 2 (item 5) sobre insumo: uma fazenda
 * com titular, o dono logado e os atalhos HTTP de comprar e de usar na Saúde.
 */
trait PreparaFazendaDeInsumo
{
    private string $token;

    private int $fazenda;

    private int $usuarioId;

    private int $fornecedor;

    private function prepararFazendaDeInsumo(string $email = 'marta@fazenda.com'): void
    {
        $titular = Titular::create(['documento' => '11222333000181', 'tipo_documento' => 'cnpj']);
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Boa Vista', 'titular_id' => $titular->id])->id;
        $this->fornecedor = $this->fornecedorNovo('Casa Veterinária Cerrado');
        $usuario = app(AuthService::class)->registrar('Marta', $email, null, 'senha123');
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->usuarioId = $usuario->id;
        $this->token = Usuario::where('email', $email)->firstOrFail()->createToken('teste')->plainTextToken;
    }

    private function auth(): self
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    private function fornecedorNovo(string $nome, ?int $fazenda = null): int
    {
        return Fornecedor::create(['nome' => $nome, 'fazenda_dona_id' => $fazenda ?? $this->fazenda])->id;
    }

    /** @param  array<int, array<string, mixed>>  $itens */
    private function comprar(array $itens, string $data, string $chave, ?int $fornecedor = null): TestResponse
    {
        return $this->auth()->postJson('/api/compras-insumo', [
            'fazenda_id' => $this->fazenda,
            'fornecedor_id' => $fornecedor ?? $this->fornecedor,
            'itens' => $itens,
            'data_compra' => $data,
            'chave_idempotencia' => $chave,
        ]);
    }

    /**
     * Compra pelo caminho HTTP, confere o 201 e devolve o id da compra.
     *
     * @param  array<int, array<string, mixed>>  $itens
     */
    private function comprarOk(array $itens, string $data, string $chave, ?int $fornecedor = null): int
    {
        $resposta = $this->comprar($itens, $data, $chave, $fornecedor);
        $resposta->assertStatus(201);

        return (int) $resposta->json('compra.id');
    }

    private function insumoDe(string $nome): Insumo
    {
        return Insumo::where('fazenda_id', $this->fazenda)->where('nome', $nome)->firstOrFail();
    }

    private function usarNaSaude(int $insumoId, float $quantidade, string $chave, int $animais = 1, string $data = '2026-12-03 10:00:00', string $descricao = 'Vacinação contra aftosa'): TestResponse
    {
        $ids = [];
        for ($i = 0; $i < $animais; $i++) {
            $ids[] = Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => 3000 + $i, 'status' => 'ativo'])->id;
        }

        return $this->auth()->postJson('/api/eventos-saude', [
            'fazenda_id' => $this->fazenda,
            'animal_ids' => $ids,
            'insumo_id' => $insumoId,
            'quantidade' => $quantidade,
            'descricao' => $descricao,
            'data_aplicacao' => $data,
            'chave_idempotencia' => $chave,
        ]);
    }

    /** @return array<string, int> */
    private function contagens(): array
    {
        $tabelas = ['compras_insumo', 'compra_insumo_itens', 'insumos', 'consumos_insumo', 'eventos_saude',
            'obrigacoes_financeiras', 'formas_pagamento', 'eventos_dominio', 'lancamentos'];
        $contagens = [];
        foreach ($tabelas as $tabela) {
            $contagens[$tabela] = DB::table($tabela)->count();
        }
        if (DB::getSchemaBuilder()->hasTable('compras_insumo_desfeitas')) {
            $contagens['compras_insumo_desfeitas'] = DB::table('compras_insumo_desfeitas')->count();
        }

        return $contagens;
    }
}
