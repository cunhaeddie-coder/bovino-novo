<?php

use App\Models\Animal;
use App\Models\Insumo;
use App\Models\Lote;
use App\Services\EventoSaudeService;
use App\Services\ProtocoloReprodutivoService;
use Tests\Feature\Acesso\Cenario;

/*
 * Linhas deste grupo do teste de todas as rotas (formato em Leituras.php): animal, saúde, reprodução, leite e lote.
 * Cada linha que muda um registro leva o seu próprio registro (tipos 'rb_*'), para uma linha não gastar o que a outra precisa.
 */

$animal = fn (Cenario $c, array $extra = []): Animal => Animal::create($extra + [
    'fazenda_id' => $c->fazendaDaDona, 'lote_id' => null, 'custo_aquisicao' => 3200.00, 'status' => 'ativo',
    'sexo' => 'macho', 'categoria' => 'adulto',
]);

$vaca = fn (Cenario $c, array $extra = []): Animal => $animal($c, $extra + ['sexo' => 'femea']);

$linha = fn (string $caminho, ?string $tipo, Closure $pedido, string $metodo = 'POST', ?bool $corpo = null, array $ids = []): array => [
    'ids_no_corpo' => $ids,
    'metodo' => $metodo,
    'caminho' => $caminho,
    'fazenda' => 'corpo',
    'tipo' => $tipo,
    'pedido' => $pedido,
    'pendente' => null,
    'acesso' => 'operar',
] + ($corpo === null ? [] : ['registro_no_corpo' => $corpo]);

return [
    'registros' => [
        'rb_animal_a_sexar' => fn (Cenario $c): int => $animal($c, ['sexo' => 'a_sexar', 'categoria' => null])->id,
        'rb_animal_nome' => fn (Cenario $c): int => $animal($c)->id,
        'rb_animal_funcao' => fn (Cenario $c): int => $animal($c)->id,
        'rb_vaca_prenhez' => fn (Cenario $c): int => $vaca($c)->id,
        'rb_vaca_cio' => fn (Cenario $c): int => $vaca($c)->id,
        'rb_rufiao_cio' => fn (Cenario $c): int => $animal($c, ['categoria' => 'reprodutor', 'custo_aquisicao' => 6100.00])->id,
        'rb_animal_saude' => fn (Cenario $c): int => $animal($c, ['custo_aquisicao' => 2750.00])->id,
        'rb_insumo_saude' => fn (Cenario $c): int => Insumo::create(['fazenda_id' => $c->fazendaDaDona, 'nome' => 'Vacina do elenco', 'quantidade' => 100])->id,
        'rb_insumo_saude_desfazer' => fn (Cenario $c): int => Insumo::create(['fazenda_id' => $c->fazendaDaDona, 'nome' => 'Vacina para desfazer', 'quantidade' => 64])->id,
        'rb_animal_saude_desfazer' => fn (Cenario $c): int => $animal($c, ['custo_aquisicao' => 2810.00])->id,
        'rb_evento_saude_desfazer' => fn (Cenario $c): int => app(EventoSaudeService::class)->registrar(
            $c->donaId, $c->fazendaDaDona, [$c->registro('rb_animal_saude_desfazer')], $c->registro('rb_insumo_saude_desfazer'), 7.5,
            'Vacina para desfazer', '2026-09-14 08:00:00', 'elenco-saude-desfazer-base',
        )['evento']->id,
        'rb_vaca_leite' => fn (Cenario $c): int => $vaca($c)->id,
        'rb_vaca_protocolo' => fn (Cenario $c): int => $vaca($c)->id,
        'rb_protocolo' => fn (Cenario $c): int => app(ProtocoloReprodutivoService::class)->iniciar(
            $c->donaId, $c->fazendaDaDona, [$c->registro('rb_vaca_protocolo_etapa')], '2026-09-01', 'elenco-protocolo-base',
        )['protocolo']->id,
        'rb_vaca_protocolo_etapa' => fn (Cenario $c): int => $vaca($c)->id,
        'rb_animal_lote_novo_a' => fn (Cenario $c): int => $animal($c, ['custo_aquisicao' => 2100.00])->id,
        'rb_animal_lote_novo_b' => fn (Cenario $c): int => $animal($c, ['custo_aquisicao' => 2200.00])->id,
        'rb_lote_colocar' => fn (Cenario $c): int => Lote::create(['fazenda_id' => $c->fazendaDaDona, 'nome' => 'Lote para colocar'])->id,
        'rb_animal_colocar' => fn (Cenario $c): int => $animal($c, ['custo_aquisicao' => 2300.00])->id,
        'rb_lote_tirar' => fn (Cenario $c): int => Lote::create(['fazenda_id' => $c->fazendaDaDona, 'nome' => 'Lote para tirar'])->id,
        'rb_animal_tirar' => fn (Cenario $c): int => $animal($c, ['custo_aquisicao' => 2400.00, 'lote_id' => $c->registro('rb_lote_tirar')])->id,
        'rb_lote_desfazer' => fn (Cenario $c): int => Lote::create(['fazenda_id' => $c->fazendaDaDona, 'nome' => 'Lote para desfazer'])->id,
    ],
    // As rotas da transferência (E4-A2.08), da correção do cadastro e da troca (E4-A2.09) ganham a linha na E4-A2.10, com as leituras do pacote.
    'a_preencher' => [
        'POST api/transferencias', 'POST api/transferencias/{transferencia}/desfazer',
        'POST api/animais/{animal}/corrigir-cadastro', 'GET api/trocas', 'POST api/trocas', 'POST api/trocas/{troca}/desfazer',
    ],
    'linhas' => [
        $linha('api/animais/completar', null, fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('completar'),
            'alteracoes' => [['animal_id' => $c->registro('rb_animal_a_sexar'), 'sexo' => 'macho']],
        ], corpo: true, ids: ['alteracoes.0.animal_id' => 'rb_animal_a_sexar']),
        $linha('api/animais/{animal}/funcao-reprodutiva', 'rb_animal_funcao', fn (Cenario $c): array => [
            'funcao' => 'rufiao', 'chave_idempotencia' => $c->chave('funcao'),
        ]),
        $linha('api/animais/{animal}/nome', 'rb_animal_nome', fn (Cenario $c): array => [
            'nome' => 'Faísca', 'chave_idempotencia' => $c->chave('nome'),
        ]),
        $linha('api/confirmacoes-prenhez', null, fn (Cenario $c): array => [
            'vaca_id' => $c->registro('rb_vaca_prenhez'), 'resultado' => 'positivo', 'tipo_exame' => 'ultrassom',
            'data_confirmacao' => '2026-09-12', 'chave_idempotencia' => $c->chave('prenhez'),
        ], corpo: true, ids: ['vaca_id' => 'rb_vaca_prenhez']),
        $linha('api/eventos-saude', null, fn (Cenario $c): array => [
            'animal_ids' => [$c->registro('rb_animal_saude')], 'insumo_id' => $c->registro('rb_insumo_saude'), 'quantidade' => 3,
            'descricao' => 'Vacinação do elenco', 'data_aplicacao' => '2026-09-14 08:00:00', 'chave_idempotencia' => $c->chave('saude'),
        ], corpo: true, ids: ['animal_ids.0' => 'rb_animal_saude', 'insumo_id' => 'rb_insumo_saude']),
        $linha('api/eventos-saude/{evento}/desfazer', 'rb_evento_saude_desfazer', fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('desfazer-saude'),
        ]),
        $linha('api/lotes', null, fn (Cenario $c): array => [
            'nome' => 'Lote novo do elenco', 'animal_ids' => [$c->registro('rb_animal_lote_novo_a'), $c->registro('rb_animal_lote_novo_b')],
            'chave_idempotencia' => $c->chave('lote'),
        ], corpo: true, ids: ['animal_ids.0' => 'rb_animal_lote_novo_a']),
        $linha('api/lotes/{lote}/colocar', 'rb_lote_colocar', fn (Cenario $c): array => [
            'animal_ids' => [$c->registro('rb_animal_colocar')], 'chave_idempotencia' => $c->chave('colocar'),
        ], ids: [
            'animal_ids.0' => 'rb_animal_colocar',
            // Levar os animais para um piquete: o piquete vai no corpo (um animal novo a cada pedido, para o lote não gastar).
            // Só vale piquete onde o lote já tem um animal: este fica no lote, no piquete da dona.
            'levar_para_piquete_id' => ['tipo' => 'piquete', 'pedido' => function (Cenario $c) use ($animal): array {
                $animal($c, ['custo_aquisicao' => 2340.00, 'lote_id' => $c->registro('rb_lote_colocar')])->forceFill(['piquete_id' => $c->registro('piquete')])->save();

                return [
                    'animal_ids' => [$animal($c, ['custo_aquisicao' => 2350.00])->id], 'levar_para_piquete_id' => $c->registro('piquete'), 'chave_idempotencia' => $c->chave('colocar-piquete'),
                ];
            }],
        ]),
        $linha('api/lotes/{lote}/desfazer', 'rb_lote_desfazer', fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('desfazer-lote'),
        ]),
        $linha('api/lotes/{lote}/tirar', 'rb_lote_tirar', fn (Cenario $c): array => [
            'animal_ids' => [$c->registro('rb_animal_tirar')], 'chave_idempotencia' => $c->chave('tirar'),
        ], ids: ['animal_ids.0' => 'rb_animal_tirar']),
        $linha('api/marcacoes-cio', null, fn (Cenario $c): array => [
            'vaca_id' => $c->registro('rb_vaca_cio'), 'rufiao_id' => $c->registro('rb_rufiao_cio'),
            'data_marcacao' => '2026-09-13', 'chave_idempotencia' => $c->chave('cio'),
        ], corpo: true, ids: ['vaca_id' => 'rb_vaca_cio', 'rufiao_id' => 'rb_rufiao_cio']),
        $linha('api/producoes-leiteiras', null, fn (Cenario $c): array => [
            'animal_id' => $c->registro('rb_vaca_leite'), 'data_producao' => '2026-09-15',
            'quantidade_total' => 38.5, 'quantidade_vendida' => 21.25, 'chave_idempotencia' => $c->chave('leite'),
        ], corpo: true, ids: ['animal_id' => 'rb_vaca_leite']),
        $linha('api/protocolos-reprodutivos', null, fn (Cenario $c): array => [
            'animal_ids' => [$c->registro('rb_vaca_protocolo')], 'data_inicio' => '2026-09-16', 'chave_idempotencia' => $c->chave('protocolo'),
        ], corpo: true, ids: ['animal_ids.0' => 'rb_vaca_protocolo']),
        $linha('api/protocolos-reprodutivos/{protocolo}/etapas', 'rb_protocolo', fn (Cenario $c): array => [
            'tipo_etapa' => 'prostaglandina', 'data_realizada' => '2026-09-08',
        ]),
    ],
];
