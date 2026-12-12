<?php

namespace Tests\Feature\VerticalDesfazer\Concerns;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Papel;
use App\Models\Piquete;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\AuthService;
use App\Services\CompraService;
use App\Services\LoteService;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Apoio dos testes do desfazer da etapa 4 (pacote 1): uma fazenda com titular, o dono Bruno Costa
 * logado, uma segunda fazenda do mesmo titular e os atalhos de comprar, de pôr os animais no
 * lote e no piquete e de lançar cada fato que segura um desfazer (DE5). Os cinco garrotes da compra
 * padrão custam valores diferentes entre si (R3): 2.700, 2.800, 2.850, 2.900 e 3.000 (total 14.250).
 */
trait PreparaCompraDesfazivel
{
    private string $token;

    private int $fazenda;

    private int $usuarioId;

    private int $fornecedor;

    private int $titularId;

    /** Preço de cada garrote da compra padrão, na ordem de id. @var list<string> */
    private array $precos = ['2700.00', '2800.00', '2850.00', '2900.00', '3000.00'];

    private function prepararFazenda(): void
    {
        $this->titularId = Titular::create(['documento' => '11222333000181', 'tipo_documento' => 'cnpj'])->id;
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Boa Vista', 'titular_id' => $this->titularId])->id;
        $this->fornecedor = Fornecedor::create(['nome' => 'Agropecuária Boa Vista', 'fazenda_dona_id' => $this->fazenda])->id;
        $usuario = app(AuthService::class)->registrar('Bruno Costa', 'bruno@fazenda.com', null, 'senha123');
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->usuarioId = $usuario->id;
        $this->token = Usuario::where('email', 'bruno@fazenda.com')->firstOrFail()->createToken('teste')->plainTextToken;
    }

    private function auth(): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    /** Uma segunda fazenda do mesmo titular, com o mesmo dono (para a transferência e para a chave repetida). */
    private function outraFazendaDoTitular(): int
    {
        $outra = Fazenda::create(['nome' => 'Fazenda Santa Luzia', 'titular_id' => $this->titularId])->id;
        Papel::create(['usuario_id' => $this->usuarioId, 'fazenda_id' => $outra, 'papel' => 'dono']);

        return $outra;
    }

    /** @return list<array<string, mixed>> */
    private function gruposDosGarrotes(): array
    {
        return array_map(fn (string $preco) => [
            'quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'preco_por_cabeca' => $preco,
        ], $this->precos);
    }

    /**
     * A compra à vista de 5 garrotes pelo HTTP.
     *
     * @return array{compra: int, animais: list<int>}
     */
    private function comprarGarrotes(string $dia = '2026-12-03', string $chave = 'compra-garrotes', ?array $grupos = null, ?int $fazenda = null, ?int $fornecedor = null): array
    {
        $resposta = $this->auth()->postJson('/api/compras', [
            'fazenda_id' => $fazenda ?? $this->fazenda,
            'fornecedor_id' => $fornecedor ?? $this->fornecedor,
            'data_compra' => $dia,
            'chave_idempotencia' => $chave,
            'grupos' => $grupos ?? $this->gruposDosGarrotes(),
        ]);
        $resposta->assertStatus(201);
        $compra = (int) $resposta->json('compra.id');

        return ['compra' => $compra, 'animais' => $this->animaisDaCompra($compra)];
    }

    /**
     * A compra de 5 garrotes com parcelas declaradas (a rota HTTP ainda não as recebe): 6.000 paga na
     * data da compra, 4.750 e 3.500 pendentes.
     *
     * @return array{compra: int, animais: list<int>, parcelas: list<int>}
     */
    private function comprarGarrotesParcelados(string $dia = '2026-12-03', string $chave = 'compra-parcelada'): array
    {
        $itens = array_map(fn (string $preco) => ['valor' => (float) $preco, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore'], $this->precos);
        $resultado = app(CompraService::class)->registrar($this->usuarioId, $this->fazenda, $this->fornecedor, $itens, $dia, $chave, [
            ['nome' => 'Entrada', 'valor' => 6000, 'pago' => true],
            ['nome' => '2ª parcela', 'valor' => 4750, 'vencimento' => '2026-12-20'],
            ['nome' => '3ª parcela', 'valor' => 3500, 'vencimento' => '2027-01-20'],
        ]);
        $compra = (int) $resultado['compra']->id;
        $parcelas = DB::table('formas_pagamento')->where('obrigacao_financeira_id', $resultado['obrigacao_financeira']->id)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();

        return ['compra' => $compra, 'animais' => $this->animaisDaCompra($compra), 'parcelas' => $parcelas];
    }

    /** @return list<int> */
    private function animaisDaCompra(int $compra): array
    {
        return DB::table('compra_itens')->where('compra_id', $compra)->orderBy('animal_id')->pluck('animal_id')->map(fn ($id) => (int) $id)->all();
    }

    private function desfazerCompra(int $compra, string $chave, array $extra = [], ?int $fazenda = null): TestResponse
    {
        return $this->auth()->postJson("/api/compras/{$compra}/desfazer", [
            'fazenda_id' => $fazenda ?? $this->fazenda,
            'chave_idempotencia' => $chave,
        ] + $extra);
    }

    /** Põe os animais num lote e num piquete da fazenda. @return array{lote: int, piquete: int} */
    private function porNoLoteENoPiquete(array $animais, string $lote = 'Lote do Açude', string $piquete = 'Açude'): array
    {
        $loteId = app(LoteService::class)->criar($this->usuarioId, $this->fazenda, $lote, $animais, "lote-{$lote}")['lote']->id;
        $piqueteId = Piquete::create(['fazenda_id' => $this->fazenda, 'nome' => $piquete])->id;
        Animal::whereIn('id', $animais)->update(['piquete_id' => $piqueteId]);

        return ['lote' => (int) $loteId, 'piquete' => (int) $piqueteId];
    }

    /** Compra 20 doses da vacina (R$ 19,00 cada) e devolve o id do insumo. */
    private function comprarVacina(string $chave = 'compra-vacina'): int
    {
        $this->auth()->postJson('/api/compras-insumo', [
            'fazenda_id' => $this->fazenda,
            'fornecedor_id' => $this->fornecedor,
            'itens' => [['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'dose'], 'quantidade' => 20, 'valor_unitario' => 19]],
            'data_compra' => '2026-12-01',
            'chave_idempotencia' => $chave,
        ])->assertStatus(201);

        return (int) DB::table('insumos')->where('fazenda_id', $this->fazenda)->where('nome', 'Vacina contra aftosa')->value('id');
    }

    /** A vacina lançada nos animais, pelo HTTP. @return int o id do evento de saúde */
    private function vacinar(array $animais, string $data, string $chave = 'vacina-1'): int
    {
        $insumo = DB::table('insumos')->where('fazenda_id', $this->fazenda)->where('nome', 'Vacina contra aftosa')->value('id') ?? $this->comprarVacina();
        $resposta = $this->auth()->postJson('/api/eventos-saude', [
            'fazenda_id' => $this->fazenda,
            'animal_ids' => $animais,
            'insumo_id' => $insumo,
            'quantidade' => count($animais),
            'descricao' => 'Vacina contra aftosa',
            'data_aplicacao' => "{$data} 10:00:00",
            'chave_idempotencia' => $chave,
        ]);
        $resposta->assertStatus(201);

        return (int) DB::table('eventos_saude')->where('fazenda_id', $this->fazenda)->where('chave_idempotencia', $chave)->value('id');
    }

    /**
     * O retrato do banco que a recusa não pode mexer: as contagens, os animais e as parcelas.
     *
     * @return array<string, mixed>
     */
    private function retrato(): array
    {
        $retrato = [];
        foreach (['compras', 'compra_itens', 'animais', 'obrigacoes_financeiras', 'formas_pagamento', 'eventos_dominio', 'lancamentos',
            'eventos_saude', 'pesagens', 'marcacoes_cio', 'vendas', 'mortes', 'transferencias_fazenda', 'lotes', 'desfazeres'] as $tabela) {
            $retrato[$tabela] = DB::getSchemaBuilder()->hasTable($tabela) ? DB::table($tabela)->count() : null;
        }
        $retrato['_animais'] = DB::table('animais')->orderBy('id')->get(['id', 'status', 'lote_id', 'piquete_id', 'data_saida'])->map(fn ($a) => (array) $a)->all();
        $retrato['_formas'] = DB::table('formas_pagamento')->orderBy('id')->get()->map(fn ($f) => (array) $f)->all();

        return $retrato;
    }
}
