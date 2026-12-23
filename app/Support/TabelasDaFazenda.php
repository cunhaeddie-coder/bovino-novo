<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * O que conta como registro da fazenda para apagá-la (DA15, item 5). "Vazia" é nenhuma linha em nenhuma tabela de `REGISTROS`
 * (tabela => as colunas de fazenda que ligam a linha à fazenda) e nenhum outro papel ativo.
 *
 * A regra de classificação (arquiteto, 11/12/2026):
 *  - conta todo registro da operação: o que a pessoa registrou sobre o rebanho, o dinheiro, o campo, o estoque, as pessoas e os
 *    negócios, inclusive o anúncio, a negociação e o frete;
 *  - não contam a equipe, os eventos, a configuração e o perfil da própria fazenda (com o histórico deles) e a conversa com a agência;
 *  - na dúvida, conta: recusar um apagar se resolve, e apagar uma fazenda com registros some com eles da tela.
 *
 * O `TabelasDaFazendaTest` lê o esquema e falha se uma tabela com coluna de fazenda (`fazenda_id`, `fazenda_*_id` ou
 * `*_fazenda_id`) não estiver em nenhuma das duas listas: a tabela nova decide aqui, ao nascer.
 */
final class TabelasDaFazenda
{
    /** @var array<string, list<string>> tabela => colunas de fazenda que contam como registro */
    public const REGISTROS = [
        'acertos_rescisao' => ['fazenda_id'],
        'animais' => ['fazenda_id'],
        'animal_cadastro_historico' => ['fazenda_id'],
        'anuncios' => ['fazenda_id'],
        'arrendamentos' => ['fazenda_id'],
        'compras' => ['fazenda_id'],
        'compras_insumo' => ['fazenda_id'],
        'compras_insumo_desfeitas' => ['fazenda_id'],
        'conversoes_insumo' => ['fazenda_id'],
        'desfazeres' => ['fazenda_id'],
        'encerramentos_arrendamento' => ['fazenda_id'],
        'desmamas' => ['fazenda_id'],
        'confirmacoes_prenhez' => ['fazenda_id'],
        'consumos_insumo' => ['fazenda_id'],
        'entradas_patrimonio_inicial' => ['fazenda_id'],
        'envios_campo' => ['fazenda_id'],
        'etapas_protocolo' => ['fazenda_id'],
        'eventos_saude' => ['fazenda_id'],
        'folhas_pagamento' => ['fazenda_id'],
        'fornecedores' => ['fazenda_id', 'fazenda_dona_id'],
        'funcionarios' => ['fazenda_id'],
        'gtas' => ['fazenda_id'],
        'incendios' => ['fazenda_id'],
        'informacoes_de_idade' => ['fazenda_id'],
        'insumos' => ['fazenda_id'],
        'itens_acerto_rescisao' => ['fazenda_id'],
        'lote_historico' => ['fazenda_id'],
        'lote_operacoes' => ['fazenda_id'],
        'lotes' => ['fazenda_id'],
        'marcacoes_cio' => ['fazenda_id'],
        'mortes' => ['fazenda_id'],
        'motoristas' => ['fazenda_id'],
        'movimentos_pastagem' => ['fazenda_id'],
        'nascimentos' => ['fazenda_id'],
        'negociacoes' => ['fazenda_compradora_id', 'cancelada_por_fazenda_id'],
        'obrigacoes_financeiras' => ['fazenda_id'],
        'ordens_frete' => ['fazenda_id'],
        'parcelas_arrendamento' => ['fazenda_id'],
        'pesagens' => ['fazenda_id'],
        'piquete_historico' => ['fazenda_id'],
        'piquetes' => ['fazenda_id'],
        'producoes_leiteiras' => ['fazenda_id'],
        'protocolos_reprodutivos' => ['fazenda_id'],
        'reclassificacoes_categoria' => ['fazenda_id'],
        'reclassificacoes_finalidade' => ['fazenda_id'],
        'separacoes_venda' => ['fazenda_id'],
        'sessoes_pesagem' => ['fazenda_id'],
        'tipos_pastagem' => ['fazenda_id'],
        'transferencias_fazenda' => ['fazenda_origem_id', 'fazenda_destino_id'],
        'trocas_animais' => ['fazenda_id'],
        'trocas_piquete' => ['fazenda_id'],
        'vendas' => ['fazenda_id'],
        'voltas_ao_rebanho' => ['fazenda_id'],
    ];

    /** @var array<string, string> tabela => o motivo de não contar como registro */
    public const NAO_CONTAM = [
        'papeis' => 'a equipe: o outro papel ativo tem a frase própria do apagar',
        'convites' => 'a equipe: os convites pendentes se cancelam ao apagar, cada um com o seu evento',
        'eventos_dominio' => 'todo fato tem tabela própria; os eventos da fazenda e da equipe não são registro',
        'fazendas' => 'a própria fazenda, que ganha a data de apagada',
        'configuracoes_fazenda' => 'ajuste da própria fazenda, não é registro da operação',
        'valores_desmama_raca' => 'ajuste da própria fazenda (o valor de desmama por raça), não é registro da operação',
        'configuracao_fazenda_historico' => 'o histórico do ajuste da própria fazenda, não é registro da operação',
        'conversas_suporte' => 'conversa com a agência; fica guardada, e pedir ajuda não pode impedir de apagar',
        'sugestoes' => 'conversa com a agência; fica guardada, e pedir ajuda não pode impedir de apagar',
        'notificacoes' => 'o aviso é da pessoa, não é registro da fazenda',
        'responsavel_fiscal' => 'nasce junto da primeira taxa da venda, que é ajuste da própria fazenda, não é registro da operação',
        'taxas_da_venda' => 'o histórico do ajuste da própria fazenda (a taxa da venda), não é registro da operação',
    ];

    /** A fazenda tem alguma linha em alguma tabela de registros (consulta por tabela, parando na primeira). */
    public static function temRegistro(int $fazendaId): bool
    {
        foreach (self::REGISTROS as $tabela => $colunas) {
            $consulta = DB::table($tabela)->where(function ($condicao) use ($colunas, $fazendaId) {
                foreach ($colunas as $coluna) {
                    $condicao->orWhere($coluna, $fazendaId);
                }
            });
            if ($consulta->exists()) {
                return true;
            }
        }

        return false;
    }
}
