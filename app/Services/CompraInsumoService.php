<?php

namespace App\Services;

use App\Models\CompraInsumo;
use App\Models\CompraInsumoItem;
use App\Models\FormaPagamento;
use App\Models\Insumo;
use App\Models\ObrigacaoFinanceira;
use App\Models\Papel;
use App\Services\Concerns\ConfereFornecedorDaGravacao;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\DiaDoNegocio;
use App\Support\Fiscal\ImpostoNaCompra;
use App\Support\HojeDaFazenda;
use App\Support\UnidadeDoInsumo;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * O núcleo do Vertical 3 (Compra de Insumo), nascido de
 * VERTICAL-COMPRA-INSUMO.md, traduzindo SCHEMA-CONTRATO-COMPRA-INSUMO.md
 * pra código real. Reaproveita o mesmo mecanismo genérico já provado (núcleo
 * atômico, idempotência, isolamento, outbox) — a diferença estrutural real
 * é que um item de Compra de Insumo pode referenciar um Insumo que já
 * existe (reposição) ou criar um novo, nunca por casamento automático de
 * nome (VERTICAL-COMPRA-INSUMO.md §8.1).
 */
class CompraInsumoService
{
    use ConfereFornecedorDaGravacao;
    use RegistraEventoDominio;

    public function buscar(int $usuarioId, int $compraInsumoId): ?CompraInsumo
    {
        $compra = CompraInsumo::find($compraInsumoId);
        if (! $compra) {
            return null;
        }

        if (! app(Acesso::class)->temPapel($usuarioId, $compra->fazenda_id, Papel::QUEM_OPERA)) {
            return null;
        }

        return $compra;
    }

    /**
     * @param  array<int, array{insumo_id?: int, insumo_novo?: array{nome: string}, quantidade: float, valor_unitario: float}>  $itens
     *                                                                                                                                  cada entrada referencia um Insumo já existente (insumo_id) OU declara um novo (insumo_novo) — nunca os dois, nunca nenhum
     *                                                                                                                                  (VERTICAL-COMPRA-INSUMO.md §8.1: sempre resolvido no momento do registro, nunca casamento automático de nome).
     *
     * `$impostoPago` e `$vencimentoImposto` (IM3, DQ11): o imposto entra no custo do estoque, repartido pelo valor de cada item,
     * e vira uma parcela própria a pagar.
     */
    public function registrar(int $usuarioId, int $fazendaId, int $fornecedorId, array $itens, string $dataCompra, string $chaveIdempotencia, ?float $impostoPago = null, ?string $vencimentoImposto = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        // GATE-DECISAO-DOMINIO-COMPRA.md — chave vazia recusada, mesma regra
        // geral de Compra (Animal e Insumo).
        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = CompraInsumo::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
            return ['reenvio_detectado' => true, 'compra' => $existente];
        }

        // INV-008 (E5-DF.01): o dia não pode ser depois do hoje da fazenda.
        DiaDoNegocio::conferir($dataCompra, HojeDaFazenda::de($fazendaId));

        if (empty($itens)) {
            throw new DomainException('Uma Compra de Insumo precisa de pelo menos um item.');
        }

        // SCHEMA-CONTRATO-COMPRA-INSUMO.md §12 — quantidade/valor <= 0 nunca
        // é Compra. Valor zero é um fato diferente (Amostra Grátis,
        // MAPA-DOMINIO.md), fora do corte mínimo deste vertical
        // (PRINCIPIOS-BOVINO-NOVO.md item 12).
        foreach ($itens as $item) {
            if ($this->emEmbalagens($item)) {
                // LP22: o item em embalagens manda só `quantidade_embalagens` e `preco_embalagem`; a quantidade e o valor por unidade saem do cadastro.
                $this->conferirItemEmEmbalagens($item, $fazendaId);
            } else {
                $quantidade = $item['quantidade'] ?? null;
                $valorUnitario = $item['valor_unitario'] ?? null;
                if ($quantidade === null || $quantidade <= 0) {
                    throw new DomainException("Compra de Insumo exige quantidade positiva por item (recebido: {$quantidade}).");
                }
                if ($valorUnitario === null || $valorUnitario <= 0) {
                    throw new DomainException(
                        "Compra de Insumo exige valor unitário positivo por item (recebido: {$valorUnitario}). Insumo recebido sem pagamento é um fato diferente (Amostra Grátis), fora do corte mínimo deste vertical."
                    );
                }
            }
            if (! isset($item['insumo_id']) && ! isset($item['insumo_novo'])) {
                throw new DomainException('Todo item precisa referenciar um Insumo existente (insumo_id) ou declarar um novo (insumo_novo).');
            }
            if (isset($item['insumo_id']) && isset($item['insumo_novo'])) {
                throw new DomainException('Um item não pode referenciar um Insumo existente e declarar um novo ao mesmo tempo.');
            }
            // DAc3: o insumo novo exige a unidade, da lista do sistema.
            if (isset($item['insumo_novo'])) {
                $unidade = $item['insumo_novo']['unidade'] ?? null;
                if ($unidade === null || $unidade === '') {
                    throw new DomainException('Escolha a unidade do insumo novo.');
                }
                if (! UnidadeDoInsumo::valida((string) $unidade)) {
                    throw new DomainException('Unidade inválida: use '.UnidadeDoInsumo::listaParaMensagem().'.');
                }
                // LP20: o nome, o plural e quanto vem em cada embalagem andam juntos, os três ou nenhum.
                if ($this->embalagemDoInsumoNovo($item['insumo_novo']) === null && $this->emEmbalagens($item)) {
                    throw new DomainException('Informe o nome da embalagem, o plural e quanto vem em cada uma.');
                }
            }
        }

        // Revisão de fronteira de Compra de Animal (mesma classe de bug já
        // corrigida): fornecedor_id/insumo_id inexistentes/de outra Fazenda
        // violam FK/isolamento dentro da transação, e violacaoDeUnicidade()
        // confundiria isso com colisão de chave_idempotencia (mesma
        // SQLSTATE 23000). Checado explicitamente, antes da transação.
        $this->fornecedorDaGravacao($fornecedorId, $fazendaId);
        foreach ($itens as $item) {
            if (isset($item['insumo_id']) && ! Insumo::where('id', $item['insumo_id'])->where('fazenda_id', $fazendaId)->exists()) {
                throw new DomainException("Insumo #{$item['insumo_id']} não encontrado nesta Fazenda.");
            }
        }

        // Achado real, mesma classe do bug de Fornecedor: um insumo_novo
        // com nome já existente na Fazenda (ou repetido entre itens da
        // mesma Compra) violava UNIQUE(fazenda_id, nome) DENTRO da
        // transação, e violacaoDeUnicidade() confundia isso com colisão de
        // chave_idempotencia — como a CompraInsumo nunca chegava a ser
        // commitada, o chamador recebia ModelNotFoundException, não um erro
        // que diz o que realmente aconteceu. Confirmado falhando antes da
        // correção (execução real via probe), corrigido com checagem
        // explícita, mesmo padrão de Acesso::garantirOperar().
        $nomesNovosNestaCompra = [];
        foreach ($itens as $item) {
            if (! isset($item['insumo_novo'])) {
                continue;
            }
            $nome = $item['insumo_novo']['nome'];
            if (in_array($nome, $nomesNovosNestaCompra, true)) {
                throw new DomainException("Insumo \"{$nome}\" declarado como novo mais de uma vez na mesma Compra.");
            }
            $nomesNovosNestaCompra[] = $nome;
            if (Insumo::where('fazenda_id', $fazendaId)->where('nome', $nome)->exists()) {
                throw new DomainException("Insumo \"{$nome}\" já existe nesta Fazenda — referencie por insumo_id, não declare como novo.");
            }
        }

        // Mesma classe de bug, outra ponta: dois itens da mesma Compra
        // referenciando o mesmo insumo_id existente violaria
        // UNIQUE(compra_insumo_id, insumo_id) dentro da transação, com a
        // mesma confusão de SQLSTATE 23000. Um item por Insumo — quem
        // compra a mesma coisa duas vezes soma quantidade numa única linha,
        // nunca duas.
        $idsExistentesNestaCompra = [];
        foreach ($itens as $item) {
            if (! isset($item['insumo_id'])) {
                continue;
            }
            if (in_array($item['insumo_id'], $idsExistentesNestaCompra, true)) {
                throw new DomainException("Insumo #{$item['insumo_id']} referenciado mais de uma vez na mesma Compra — some a quantidade numa única linha.");
            }
            $idsExistentesNestaCompra[] = $item['insumo_id'];
        }

        // LP22: o total é `embalagens × preço` (exato) no item em embalagens; o valor por unidade é só informativo.
        $valorTotal = round(array_sum(array_map(
            fn (array $item) => $this->emEmbalagens($item)
                ? (int) $item['quantidade_embalagens'] * round((float) $item['preco_embalagem'], 2) // o mesmo preço que o item grava
                : $item['quantidade'] * $item['valor_unitario'],
            $itens
        )), 2);
        $imposto = ImpostoNaCompra::conferir($impostoPago, $valorTotal, $vencimentoImposto, Carbon::parse($dataCompra)->toDateString());

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $fornecedorId, $itens, $dataCompra, $chaveIdempotencia, $valorTotal, $imposto) {
                // DA3 — primeira leitura da transação: o fornecedor, com trava
                // compartilhada; se sumiu, "não encontrado", nunca erro de chave
                // estrangeira confundido com reenvio.
                $this->fornecedorDaGravacao($fornecedorId, $fazendaId, true);

                // DA23, decisão 5: os insumos que já existem, travados num pedido só da fazenda, em ordem de id,
                // depois do fornecedor e antes de gravar a compra (a chave estrangeira dela já pega a trava
                // compartilhada da fazenda). É a ordem do DesfazerCompraInsumoService. Sem isso, duas compras com
                // os mesmos insumos em ordem trocada fechavam um ciclo. O insumo que falta recebe a recusa de sempre.
                $idsExistentes = collect($itens)->pluck('insumo_id')->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
                $travados = $idsExistentes === []
                    ? collect()
                    : Insumo::where('fazenda_id', $fazendaId)->whereIn('id', $idsExistentes)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

                // LP24: a unidade e o cadastro da embalagem que a tela mostrou, conferidos sob a trava do insumo.
                foreach ($itens as $item) {
                    if (isset($item['insumo_id'])) {
                        $insumoTravado = $travados[(int) $item['insumo_id']]
                            ?? throw (new ModelNotFoundException)->setModel(Insumo::class, [$item['insumo_id']]);
                        $this->conferirOQueATelaMostrou($insumoTravado, $item);
                    }
                }

                [$deducaoFiscal, $ehPremissa] = $this->calcularDeducaoFiscal($fazendaId, $valorTotal);

                $compra = CompraInsumo::create([
                    'fazenda_id' => $fazendaId,
                    'fornecedor_id' => $fornecedorId,
                    'compra_original_id' => null,
                    'chave_idempotencia' => $chaveIdempotencia,
                    'data_compra' => $dataCompra,
                    'valor_total' => $valorTotal,
                    'deducao_fiscal' => $deducaoFiscal,
                    'fiscal_e_premissa' => $ehPremissa,
                    'imposto_pago' => $imposto['valor'] ?? null,
                ]);

                $partesDoImposto = $imposto === null ? [] : ImpostoNaCompra::ratear(
                    (int) round($imposto['valor'] * 100), array_map(fn (array $item) => $this->centavosDe($item), array_values($itens))
                );

                $insumosAfetados = [];
                foreach (array_values($itens) as $indice => $item) {
                    if (isset($item['insumo_novo'])) {
                        $embalagem = $this->embalagemDoInsumoNovo($item['insumo_novo']);
                        $insumo = Insumo::create([
                            'fazenda_id' => $fazendaId,
                            'nome' => $item['insumo_novo']['nome'],
                            'unidade' => $item['insumo_novo']['unidade'],
                            'quantidade' => 0,
                            'valor_referencia' => 0,
                            'embalagem' => $embalagem['nome'] ?? null,
                            'embalagem_plural' => $embalagem['plural'] ?? null,
                            'quantidade_por_embalagem' => $embalagem['quanto'] ?? null,
                        ]);
                    } else {
                        // Achado real (Spike 007, extensão, Ataque K, MySQL real): sem a trava, duas
                        // Compras concorrentes repondo o mesmo Insumo perdiam incremento (lost update).
                        // A trava agora é a de cima, antes das gravações (DA23); aqui só se usa a linha travada.
                        $insumo = $travados[(int) $item['insumo_id']]
                            ?? throw (new ModelNotFoundException)->setModel(Insumo::class, [$item['insumo_id']]);
                    }

                    // SCHEMA-CONTRATO-COMPRA-INSUMO.md §5 — núcleo obrigatório:
                    // quantidade soma, valor_referencia é o preço mais
                    // recente pago (nunca média, nunca acumulado).
                    $embalagens = null;
                    $precoEmbalagem = null;
                    if ($this->emEmbalagens($item)) {
                        $embalagens = (int) $item['quantidade_embalagens'];
                        $precoEmbalagem = round((float) $item['preco_embalagem'], 2);
                        $porEmbalagem = (float) $insumo->quantidade_por_embalagem;
                        $quantidade = round($embalagens * $porEmbalagem, 2);
                        $valorUnitario = round($precoEmbalagem / $porEmbalagem, 2);
                    } else {
                        $quantidade = $item['quantidade'];
                        $valorUnitario = $item['valor_unitario'];
                    }

                    $insumo->quantidade += $quantidade;
                    // IM3: com imposto, o custo por unidade é (valor do item + a parte dele no imposto) ÷ quantidade. O preço
                    // pago (`valor_unitario` e `preco_embalagem` do item e a referência da embalagem) continua sem o imposto.
                    $insumo->valor_referencia = $imposto === null ? $valorUnitario : round(
                        (ImpostoNaCompra::centavosDoItem($embalagens, $precoEmbalagem, $quantidade, $valorUnitario) + $partesDoImposto[$indice]) / 100 / $quantidade, 2
                    );
                    // LP22: o item comprado solto apaga o preço da embalagem de referência.
                    $insumo->preco_embalagem_referencia = $precoEmbalagem;
                    $insumo->save();

                    CompraInsumoItem::create([
                        'compra_insumo_id' => $compra->id,
                        'insumo_id' => $insumo->id,
                        'quantidade' => $quantidade,
                        'valor_unitario' => $valorUnitario,
                        'quantidade_embalagens' => $embalagens,
                        'preco_embalagem' => $precoEmbalagem,
                    ]);

                    $insumosAfetados[] = $insumo;
                }

                // SCHEMA-CONTRATO-FORMA-PAGAMENTO.md §3, Opção A — mesma
                // troca de status='pago' por direcao+FormaPagamento que
                // CompraService faz (INV-032).
                $obrigacao = ObrigacaoFinanceira::create([
                    'fazenda_id' => $fazendaId,
                    'compra_id' => null,
                    'compra_insumo_id' => $compra->id,
                    'direcao' => 'a_pagar',
                    'valor' => $valorTotal,
                ]);

                $this->criarFormaPagamentoAVista($obrigacao, $valorTotal, $dataCompra, $usuarioId);

                if ($imposto !== null) {
                    $diaDaCompra = Carbon::parse($dataCompra)->toDateString();
                    ImpostoNaCompra::criarParcela($fazendaId, ['compra_insumo_id' => $compra->id], $imposto['valor'], ImpostoNaCompra::NOME, $diaDaCompra, $imposto['vencimento']);
                }

                $this->registrarEvento('compra_insumo_concluida', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'compra_insumo_concluida', 'compra_insumo_id' => $compra->id, 'fazenda_id' => $fazendaId,
                ], $usuarioId);

                return [
                    'reenvio_detectado' => false,
                    'compra' => $compra,
                    'insumos' => $insumosAfetados,
                    'obrigacao_financeira' => $obrigacao,
                    'valor_total' => $valorTotal,
                    'deducao_fiscal' => $deducaoFiscal,
                    'fiscal_e_premissa' => $ehPremissa,
                ];
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                $existente = CompraInsumo::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->first();
                if ($existente) {
                    return ['reenvio_detectado' => true, 'compra' => $existente];
                }

                // Achado real (Spike 007, extensão 3, Ataque L, MySQL real):
                // SQLSTATE 23000 sem CompraInsumo correspondente não é
                // colisão de chave_idempotencia — é outra violação de
                // UNIQUE (ex: dois processos declarando insumo_novo com o
                // mesmo nome ao mesmo tempo). O pre-check sequencial não
                // evita isso: é uma corrida TOCTOU genuína entre o SELECT
                // do pre-check e o INSERT dentro da transação, só visível
                // sob concorrência real. Sem este catch, `firstOrFail()`
                // vazava ModelNotFoundException — corrigido pra um erro
                // claro que diz o que aconteceu.
                throw new DomainException(
                    'Não foi possível concluir a Compra de Insumo — um dos itens colidiu com outra operação concorrente (nome de Insumo já criado por outra Compra ao mesmo tempo). Tente novamente referenciando o Insumo por insumo_id.'
                );
            }
            throw $e;
        }
    }

    /** O valor do item em centavos, como a linha o grava (a base do rateio do imposto). */
    private function centavosDe(array $item): int
    {
        if (! $this->emEmbalagens($item)) {
            return ImpostoNaCompra::centavosDoItem(null, null, $item['quantidade'], $item['valor_unitario']);
        }

        return ImpostoNaCompra::centavosDoItem((int) $item['quantidade_embalagens'], round((float) $item['preco_embalagem'], 2), 0, 0);
    }

    /** O item que manda `quantidade_embalagens` (LP22). */
    private function emEmbalagens(array $item): bool
    {
        return isset($item['quantidade_embalagens']);
    }

    /** O formato do item em embalagens (LP22, FES1), antes de qualquer trava: inteiro de 1 em diante e preço maior que zero. */
    private function conferirItemEmEmbalagens(array $item, int $fazendaId): void
    {
        $plural = isset($item['insumo_novo'])
            ? trim((string) ($item['insumo_novo']['embalagem_plural'] ?? ''))
            : (string) Insumo::where('id', $item['insumo_id'] ?? 0)->where('fazenda_id', $fazendaId)->value('embalagem_plural');
        $plural = $plural === '' ? 'embalagens' : $plural;
        $nome = isset($item['insumo_novo'])
            ? trim((string) ($item['insumo_novo']['embalagem'] ?? ''))
            : (string) Insumo::where('id', $item['insumo_id'] ?? 0)->where('fazenda_id', $fazendaId)->value('embalagem');
        $nome = $nome === '' ? 'embalagem' : $nome;

        $quantidade = $item['quantidade_embalagens'];
        if (! is_numeric($quantidade) || (float) $quantidade != floor((float) $quantidade)) {
            throw new DomainException("A quantidade de {$plural} tem de ser um número inteiro.");
        }
        if ((int) $quantidade < 1) {
            throw new DomainException("A quantidade de {$plural} tem de ser maior que zero.");
        }
        $preco = $item['preco_embalagem'] ?? null;
        if ($preco === null || ! is_numeric($preco) || round((float) $preco, 2) <= 0) {
            throw new DomainException('O preço de cada '.$nome.' tem de ser maior que zero.');
        }
    }

    /**
     * O cadastro da embalagem do insumo novo (LP20, LP38): o nome, o plural e quanto vem andam juntos, os três ou nenhum.
     *
     * @return array{nome: string, plural: string, quanto: float}|null
     */
    private function embalagemDoInsumoNovo(array $novo): ?array
    {
        $nome = trim((string) ($novo['embalagem'] ?? ''));
        $plural = trim((string) ($novo['embalagem_plural'] ?? ''));
        $quanto = $novo['quantidade_por_embalagem'] ?? null;

        if ($nome === '' && $plural === '' && $quanto === null) {
            return null;
        }
        if ($nome === '' || $plural === '' || $quanto === null || ! is_numeric($quanto)) {
            throw new DomainException('Informe o nome da embalagem, o plural e quanto vem em cada uma.');
        }
        if (mb_strlen($nome) > 30 || mb_strlen($plural) > 30) {
            throw new DomainException('O nome da embalagem pode ter no máximo 30 letras.');
        }
        // Arredonda antes de conferir: 0,004 vira 0, e o zero dividiria o preço da embalagem (como no Editar).
        if (round((float) $quanto, 2) <= 0) {
            throw new DomainException("Quanto vem em cada {$nome} tem de ser maior que zero.");
        }

        return ['nome' => $nome, 'plural' => $plural, 'quanto' => round((float) $quanto, 2)];
    }

    /** LP24: o item de um insumo que já existe confere, sob a trava, a unidade e o quanto vem que a tela mostrou. */
    private function conferirOQueATelaMostrou(Insumo $insumo, array $item): void
    {
        $unidade = $item['unidade'] ?? null;
        if ($unidade !== null && $insumo->unidade !== null && $unidade !== $insumo->unidade) {
            throw new DomainException("A unidade de {$insumo->nome} mudou para ".UnidadeDoInsumo::nome($insumo->unidade, false).'. Confira a quantidade.');
        }

        $mostrado = $item['quantidade_por_embalagem'] ?? null;
        $mudou = $this->emEmbalagens($item) && $insumo->quantidade_por_embalagem === null;
        if ($mostrado !== null && ($insumo->quantidade_por_embalagem === null || abs((float) $mostrado - (float) $insumo->quantidade_por_embalagem) > 0.001)) {
            $mudou = true;
        }
        if ($mudou) {
            throw new DomainException("O cadastro de {$insumo->nome} mudou. Confira a quantidade.");
        }
    }

    /**
     * SCHEMA-CONTRATO-COMPRA-INSUMO.md §3b — mesma premissa pendente de
     * Compra de Animal, confirmado que não mudou. Fica sempre 0, marcada
     * como premissa, até uma regra real ser declarada.
     */
    private function calcularDeducaoFiscal(int $fazendaId, float $valorTotal): array
    {
        return [0.0, true];
    }

    // VERTICAL-FORMA-PAGAMENTO.md §3 — mesmo padrão de CompraService/VendaService.
    //
    // SCHEMA-CONTRATO-CARTEIRA.md §4 — achado real ao implementar o
    // Vertical 27: à vista nasce JÁ paga, sem nunca passar por
    // FormaPagamentoService::liquidar() — sem esta correção, o evento
    // forma_pagamento_liquidada nunca era emitido pra este caminho (o mais
    // comum do projeto). valor_liquidado_reais gravado direto, mesmo
    // cálculo de liquidar() pra unidade=dinheiro.
    private function criarFormaPagamentoAVista(ObrigacaoFinanceira $obrigacao, float $valorTotal, string $data, int $usuarioId): FormaPagamento
    {
        $forma = FormaPagamento::create([
            'obrigacao_financeira_id' => $obrigacao->id,
            'nome' => 'à vista',
            'unidade' => 'dinheiro',
            'valor' => $valorTotal,
            'data' => $data,
            'vencimento' => $data,
            'pago_em' => $data,
            'valor_liquidado_reais' => $valorTotal,
        ]);

        $this->registrarEvento('forma_pagamento_liquidada', $obrigacao->fazenda_id, "forma-pagamento-{$forma->id}", FormaPagamento::payloadDaLiquidacao($forma), $usuarioId);

        return $forma;
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
