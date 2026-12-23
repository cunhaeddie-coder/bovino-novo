<?php

namespace App\Services;

use App\Models\Animal;
use App\Models\Compra;
use App\Models\CompraItem;
use App\Models\FormaPagamento;
use App\Models\ObrigacaoFinanceira;
use App\Models\Papel;
use App\Services\Concerns\ConfereFornecedorDaGravacao;
use App\Services\Concerns\DeclaraParcelas;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\Rebanho\InformarIdadeService;
use App\Support\DiaDoNegocio;
use App\Support\Fiscal\ImpostoNaCompra;
use App\Support\HojeDaFazenda;
use App\Support\Rebanho\PresencaNoRebanho;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * O núcleo do Vertical 2 (Compra), nascido de VERTICAL-COMPRA.md, traduzindo
 * SCHEMA-CONTRATO-COMPRA.md pra código real. Reaproveita o mesmo mecanismo
 * genérico já provado pra Venda (isolamento, idempotência, núcleo atômico,
 * outbox) — a diferença estrutural real é que Compra CRIA animais novos,
 * nunca referencia animais existentes (diferente de VendaService).
 */
class CompraService
{
    use ConfereFornecedorDaGravacao;
    use DeclaraParcelas;
    use RegistraEventoDominio;

    public function buscar(int $usuarioId, int $compraId): ?Compra
    {
        $compra = Compra::find($compraId);
        if (! $compra) {
            return null;
        }

        if (! app(Acesso::class)->temPapel($usuarioId, $compra->fazenda_id, Papel::QUEM_OPERA)) {
            return null;
        }

        return $compra;
    }

    /**
     * @param  array<int, float|int|string|array>  $valoresPorAnimal  um item por animal — cada entrada
     *                                                                cria um Animal novo. O item é um número
     *                                                                (o preço: animal "a sexar", sem categoria)
     *                                                                ou ['valor','sexo','categoria','raca','mae_indice'];
     *                                                                mae_indice aponta para um item anterior
     *                                                                da mesma compra (DA9, etapa 2).
     *
     * `$impostoPago` e `$vencimentoImposto` (IM3, DQ11): o imposto da compra, que entra no custo dos animais e vira uma parcela
     * própria a pagar. `$impostoDescontado` (PL6): só o Marketplace passa; o imposto sai do que se paga a quem vendeu.
     */
    // DAr11: $dataCompra é a hora de parede da fazenda (sem fuso), nunca um instante UTC;
    // quem a gera pelo relógio usa HojeDaFazenda::agora(). Colunas de dia recebem só o dia dela.
    // INV-008 (E5-DF.01): o dia não pode ser depois do hoje da fazenda; o reenvio responde antes. `$hoje` é de quem chama já
    // dentro de uma transação (o pagamento com animal), que lê o horário antes dela (DAr13).
    public function registrar(int $usuarioId, int $fazendaId, int $fornecedorId, array $valoresPorAnimal, string $dataCompra, string $chaveIdempotencia, ?array $parcelas = null, ?HojeDaFazenda $hoje = null, ?float $impostoPago = null, ?string $vencimentoImposto = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (! Compra::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->exists()) {
            DiaDoNegocio::conferir($dataCompra, $hoje ?? HojeDaFazenda::de($fazendaId));
        }

        return $this->registrarSemAcesso($usuarioId, $fazendaId, $fornecedorId, $valoresPorAnimal, $dataCompra, $chaveIdempotencia, $parcelas, $impostoPago, $vencimentoImposto);
    }

    /**
     * A compra sem a conferência do `Acesso`, só para a conclusão da negociação (P12 = a, DA21): quem confirmou o lado do comprador
     * fica como autor mesmo que já tenha saído da equipe. Nenhum outro serviço chama este método.
     */
    public function registrarSemAcesso(int $usuarioId, int $fazendaId, int $fornecedorId, array $valoresPorAnimal, string $dataCompra, string $chaveIdempotencia, ?array $parcelas = null, ?float $impostoPago = null, ?string $vencimentoImposto = null, ?float $impostoDescontado = null): array
    {
        // Gate de Decisão de Domínio (27/08/2026) — chave_idempotencia vazia
        // recusada, mesma correção simétrica em VendaService. Não é sobre
        // formato: é que uma string vazia nunca foi gerada de propósito por
        // nenhum caller real, mais provável de ser erro de integração.
        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = Compra::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
            return ['reenvio_detectado' => true, 'compra' => $existente];
        }

        if (empty($valoresPorAnimal)) {
            throw new DomainException('Uma Compra precisa de pelo menos um animal.');
        }

        $valoresPorAnimal = $this->normalizarItens($valoresPorAnimal);

        // Gate de Decisão de Domínio (27/08/2026) — declaração direta do
        // produtor: uma aquisição sem pagamento não é o fato Compra, é um
        // fato diferente (Doação — MAPA-DOMINIO.md, conceito novo, fora de
        // escopo deste vertical). Preço <= 0 nunca é uma Compra válida.
        foreach ($valoresPorAnimal as $item) {
            if ($item['valor'] <= 0) {
                throw new DomainException(
                    "Compra exige preço positivo por animal (recebido: {$item['valor']}). Aquisição sem pagamento é um fato diferente (Doação), fora do corte mínimo deste vertical."
                );
            }
        }
        $valoresDosAnimais = array_map(fn (array $item) => $item['valor'], $valoresPorAnimal);

        $totalDosAnimais = round(array_sum($valoresDosAnimais), 2);
        $imposto = ImpostoNaCompra::conferir($impostoPago, $totalDosAnimais, $vencimentoImposto, Carbon::parse($dataCompra)->toDateString());

        // DA27 (1d) — parcelas declaradas: soma igual ao que se paga a quem vendeu, conferida antes
        // de gravar qualquer coisa. null = o "à vista" de sempre.
        if ($parcelas !== null) {
            $this->validarParcelasDeclaradas($parcelas, round($totalDosAnimais - ($impostoDescontado ?? 0), 2));
        }

        // Revisão de fronteira (27/08/2026) — achado real: sem esta checagem,
        // um fornecedor_id inexistente violava a FK em compras.fornecedor_id
        // dentro da transação, e violacaoDeUnicidade() confundia isso com
        // colisão de chave_idempotencia (as duas retornam SQLSTATE 23000) —
        // o chamador recebia ModelNotFoundException, não um erro que diz o
        // que realmente aconteceu. Checado explicitamente, antes da
        // transação, mesmo padrão de Acesso::garantirOperar().
        $this->fornecedorDaGravacao($fornecedorId, $fazendaId);

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $fornecedorId, $valoresPorAnimal, $valoresDosAnimais, $dataCompra, $chaveIdempotencia, $parcelas, $imposto, $impostoDescontado) {
                // DA3 — primeira leitura da transação: o fornecedor, com trava
                // compartilhada. Se sumiu entre a conferência e aqui, é "não
                // encontrado", nunca erro de chave estrangeira.
                $this->fornecedorDaGravacao($fornecedorId, $fazendaId, true);

                $valorTotal = round(array_sum($valoresDosAnimais), 2);

                [$deducaoFiscal, $ehPremissa] = $this->calcularDeducaoFiscal($fazendaId, $valorTotal);

                $compra = Compra::create([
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

                // IM3: cada animal leva a parte do imposto pelo valor dele; o preço pago (`compra_itens.valor`) não muda.
                $partesDoImposto = $imposto === null ? [] : ImpostoNaCompra::ratear(
                    (int) round($imposto['valor'] * 100), array_map(fn (float $valor) => (int) round($valor * 100), $valoresDosAnimais)
                );

                $animaisCriados = [];
                $pesosDaChegada = [];
                $idadesDaChegada = [];
                foreach ($valoresPorAnimal as $indice => $item) {
                    // Lote nunca é automático (VERTICAL-COMPRA.md §8.1/§6) —
                    // todo animal sai da Compra sem lote_id, com seu próprio
                    // custo_aquisicao. A origem é sempre "comprado" (DA9); a
                    // mãe é um animal anterior da mesma compra.
                    $atributos = [
                        'fazenda_id' => $fazendaId,
                        'lote_id' => null,
                        'custo_aquisicao' => round($item['valor'] + ($partesDoImposto[$indice] ?? 0) / 100, 2),
                        'status' => 'ativo',
                        'tipo_origem' => 'comprado',
                        'categoria' => $item['categoria'],
                        'raca' => $item['raca'],
                        'mae_id' => $item['mae_indice'] === null ? null : $animaisCriados[$item['mae_indice']]->id,
                        'data_entrada' => PresencaNoRebanho::diaDoFato($dataCompra),
                    ];
                    if ($item['sexo'] !== null) {
                        $atributos['sexo'] = $item['sexo'];
                    }
                    $animal = Animal::create($atributos);

                    CompraItem::create([
                        'compra_id' => $compra->id,
                        'animal_id' => $animal->id,
                        'valor' => $item['valor'],
                    ]);

                    $animaisCriados[] = $animal;
                    if ($item['idade_meses'] !== null) {
                        $idadesDaChegada[$animal->id] = $item['idade_meses'];
                    }
                    if ($item['peso'] ?? null) {
                        $pesosDaChegada[] = ['animal_id' => $animal->id, 'peso' => $item['peso'], 'media' => $item['peso_media']];
                    }
                }

                // LP5: o peso na chegada vira a sessão `chegada`, na mesma transação e depois dos animais.
                if ($pesosDaChegada !== []) {
                    app(PesagemService::class)->registrarChegada($usuarioId, $fazendaId, $compra->id, $dataCompra, $chaveIdempotencia, $pesosDaChegada);
                }

                // DN1: a idade informada na chegada, na mesma transação.
                app(InformarIdadeService::class)->registrarNaChegada($usuarioId, $fazendaId, 'compra', PresencaNoRebanho::diaDoFato($dataCompra), $chaveIdempotencia, $idadesDaChegada);

                // SCHEMA-CONTRATO-FORMA-PAGAMENTO.md §3, Opção A — status não
                // é mais gravado (INV-032); direcao=a_pagar porque é a
                // Fazenda quem deve. registrar() ainda não aceita Formas de
                // Pagamento declaradas (parcelamento fica pra frente
                // seguinte) — sempre cria uma única "à vista", já liquidada
                // na data da própria Compra, preservando o comportamento
                // hoje testado (CompraDominioTest::a8_pago_imediato_a_vista).
                $aPagarAQuemVendeu = round($valorTotal - ($impostoDescontado ?? 0), 2);
                $obrigacao = ObrigacaoFinanceira::create([
                    'fazenda_id' => $fazendaId,
                    'compra_id' => $compra->id,
                    'direcao' => 'a_pagar',
                    'valor' => $aPagarAQuemVendeu,
                ]);

                $diaDaCompra = Carbon::parse($dataCompra)->toDateString();

                if ($parcelas === null) {
                    $this->criarFormaPagamentoAVista($obrigacao, $aPagarAQuemVendeu, $diaDaCompra, $usuarioId);
                } else {
                    $this->criarParcelasDeclaradas($obrigacao, $parcelas, $diaDaCompra, $usuarioId);
                }

                // IM3 e PL6: o imposto é uma conta à parte, pendente.
                if ($imposto !== null) {
                    ImpostoNaCompra::criarParcela($fazendaId, ['compra_id' => $compra->id], $imposto['valor'], ImpostoNaCompra::NOME, $diaDaCompra, $imposto['vencimento']);
                }
                if ($impostoDescontado !== null) {
                    ImpostoNaCompra::criarParcela($fazendaId, ['compra_id' => $compra->id], $impostoDescontado, ImpostoNaCompra::NOME_DESCONTADO, $diaDaCompra, $diaDaCompra);
                }

                $this->registrarEvento('compra_concluida', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'compra_concluida', 'compra_id' => $compra->id, 'fazenda_id' => $fazendaId,
                ], $usuarioId);

                return [
                    'reenvio_detectado' => false,
                    'compra' => $compra,
                    'animais' => $animaisCriados,
                    'obrigacao_financeira' => $obrigacao,
                    'valor_total' => $valorTotal,
                    'deducao_fiscal' => $deducaoFiscal,
                    'fiscal_e_premissa' => $ehPremissa,
                ];
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                return ['reenvio_detectado' => true, 'compra' => Compra::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->firstOrFail()];
            }
            throw $e;
        }
    }

    /**
     * DA9 — cada item vira ['valor','sexo','categoria','raca','mae_indice'];
     * o número vira animal "a sexar", sem categoria (sexo nulo = o padrão do
     * banco). A mãe é conferida aqui, antes de gravar qualquer coisa.
     *
     * @return list<array{valor: float, sexo: ?string, categoria: ?string, raca: ?string, mae_indice: ?int, peso: ?float, peso_media: bool}>
     */
    private function normalizarItens(array $itens): array
    {
        $itens = array_values($itens);
        $normalizados = [];
        foreach ($itens as $i => $item) {
            if (! is_array($item)) {
                $normalizados[] = ['valor' => (float) $item, 'sexo' => null, 'categoria' => null, 'raca' => null, 'mae_indice' => null, 'peso' => null, 'peso_media' => false, 'idade_meses' => null];

                continue;
            }
            if (! isset($item['valor']) || ! is_numeric($item['valor'])) {
                throw new DomainException('Animal '.($i + 1).': informe o valor.');
            }
            $normalizados[] = [
                'valor' => (float) $item['valor'],
                'sexo' => $item['sexo'] ?? null,
                'categoria' => $item['categoria'] ?? null,
                'raca' => $item['raca'] ?? null,
                'mae_indice' => isset($item['mae_indice']) ? (int) $item['mae_indice'] : null,
                // O peso de chegada (LP5): já dividido e conferido pelo `GruposDeAnimais`.
                'peso' => isset($item['peso']) ? (float) $item['peso'] : null,
                'peso_media' => (bool) ($item['peso_media'] ?? false),
                // A idade na chegada (DN1): já conferida pelo `GruposDeAnimais`.
                'idade_meses' => isset($item['idade_meses']) ? (int) $item['idade_meses'] : null,
            ];
        }

        foreach ($normalizados as $i => $item) {
            if ($item['mae_indice'] === null) {
                continue;
            }
            $mae = $normalizados[$item['mae_indice']] ?? null;
            if ($item['mae_indice'] < 0 || $item['mae_indice'] >= $i || $mae === null) {
                throw new DomainException('Animal '.($i + 1).': a mãe precisa ser um animal anterior da mesma compra.');
            }
            if ($mae['sexo'] !== 'femea' || ! in_array($mae['categoria'], ['jovem', 'adulto'], true)) {
                throw new DomainException('Animal '.($i + 1).': a mãe precisa ser fêmea jovem ou adulta.');
            }
        }

        return $normalizados;
    }

    /**
     * VERTICAL-COMPRA.md §3b — dedução/crédito fiscal de entrada. Mais aberta
     * ainda que a de Venda: nenhum LAB declarou um valor de exemplo. Fica
     * sempre 0, marcada como premissa, até uma regra real ser declarada.
     */
    private function calcularDeducaoFiscal(int $fazendaId, float $valorTotal): array
    {
        return [0.0, true];
    }

    // VERTICAL-FORMA-PAGAMENTO.md §3 — a mesma FormaPagamento "à vista" que
    // os 3 Services criam por padrão até registrar() aceitar parcelamento
    // declarado. Duplicado nos 3 Services (mesmo padrão de registrarEvento()
    // já duplicado neste código) — cada Service é independente.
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
