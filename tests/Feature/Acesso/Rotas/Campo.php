<?php

use App\Models\Animal;
use App\Models\Insumo;
use App\Models\Lote;
use App\Services\ConfiguracaoFazendaService;
use App\Services\ConsumoInsumoService;
use App\Services\ConversaoInsumoService;
use App\Services\Pastagem\MovimentoPastagemService;
use App\Services\PiqueteService;
use Tests\Feature\Acesso\Cenario;

/*
 * Linhas deste grupo do teste de todas as rotas (formato em Leituras.php): Pastagem, piquetes, Configurações,
 * incêndio e a unidade do insumo. Os tipos de registro daqui começam com 'campo_' e cada rota que muda o
 * registro tem o seu próprio (o arquivar não gasta o piquete que o reativar precisa).
 */

$piquete = fn (string $nome, array $extra = []): Closure => fn (Cenario $c): int => (int) app(PiqueteService::class)->criar(
    $c->donaId, $c->fazendaDaDona, ['nome' => $nome] + $extra, $c->chave('campo-piquete'),
)['piquete']['id'];

$tipoDePasto = fn (string $nome, bool $arquivado = false): Closure => function (Cenario $c) use ($nome, $arquivado): int {
    $servico = app(ConfiguracaoFazendaService::class);
    $id = (int) $servico->criarTipo($c->donaId, $c->fazendaDaDona, $nome, $c->chave('campo-tipo'))['tipo']['id'];
    if ($arquivado) {
        $servico->arquivarTipo($c->donaId, $c->fazendaDaDona, $id, $c->chave('campo-tipo'));
    }

    return $id;
};

/** Lote com animais ativos (sem piquete), para o movimento. */
$loteComAnimais = fn (string $nome, float $custo): Closure => function (Cenario $c) use ($nome, $custo): int {
    $lote = Lote::create(['fazenda_id' => $c->fazendaDaDona, 'nome' => $nome])->id;
    foreach ([0, 1] as $i) {
        Animal::create([
            'fazenda_id' => $c->fazendaDaDona, 'lote_id' => $lote, 'status' => 'ativo', 'custo_aquisicao' => $custo + $i * 13,
            'categoria' => 'adulto', 'sexo' => 'macho',
        ]);
    }

    return $lote;
};

/** Insumo da dona contado em frasco, com saldo e valor de referência próprios. */
$insumoEmFrasco = fn (string $nome, int $saldo): Closure => fn (Cenario $c): int => Insumo::create([
    'fazenda_id' => $c->fazendaDaDona, 'nome' => $nome, 'quantidade' => $saldo, 'valor_referencia' => 40 + $saldo, 'unidade' => 'frasco',
])->id;

$linha = fn (string $metodo, string $caminho, string|array|null $tipo, Closure $pedido, ?bool $corpo = null, array $ids = []): array => [
    'ids_no_corpo' => $ids,
    'metodo' => $metodo,
    'caminho' => $caminho,
    'fazenda' => 'corpo',
    'tipo' => $tipo,
    'pedido' => $pedido,
    'pendente' => null,
    'acesso' => 'operar',
] + ($corpo === null ? [] : ['registro_no_corpo' => $corpo]);

$acao = fn (string $metodo, string $caminho, string|array|null $tipo, array $extra = [], array $ids = []): array => $linha(
    $metodo, $caminho, $tipo, fn (Cenario $c): array => ['chave_idempotencia' => $c->chave('campo')] + $extra, corpo: false, ids: $ids,
);

// O pedido de um movimento (ou da prévia) com a seleção e o destino dados, todos da dona: cada pedido leva registros novos.
$pedidoDeMovimento = fn (Cenario $c, array $selecao, int $destino): array => [
    'data' => '2026-09-05', 'chave_idempotencia' => $c->chave('campo'), 'selecao' => $selecao, 'destinos' => [['piquete_id' => $destino]],
];

// Os pedidos que usam o que o pedido base não manda: os animais escolhidos um a um e o piquete de onde saem.
$movimentoPorAnimais = fn (Cenario $c) => $pedidoDeMovimento($c, [
    'tipo' => 'animais',
    'animal_ids' => [Animal::create(['fazenda_id' => $c->fazendaDaDona, 'lote_id' => null, 'status' => 'ativo', 'custo_aquisicao' => 2610.00, 'categoria' => 'adulto', 'sexo' => 'macho'])->id],
], $piquete('Piquete destino por animais '.$c->chave('p'))($c));

$movimentoDeUmPiquete = function (Cenario $c) use ($piquete, $loteComAnimais, $pedidoDeMovimento): array {
    $origem = $piquete('Piquete de origem '.$c->chave('p'))($c);
    $lote = $loteComAnimais('Lote do piquete de origem '.$c->chave('l'), 2710.00)($c);
    app(MovimentoPastagemService::class)->mover($c->donaId, $c->fazendaDaDona, [
        'data' => '2026-09-01', 'chave_idempotencia' => $c->chave('campo-mov'),
        'selecao' => ['tipo' => 'lote', 'lote_id' => $lote, 'de_piquete_id' => null, 'de_sem_piquete' => false],
        'destinos' => [['piquete_id' => $origem]],
    ]);

    return $pedidoDeMovimento($c, ['tipo' => 'lote', 'lote_id' => $lote, 'de_piquete_id' => $origem, 'de_sem_piquete' => false], $piquete('Piquete destino de origem '.$c->chave('p'))($c));
};

// Os mesmos três campos do movimento e da prévia (a prévia só não grava).
$idsDoMovimento = [
    'selecao.lote_id' => 'campo_lote_mover',
    'destinos.0.piquete_id' => 'campo_piquete_destino_mover',
    'selecao.animal_ids.0' => ['tipo' => 'animal', 'pedido' => $movimentoPorAnimais],
    'selecao.de_piquete_id' => ['tipo' => 'campo_piquete_destino_mover', 'pedido' => $movimentoDeUmPiquete],
];

return [
    'registros' => [
        'campo_tipo_renomear' => $tipoDePasto('Brachiaria do elenco'),
        'campo_tipo_arquivar' => $tipoDePasto('Mombaça do elenco'),
        'campo_tipo_reativar' => $tipoDePasto('Tifton do elenco', true),
        'campo_piquete_editar' => $piquete('Piquete para editar'),
        'campo_piquete_arquivar' => $piquete('Piquete para arquivar'),
        'campo_piquete_reativar' => function (Cenario $c) use ($piquete): int {
            $id = $piquete('Piquete para reativar')($c);
            app(PiqueteService::class)->arquivar($c->donaId, $c->fazendaDaDona, $id, $c->chave('campo-piquete'));

            return $id;
        },
        'campo_piquete_excluir' => $piquete('Piquete para excluir'),
        'campo_piquete_situacao' => $piquete('Piquete com situação'),
        'campo_piquete_incendio' => $piquete('Piquete do incêndio'),
        'campo_piquete_destino_mover' => $piquete('Piquete destino do movimento'),
        'campo_piquete_destino_previa' => $piquete('Piquete destino da prévia'),
        'campo_lote_mover' => $loteComAnimais('Lote para mover', 1800.00),
        'campo_lote_previa' => $loteComAnimais('Lote para a prévia', 2300.00),
        'campo_movimento_desfazer' => function (Cenario $c) use ($piquete, $loteComAnimais): int {
            $lote = $loteComAnimais('Lote do movimento a desfazer', 2900.00)($c);
            $destino = $piquete('Piquete do movimento a desfazer')($c);
            $resultado = app(MovimentoPastagemService::class)->mover($c->donaId, $c->fazendaDaDona, [
                'data' => '2026-09-01', 'chave_idempotencia' => $c->chave('campo-mov'),
                'selecao' => ['tipo' => 'lote', 'lote_id' => $lote, 'de_piquete_id' => null, 'de_sem_piquete' => false],
                'destinos' => [['piquete_id' => $destino]],
            ]);

            return (int) $resultado['movimento']['id'];
        },
        // E4-A4.07: o Editar, o uso, a conversão e os desfazeres. Cada rota tem o seu insumo (o desfazer confere que ninguém mexeu nele depois).
        'campo_insumo_editar' => $insumoEmFrasco('Vacina para editar', 7),
        'campo_insumo_uso' => $insumoEmFrasco('Arame para usar', 11),
        'campo_insumo_uso_desfazer' => $insumoEmFrasco('Sal para desfazer o uso', 13),
        'campo_uso_desfazer' => fn (Cenario $c): int => app(ConsumoInsumoService::class)->usar(
            $c->donaId, $c->fazendaDaDona, $c->registro('campo_insumo_uso_desfazer'), 2, '2026-09-10', null, 'Cerca do elenco', 'elenco-uso-base',
        )['consumo']->id,
        'campo_insumo_converter' => $insumoEmFrasco('Vermífugo para converter', 17),
        'campo_insumo_conversao_desfazer' => $insumoEmFrasco('Vermífugo da conversão a desfazer', 19),
        'campo_conversao_desfazer' => fn (Cenario $c): int => app(ConversaoInsumoService::class)->converter(
            $c->donaId, $c->fazendaDaDona, $c->registro('campo_insumo_conversao_desfazer'), 'dose', 10, 'frasco', 'frascos', 'elenco-conversao-base',
        )['conversao']->id,
        'campo_insumo_sem_unidade' => fn (Cenario $c): int => Insumo::create([
            'fazenda_id' => $c->fazendaDaDona, 'nome' => 'Ração sem unidade do elenco', 'quantidade' => 0, 'valor_referencia' => 0, 'unidade' => null,
        ])->id,
    ],
    'a_preencher' => [],
    'linhas' => [
        $acao('POST', 'api/configuracoes/tipos-pastagem', null, ['nome' => 'Capim novo do elenco']),
        $acao('PUT', 'api/configuracoes/tipos-pastagem/{tipo}', 'campo_tipo_renomear', ['nome' => 'Brachiaria renomeada']),
        $acao('POST', 'api/configuracoes/tipos-pastagem/{tipo}/arquivar', 'campo_tipo_arquivar'),
        $acao('POST', 'api/configuracoes/tipos-pastagem/{tipo}/reativar', 'campo_tipo_reativar'),
        $acao('PUT', 'api/configuracoes/pastagem', null, ['unidade_area' => 'alqueire_paulista']),
        $acao('PUT', 'api/configuracoes/tamanho', null, ['area_total' => 1234.5]),
        $acao('PUT', 'api/configuracoes/valor-da-propriedade', null, ['valor' => 1850000.75, 'mes' => '2026-03']),
        $acao('PUT', 'api/configuracoes/idades', null, ['boi_aos_meses' => 31]),
        $acao('PUT', 'api/configuracoes/inseminacao', null, ['dias_ate_inseminar' => 52]),
        $acao('POST', 'api/piquetes', null, ['nome' => 'Piquete criado pelo elenco', 'tamanho' => 12.5, 'dias_descanso' => 31], [
            // O tipo de pastagem é opcional: o pedido que o usa leva um tipo da dona.
            'tipo_pastagem_id' => ['tipo' => 'campo_tipo_renomear', 'pedido' => fn (Cenario $c): array => [
                'nome' => 'Piquete com tipo '.$c->chave('p'), 'dias_descanso' => 33, 'tipo_pastagem_id' => $c->registro('campo_tipo_renomear'), 'chave_idempotencia' => $c->chave('campo'),
            ]],
        ]),
        $acao('PUT', 'api/piquetes/{piquete}', 'campo_piquete_editar', ['nome' => 'Piquete editado', 'tamanho' => 7.25, 'dias_descanso' => 28], [
            'tipo_pastagem_id' => ['tipo' => 'campo_tipo_renomear', 'pedido' => fn (Cenario $c): array => [
                'nome' => 'Piquete editado com tipo', 'dias_descanso' => 29, 'tipo_pastagem_id' => $c->registro('campo_tipo_renomear'), 'chave_idempotencia' => $c->chave('campo'),
            ]],
        ]),
        $acao('POST', 'api/piquetes/{piquete}/arquivar', 'campo_piquete_arquivar'),
        $acao('POST', 'api/piquetes/{piquete}/reativar', 'campo_piquete_reativar'),
        $acao('POST', 'api/piquetes/{piquete}/excluir', 'campo_piquete_excluir'),
        $acao('POST', 'api/piquetes/{piquete}/situacao', 'campo_piquete_situacao', ['situacao' => 'vedado', 'data' => '2026-09-02']),
        // O piquete vai no corpo: o segundo passo (fazenda de quem pede, piquete da dona) também vale.
        $linha('POST', 'api/incendios', 'campo_piquete_incendio', fn (Cenario $c): array => [
            'piquete_id' => $c->registro('campo_piquete_incendio'), 'data_incendio' => '2026-08-20', 'chave_idempotencia' => $c->chave('campo'),
        ], ids: ['piquete_id' => 'campo_piquete_incendio']),
        $linha('POST', 'api/insumos/{insumo}/unidade', 'campo_insumo_sem_unidade', fn (Cenario $c): array => ['unidade' => 'saco']),
        $acao('PATCH', 'api/insumos/{insumo}', 'campo_insumo_editar', ['unidade' => 'saco']),
        $acao('POST', 'api/insumos/{insumo}/usos', 'campo_insumo_uso', ['data' => '2026-09-05', 'quantidade' => 3, 'finalidade' => 'Cerca do pasto']),
        $acao('POST', 'api/insumos/usos/{consumo}/desfazer', 'campo_uso_desfazer'),
        $acao('POST', 'api/insumos/{insumo}/conversao', 'campo_insumo_converter', [
            'unidade_nova' => 'dose', 'quantidade_por_embalagem' => 25, 'embalagem' => 'frasco', 'embalagem_plural' => 'frascos',
        ]),
        $acao('POST', 'api/insumos/conversoes/{conversao}/desfazer', 'campo_conversao_desfazer'),
        $linha('POST', 'api/pastagem/movimentos', 'campo_lote_mover', fn (Cenario $c): array => [
            'data' => '2026-09-03', 'chave_idempotencia' => $c->chave('campo'),
            'selecao' => ['tipo' => 'lote', 'lote_id' => $c->registro('campo_lote_mover'), 'de_piquete_id' => null, 'de_sem_piquete' => false],
            'destinos' => [['piquete_id' => $c->registro('campo_piquete_destino_mover')]],
        ], ids: $idsDoMovimento),
        $linha('POST', 'api/pastagem/movimentos/previa', 'campo_lote_previa', fn (Cenario $c): array => [
            'data' => '2026-09-04', 'chave_idempotencia' => $c->chave('campo'),
            'selecao' => ['tipo' => 'lote', 'lote_id' => $c->registro('campo_lote_previa'), 'de_piquete_id' => null, 'de_sem_piquete' => false],
            'destinos' => [['piquete_id' => $c->registro('campo_piquete_destino_previa')]],
        ], ids: [
            'selecao.lote_id' => 'campo_lote_previa',
            'destinos.0.piquete_id' => 'campo_piquete_destino_previa',
            'selecao.animal_ids.0' => $idsDoMovimento['selecao.animal_ids.0'],
            'selecao.de_piquete_id' => $idsDoMovimento['selecao.de_piquete_id'],
        ]),
        $acao('POST', 'api/pastagem/movimentos/{movimento}/desfazer', 'campo_movimento_desfazer'),
    ],
];
