<?php

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Insumo;
use App\Models\Lote;
use App\Services\CompraInsumoService;
use App\Services\CompraService;
use App\Services\GtaService;
use App\Services\PesagemService;
use App\Services\PiqueteService;
use App\Services\SeparacaoVendaService;
use App\Services\VendaService;
use Tests\Feature\Acesso\Cenario;

/*
 * Linhas das rotas que só leem (GET), e os construtores dos registros que elas pedem.
 *
 * Formato de cada linha (o mesmo nos quatro arquivos de grupo, em `Rotas/`):
 *   'metodo'   => 'GET' | 'POST' | 'PUT' | 'DELETE'
 *   'caminho'  => como no route:list ('api/vendas/{venda}'); cada {x} troca pelo id do registro do 'tipo'
 *   'fazenda'  => onde vai o fazenda_id: 'query' (na consulta) ou 'corpo' (no corpo do pedido)
 *   'tipo'     => null, um tipo ('venda') ou a lista de tipos, um por {x}, na ordem; cada tipo vem de 'registros'
 *   'pedido'   => fn (Cenario $c): array, SEM o fazenda_id: a consulta ou o corpo. Rota que grava leva pedido
 *                 válido e diferente de todas as outras (R3), com a chave de `$c->chave()`
 *   'acesso'   => 'operar' (dono e gerente passam) | 'dono' (só o dono; o gerente recebe a recusa igual). Obrigatório em toda linha
 *   'ids_no_corpo' => (DA23) cada id de registro do corpo ou da consulta, que a `RegistroNoCorpoTest` troca pelo de outra fazenda e pelo que não
 *                 existe. Chave: o caminho no pedido ('animal_ids.0', 'selecao.lote_id'); valor: o tipo do registro (de 'registros'),
 *                 ou ['tipo' => ..., 'pedido' => fn (Cenario $c): array] quando o pedido base não manda o campo (o opcional): o 'pedido'
 *                 é o pedido completo que o usa, válido, SEM o fazenda_id. Toda chave `*_id` ou `*_ids` do pedido base está aqui ou em
 *                 `PUBLICOS_NO_CORPO` do `TodasAsRotasTest`; linha com 'registro_no_corpo' => true declara ao menos um.
 *   'pendente' => null, ou SÓ o código do achado de vazamento (DOP3). A linha pendente é pulada; a descrição
 *                 fica no arquivo privado, nunca aqui nem no registro público.
 *
 * 'registros': tipo => fn (Cenario $c): int, que cria o registro na fazenda da dona e devolve o id.
 */

$linha = fn (string $caminho, ?string $tipo = null, array $ids = []): array => [
    'ids_no_corpo' => $ids,
    'metodo' => 'GET',
    'caminho' => $caminho,
    'fazenda' => 'query',
    'tipo' => $tipo,
    'pedido' => fn (Cenario $c): array => [],
    'pendente' => null,
    'acesso' => 'operar',
];

return [
    'registros' => [
        // O titular da fazenda da dona (o do cadastro dela).
        'titular' => fn (Cenario $c): int => (int) Fazenda::findOrFail($c->fazendaDaDona)->titular_id,
        'fornecedor' => fn (Cenario $c): int => Fornecedor::create(['nome' => 'Fazenda Marília', 'fazenda_dona_id' => $c->fazendaDaDona])->id,
        // A compra de animais nasce com dois animais de valores diferentes (R3); o 'animal' é o primeiro.
        'compra' => fn (Cenario $c): int => app(CompraService::class)->registrar(
            $c->donaId, $c->fazendaDaDona, $c->registro('fornecedor'), [5000.00, 7500.00], '2026-09-15', 'elenco-compra',
        )['compra']->id,
        'animal' => function (Cenario $c): int {
            $c->registro('compra');

            return (int) Animal::where('fazenda_id', $c->fazendaDaDona)->orderBy('id')->value('id');
        },
        'gta_para_ler' => fn (Cenario $c): int => app(GtaService::class)->registrar(
            $c->donaId, $c->fazendaDaDona, [Animal::create(['fazenda_id' => $c->fazendaDaDona, 'lote_id' => null, 'custo_aquisicao' => 1850.00, 'status' => 'ativo'])->id], 'Frigorífico da Leitura', 1, 6100.00, '2026-09-30 00:00:00', 'gta-para-ler',
        )['gta']->id,
        'separacao_para_ler' => fn (Cenario $c): int => app(SeparacaoVendaService::class)->registrar(
            $c->donaId, $c->fazendaDaDona, [Animal::create(['fazenda_id' => $c->fazendaDaDona, 'lote_id' => null, 'custo_aquisicao' => 1960.00, 'status' => 'ativo'])->id], 6200.00, '2026-09-29 00:00:00', 'sep-para-ler',
        )['separacao']->id,
        'venda' => function (Cenario $c): int {
            $animal = Animal::create(['fazenda_id' => $c->fazendaDaDona, 'lote_id' => null, 'custo_aquisicao' => 900.00, 'status' => 'ativo'])->id;

            return app(VendaService::class)->registrar($c->donaId, $c->fazendaDaDona, [$animal], 1750.00, '2026-09-20 10:00:00', 'elenco-venda')['venda']->id;
        },
        'lote' => fn (Cenario $c): int => Lote::create(['fazenda_id' => $c->fazendaDaDona, 'nome' => 'Lote do elenco'])->id,
        'insumo' => function (Cenario $c): int {
            app(CompraInsumoService::class)->registrar($c->donaId, $c->fazendaDaDona, $c->registro('fornecedor'), [
                ['insumo_novo' => ['nome' => 'Sal mineral do elenco', 'unidade' => 'saco'], 'quantidade' => 30, 'valor_unitario' => 41.50],
            ], '2026-09-10', 'elenco-insumo');

            return (int) Insumo::where('fazenda_id', $c->fazendaDaDona)->value('id');
        },
        // E4-A4.07: uma sessão de pesagem de um animal da dona (peso de valor próprio).
        'sessao_pesagem' => fn (Cenario $c): int => app(PesagemService::class)->registrarSessao($c->donaId, $c->fazendaDaDona, [
            'modo' => 'curral', 'lote_id' => null, 'data' => '2026-09-16', 'chave_idempotencia' => 'elenco-leitura-pesagem',
            'pesagens' => [['animal_id' => $c->registro('animal'), 'peso' => 391.25]],
        ])['sessao']->id,
        'piquete' => fn (Cenario $c): int => (int) app(PiqueteService::class)->criar(
            $c->donaId, $c->fazendaDaDona, ['nome' => 'Piquete do elenco'], 'elenco-piquete',
        )['piquete']['id'],
    ],
    'linhas' => [
        $linha('api/animais', null, [
            'lote_id' => ['tipo' => 'lote', 'pedido' => fn (Cenario $c): array => ['lote_id' => $c->registro('lote')]],
            'piquete_id' => ['tipo' => 'piquete', 'pedido' => fn (Cenario $c): array => ['piquete_id' => $c->registro('piquete')]],
        ]),
        $linha('api/anuncios'),
        // TIT1: o titular é do dono; não leva `fazenda_id`, e o que vai na consulta é ignorado.
        ['acesso' => 'dono'] + $linha('api/titulares/{titular}', 'titular'),
        // CA1: a Carteira é do dono. Sem `titular_id` na consulta, o titular é o da fazenda.
        ['acesso' => 'dono'] + $linha('api/carteira'),
        ['acesso' => 'dono'] + $linha('api/carteira/contas/{conta}', 'car_conta'),
        $linha('api/arrendamentos'),
        // PA11: a prévia só lê; o pedido é válido e de valores próprios (R$ 1.875,40 por mês).
        ['pedido' => fn (Cenario $c): array => [
            'periodicidade' => 'mensal', 'valor_parcela' => 1875.40, 'inicio' => '2026-03-01', 'fim' => '2026-11-30', 'parcelas_antes' => 1,
        ]] + $linha('api/arrendamentos/previa'),
        $linha('api/compras'),
        $linha('api/compras-insumo'),
        $linha('api/configuracoes'),
        $linha('api/configuracoes/historico'),
        $linha('api/confirmacoes-prenhez'),
        $linha('api/eventos-saude'),
        $linha('api/formas-pagamento'),
        $linha('api/fornecedores'),
        $linha('api/funcionarios'),
        $linha('api/gtas'),
        $linha('api/separacoes-venda'),
        $linha('api/incendios'),
        $linha('api/insumos'),
        $linha('api/inteligencia-mercado/cotacoes'),
        $linha('api/lotes'),
        $linha('api/marcacoes-cio'),
        $linha('api/negociacoes'),
        $linha('api/ordens-frete'),
        $linha('api/ordens-frete/{ordemFrete}', 'frete_aceita'),
        $linha('api/pagos-e-recebidos'),
        $linha('api/painel'),
        $linha('api/pastagem/avisos'),
        $linha('api/pastagem/movimentos', null, [
            'piquete_id' => ['tipo' => 'piquete', 'pedido' => fn (Cenario $c): array => ['piquete_id' => $c->registro('piquete')]],
            'lote_id' => ['tipo' => 'lote', 'pedido' => fn (Cenario $c): array => ['lote_id' => $c->registro('lote')]],
            'animal_id' => ['tipo' => 'animal', 'pedido' => fn (Cenario $c): array => ['animal_id' => $c->registro('animal')]],
        ]),
        $linha('api/patrimonio-inicial'),
        $linha('api/pesagens'),
        $linha('api/pesagens/animais'),
        $linha('api/piquetes'),
        $linha('api/producoes-leiteiras'),
        $linha('api/protocolos-reprodutivos'),
        $linha('api/fiscal/taxa-da-venda'),
        $linha('api/vendas'),
        $linha('api/animais/{animal}', 'animal'),
        $linha('api/arrendamentos/{arrendamento}', 'arrendamento'),
        $linha('api/compras/{compra}', 'compra'),
        $linha('api/insumos/{insumo}', 'insumo'),
        $linha('api/lotes/{lote}', 'lote'),
        $linha('api/pesagens/{sessao}', 'sessao_pesagem'),
        $linha('api/piquetes/{piquete}', 'piquete'),
        $linha('api/vendas/{venda}', 'venda'),
        $linha('api/gtas/{gta}', 'gta_para_ler'),
        $linha('api/separacoes-venda/{separacao}', 'separacao_para_ler'),
    ],
];
