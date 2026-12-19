<?php

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Kyc;
use App\Models\Motorista;
use App\Models\Papel;
use App\Models\PropostaFrete;
use App\Models\SeparacaoVenda;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\AnuncioService;
use App\Services\ArrendamentoService;
use App\Services\AuthService;
use App\Services\ConfiguracaoPlataformaService;
use App\Services\FuncionarioService;
use App\Services\GtaService;
use App\Services\MotoristaService;
use App\Services\NegociacaoService;
use App\Services\OrdemFreteService;
use App\Services\PropostaFreteService;
use App\Services\SeparacaoVendaService;
use App\Support\HojeDaFazenda;
use Tests\Feature\Acesso\Cenario;

/*
 * Linhas das rotas que gravam de Marketplace, GTA, frete, arrendamento, funcionários e folha (formato em Leituras.php).
 * Cada rota que muda o registro tem o seu próprio registro (tipo), porque a dona, ao passar, o deixa em outro estado.
 * Os animais e os valores de cada pedido são diferentes entre si (R3).
 */

// Animal ativo na fazenda, com custo próprio.
$animal = fn (int $fazenda, float $custo): int => Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo'])->id;

// Titular com KYC aprovado: o Marketplace só abre para quem tem.
$aprovarKyc = function (int $fazenda): void {
    $titular = Fazenda::findOrFail($fazenda)->titular_id;
    if ($titular === null) {
        $titular = Titular::create(['documento' => '11144477735'.$fazenda, 'tipo_documento' => 'cpf'])->id;
        Fazenda::where('id', $fazenda)->update(['titular_id' => $titular]);
    }
    Kyc::updateOrCreate(['titular_id' => $titular], ['status' => 'aprovado', 'verificado_em' => now()]);
};

$donoDe = fn (int $fazenda): int => (int) Papel::where('fazenda_id', $fazenda)->where('papel', 'dono')->value('usuario_id');

// Anúncio publicado pela fazenda, com um animal novo.
$anunciar = fn (int $usuario, int $fazenda, float $preco, float $custo, string $chave): int => app(AnuncioService::class)->publicar(
    $usuario, $fazenda, $preco, [$animal($fazenda, $custo)], $chave,
)['anuncio']->id;

// Negociação proposta (e aceita, se pedido). Quando a dona vende, a terceira compra; quando a dona compra, a terceira vende.
$negociar = function (Cenario $c, bool $donaVende, float $preco, string $chave, bool $aceita) use ($anunciar, $donoDe): int {
    $terceira = $c->registro('neg_terceira');
    [$vendedor, $comprador] = $donaVende ? [$c->fazendaDaDona, $terceira] : [$terceira, $c->fazendaDaDona];
    $anuncio = $anunciar($donoDe($vendedor), $vendedor, $preco + 300, $preco / 2, $chave.'-anuncio');
    $negociacao = app(NegociacaoService::class)->propor($donoDe($comprador), $anuncio, $comprador, $preco, $chave)['negociacao']->id;
    if ($aceita) {
        app(NegociacaoService::class)->aceitar($donoDe($vendedor), $negociacao);
    }

    return $negociacao;
};

// O pedido de frete completo (FFR1), com a data daqui a 20 dias; `$troca` muda o que a linha quiser.
$pedidoDeFrete = fn (array $troca = []): array => $troca + [
    'origem_cidade' => 'Corguinho', 'origem_uf' => 'MS', 'destino_cidade' => 'Campo Grande', 'destino_uf' => 'MS',
    'destino_nome' => 'Frigorífico Pantanal', 'cabecas' => 38, 'sexo' => 'macho', 'categoria' => 'adulto',
    'data_desejada' => now()->addDays(20)->format('Y-m-d'), 'embarque' => 'Curral da MS-080, km 32',
    'telefone_contato' => '(67) 99812-3456', 'observacao' => 'Embarque às 5h',
];

$ordemAguardando = fn (Cenario $c, string $chave) => app(OrdemFreteService::class)->solicitar($c->donaId, $c->fazendaDaDona, $chave, $pedidoDeFrete())['ordem_frete']->id;

$contratado = fn (string $chave, float $valor, string $chaveDoLance): Closure => function (Cenario $c) use ($chave, $valor, $chaveDoLance, $pedidoDeFrete): int {
    $motorista = Motorista::findOrFail($c->registro('frete_motorista'));
    $ordem = app(OrdemFreteService::class)->solicitar($c->donaId, $c->fazendaDaDona, $chave, $pedidoDeFrete())['ordem_frete'];
    $lance = app(PropostaFreteService::class)->darLance($motorista->usuario_id, $ordem->id, $valor, $chaveDoLance)['proposta'];

    return app(PropostaFreteService::class)->aceitarProposta($c->donaId, $ordem->id, $lance->id, '2026-12-20')['ordem_frete']->id;
};

$funcionario = fn (Cenario $c, float $salario, string $chave): int => app(FuncionarioService::class)->contratar(
    $c->donaId, $c->fazendaDaDona, 'Funcionário '.$chave, 'Peão', $salario, '2026-03-01', $chave,
)['funcionario']->id;

return [
    'registros' => [
        // Fazenda de terceiros, com dono, titular e KYC aprovado: a outra ponta das negociações. A dona também precisa de KYC aprovado.
        'neg_terceira' => function (Cenario $c) use ($aprovarKyc): int {
            $fazenda = Fazenda::create(['nome' => 'Fazenda Terceira do Elenco'])->id;
            $dono = app(AuthService::class)->registrar('Terceiro do Elenco', 'terceiro@elenco-rotas.test', null, 'senha-do-elenco');
            Papel::create(['usuario_id' => $dono->id, 'fazenda_id' => $fazenda, 'papel' => 'dono']);
            $aprovarKyc($fazenda);
            $aprovarKyc($c->fazendaDaDona);

            return $fazenda;
        },
        'neg_anuncio_da_terceira' => fn (Cenario $c): int => $anunciar($donoDe($c->registro('neg_terceira')), $c->registro('neg_terceira'), 4300.00, 1900.00, 'neg-anuncio-proposta'),
        'neg_aceitar' => fn (Cenario $c): int => $negociar($c, true, 3100.00, 'neg-aceitar', false),
        'neg_recusar' => fn (Cenario $c): int => $negociar($c, true, 3200.00, 'neg-recusar', false),
        'neg_cancelar' => fn (Cenario $c): int => $negociar($c, true, 3300.00, 'neg-cancelar', false),
        'neg_confirmar_vendedor' => fn (Cenario $c): int => $negociar($c, true, 3400.00, 'neg-conf-vendedor', true),
        'neg_confirmar_comprador' => fn (Cenario $c): int => $negociar($c, false, 3500.00, 'neg-conf-comprador', true),
        'gta_emitida' => fn (Cenario $c): int => app(GtaService::class)->registrar(
            $c->donaId, $c->fazendaDaDona, [$animal($c->fazendaDaDona, 2100.00)], 'Frigorífico do Elenco', 1, 8400.00, '2026-09-30 10:00:00', 'gta-concluir',
        )['gta']->id,
        // Pacote 5: cada rota da separação e da GTA com o registro no estado que ela pede; os animais têm custos diferentes (R3).
        'animal_da_separacao_para_gta' => fn (Cenario $c): int => (int) SeparacaoVenda::findOrFail($c->registro('separacao_para_gta'))->animal_ids[0],
        'animal_da_separacao_a_concluir' => fn (Cenario $c): int => (int) SeparacaoVenda::findOrFail($c->registro('separacao_a_concluir'))->animal_ids[0],
        'gta_a_cancelar' => fn (Cenario $c): int => app(GtaService::class)->registrar(
            $c->donaId, $c->fazendaDaDona, [$animal($c->fazendaDaDona, 2310.00)], 'Frigorífico a Cancelar', 1, 7300.00, '2026-09-30 00:00:00', 'gta-cancelar',
        )['gta']->id,
        'gta_a_desfazer_conclusao' => function (Cenario $c) use ($animal): int {
            $gta = app(GtaService::class)->registrar(
                $c->donaId, $c->fazendaDaDona, [$animal($c->fazendaDaDona, 2420.00)], 'Frigorífico a Desfazer', 1, 7400.00, '2026-09-30 00:00:00', 'gta-desfazer-conclusao',
            )['gta'];
            app(GtaService::class)->concluir($c->donaId, $gta->id, '2026-10-01');

            return $gta->id;
        },
        'gta_cancelada' => function (Cenario $c) use ($animal): int {
            $gta = app(GtaService::class)->registrar(
                $c->donaId, $c->fazendaDaDona, [$animal($c->fazendaDaDona, 2530.00)], 'Frigorífico Cancelado', 1, 7500.00, '2026-09-30 00:00:00', 'gta-cancelada',
            )['gta'];
            app(GtaService::class)->cancelar($c->donaId, $gta->id, 'Cancelada no elenco', 'gta-cancelada-cancelar');

            return $gta->id;
        },
        'separacao_a_concluir' => fn (Cenario $c): int => app(SeparacaoVendaService::class)->registrar(
            $c->donaId, $c->fazendaDaDona, [$animal($c->fazendaDaDona, 2640.00), $animal($c->fazendaDaDona, 2751.00)], 15100.00, '2026-09-29 00:00:00', 'sep-concluir',
        )['separacao']->id,
        'separacao_a_cancelar' => fn (Cenario $c): int => app(SeparacaoVendaService::class)->registrar(
            $c->donaId, $c->fazendaDaDona, [$animal($c->fazendaDaDona, 2862.00)], 6900.00, '2026-09-29 00:00:00', 'sep-cancelar',
        )['separacao']->id,
        'separacao_cancelada' => function (Cenario $c) use ($animal): int {
            $s = app(SeparacaoVendaService::class)->registrar(
                $c->donaId, $c->fazendaDaDona, [$animal($c->fazendaDaDona, 2973.00)], 7100.00, '2026-09-29 00:00:00', 'sep-cancelada',
            )['separacao'];
            app(SeparacaoVendaService::class)->cancelar($c->donaId, $s->id, 'Cancelada no elenco', 'sep-cancelada-cancelar');

            return $s->id;
        },
        'separacao_para_gta' => fn (Cenario $c): int => app(SeparacaoVendaService::class)->registrar(
            $c->donaId, $c->fazendaDaDona, [$animal($c->fazendaDaDona, 3084.00)], 7200.00, '2026-09-29 00:00:00', 'sep-para-gta',
        )['separacao']->id,
        // O motorista aprovado e a comissão de frete que a plataforma exige.
        'frete_motorista' => function (Cenario $c): int {
            $admin = Usuario::create(['nome' => 'Administrador do Elenco', 'eh_administrador' => true]);
            app(ConfiguracaoPlataformaService::class)->definirComissaoFrete($admin->id, 10.0);
            $usuario = Usuario::create(['nome' => 'Motorista do Elenco', 'email' => 'motorista@elenco-rotas.test']);
            $usuario->forceFill(['email_confirmado_em' => now()])->save();
            $motorista = app(MotoristaService::class)->cadastrar($usuario->id, [
                'documento' => '52998224725', 'cnh' => '12345678901', 'placa' => 'ABC1D23', 'telefone' => '67991234567', 'cidade' => 'Campo Grande', 'uf' => 'MS',
            ]);

            return app(MotoristaService::class)->aprovar($motorista->id)->id;
        },
        'frete_cancelar' => fn (Cenario $c): int => $ordemAguardando($c, 'frete-cancelar'),
        'frete_com_proposta' => function (Cenario $c) use ($ordemAguardando): int {
            $motorista = Motorista::findOrFail($c->registro('frete_motorista'));
            $ordem = $ordemAguardando($c, 'frete-aceitar-proposta');
            app(PropostaFreteService::class)->darLance($motorista->usuario_id, $ordem, 870.00, 'lance-elenco-1');

            return $ordem;
        },
        // A proposta de uma ordem (o id da proposta, para ir no corpo do aceitar de outra ordem).
        'frete_proposta' => function (Cenario $c) use ($ordemAguardando): int {
            $motorista = Motorista::findOrFail($c->registro('frete_motorista'));
            $ordem = $ordemAguardando($c, 'frete-proposta-no-corpo');
            app(PropostaFreteService::class)->darLance($motorista->usuario_id, $ordem, 840.00, 'lance-elenco-2');

            return (int) PropostaFrete::where('ordem_frete_id', $ordem)->value('id');
        },
        // Um pedido contratado pelo lance: o `$lance` de cada tipo tem chave e valor próprios (R3).
        'frete_aceita' => $contratado('frete-concluir', 910.00, 'lance-elenco-3'),
        'frete_a_desfazer' => $contratado('frete-desfazer', 925.00, 'lance-elenco-4'),
        'arr_fornecedor' => fn (Cenario $c): int => Fornecedor::create(['nome' => 'Dono da Terra do Elenco', 'fazenda_dona_id' => $c->fazendaDaDona])->id,
        'arrendamento' => fn (Cenario $c): int => app(ArrendamentoService::class)->registrar(
            $c->donaId, $c->fazendaDaDona, $c->registro('arr_fornecedor'), 2400.00, 'mensal', '2026-01-01', '2026-06-01', 'arr-parcela',
        )['arrendamento']->id,
        // O contrato de 11 parcelas de R$ 1.730,00 que a rota de encerrar encerra em 10/02/2026.
        'arr_encerrar' => fn (Cenario $c): int => app(ArrendamentoService::class)->registrar(
            $c->donaId, $c->fazendaDaDona, $c->registro('arr_fornecedor'), 1730.00, 'mensal', '2026-01-01', '2026-12-01', 'arr-encerrar-registro',
        )['arrendamento']->id,
        'func_desligar' => fn (Cenario $c): int => $funcionario($c, 2300.00, 'func-desligar'),
        'func_rescisao' => function (Cenario $c) use ($funcionario): int {
            $id = $funcionario($c, 2400.00, 'func-rescisao');
            app(FuncionarioService::class)->desligar($c->donaId, $id, '2026-08-15');

            return $id;
        },
        'func_da_folha' => fn (Cenario $c): int => $funcionario($c, 2500.00, 'func-folha'),
    ],
    'linhas' => [
        [
            'metodo' => 'POST', 'caminho' => 'api/anuncios', 'ids_no_corpo' => ['animal_ids.0' => 'animal'], 'fazenda' => 'corpo', 'tipo' => null, 'registro_no_corpo' => true, 'pendente' => null, 'acesso' => 'operar',
            'pedido' => function (Cenario $c) use ($animal, $aprovarKyc): array {
                $aprovarKyc($c->fazendaDaDona);
                // A pessoa de fora também tem KYC aprovado: a recusa do passo 2 tem de vir do animal da dona, não da falta de KYC dela.
                $aprovarKyc($c->fazendaDoForasteiro);

                return [
                    'preco_total' => 5200.00,
                    'animal_ids' => [$animal($c->fazendaDaDona, 2600.00)],
                    'chave_idempotencia' => $c->chave('anuncio'),
                ];
            },
        ],
        [
            'metodo' => 'POST', 'caminho' => 'api/negociacoes', 'ids_no_corpo' => [], 'fazenda' => 'corpo', 'tipo' => null, 'registro_no_corpo' => true, 'pendente' => null, 'acesso' => 'operar',
            'pedido' => fn (Cenario $c): array => [
                'anuncio_id' => $c->registro('neg_anuncio_da_terceira'),
                'fazenda_compradora_id' => $c->fazendaDaDona,
                'preco_proposto' => 4100.00,
                'chave_idempotencia' => $c->chave('negociacao'),
            ],
        ],
        ['metodo' => 'POST', 'caminho' => 'api/negociacoes/{negociacao}/aceitar', 'fazenda' => 'corpo', 'tipo' => 'neg_aceitar', 'pendente' => null, 'acesso' => 'operar', 'pedido' => fn (Cenario $c): array => []],
        ['metodo' => 'POST', 'caminho' => 'api/negociacoes/{negociacao}/recusar', 'fazenda' => 'corpo', 'tipo' => 'neg_recusar', 'pendente' => null, 'acesso' => 'operar', 'pedido' => fn (Cenario $c): array => []],
        ['metodo' => 'POST', 'caminho' => 'api/negociacoes/{negociacao}/cancelar', 'fazenda' => 'corpo', 'tipo' => 'neg_cancelar', 'pendente' => null, 'acesso' => 'operar', 'pedido' => fn (Cenario $c): array => ['motivo' => 'Desistência do elenco']],
        ['metodo' => 'POST', 'caminho' => 'api/negociacoes/{negociacao}/confirmar-vendedor', 'fazenda' => 'corpo', 'tipo' => 'neg_confirmar_vendedor', 'pendente' => null, 'acesso' => 'operar', 'pedido' => fn (Cenario $c): array => []],
        ['metodo' => 'POST', 'caminho' => 'api/negociacoes/{negociacao}/confirmar-comprador', 'fazenda' => 'corpo', 'tipo' => 'neg_confirmar_comprador', 'pendente' => null, 'acesso' => 'operar', 'pedido' => fn (Cenario $c): array => []],
        [
            'metodo' => 'POST', 'caminho' => 'api/gtas', 'fazenda' => 'corpo', 'tipo' => null, 'registro_no_corpo' => true, 'pendente' => null, 'acesso' => 'operar',
            'ids_no_corpo' => [
                'animal_ids.0' => 'animal',
                'separacao_venda_id' => ['tipo' => 'separacao_para_gta', 'pedido' => fn (Cenario $c): array => [
                    'animal_ids' => [$c->registro('animal_da_separacao_para_gta')], 'destino' => 'João Pereira', 'valor_bruto' => 7150.00,
                    'data_emissao' => '2026-09-30', 'separacao_venda_id' => $c->registro('separacao_para_gta'), 'chave_idempotencia' => $c->chave('gta-da-separacao'),
                ]],
            ],
            'pedido' => fn (Cenario $c): array => [
                'animal_ids' => [$animal($c->fazendaDaDona, 2200.00)],
                'destino' => 'Frigorífico São Marcos',
                'valor_bruto' => 9100.00,
                'data_emissao' => '2026-09-30 10:00:00',
                'chave_idempotencia' => $c->chave('gta'),
            ],
        ],
        ['metodo' => 'POST', 'caminho' => 'api/gtas/{gta}/concluir', 'fazenda' => 'corpo', 'tipo' => 'gta_emitida', 'pendente' => null, 'acesso' => 'operar', 'pedido' => fn (Cenario $c): array => []],
        ['metodo' => 'POST', 'caminho' => 'api/gtas/{gta}/cancelar', 'fazenda' => 'corpo', 'tipo' => 'gta_a_cancelar', 'pendente' => null, 'acesso' => 'operar', 'pedido' => fn (Cenario $c): array => ['motivo' => 'Emitida em duplicidade', 'chave_idempotencia' => $c->chave('gta-cancelar')]],
        ['metodo' => 'POST', 'caminho' => 'api/gtas/{gta}/desfazer-conclusao', 'fazenda' => 'corpo', 'tipo' => 'gta_a_desfazer_conclusao', 'pendente' => null, 'acesso' => 'operar', 'pedido' => fn (Cenario $c): array => ['chave_idempotencia' => $c->chave('gta-desfazer-conclusao')]],
        ['metodo' => 'POST', 'caminho' => 'api/gtas/{gta}/desfazer-cancelamento', 'fazenda' => 'corpo', 'tipo' => 'gta_cancelada', 'pendente' => null, 'acesso' => 'operar', 'pedido' => fn (Cenario $c): array => ['chave_idempotencia' => $c->chave('gta-desfazer-cancelamento')]],
        [
            'metodo' => 'POST', 'caminho' => 'api/separacoes-venda', 'ids_no_corpo' => ['animal_ids.0' => 'animal'], 'fazenda' => 'corpo', 'tipo' => null, 'registro_no_corpo' => true, 'pendente' => null, 'acesso' => 'operar',
            'pedido' => fn (Cenario $c): array => [
                'animal_ids' => [$animal($c->fazendaDaDona, 3306.00)], 'valor_total' => 7700.00, 'data' => '2026-09-29', 'comprador' => 'Maria Souza', 'chave_idempotencia' => $c->chave('separacao'),
            ],
        ],
        ['metodo' => 'POST', 'caminho' => 'api/separacoes-venda/{separacao}/concluir', 'ids_no_corpo' => ['animal_ids.0' => 'animal_da_separacao_a_concluir'], 'fazenda' => 'corpo', 'tipo' => 'separacao_a_concluir', 'pendente' => null, 'acesso' => 'operar', 'pedido' => fn (Cenario $c): array => [
            'data' => '2026-10-01', 'animal_ids' => [(int) SeparacaoVenda::findOrFail($c->registro('separacao_a_concluir'))->animal_ids[0]], 'valor_final' => 7050.50, 'chave_idempotencia' => $c->chave('separacao-concluir'),
        ]],
        ['metodo' => 'POST', 'caminho' => 'api/separacoes-venda/{separacao}/cancelar', 'fazenda' => 'corpo', 'tipo' => 'separacao_a_cancelar', 'pendente' => null, 'acesso' => 'operar', 'pedido' => fn (Cenario $c): array => ['motivo' => 'O comprador desistiu', 'chave_idempotencia' => $c->chave('separacao-cancelar')]],
        ['metodo' => 'POST', 'caminho' => 'api/separacoes-venda/{separacao}/desfazer-cancelamento', 'fazenda' => 'corpo', 'tipo' => 'separacao_cancelada', 'pendente' => null, 'acesso' => 'operar', 'pedido' => fn (Cenario $c): array => ['chave_idempotencia' => $c->chave('separacao-desfazer-cancelamento')]],
        ['metodo' => 'POST', 'caminho' => 'api/ordens-frete', 'fazenda' => 'corpo', 'tipo' => null, 'registro_no_corpo' => false, 'pendente' => null, 'acesso' => 'operar', 'pedido' => fn (Cenario $c): array => $pedidoDeFrete(['chave_idempotencia' => $c->chave('frete'), 'cabecas' => 41, 'embarque' => 'Retiro do Cedro, porteira azul'])],
        [
            'metodo' => 'POST', 'caminho' => 'api/ordens-frete/{ordemFrete}/aceitar-proposta', 'ids_no_corpo' => ['proposta_id' => 'frete_proposta'], 'fazenda' => 'corpo', 'tipo' => 'frete_com_proposta', 'pendente' => null, 'acesso' => 'operar',
            'pedido' => fn (Cenario $c): array => [
                'proposta_id' => PropostaFrete::where('ordem_frete_id', $c->registro('frete_com_proposta'))->value('id'),
                'vencimento' => '2026-12-30',
            ],
        ],
        ['metodo' => 'POST', 'caminho' => 'api/ordens-frete/{ordemFrete}/cancelar', 'fazenda' => 'corpo', 'tipo' => 'frete_cancelar', 'pendente' => null, 'acesso' => 'operar', 'pedido' => fn (Cenario $c): array => []],
        ['metodo' => 'POST', 'caminho' => 'api/ordens-frete/{ordemFrete}/concluir', 'fazenda' => 'corpo', 'tipo' => 'frete_aceita', 'pendente' => null, 'acesso' => 'operar', 'pedido' => fn (Cenario $c): array => ['data' => HojeDaFazenda::de($c->fazendaDaDona)->data()]],
        // FM2 = A: desfazer a contratação do frete (tipo `frete_contratacao`).
        ['metodo' => 'POST', 'caminho' => 'api/ordens-frete/{ordemFrete}/desfazer-contratacao', 'fazenda' => 'corpo', 'tipo' => 'frete_a_desfazer', 'pendente' => null, 'acesso' => 'operar', 'pedido' => fn (Cenario $c): array => ['motivo' => 'O caminhão quebrou', 'chave_idempotencia' => $c->chave('frete-desfazer')]],
        [
            'metodo' => 'POST', 'caminho' => 'api/arrendamentos', 'ids_no_corpo' => ['fornecedor_id' => 'arr_fornecedor'], 'fazenda' => 'corpo', 'tipo' => null, 'registro_no_corpo' => true, 'pendente' => null, 'acesso' => 'operar',
            'pedido' => fn (Cenario $c): array => [
                'fornecedor_id' => $c->registro('arr_fornecedor'),
                'valor_parcela' => 3000.00,
                'periodicidade' => 'mensal',
                'data_inicio' => '2026-02-01',
                'data_fim' => '2026-08-01',
                'chave_idempotencia' => $c->chave('arrendamento'),
            ],
        ],
        [
            'metodo' => 'POST', 'caminho' => 'api/arrendamentos/{arrendamento}/encerrar', 'fazenda' => 'corpo', 'tipo' => 'arr_encerrar', 'pendente' => null, 'acesso' => 'operar',
            'pedido' => fn (Cenario $c): array => [
                'data' => '2026-02-10',
                'como_terminou' => 'retomada',
                'observacao' => 'O dono pediu a terra de volta',
                'chave_idempotencia' => $c->chave('arrendamento-encerrar'),
            ],
        ],
        [
            'metodo' => 'POST', 'caminho' => 'api/funcionarios', 'fazenda' => 'corpo', 'tipo' => null, 'registro_no_corpo' => false, 'pendente' => null, 'acesso' => 'operar',
            'pedido' => fn (Cenario $c): array => [
                'nome' => 'Funcionário Contratado',
                'cargo' => 'Vaqueiro',
                'salario' => 2650.00,
                'data_contratacao' => '2026-04-01',
                'chave_idempotencia' => $c->chave('funcionario'),
            ],
        ],
        ['metodo' => 'POST', 'caminho' => 'api/funcionarios/{funcionario}/desligar', 'fazenda' => 'corpo', 'tipo' => 'func_desligar', 'pendente' => null, 'acesso' => 'operar', 'pedido' => fn (Cenario $c): array => ['data_desligamento' => '2026-08-20']],
        [
            'metodo' => 'POST', 'caminho' => 'api/funcionarios/{funcionario}/acerto-rescisao', 'fazenda' => 'corpo', 'tipo' => 'func_rescisao', 'pendente' => null, 'acesso' => 'operar',
            'pedido' => fn (Cenario $c): array => [
                'itens' => [['nome' => 'Saldo de salário', 'valor' => 1180.00, 'vencimento' => '2026-09-05'], ['nome' => 'Férias proporcionais', 'valor' => 770.00, 'vencimento' => '2026-09-05']],
                'chave_idempotencia' => $c->chave('rescisao'),
            ],
        ],
        [
            'metodo' => 'POST', 'caminho' => 'api/folha-pagamento/gerar-mes', 'fazenda' => 'corpo', 'tipo' => null, 'registro_no_corpo' => false, 'pendente' => null, 'acesso' => 'operar',
            'pedido' => function (Cenario $c): array {
                $c->registro('func_da_folha');

                return ['mes_referencia' => '2026-09'];
            },
        ],
    ],
];
