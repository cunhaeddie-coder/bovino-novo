<?php

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Insumo;
use App\Models\Lote;
use App\Models\Papel;
use App\Services\ConfiguracaoFazendaService;
use App\Services\ConfirmacaoPrenhezService;
use App\Services\DesmamaService;
use App\Services\EventoSaudeService;
use App\Services\LoteService;
use App\Services\MarcacaoCioService;
use App\Services\MorteService;
use App\Services\NascimentoService;
use App\Services\PesagemService;
use App\Services\ProducaoLeiteiraService;
use App\Services\ProtocoloReprodutivoService;
use App\Services\Rebanho\InformarIdadeService;
use App\Services\ReclassificacaoCategoriaService;
use App\Services\ReclassificacaoFinalidadeService;
use App\Services\TransferenciaFazendaService;
use App\Services\TrocaAnimaisService;
use Tests\Feature\Acesso\Cenario;

/*
 * Linhas deste grupo do teste de todas as rotas (formato em Leituras.php): animal, saúde, reprodução, leite e lote.
 * Cada linha que muda um registro leva o seu próprio registro (tipos 'rb_*'), para uma linha não gastar o que a outra precisa.
 */

$animal = fn (Cenario $c, array $extra = []): Animal => Animal::create($extra + [
    'fazenda_id' => $c->fazendaDaDona, 'lote_id' => null, 'custo_aquisicao' => 3200.00, 'status' => 'ativo',
    'sexo' => 'macho', 'categoria' => 'adulto',
]);

$bezerro = fn (Cenario $c, array $extra = []): Animal => $animal($c, $extra + [
    'sexo' => 'macho', 'categoria' => 'bezerro', 'custo_aquisicao' => 0, 'tipo_origem' => 'nascido_na_fazenda',
]);

// A fazenda de destino da transferência: do mesmo titular, com a dona e o gerente nela (a rota pede operar nas duas).
$destino = function (Cenario $c): int {
    $fazenda = Fazenda::create(['nome' => 'Fazenda de destino '.$c->fazendaDaDona, 'titular_id' => Fazenda::findOrFail($c->fazendaDaDona)->titular_id]);
    Papel::create(['usuario_id' => $c->donaId, 'fazenda_id' => $fazenda->id, 'papel' => 'dono']);
    Papel::create(['usuario_id' => $c->gerenteId, 'fazenda_id' => $fazenda->id, 'papel' => 'gerente']);

    return $fazenda->id;
};

// E4-A4.07: um lote da dona com os animais ativos dados (custos próprios, para nenhuma linha repetir valor).
$loteComAnimais = fn (Cenario $c, string $nome, array $custos): int => tap(Lote::create(['fazenda_id' => $c->fazendaDaDona, 'nome' => $nome]), function (Lote $lote) use ($animal, $c, $custos): void {
    foreach ($custos as $custo) {
        $animal($c, ['custo_aquisicao' => $custo, 'lote_id' => $lote->id]);
    }
})->id;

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
        'rb_animal_idade' => fn (Cenario $c): int => $animal($c, ['custo_aquisicao' => 2415.00])->id,
        'rb_idade_desfazer' => fn (Cenario $c): int => app(InformarIdadeService::class)->informar(
            $c->donaId, $c->fazendaDaDona, [$animal($c, ['custo_aquisicao' => 2465.00])->id], 31, 'elenco-idade-desfazer',
        )['informacao']->id,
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
        // E4-A2b.01 (DE21): um registro de cada, para o desfazer do cio, do exame, do protocolo e do leite.
        'rb_vaca_cio_desfazer' => fn (Cenario $c): int => $vaca($c, ['custo_aquisicao' => 4150.00])->id,
        'rb_cio_desfazer' => fn (Cenario $c): int => app(MarcacaoCioService::class)->registrar(
            $c->donaId, $c->fazendaDaDona, $c->registro('rb_vaca_cio_desfazer'), $c->registro('rb_rufiao_cio'), '2026-09-05', 'elenco-cio-desfazer-base',
        )['marcacao']->id,
        'rb_vaca_exame_desfazer' => fn (Cenario $c): int => $vaca($c, ['custo_aquisicao' => 4260.00])->id,
        'rb_exame_desfazer' => fn (Cenario $c): int => app(ConfirmacaoPrenhezService::class)->registrar(
            $c->donaId, $c->fazendaDaDona, $c->registro('rb_vaca_exame_desfazer'), 'positivo', 'ultrassom', '2026-09-06', 'elenco-exame-desfazer-base',
        )['confirmacao']->id,
        'rb_vaca_protocolo_desfazer' => fn (Cenario $c): int => $vaca($c, ['custo_aquisicao' => 4370.00])->id,
        'rb_protocolo_desfazer' => fn (Cenario $c): int => app(ProtocoloReprodutivoService::class)->iniciar(
            $c->donaId, $c->fazendaDaDona, [$c->registro('rb_vaca_protocolo_desfazer')], '2026-09-02', 'elenco-protocolo-desfazer-base',
        )['protocolo']->id,
        'rb_vaca_leite_desfazer' => fn (Cenario $c): int => $vaca($c, ['custo_aquisicao' => 4480.00])->id,
        'rb_leite_desfazer' => fn (Cenario $c): int => app(ProducaoLeiteiraService::class)->registrar(
            $c->donaId, $c->fazendaDaDona, $c->registro('rb_vaca_leite_desfazer'), '2026-09-07', 27.5, 9.25, 'elenco-leite-desfazer-base',
        )['producao']->id,
        'rb_animal_lote_novo_a' => fn (Cenario $c): int => $animal($c, ['custo_aquisicao' => 2100.00])->id,
        'rb_animal_lote_novo_b' => fn (Cenario $c): int => $animal($c, ['custo_aquisicao' => 2200.00])->id,
        'rb_lote_colocar' => fn (Cenario $c): int => Lote::create(['fazenda_id' => $c->fazendaDaDona, 'nome' => 'Lote para colocar'])->id,
        'rb_animal_colocar' => fn (Cenario $c): int => $animal($c, ['custo_aquisicao' => 2300.00])->id,
        'rb_lote_tirar' => fn (Cenario $c): int => Lote::create(['fazenda_id' => $c->fazendaDaDona, 'nome' => 'Lote para tirar'])->id,
        'rb_animal_tirar' => fn (Cenario $c): int => $animal($c, ['custo_aquisicao' => 2400.00, 'lote_id' => $c->registro('rb_lote_tirar')])->id,
        'rb_lote_desfazer' => fn (Cenario $c): int => Lote::create(['fazenda_id' => $c->fazendaDaDona, 'nome' => 'Lote para desfazer'])->id,
        // E4-A2.10: o pacote do rebanho.
        'rb_mae_nascimento' => fn (Cenario $c): int => $vaca($c, ['raca' => 'Gir', 'custo_aquisicao' => 3310.00])->id,
        'rb_nascimento_desfazer' => fn (Cenario $c): int => app(NascimentoService::class)->registrar(
            $c->donaId, $c->fazendaDaDona, [['sexo' => 'femea', 'raca' => 'Nelore']], '2026-09-10', 'elenco-nascimento-base',
        )['nascimento']->id,
        'rb_bezerro_desmama' => fn (Cenario $c): int => $bezerro($c)->id,
        'rb_bezerro_desmama_desfazer' => fn (Cenario $c): int => $bezerro($c, ['sexo' => 'femea'])->id,
        'rb_desmama_desfazer' => fn (Cenario $c): int => app(DesmamaService::class)->registrar(
            $c->donaId, $c->fazendaDaDona, [$c->registro('rb_bezerro_desmama_desfazer')], '2026-09-11', 'elenco-desmama-base',
        )['desmama']->id,
        'rb_animal_valor_de_desmama' => function (Cenario $c) use ($animal): int {
            app(ConfiguracaoFazendaService::class)->gravarDesmama($c->donaId, $c->fazendaDaDona, ['valor_desmama_macho' => 1480.50, 'valor_desmama_femea' => 1390.25], 'elenco-valor-desmama-base');

            return $animal($c, ['categoria' => 'jovem', 'custo_aquisicao' => 0, 'tipo_origem' => 'nascido_na_fazenda'])->id;
        },
        'rb_animal_morte' => fn (Cenario $c): int => $animal($c, ['custo_aquisicao' => 3720.00])->id,
        'rb_animal_sumico' => fn (Cenario $c): int => $animal($c, ['custo_aquisicao' => 3830.00])->id,
        'rb_animal_morte_desfazer' => fn (Cenario $c): int => $animal($c, ['custo_aquisicao' => 3940.00])->id,
        'rb_morte_desfazer' => fn (Cenario $c): int => app(MorteService::class)->registrar(
            $c->donaId, $c->fazendaDaDona, [$c->registro('rb_animal_morte_desfazer')], 'doença', '2026-09-12', 'elenco-morte-base',
        )['morte']->id,
        'rb_animal_volta' => function (Cenario $c) use ($animal): int {
            $id = $animal($c, ['custo_aquisicao' => 4050.00])->id;
            app(MorteService::class)->registrar($c->donaId, $c->fazendaDaDona, [$id], 'desaparecido', '2026-09-12', 'elenco-sumico-base', 'sumico');

            return $id;
        },
        'rb_animal_categoria' => fn (Cenario $c): int => $animal($c, ['categoria' => 'jovem', 'custo_aquisicao' => 2610.00])->id,
        'rb_animal_categoria_desfazer' => fn (Cenario $c): int => $animal($c, ['categoria' => 'jovem', 'custo_aquisicao' => 2720.00])->id,
        'rb_categoria_desfazer' => fn (Cenario $c): int => app(ReclassificacaoCategoriaService::class)->registrar(
            $c->donaId, $c->fazendaDaDona, [$c->registro('rb_animal_categoria_desfazer')], 'adulto', 'elenco-categoria-base', '2026-09-12',
        )['reclassificacao']->id,
        'rb_animal_finalidade' => fn (Cenario $c): int => $animal($c, ['custo_aquisicao' => 2830.00])->id,
        'rb_animal_finalidade_desfazer' => fn (Cenario $c): int => $animal($c, ['custo_aquisicao' => 2940.00])->id,
        'rb_finalidade_desfazer' => fn (Cenario $c): int => app(ReclassificacaoFinalidadeService::class)->registrar(
            $c->donaId, $c->fazendaDaDona, [$c->registro('rb_animal_finalidade_desfazer')], 'corte', 'elenco-finalidade-base', '2026-09-12',
        )['reclassificacao']->id,
        'rb_fazenda_destino' => $destino,
        'rb_fazenda_destino_desfazer' => $destino,
        'rb_animal_transferir' => fn (Cenario $c): int => $animal($c, ['custo_aquisicao' => 3050.00])->id,
        'rb_animal_transferido' => fn (Cenario $c): int => $animal($c, ['custo_aquisicao' => 3160.00])->id,
        'rb_transferencia_desfazer' => fn (Cenario $c): int => app(TransferenciaFazendaService::class)->transferir(
            $c->donaId, $c->fazendaDaDona, $c->registro('rb_fazenda_destino_desfazer'), [$c->registro('rb_animal_transferido')], 'elenco-transferencia-base', '2026-09-13',
        )['transferencia']->id,
        'rb_animal_corrigir' => fn (Cenario $c): int => $animal($c, ['custo_aquisicao' => 3270.00])->id,
        'rb_animal_troca' => fn (Cenario $c): int => $animal($c, ['custo_aquisicao' => 3380.00])->id,
        'rb_animal_troca_desfazer' => fn (Cenario $c): int => $animal($c, ['custo_aquisicao' => 3490.00])->id,
        // E4-A4.07: a pesagem, dividir, juntar e os desfazeres.
        'rb_animal_pesar' => fn (Cenario $c): int => $animal($c, ['custo_aquisicao' => 3510.00])->id,
        'rb_lote_pesar_media' => fn (Cenario $c): int => $loteComAnimais($c, 'Lote da pesagem pela média', [3521.00, 3532.00]),
        'rb_animal_pesagem_desfazer' => fn (Cenario $c): int => $animal($c, ['custo_aquisicao' => 3543.00])->id,
        'rb_pesagem_desfazer' => fn (Cenario $c): int => app(PesagemService::class)->registrarSessao($c->donaId, $c->fazendaDaDona, [
            'modo' => 'curral', 'lote_id' => null, 'data' => '2026-09-10', 'chave_idempotencia' => 'elenco-pesagem-base',
            'pesagens' => [['animal_id' => $c->registro('rb_animal_pesagem_desfazer'), 'peso' => 412.5]],
        ])['sessao']->id,
        'rb_lote_dividir' => fn (Cenario $c): int => $loteComAnimais($c, 'Lote para dividir', [3554.00, 3565.00]),
        'rb_animal_dividir' => fn (Cenario $c): int => (int) Animal::where('lote_id', $c->registro('rb_lote_dividir'))->orderBy('id')->value('id'),
        'rb_lote_juntar' => fn (Cenario $c): int => $loteComAnimais($c, 'Lote que recebe', [3576.00]),
        'rb_lote_juntar_outro' => fn (Cenario $c): int => $loteComAnimais($c, 'Lote que sai', [3587.00]),
        'rb_lote_operacao_desfazer' => fn (Cenario $c): int => $loteComAnimais($c, 'Lote da operação a desfazer', [3598.00, 3609.00]),
        'rb_operacao_lote_desfazer' => fn (Cenario $c): int => (int) app(LoteService::class)->dividir(
            $c->donaId, $c->fazendaDaDona, $c->registro('rb_lote_operacao_desfazer'), 'Lote dividido do elenco',
            [(int) Animal::where('lote_id', $c->registro('rb_lote_operacao_desfazer'))->orderBy('id')->value('id')], 'elenco-divisao-base',
        )['operacao']['id'],
        'rb_troca_desfazer' => fn (Cenario $c): int => app(TrocaAnimaisService::class)->trocar(
            $c->donaId, $c->fazendaDaDona, 'Fazenda Boa Vista', null, [$c->registro('rb_animal_troca_desfazer')],
            [['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'adulto', 'raca' => 'Nelore']], 4100.00, '2026-09-14', 'elenco-troca-base',
        )['troca']->id,
    ],
    'a_preencher' => [],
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
        $linha('api/pesagens', null, fn (Cenario $c): array => [
            'modo' => 'curral', 'lote_id' => null, 'data' => '2026-09-23', 'chave_idempotencia' => $c->chave('pesagem'),
            'pesagens' => [['animal_id' => $c->registro('rb_animal_pesar'), 'peso' => 438.75]],
        ], corpo: true, ids: [
            'pesagens.0.animal_id' => 'rb_animal_pesar',
            // O lote é opcional no curral: o pedido que o usa pesa o animal que já está nele.
            'lote_id' => ['tipo' => 'rb_lote_pesar_media', 'pedido' => fn (Cenario $c): array => [
                'modo' => 'media', 'lote_id' => $c->registro('rb_lote_pesar_media'), 'data' => '2026-09-23', 'peso_total' => 905.5, 'quantidade' => 2,
                'chave_idempotencia' => $c->chave('pesagem-media'),
            ]],
        ]),
        $linha('api/pesagens/{sessao}/desfazer', 'rb_pesagem_desfazer', fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('desfazer-pesagem'),
        ]),
        $linha('api/lotes/{lote}/dividir', 'rb_lote_dividir', fn (Cenario $c): array => [
            'nome' => 'Lote dividido', 'animal_ids' => [$c->registro('rb_animal_dividir')], 'chave_idempotencia' => $c->chave('dividir'),
        ], ids: ['animal_ids.0' => 'rb_animal_dividir']),
        $linha('api/lotes/{lote}/juntar', 'rb_lote_juntar', fn (Cenario $c): array => [
            'outro_lote_id' => $c->registro('rb_lote_juntar_outro'), 'chave_idempotencia' => $c->chave('juntar'),
        ], ids: ['outro_lote_id' => 'rb_lote_juntar_outro']),
        $linha('api/lotes/operacoes/{operacao}/desfazer', 'rb_operacao_lote_desfazer', fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('desfazer-operacao-lote'),
        ]),
        $linha('api/marcacoes-cio', null, fn (Cenario $c): array => [
            'vaca_id' => $c->registro('rb_vaca_cio'), 'rufiao_id' => $c->registro('rb_rufiao_cio'),
            'data_marcacao' => '2026-09-13', 'chave_idempotencia' => $c->chave('cio'),
        ], corpo: true, ids: ['vaca_id' => 'rb_vaca_cio', 'rufiao_id' => 'rb_rufiao_cio']),
        $linha('api/producoes-leiteiras', null, fn (Cenario $c): array => [
            'animal_id' => $c->registro('rb_vaca_leite'), 'data_producao' => '2026-09-15',
            'quantidade_total' => 38.5, 'quantidade_vendida' => 21.25, 'chave_idempotencia' => $c->chave('leite'),
        ], corpo: true, ids: ['animal_id' => 'rb_vaca_leite']),
        $linha('api/nascimentos', null, fn (Cenario $c): array => [
            'modo' => 'um_a_um', 'data' => '2026-09-17', 'chave_idempotencia' => $c->chave('nascimento'),
            'filhotes' => [['mae_id' => $c->registro('rb_mae_nascimento'), 'sexo' => 'macho', 'raca' => 'Gir', 'peso_nascimento' => 31.5]],
        ], corpo: true, ids: ['filhotes.0.mae_id' => 'rb_mae_nascimento']),
        $linha('api/nascimentos/{nascimento}/desfazer', 'rb_nascimento_desfazer', fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('desfazer-nascimento'),
        ]),
        $linha('api/desmamas', null, fn (Cenario $c): array => [
            'animal_ids' => [$c->registro('rb_bezerro_desmama')], 'data' => '2026-09-18', 'chave_idempotencia' => $c->chave('desmama'),
        ], corpo: true, ids: ['animal_ids.0' => 'rb_bezerro_desmama']),
        $linha('api/desmamas/usar-valor', null, fn (Cenario $c): array => [
            'animal_ids' => [$c->registro('rb_animal_valor_de_desmama')], 'chave_idempotencia' => $c->chave('usar-valor'),
        ], corpo: true, ids: ['animal_ids.0' => 'rb_animal_valor_de_desmama']),
        $linha('api/desmamas/{desmama}/desfazer', 'rb_desmama_desfazer', fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('desfazer-desmama'),
        ]),
        $linha('api/configuracoes/desmama', null, fn (Cenario $c): array => [
            'valor_macho' => 1555.55, 'valor_femea' => 1444.44, 'chave_idempotencia' => $c->chave('config-desmama'),
        ], 'PUT', corpo: false),
        $linha('api/mortes', null, fn (Cenario $c): array => [
            'tipo' => 'morte', 'causa' => 'acidente', 'animal_ids' => [$c->registro('rb_animal_morte')], 'data' => '2026-09-19',
            'chave_idempotencia' => $c->chave('morte'),
        ], corpo: true, ids: ['animal_ids.0' => 'rb_animal_morte']),
        $linha('api/mortes/{morte}/desfazer', 'rb_morte_desfazer', fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('desfazer-morte'),
        ]),
        $linha('api/animais/{animal}/volta', 'rb_animal_volta', fn (Cenario $c): array => [
            'data' => '2026-09-20', 'chave_idempotencia' => $c->chave('volta'),
        ]),
        $linha('api/reclassificacoes/categoria', null, fn (Cenario $c): array => [
            'categoria' => 'adulto', 'animal_ids' => [$c->registro('rb_animal_categoria')], 'data' => '2026-09-21',
            'chave_idempotencia' => $c->chave('categoria'),
        ], corpo: true, ids: ['animal_ids.0' => 'rb_animal_categoria']),
        $linha('api/reclassificacoes/categoria/{reclassificacao}/desfazer', 'rb_categoria_desfazer', fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('desfazer-categoria'),
        ]),
        $linha('api/reclassificacoes/finalidade', null, fn (Cenario $c): array => [
            'finalidade' => 'corte', 'animal_ids' => [$c->registro('rb_animal_finalidade')], 'data' => '2026-09-21',
            'chave_idempotencia' => $c->chave('finalidade'),
        ], corpo: true, ids: ['animal_ids.0' => 'rb_animal_finalidade']),
        $linha('api/reclassificacoes/finalidade/{reclassificacao}/desfazer', 'rb_finalidade_desfazer', fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('desfazer-finalidade'),
        ]),
        $linha('api/transferencias', null, fn (Cenario $c): array => [
            'fazenda_destino_id' => $c->registro('rb_fazenda_destino'), 'animal_ids' => [$c->registro('rb_animal_transferir')],
            'data' => '2026-09-22', 'chave_idempotencia' => $c->chave('transferencia'),
        ], corpo: true, ids: ['fazenda_destino_id' => 'rb_fazenda_destino', 'animal_ids.0' => 'rb_animal_transferir']),
        $linha('api/transferencias/{transferencia}/desfazer', 'rb_transferencia_desfazer', fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('desfazer-transferencia'),
        ]),
        $linha('api/animais/{animal}/corrigir-cadastro', 'rb_animal_corrigir', fn (Cenario $c): array => [
            'raca' => 'Brahman', 'motivo' => 'A raça estava errada', 'chave_idempotencia' => $c->chave('corrigir'),
        ]),
        $linha('api/idades', null, fn (Cenario $c): array => [
            'animal_ids' => [$c->registro('rb_animal_idade')], 'idade_hoje_meses' => 17, 'chave_idempotencia' => $c->chave('idade'),
        ], corpo: true, ids: ['animal_ids.0' => 'rb_animal_idade']),
        $linha('api/idades/{informacao}/desfazer', 'rb_idade_desfazer', fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('desfazer-idade'),
        ]),
        $linha('api/trocas', null, fn (Cenario $c): array => [
            'contraparte' => 'Fazenda Santa Rita', 'data' => '2026-09-23', 'animal_ids' => [$c->registro('rb_animal_troca')],
            'grupos' => [['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'adulto', 'raca' => 'Gir']], 'valor_combinado' => 5230.00,
            'chave_idempotencia' => $c->chave('troca'),
        ], corpo: true, ids: ['animal_ids.0' => 'rb_animal_troca']),
        ['ids_no_corpo' => [], 'metodo' => 'GET', 'caminho' => 'api/trocas', 'fazenda' => 'query', 'tipo' => null, 'pedido' => fn (Cenario $c): array => [], 'pendente' => null, 'acesso' => 'operar'],
        $linha('api/trocas/{troca}/desfazer', 'rb_troca_desfazer', fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('desfazer-troca'),
        ]),
        $linha('api/protocolos-reprodutivos', null, fn (Cenario $c): array => [
            'animal_ids' => [$c->registro('rb_vaca_protocolo')], 'data_inicio' => '2026-09-16', 'chave_idempotencia' => $c->chave('protocolo'),
        ], corpo: true, ids: ['animal_ids.0' => 'rb_vaca_protocolo']),
        $linha('api/marcacoes-cio/{marcacao}/desfazer', 'rb_cio_desfazer', fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('desfazer-cio'),
        ]),
        $linha('api/confirmacoes-prenhez/{confirmacao}/desfazer', 'rb_exame_desfazer', fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('desfazer-exame'),
        ]),
        $linha('api/protocolos-reprodutivos/{protocolo}/desfazer', 'rb_protocolo_desfazer', fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('desfazer-protocolo'),
        ]),
        $linha('api/producoes-leiteiras/{producao}/desfazer', 'rb_leite_desfazer', fn (Cenario $c): array => [
            'chave_idempotencia' => $c->chave('desfazer-leite'),
        ]),
        $linha('api/protocolos-reprodutivos/{protocolo}/etapas', 'rb_protocolo', fn (Cenario $c): array => [
            'tipo_etapa' => 'prostaglandina', 'data_realizada' => '2026-09-08',
        ]),
    ],
];
