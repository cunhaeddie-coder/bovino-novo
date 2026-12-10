<?php

use App\Models\Animal;
use App\Models\Insumo;
use App\Models\Lote;
use App\Services\ConfiguracaoFazendaService;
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

$linha = fn (string $metodo, string $caminho, string|array|null $tipo, Closure $pedido, ?bool $corpo = null): array => [
    'metodo' => $metodo,
    'caminho' => $caminho,
    'fazenda' => 'corpo',
    'tipo' => $tipo,
    'pedido' => $pedido,
    'pendente' => null,
    'acesso' => 'operar',
] + ($corpo === null ? [] : ['registro_no_corpo' => $corpo]);

$acao = fn (string $metodo, string $caminho, string|array|null $tipo, array $extra = []): array => $linha(
    $metodo, $caminho, $tipo, fn (Cenario $c): array => ['chave_idempotencia' => $c->chave('campo')] + $extra, corpo: false,
);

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
        $acao('POST', 'api/piquetes', null, ['nome' => 'Piquete criado pelo elenco', 'tamanho' => 12.5, 'dias_descanso' => 31]),
        $acao('PUT', 'api/piquetes/{piquete}', 'campo_piquete_editar', ['nome' => 'Piquete editado', 'tamanho' => 7.25, 'dias_descanso' => 28]),
        $acao('POST', 'api/piquetes/{piquete}/arquivar', 'campo_piquete_arquivar'),
        $acao('POST', 'api/piquetes/{piquete}/reativar', 'campo_piquete_reativar'),
        $acao('POST', 'api/piquetes/{piquete}/excluir', 'campo_piquete_excluir'),
        $acao('POST', 'api/piquetes/{piquete}/situacao', 'campo_piquete_situacao', ['situacao' => 'vedado', 'data' => '2026-09-02']),
        // O piquete vai no corpo: o segundo passo (fazenda de quem pede, piquete da dona) também vale.
        $linha('POST', 'api/incendios', 'campo_piquete_incendio', fn (Cenario $c): array => [
            'piquete_id' => $c->registro('campo_piquete_incendio'), 'data_incendio' => '2026-08-20', 'chave_idempotencia' => $c->chave('campo'),
        ]),
        $linha('POST', 'api/insumos/{insumo}/unidade', 'campo_insumo_sem_unidade', fn (Cenario $c): array => ['unidade' => 'saco']),
        $linha('POST', 'api/pastagem/movimentos', 'campo_lote_mover', fn (Cenario $c): array => [
            'data' => '2026-09-03', 'chave_idempotencia' => $c->chave('campo'),
            'selecao' => ['tipo' => 'lote', 'lote_id' => $c->registro('campo_lote_mover'), 'de_piquete_id' => null, 'de_sem_piquete' => false],
            'destinos' => [['piquete_id' => $c->registro('campo_piquete_destino_mover')]],
        ]),
        $linha('POST', 'api/pastagem/movimentos/previa', 'campo_lote_previa', fn (Cenario $c): array => [
            'data' => '2026-09-04', 'chave_idempotencia' => $c->chave('campo'),
            'selecao' => ['tipo' => 'lote', 'lote_id' => $c->registro('campo_lote_previa'), 'de_piquete_id' => null, 'de_sem_piquete' => false],
            'destinos' => [['piquete_id' => $c->registro('campo_piquete_destino_previa')]],
        ]),
        $acao('POST', 'api/pastagem/movimentos/{movimento}/desfazer', 'campo_movimento_desfazer'),
    ],
];
