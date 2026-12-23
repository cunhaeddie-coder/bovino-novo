<?php

use App\Models\Animal;
use App\Models\Arrendamento;
use App\Models\Compra;
use App\Models\CompraInsumo;
use App\Models\EncerramentoArrendamento;
use App\Models\Fazenda;
use App\Models\FormaPagamento;
use App\Models\Fornecedor;
use App\Models\ObrigacaoFinanceira;
use App\Services\Arrendamento\EncerramentoArrendamentoService;
use App\Services\ArrendamentoService;
use App\Services\CompraInsumoService;
use App\Services\CompraService;
use App\Services\ContaService;
use App\Services\LancamentoService;
use App\Services\VendaService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Acesso\Cenario;

/*
 * Linhas das rotas que gravam de compra, venda, correção, Formas de Pagamento, fornecedor e patrimônio inicial
 * (formato em Leituras.php). Os tipos de registro daqui começam com 'din_' para não colidir com os dos outros grupos;
 * cada rota que muda o registro tem o seu, para uma não estragar a outra.
 */

$linha = fn (string $metodo, string $caminho, $tipo, Closure $pedido, ?string $pendente = null, ?bool $corpo = null, array $ids = []): array => [
    'ids_no_corpo' => $ids,
    'metodo' => $metodo,
    'caminho' => $caminho,
    'fazenda' => 'corpo',
    'tipo' => $tipo,
    'pedido' => $pedido,
    'pendente' => $pendente,
    'acesso' => 'operar',
] + ($corpo === null ? [] : ['registro_no_corpo' => $corpo]);

// Uma parcela a pagar, ainda aberta, em conta nova da compra da dona (as compras e vendas à vista já nascem pagas).
$formaAberta = function (Cenario $c, float $valorDaConta, float $valorDaParcela, string $nome): int {
    $obrigacao = ObrigacaoFinanceira::create([
        'fazenda_id' => $c->fazendaDaDona, 'compra_id' => $c->registro('compra'), 'direcao' => 'a_pagar', 'valor' => $valorDaConta,
    ]);

    return FormaPagamento::create([
        'obrigacao_financeira_id' => $obrigacao->id, 'nome' => $nome, 'unidade' => 'dinheiro',
        'valor' => $valorDaParcela, 'data' => '2026-10-01', 'vencimento' => '2026-11-01',
    ])->id;
};

// Um animal ativo da dona, com custo próprio, para entrar numa venda.
$animalLivre = fn (Cenario $c, float $custo): int => Animal::create([
    'fazenda_id' => $c->fazendaDaDona, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo',
])->id;

// A conta externa da dona, no titular da fazenda dela, com o saldo de abertura ou sem ele.
$contaDaCarteira = fn (Cenario $c, string $nome, ?float $saldo): int => app(ContaService::class)->criarExterna(
    $c->donaId, (int) Fazenda::findOrFail($c->fazendaDaDona)->titular_id, $nome, 'elenco-'.str_replace(' ', '-', $nome), $saldo, $saldo === null ? null : '2026-09-01',
)['conta']->id;

return [
    'registros' => [
        'car_conta' => fn (Cenario $c): int => $contaDaCarteira($c, 'Banco do elenco', 8120.35),
        'car_conta_renomear' => fn (Cenario $c): int => $contaDaCarteira($c, 'Banco para renomear', 410.20),
        'car_conta_sem_saldo' => fn (Cenario $c): int => $contaDaCarteira($c, 'Banco sem saldo', null),
        'car_lancamento' => fn (Cenario $c): int => app(LancamentoService::class)->lancarManual(
            $c->donaId, $contaDaCarteira($c, 'Banco do lançamento', 920.65), 'saida', 37.90, '2026-09-18', 'Tarifa do elenco', 'elenco-lancamento',
        )['lancamento']->id,
        'din_fornecedor_editar' => fn (Cenario $c): int => Fornecedor::create(['nome' => 'Fornecedor para editar', 'fazenda_dona_id' => $c->fazendaDaDona])->id,
        'din_fornecedor_arquivar' => fn (Cenario $c): int => Fornecedor::create(['nome' => 'Fornecedor para arquivar', 'fazenda_dona_id' => $c->fazendaDaDona])->id,
        'din_fornecedor_reativar' => function (Cenario $c): int {
            $fornecedor = Fornecedor::create(['nome' => 'Fornecedor para reativar', 'fazenda_dona_id' => $c->fazendaDaDona]);
            $fornecedor->forceFill(['arquivado_em' => now()])->save();

            return $fornecedor->id;
        },
        'din_fornecedor_excluir' => fn (Cenario $c): int => Fornecedor::create(['nome' => 'Fornecedor para excluir', 'fazenda_dona_id' => $c->fazendaDaDona])->id,
        'din_forma_liquidar' => fn (Cenario $c): int => $formaAberta($c, 640.00, 640.00, 'Parcela para liquidar'),
        // Uma parcela já paga em dinheiro, para o desfazer do pagamento (a conta de uma compra da dona).
        'din_forma_desfazer' => function (Cenario $c): int {
            $obrigacao = ObrigacaoFinanceira::create([
                'fazenda_id' => $c->fazendaDaDona, 'compra_id' => $c->registro('compra'), 'direcao' => 'a_pagar', 'valor' => 735.60,
            ]);

            return FormaPagamento::create([
                'obrigacao_financeira_id' => $obrigacao->id, 'nome' => 'Parcela para desfazer', 'unidade' => 'dinheiro', 'valor' => 735.60,
                'data' => '2026-10-01', 'vencimento' => '2026-11-01', 'pago_em' => '2026-10-02', 'meio_liquidacao' => 'dinheiro', 'valor_liquidado_reais' => 735.60,
            ])->id;
        },
        'din_forma_editar' => fn (Cenario $c): int => $formaAberta($c, 910.00, 310.35, 'Parcela para editar'),
        'din_compra_insumo' => function (Cenario $c): int {
            app(CompraInsumoService::class)->registrar($c->donaId, $c->fazendaDaDona, $c->registro('fornecedor'), [
                ['insumo_novo' => ['nome' => 'Ração para desfazer', 'unidade' => 'saco'], 'quantidade' => 12, 'valor_unitario' => 27.80],
            ], '2026-09-12', 'elenco-compra-insumo-desfazer');

            return (int) CompraInsumo::where('fazenda_id', $c->fazendaDaDona)->where('chave_idempotencia', 'elenco-compra-insumo-desfazer')->value('id');
        },
        'din_venda_corrigir' => fn (Cenario $c): int => app(VendaService::class)->registrar(
            $c->donaId, $c->fazendaDaDona, [$animalLivre($c, 1300.00), $animalLivre($c, 1380.00)], 4480.00, '2026-09-22 09:00:00', 'elenco-venda-corrigir',
        )['venda']->id,
        'din_animal_venda' => fn (Cenario $c): int => $animalLivre($c, 1450.00),
        // As prévias só leem: têm os seus registros, que nenhuma rota que grava gasta.
        'din_animal_previa' => fn (Cenario $c): int => $animalLivre($c, 1375.00),
        'din_venda_previa' => fn (Cenario $c): int => app(VendaService::class)->registrar(
            $c->donaId, $c->fazendaDaDona, [$animalLivre($c, 1330.00), $animalLivre($c, 1395.00)], 4610.00, '2026-09-24 09:00:00', 'elenco-venda-previa',
        )['venda']->id,
        'din_venda_anular' => fn (Cenario $c): int => app(VendaService::class)->registrar(
            $c->donaId, $c->fazendaDaDona, [$animalLivre($c, 1210.00), $animalLivre($c, 1470.00)], 4150.00, '2026-09-23 09:00:00', 'elenco-venda-anular',
        )['venda']->id,
        'din_compra_desfazer' => function (Cenario $c): int {
            app(CompraService::class)->registrar($c->donaId, $c->fazendaDaDona, $c->registro('fornecedor'), [3120.00, 2870.50], '2026-09-14 10:00:00', 'elenco-compra-desfazer');

            return (int) Compra::where('fazenda_id', $c->fazendaDaDona)->where('chave_idempotencia', 'elenco-compra-desfazer')->value('id');
        },
        'din_arrendamento_desfazer' => function (Cenario $c): int {
            app(ArrendamentoService::class)->registrar($c->donaId, $c->fazendaDaDona, $c->registro('fornecedor'), 1875.40, 'mensal', '2026-10-01', '2026-12-31', 'elenco-arrendamento-desfazer');

            return (int) Arrendamento::where('fazenda_id', $c->fazendaDaDona)->where('chave_idempotencia', 'elenco-arrendamento-desfazer')->value('id');
        },
        // O contrato de 5 parcelas de R$ 1.411,30 já encerrado em 01/10/2026; o id é o do encerramento.
        'din_encerramento_desfazer' => function (Cenario $c): int {
            $contrato = app(ArrendamentoService::class)->registrar($c->donaId, $c->fazendaDaDona, $c->registro('fornecedor'), 1411.30, 'mensal', '2026-09-01', '2027-01-31', 'elenco-encerramento-registro')['arrendamento'];
            app(EncerramentoArrendamentoService::class)->encerrar($c->donaId, $c->fazendaDaDona, $contrato->id, '2026-10-01', 'acordo', null, 'elenco-encerramento-desfazer');

            return (int) EncerramentoArrendamento::where('fazenda_id', $c->fazendaDaDona)->where('chave_idempotencia', 'elenco-encerramento-desfazer')->value('id');
        },
    ],
    'a_preencher' => [],
    'linhas' => [
        ['acesso' => 'dono'] + $linha('POST', 'api/carteira/contas', null, fn (Cenario $c): array => [
            'titular_id' => $c->registro('titular'), 'nome' => 'Cooperativa da rota', 'saldo_abertura' => 1540.75, 'data_saldo' => '2026-10-01',
            'chave_idempotencia' => $c->chave('carteira-conta'),
        ], corpo: true, ids: ['titular_id' => 'titular']),
        ['acesso' => 'dono'] + $linha('PUT', 'api/carteira/contas/{conta}', 'car_conta_renomear', fn (Cenario $c): array => [
            'nome' => 'Banco renomeado pela rota',
        ]),
        ['acesso' => 'dono'] + $linha('POST', 'api/carteira/contas/{conta}/saldo-de-abertura', 'car_conta_sem_saldo', fn (Cenario $c): array => [
            'saldo_abertura' => 265.40, 'data_saldo' => '2026-10-02', 'chave_idempotencia' => $c->chave('carteira-saldo'),
        ]),
        ['acesso' => 'dono'] + $linha('POST', 'api/carteira/lancamentos', null, fn (Cenario $c): array => [
            'conta_id' => $c->registro('car_conta'), 'tipo' => 'saida', 'valor' => 63.15, 'data' => '2026-10-03', 'descricao' => 'Tarifa da rota',
            'chave_idempotencia' => $c->chave('carteira-lancamento'),
        ], corpo: true, ids: ['conta_id' => 'car_conta']),
        ['acesso' => 'dono'] + $linha('POST', 'api/lancamentos/{lancamento}/desfazer', 'car_lancamento', fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('desfazer-lancamento'),
        ]),
        $linha('POST', 'api/compras', null, fn (Cenario $c): array => [
            'fornecedor_id' => $c->registro('fornecedor'),
            'valores_por_animal' => [4100.00, 6300.00],
            'data_compra' => '2026-10-02',
            'chave_idempotencia' => $c->chave('compra'),
        ], corpo: true, ids: ['fornecedor_id' => 'fornecedor']),
        $linha('POST', 'api/compras-insumo', null, fn (Cenario $c): array => [
            'fornecedor_id' => $c->registro('fornecedor'),
            'itens' => [['insumo_novo' => ['nome' => 'Vacina da rota', 'unidade' => 'dose'], 'quantidade' => 55, 'valor_unitario' => 6.35]],
            'data_compra' => '2026-10-03',
            'chave_idempotencia' => $c->chave('compra-insumo'),
        ], corpo: true, ids: [
            'fornecedor_id' => 'fornecedor',
            // O pedido base cria o insumo (insumo_novo); este compra mais de um que a dona já tem.
            'itens.0.insumo_id' => ['tipo' => 'insumo', 'pedido' => fn (Cenario $c): array => [
                'fornecedor_id' => $c->registro('fornecedor'),
                'itens' => [['insumo_id' => $c->registro('insumo'), 'quantidade' => 8, 'valor_unitario' => 5.75]],
                'data_compra' => '2026-10-06',
                'chave_idempotencia' => $c->chave('compra-insumo-existente'),
            ]],
        ]),
        $linha('POST', 'api/arrendamentos/{arrendamento}/desfazer', 'din_arrendamento_desfazer', fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('desfazer-arrendamento'),
        ]),
        $linha('POST', 'api/encerramentos-arrendamento/{encerramento}/desfazer', 'din_encerramento_desfazer', fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('desfazer-encerramento'),
        ]),
        $linha('POST', 'api/compras-insumo/{compra}/desfazer', 'din_compra_insumo', fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('desfazer-compra-insumo'),
        ]),
        $linha('POST', 'api/compras/{compra}/desfazer', 'din_compra_desfazer', fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('desfazer-compra'),
        ]),
        $linha('POST', 'api/formas-pagamento/{formaPagamento}/liquidar', 'din_forma_liquidar', fn (Cenario $c): array => [], ids: [
            // Pagar a parcela com um animal: o animal vai no corpo.
            'animal_id' => ['tipo' => 'din_animal_venda', 'pedido' => fn (Cenario $c): array => ['meio' => 'especie', 'animal_id' => $animalLivre($c, 1520.00)]],
        ]),
        $linha('POST', 'api/fornecedores', null, fn (Cenario $c): array => [
            'nome' => 'Fornecedor novo da rota', 'telefone' => '65999990001', 'chave_idempotencia' => $c->chave('fornecedor'),
        ], corpo: false),
        $linha('POST', 'api/fornecedores/{fornecedor}/arquivar', 'din_fornecedor_arquivar', fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('arquivar'),
        ]),
        $linha('POST', 'api/fornecedores/{fornecedor}/excluir', 'din_fornecedor_excluir', fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('excluir'),
        ]),
        $linha('POST', 'api/fornecedores/{fornecedor}/reativar', 'din_fornecedor_reativar', fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('reativar'),
        ]),
        $linha('POST', 'api/patrimonio-inicial', null, fn (Cenario $c): array => [
            'data_referencia' => '2026-10-04',
            'grupos' => [['quantidade' => 3, 'sexo' => 'femea', 'categoria' => 'adulto', 'valor_por_cabeca' => '3150.00']],
            'chave_idempotencia' => $c->chave('patrimonio'),
        ], corpo: false),
        $linha('POST', 'api/vendas', null, fn (Cenario $c): array => [
            'animal_ids' => [$c->registro('din_animal_venda')],
            'valor_bruto' => 2760.00,
            'data_venda' => '2026-10-05 10:00:00',
            'chave_idempotencia' => $c->chave('venda'),
        ], corpo: true, ids: ['animal_ids.0' => 'din_animal_venda']),
        ['acesso' => 'dono'] + $linha('POST', 'api/fiscal/taxa-da-venda', null, fn (Cenario $c): array => [
            'taxa' => 0.0185, 'vale_a_partir_de' => '2026-10-01', 'quem_paga_padrao' => 'comprador', 'chave_idempotencia' => $c->chave('taxa'),
        ], corpo: false),
        $linha('POST', 'api/vendas/{venda}/corrigir', 'din_venda_corrigir', fn (Cenario $c): array => [
            // A correção só tira animais da venda: fica o primeiro dos dois.
            'novos_animal_ids' => [(int) DB::table('venda_animal')->where('venda_id', $c->registro('din_venda_corrigir'))->orderBy('animal_id')->value('animal_id')],
            'novo_valor_bruto' => 2915.50,
            'chave_idempotencia' => $c->chave('corrigir'),
        ], ids: ['novos_animal_ids.0' => 'din_animal_venda']),
        $linha('POST', 'api/vendas/previa', null, fn (Cenario $c): array => [
            'animal_ids' => [$c->registro('din_animal_previa')],
            'valor_bruto' => 2840.00,
            'data_venda' => '2026-10-05 10:00:00',
        ], corpo: true, ids: ['animal_ids.0' => 'din_animal_previa']),
        $linha('POST', 'api/vendas/{venda}/corrigir/previa', 'din_venda_previa', fn (Cenario $c): array => [
            'novos_animal_ids' => [(int) DB::table('venda_animal')->where('venda_id', $c->registro('din_venda_previa'))->orderBy('animal_id')->value('animal_id')],
            'novo_valor_bruto' => 2990.25,
        ], ids: ['novos_animal_ids.0' => 'din_animal_previa']),
        $linha('POST', 'api/vendas/{venda}/anular', 'din_venda_anular', fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('anular'),
        ]),
        $linha('POST', 'api/formas-pagamento/{forma}/desfazer-pagamento', 'din_forma_desfazer', fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('desfazer-pagamento'),
        ]),
        $linha('PUT', 'api/formas-pagamento/{formaPagamento}', 'din_forma_editar', fn (Cenario $c): array => [
            'nome' => 'Parcela editada pela rota', 'valor' => 420.15, 'vencimento' => '2026-12-15',
        ]),
        $linha('PUT', 'api/fornecedores/{fornecedor}', 'din_fornecedor_editar', fn (Cenario $c): array => [
            'nome' => 'Fornecedor editado pela rota', 'telefone' => '65999990002', 'chave_idempotencia' => $c->chave('editar'),
        ]),
    ],
];
