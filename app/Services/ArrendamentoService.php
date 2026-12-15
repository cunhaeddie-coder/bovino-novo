<?php

namespace App\Services;

use App\Models\Arrendamento;
use App\Models\EventoDominio;
use App\Models\FormaPagamento;
use App\Models\ObrigacaoFinanceira;
use App\Models\Papel;
use App\Models\ParcelaArrendamento;
use App\Services\Concerns\ConfereFornecedorDaGravacao;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\Arrendamento\PeriodoDoContrato;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * O núcleo do Vertical 12 (Arrendamento), nascido de
 * VERTICAL-ARRENDAMENTO.md, traduzindo SCHEMA-CONTRATO-ARRENDAMENTO.md pra
 * código real. Segunda implementação real de INV-016 (recorrência como
 * capacidade da plataforma, primeira foi Folha de Pagamento): reaproveita
 * ObrigacaoFinanceira/FormaPagamento já provados, sem nenhum mecanismo
 * financeiro novo. Diferente de Folha de Pagamento, o número de parcelas é
 * finito e calculado a partir de data_inicio/data_fim/periodicidade — nunca
 * fixo, corrige o achado real do LAB-FA-020 (periodicidade anual gerando
 * parcelas mensais).
 *
 * Mesma disciplina do achado do Spike 007 (Evento de Saúde, Extensão 12):
 * nenhuma chamada aqui envolve outro Service com seu próprio mecanismo de
 * idempotência via DB::transaction()+catch — ObrigacaoFinanceira/
 * FormaPagamento são criadas diretamente, dentro da própria transação deste
 * Service, evitando o risco de transação aninhada.
 */
class ArrendamentoService
{
    use ConfereFornecedorDaGravacao;
    use RegistraEventoDominio;

    public function buscar(int $usuarioId, int $arrendamentoId): ?Arrendamento
    {
        $arrendamento = Arrendamento::find($arrendamentoId);
        if (! $arrendamento) {
            return null;
        }

        if (! app(Acesso::class)->temPapel($usuarioId, $arrendamento->fazenda_id, Papel::QUEM_OPERA)) {
            return null;
        }

        return $arrendamento;
    }

    /**
     * PA2, PA3, PA5, PA6 e PA8: o contrato nasce com as parcelas `parcelas_antes + 1` a `numero_parcelas`, na mesma
     * transação (parcela + obrigação + forma, como as parcelas declaradas da compra, DA27). O pedido traz o valor de
     * cada parcela; o total é `valor_parcela × numero_parcelas`. Quem conta parcelas e vencimentos é a PeriodoDoContrato.
     * As pagas antes do Bovino (`parcelas_antes`) não ganham linha nenhuma.
     */
    public function registrar(int $usuarioId, int $fazendaId, int $fornecedorId, float $valorParcela, string $periodicidade, string $dataInicio, string $dataFim, string $chaveIdempotencia, ?string $primeiroVencimento = null, int $parcelasAntes = 0): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = Arrendamento::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
            return ['reenvio_detectado' => true, 'arrendamento' => $existente];
        }

        $this->fornecedorDaGravacao($fornecedorId, $fazendaId);

        if ($valorParcela <= 0) {
            throw new DomainException('O valor de cada parcela tem de ser maior que zero.');
        }

        // O "hoje" da fazenda, antes da transação (DAr13).
        $hoje = HojeDaFazenda::de($fazendaId);

        $inicio = substr($dataInicio, 0, 10);
        $fim = substr($dataFim, 0, 10);
        $numeroParcelas = PeriodoDoContrato::numeroDeParcelas($inicio, $fim, $periodicidade);
        $primeiroVencimento = $primeiroVencimento === null
            ? PeriodoDoContrato::primeiroVencimentoPadrao($inicio, $periodicidade)
            : substr($primeiroVencimento, 0, 10);
        PeriodoDoContrato::conferirPrimeiroVencimento($inicio, $periodicidade, $primeiroVencimento);
        PeriodoDoContrato::conferirParcelasAntes(
            $parcelasAntes,
            PeriodoDoContrato::vencidasAte($inicio, $periodicidade, $primeiroVencimento, $numeroParcelas, $hoje->data()),
        );

        $valorParcela = round($valorParcela, 2);
        $valorTotal = round($valorParcela * $numeroParcelas, 2);
        $vencimentos = PeriodoDoContrato::vencimentos($inicio, $periodicidade, $primeiroVencimento, $numeroParcelas);

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $fornecedorId, $valorParcela, $valorTotal, $periodicidade, $inicio, $fim, $chaveIdempotencia, $primeiroVencimento, $parcelasAntes, $numeroParcelas, $vencimentos, $hoje) {
                // DA3 — primeira leitura da transação: o fornecedor, com trava
                // compartilhada; se sumiu, "não encontrado", nunca erro de
                // chave estrangeira confundido com reenvio.
                $this->fornecedorDaGravacao($fornecedorId, $fazendaId, true);

                $arrendamento = Arrendamento::create([
                    'fazenda_id' => $fazendaId,
                    'fornecedor_id' => $fornecedorId,
                    'valor_total' => $valorTotal,
                    'valor_parcela' => $valorParcela,
                    'numero_parcelas' => $numeroParcelas,
                    'primeiro_vencimento' => $primeiroVencimento,
                    'parcelas_antes' => $parcelasAntes,
                    'periodicidade' => $periodicidade,
                    'data_inicio' => $inicio,
                    'data_fim' => $fim,
                    'chave_idempotencia' => $chaveIdempotencia,
                ]);

                $parcelas = [];
                for ($k = $parcelasAntes + 1; $k <= $numeroParcelas; $k++) {
                    $parcelas[] = $this->criarParcela($arrendamento, $k, $numeroParcelas, $valorParcela, $vencimentos[$k - 1], $hoje->dia());
                }

                $this->registrarEvento('arrendamento_registrado', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'arrendamento_registrado', 'arrendamento_id' => $arrendamento->id, 'fornecedor_id' => $fornecedorId,
                    'valor_parcela' => $valorParcela, 'valor_total' => $valorTotal, 'numero_parcelas' => $numeroParcelas,
                    'primeiro_vencimento' => $primeiroVencimento, 'parcelas_antes' => $parcelasAntes,
                    'parcelas' => $parcelas,
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'arrendamento' => $arrendamento];
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                return ['reenvio_detectado' => true, 'arrendamento' => Arrendamento::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->firstOrFail()];
            }
            throw $e;
        }
    }

    /**
     * PA13 e PAc10, só para o comando `arrendamentos:completar-parcelas`: completa o contrato antigo (valor_parcela nulo,
     * não desfeito) com as parcelas que faltam até `numero_parcelas`, com o valor da divisão antiga (PA3) e o vencimento sem
     * estouro (PA4). Não mexe nas parcelas já gravadas. Sem `$aplicar`, só devolve o que faria. Rodar de novo não muda nada:
     * a trava do contrato e o UNIQUE(arrendamento_id, numero_parcela) seguram. O evento vai em nome de quem registrou o contrato.
     *
     * @return list<array{arrendamento_id: int, fazenda_id: int, tinha: int, faltam: list<array{numero_parcela: int, valor: float, vencimento: string}>, registrado_por: ?int, encerrado_em: ?string}>
     */
    public function completarParcelas(bool $aplicar): array
    {
        $resultado = [];
        $ids = Arrendamento::query()->whereNull('valor_parcela')->orderBy('id')->pluck('id');

        foreach ($ids as $id) {
            $feito = DB::transaction(function () use ($id, $aplicar) {
                $arrendamento = Arrendamento::whereKey($id)->lockForUpdate()->first();
                if ($arrendamento === null || $arrendamento->valor_parcela !== null || $arrendamento->desfeita()->exists()) {
                    return null;
                }

                $existentes = ParcelaArrendamento::where('arrendamento_id', $id)->pluck('numero_parcela')->map(fn ($n) => (int) $n)->all();
                $total = (int) $arrendamento->numero_parcelas;
                $faltantes = array_values(array_diff(range(1, $total), $existentes));
                if ($faltantes === []) {
                    return null;
                }

                $inicio = $arrendamento->data_inicio->toDateString();
                $primeiro = $arrendamento->primeiro_vencimento?->toDateString();
                $porParcela = round((float) $arrendamento->valor_total / $total, 2);
                $ultima = round((float) $arrendamento->valor_total - $porParcela * ($total - 1), 2);
                $evento = EventoDominio::where('fazenda_id', $arrendamento->fazenda_id)
                    ->where('chave_idempotencia', $arrendamento->chave_idempotencia.':evento')->first();
                $registradoPor = $evento?->usuario_id;

                // PA10: com encerramento ativo (não desfeito), nada nasce a pagar depois do dia do encerramento. A leitura é segura:
                // o encerrar e o desfazer do encerramento travam o contrato primeiro, e ele está travado aqui.
                $encerramento = $arrendamento->encerramentos()->whereDoesntHave('desfeita')->orderBy('id')->first();
                $encerradoEm = $encerramento?->data->format('Y-m-d');

                $faltam = [];
                foreach ($faltantes as $k) {
                    $vencimento = PeriodoDoContrato::vencimento($inicio, $arrendamento->periodicidade, $primeiro, $k);
                    if ($encerradoEm !== null && $vencimento > $encerradoEm) {
                        continue;
                    }
                    $faltam[] = [
                        'numero_parcela' => $k,
                        'valor' => $k === $total ? $ultima : $porParcela,
                        'vencimento' => $vencimento,
                    ];
                }
                if ($faltam === []) {
                    return null;
                }

                if ($aplicar) {
                    $hoje = HojeDaFazenda::de($arrendamento->fazenda_id);
                    foreach ($faltam as $linha) {
                        $criada = $this->criarParcela($arrendamento, $linha['numero_parcela'], $total, $linha['valor'], $linha['vencimento'], $hoje->dia());
                        $this->registrarEvento('parcela_arrendamento_gerada', $arrendamento->fazenda_id, "arrendamento:{$id}:parcela:{$linha['numero_parcela']}", [
                            'tipo' => 'parcela_arrendamento_gerada', 'arrendamento_id' => $id,
                            'numero_parcela' => $linha['numero_parcela'], 'obrigacao_financeira_id' => $criada['obrigacao_financeira_id'],
                        ], $registradoPor);
                    }
                }

                return [
                    'arrendamento_id' => $id, 'fazenda_id' => $arrendamento->fazenda_id, 'tinha' => count($existentes),
                    'faltam' => $faltam, 'registrado_por' => $registradoPor, 'encerrado_em' => $encerradoEm,
                ];
            });

            if ($feito !== null) {
                $resultado[] = $feito;
            }
        }

        return $resultado;
    }

    /**
     * PAc10: a criação de uma parcela (parcela + obrigação a pagar + forma), num método só. Roda dentro da transação de quem chama.
     *
     * @return array{numero_parcela: int, parcela_arrendamento_id: int, obrigacao_financeira_id: int, forma_pagamento_id: int, valor: float, vencimento: string}
     */
    private function criarParcela(Arrendamento $arrendamento, int $numero, int $total, float $valor, string $vencimento, string|\DateTimeInterface $dataDaForma): array
    {
        $parcela = ParcelaArrendamento::create([
            'fazenda_id' => $arrendamento->fazenda_id,
            'arrendamento_id' => $arrendamento->id,
            'numero_parcela' => $numero,
            'valor' => $valor,
            'data_geracao' => now(),
        ]);

        $obrigacao = ObrigacaoFinanceira::create([
            'fazenda_id' => $arrendamento->fazenda_id,
            'parcela_arrendamento_id' => $parcela->id,
            'direcao' => 'a_pagar',
            'valor' => $valor,
        ]);

        $forma = FormaPagamento::create([
            'obrigacao_financeira_id' => $obrigacao->id,
            'nome' => "Parcela {$numero} de {$total}",
            'unidade' => 'dinheiro',
            'valor' => $valor,
            'data' => $dataDaForma,
            'vencimento' => $vencimento,
            'pago_em' => null,
        ]);

        return [
            'numero_parcela' => $numero, 'parcela_arrendamento_id' => $parcela->id, 'obrigacao_financeira_id' => $obrigacao->id,
            'forma_pagamento_id' => $forma->id, 'valor' => $valor, 'vencimento' => $vencimento,
        ];
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
