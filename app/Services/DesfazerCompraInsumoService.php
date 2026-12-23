<?php

namespace App\Services;

use App\Exceptions\RecusaPorFato;
use App\Models\CompraInsumo;
use App\Models\CompraInsumoDesfeita;
use App\Models\CompraInsumoItem;
use App\Models\FormaPagamento;
use App\Models\Insumo;
use App\Models\ObrigacaoFinanceira;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\Fiscal\ImpostoNaCompra;
use App\Support\HojeDaFazenda;
use App\Support\Insumo\ConversoesDoInsumo;
use App\Support\Rebanho\FatoQueSegura;
use App\Support\Rebanho\FraseDoFato;
use App\Support\UnidadeDoInsumo;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * DAc4 (acertos da etapa 2): desfazer a compra de insumo lançada por engano.
 * Desfaz a compra inteira; a compra original não muda (INV-026): o desfazer é
 * um fato novo. O valor volta como recebido na data da compra (P2).
 *
 * A parcela do imposto (DQ11) segue a DF1: pendente, é cancelada; paga no dia da compra, volta junto; paga noutro dia, segura.
 *
 * Ordem das travas: a compra (a primeira consulta), depois os insumos dela em
 * ordem de id, depois as parcelas do imposto em ordem de id.
 */
class DesfazerCompraInsumoService
{
    use RegistraEventoDominio;

    /** @return array{reenvio_detectado: bool, desfeita: CompraInsumoDesfeita, compra: CompraInsumo} */
    public function desfazer(int $usuarioId, int $fazendaId, int $compraInsumoId, string $chaveIdempotencia): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->pelaChave($fazendaId, $chaveIdempotencia)) {
            return ['reenvio_detectado' => true, 'desfeita' => $existente, 'compra' => $existente->compraInsumo];
        }

        // O horário da fazenda (DAr13) é leitura comum: lido aqui, fora da transação, antes das travas.
        $hoje = HojeDaFazenda::de($fazendaId);

        // Sob REPEATABLE READ, a primeira leitura comum de uma transação fixa a foto do
        // banco. Os insumos da compra são lidos fora da transação (os itens de uma
        // compra não mudam) para travá-los antes de qualquer leitura comum: assim a busca
        // do valor de referência, mais abaixo, enxerga a compra nova que outra tela
        // gravou enquanto esperávamos a trava (D3 do spike 007: sem isto, o desfazer
        // devolvia ao insumo o valor da compra antiga). Travar os itens ou a desfeita
        // em vez disso trava intervalos de índice e dá deadlock com a compra nova.
        $insumoIds = CompraInsumoItem::where('compra_insumo_id', $compraInsumoId)
            ->whereIn('compra_insumo_id', CompraInsumo::where('fazenda_id', $fazendaId)->select('id'))
            ->orderBy('insumo_id')->pluck('insumo_id')->all();

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $compraInsumoId, $chaveIdempotencia, $insumoIds, $hoje) {
                $compra = CompraInsumo::where('id', $compraInsumoId)->where('fazenda_id', $fazendaId)->lockForUpdate()->first();
                if (! $compra) {
                    throw new DomainException('Compra de insumo não encontrada.');
                }

                $insumos = [];
                foreach ($insumoIds as $insumoId) {
                    $insumos[$insumoId] = Insumo::where('id', $insumoId)->lockForUpdate()->firstOrFail();
                }

                // Com a compra travada, ninguém mais a desfaz: estas leituras comuns, depois
                // da trava dos insumos, já veem o último commit.
                $jaDesfeita = CompraInsumoDesfeita::where('compra_insumo_id', $compra->id)->first();
                if ($jaDesfeita) {
                    throw new DomainException('Esta compra já foi desfeita em '.Carbon::createFromFormat('!Y-m-d', $hoje->diaDe($jaDesfeita->created_at))->format('d/m/Y').'.');
                }

                $itens = $compra->itens()->orderBy('insumo_id')->get();

                // LP27: o item de antes de uma conversão tira vezes o fator, na unidade de agora (as conversões lidas sob a trava dos insumos).
                $conversoes = [];
                $tira = [];
                foreach ($itens as $item) {
                    $conversoes[$item->insumo_id] ??= ConversoesDoInsumo::de($item->insumo_id);
                    $fator = $conversoes[$item->insumo_id]->fator('item', $item->id);
                    $tira[$item->id] = [$conversoes[$item->insumo_id]->quantidadeHoje($item->id, $item->quantidade), $fator];
                }

                // INV-035: o que já foi usado não volta ao estoque.
                foreach ($itens as $item) {
                    $insumo = $insumos[$item->insumo_id];
                    [$quantidade, $fator] = $tira[$item->id];
                    if ((float) $insumo->quantidade < $quantidade) {
                        // Com conversão no meio, o número já sai na unidade de agora (LP27).
                        $trouxe = $fator == 1.0 ? UnidadeDoInsumo::numero($quantidade) : UnidadeDoInsumo::quantidade($quantidade, $insumo->unidade);
                        throw new DomainException(
                            "Não dá para desfazer: o insumo {$insumo->nome} tem ".UnidadeDoInsumo::quantidade($insumo->quantidade, $insumo->unidade)
                            ." no estoque e esta compra trouxe {$trouxe}. O que já foi usado não volta ao estoque."
                        );
                    }
                }

                foreach ($itens as $item) {
                    $insumo = $insumos[$item->insumo_id];
                    $insumo->quantidade = round((float) $insumo->quantidade - $tira[$item->id][0], 2);
                    $referencias = $this->referenciasDaCompraMaisRecente($insumo, $compra->id, $conversoes[$item->insumo_id]);
                    $insumo->valor_referencia = $referencias['valor'];
                    $insumo->preco_embalagem_referencia = $referencias['preco_embalagem'];
                    $insumo->save();
                }

                $diaDaCompra = $compra->data_compra->format('Y-m-d');
                $contasDoImposto = ObrigacaoFinanceira::where('compra_insumo_id', $compra->id)->where('imposto', true)->pluck('id')->all();
                $impostos = $contasDoImposto === [] ? collect()
                    : DB::table('formas_pagamento')->whereIn('obrigacao_financeira_id', $contasDoImposto)->orderBy('id')->lockForUpdate()->get();
                if ($segura = FatoQueSegura::parcelaQueSegura($contasDoImposto, $diaDaCompra)) {
                    throw new RecusaPorFato(FraseDoFato::de($segura, 'compra'), $segura);
                }

                $desfeita = CompraInsumoDesfeita::create([
                    'fazenda_id' => $fazendaId,
                    'compra_insumo_id' => $compra->id,
                    'usuario_id' => $usuarioId,
                    'chave_idempotencia' => $chaveIdempotencia,
                ]);

                $valor = round((float) $compra->valor_total + (float) $impostos->whereNotNull('pago_em')->sum('valor_liquidado_reais'), 2);
                $pendentes = $impostos->filter(fn ($p) => $p->pago_em === null && $p->cancelada_em === null)->pluck('id')->all();
                if ($pendentes !== []) {
                    DB::table('formas_pagamento')->whereIn('id', $pendentes)->update(['cancelada_em' => now(), 'updated_at' => now()]);
                }
                $obrigacao = ObrigacaoFinanceira::create([
                    'fazenda_id' => $fazendaId,
                    'compra_insumo_desfeita_id' => $desfeita->id,
                    'direcao' => 'a_receber',
                    'valor' => $valor,
                ]);

                $this->criarFormaPagamentoAVista($obrigacao, $valor, $diaDaCompra, $usuarioId);

                $this->registrarEvento('compra_insumo_desfeita', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'compra_insumo_desfeita', 'compra_insumo_id' => $compra->id,
                    'compra_insumo_desfeita_id' => $desfeita->id, 'fazenda_id' => $fazendaId,
                    'valor' => $valor,
                    'itens' => $itens->map(fn ($i) => ['insumo_id' => $i->insumo_id, 'quantidade' => (float) $i->quantidade])->all(),
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'desfeita' => $desfeita, 'compra' => $compra];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->pelaChave($fazendaId, $chaveIdempotencia))) {
                return ['reenvio_detectado' => true, 'desfeita' => $existente, 'compra' => $existente->compraInsumo];
            }
            throw $e;
        }
    }

    private function pelaChave(int $fazendaId, string $chave): ?CompraInsumoDesfeita
    {
        return CompraInsumoDesfeita::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
    }

    /**
     * As duas referências da compra mais recente do insumo que não esteja desfeita (nem seja esta), na unidade de agora (LP22, LP38):
     *  - o valor por unidade: o valor unitário dela dividido pelo fator; 0 sem nenhuma compra;
     *  - o preço da embalagem, se o insumo vem em embalagem: o da compra, se ela veio em embalagens do tamanho de agora; numa compra de antes
     *    da conversão, `round(valor_unitario × quantidade_por_embalagem / fator, 2)`; nulo se ela foi solta ou a embalagem tinha outro tamanho.
     *
     * @return array{valor: float, preco_embalagem: ?float}
     */
    private function referenciasDaCompraMaisRecente(Insumo $insumo, int $compraDesfeitaId, ConversoesDoInsumo $conversoes): array
    {
        $item = DB::table('compra_insumo_itens as i')
            ->join('compras_insumo as c', 'c.id', '=', 'i.compra_insumo_id')
            ->leftJoin('compras_insumo_desfeitas as d', 'd.compra_insumo_id', '=', 'c.id')
            ->where('i.insumo_id', $insumo->id)
            ->where('c.id', '!=', $compraDesfeitaId)
            ->whereNull('d.id')
            ->orderByDesc('c.data_compra')
            ->orderByDesc('c.id')
            ->first(['i.id', 'i.compra_insumo_id', 'c.imposto_pago', 'i.quantidade', 'i.valor_unitario', 'i.quantidade_embalagens', 'i.preco_embalagem']);

        if ($item === null) {
            return ['valor' => 0.0, 'preco_embalagem' => null];
        }

        $fator = $conversoes->fator('item', (int) $item->id);
        $valor = round($this->custoPorUnidade($item) / $fator, 2);
        $porEmbalagem = $insumo->quantidade_por_embalagem === null ? null : (float) $insumo->quantidade_por_embalagem;

        $preco = null;
        if ($porEmbalagem !== null) {
            if ($item->preco_embalagem !== null && $item->quantidade_embalagens) {
                $tamanho = (float) $item->quantidade / (float) $item->quantidade_embalagens;
                $preco = abs($tamanho - $porEmbalagem) < 0.005 ? (float) $item->preco_embalagem : null;
            } elseif ($fator != 1.0) {
                $preco = round((float) $item->valor_unitario * $porEmbalagem / $fator, 2);
            }
        }

        return ['valor' => $valor, 'preco_embalagem' => $preco];
    }

    /** O custo por unidade daquela compra, na unidade dela: com imposto (IM3), o mesmo cálculo do registro. */
    private function custoPorUnidade(object $item): float
    {
        if ($item->imposto_pago === null) {
            return (float) $item->valor_unitario;
        }

        $itens = DB::table('compra_insumo_itens')->where('compra_insumo_id', $item->compra_insumo_id)->orderBy('id')->get();
        $parte = ImpostoNaCompra::partesDosItens($item->imposto_pago, $itens)[(int) $item->id];
        $centavos = ImpostoNaCompra::centavosDoItem($item->quantidade_embalagens, $item->preco_embalagem, $item->quantidade, $item->valor_unitario);

        return round(($centavos + $parte) / 100 / (float) $item->quantidade, 2);
    }

    // Mesmo caminho da compra: à vista nasce já paga e emite forma_pagamento_liquidada.
    private function criarFormaPagamentoAVista(ObrigacaoFinanceira $obrigacao, float $valor, string $data, int $usuarioId): FormaPagamento
    {
        $forma = FormaPagamento::create([
            'obrigacao_financeira_id' => $obrigacao->id,
            'nome' => 'à vista',
            'unidade' => 'dinheiro',
            'valor' => $valor,
            'data' => $data,
            'vencimento' => $data,
            'pago_em' => $data,
            'valor_liquidado_reais' => $valor,
        ]);

        $this->registrarEvento('forma_pagamento_liquidada', $obrigacao->fazenda_id, "forma-pagamento-{$forma->id}", FormaPagamento::payloadDaLiquidacao($forma), $usuarioId);

        return $forma;
    }
}
