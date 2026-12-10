<?php

namespace App\Services;

use App\Models\Arrendamento;
use App\Models\FormaPagamento;
use App\Models\ObrigacaoFinanceira;
use App\Models\Papel;
use App\Models\ParcelaArrendamento;
use App\Services\Concerns\ConfereFornecedorDaGravacao;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\HojeDaFazenda;
use Carbon\Carbon;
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

    public function registrar(int $usuarioId, int $fazendaId, int $fornecedorId, float $valorTotal, string $periodicidade, string $dataInicio, string $dataFim, string $chaveIdempotencia): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = Arrendamento::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
            return ['reenvio_detectado' => true, 'arrendamento' => $existente];
        }

        $this->fornecedorDaGravacao($fornecedorId, $fazendaId);

        if ($valorTotal <= 0) {
            throw new DomainException("Arrendamento exige valor_total positivo (recebido: {$valorTotal}).");
        }

        if (! in_array($periodicidade, ['mensal', 'anual'], true)) {
            throw new DomainException("periodicidade precisa ser 'mensal' ou 'anual' (recebido: {$periodicidade}).");
        }

        if (Carbon::parse($dataFim)->lessThanOrEqualTo(Carbon::parse($dataInicio))) {
            throw new DomainException('data_fim precisa ser posterior a data_inicio.');
        }

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $fornecedorId, $valorTotal, $periodicidade, $dataInicio, $dataFim, $chaveIdempotencia) {
                // DA3 — primeira leitura da transação: o fornecedor, com trava
                // compartilhada; se sumiu, "não encontrado", nunca erro de
                // chave estrangeira confundido com reenvio.
                $this->fornecedorDaGravacao($fornecedorId, $fazendaId, true);

                $arrendamento = Arrendamento::create([
                    'fazenda_id' => $fazendaId,
                    'fornecedor_id' => $fornecedorId,
                    'valor_total' => $valorTotal,
                    'periodicidade' => $periodicidade,
                    'data_inicio' => $dataInicio,
                    'data_fim' => $dataFim,
                    'chave_idempotencia' => $chaveIdempotencia,
                ]);

                $this->registrarEvento('arrendamento_registrado', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'arrendamento_registrado', 'arrendamento_id' => $arrendamento->id, 'fornecedor_id' => $fornecedorId,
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

    public function gerarProximaParcela(int $usuarioId, int $arrendamentoId): array
    {
        $arrendamento = Arrendamento::find($arrendamentoId);
        if (! $arrendamento) {
            throw new DomainException("Arrendamento #{$arrendamentoId} não encontrado.");
        }

        app(Acesso::class)->garantirOperar($usuarioId, $arrendamento->fazenda_id);

        $totalParcelas = $this->calcularNumeroTotalParcelas($arrendamento);
        $jaGeradas = ParcelaArrendamento::where('arrendamento_id', $arrendamentoId)->count();

        if ($jaGeradas >= $totalParcelas) {
            throw new DomainException("Arrendamento #{$arrendamentoId} já tem todas as {$totalParcelas} parcelas geradas.");
        }

        $numeroParcela = $jaGeradas + 1;
        $valorParcela = $numeroParcela === $totalParcelas
            ? round((float) $arrendamento->valor_total - round(((float) $arrendamento->valor_total / $totalParcelas), 2) * ($totalParcelas - 1), 2)
            : round((float) $arrendamento->valor_total / $totalParcelas, 2);

        $hoje = HojeDaFazenda::de($arrendamento->fazenda_id);

        try {
            return DB::transaction(function () use ($usuarioId, $arrendamento, $numeroParcela, $valorParcela, $hoje) {
                $parcela = ParcelaArrendamento::create([
                    'fazenda_id' => $arrendamento->fazenda_id,
                    'arrendamento_id' => $arrendamento->id,
                    'numero_parcela' => $numeroParcela,
                    'valor' => $valorParcela,
                    'data_geracao' => now(),
                ]);

                $obrigacao = ObrigacaoFinanceira::create([
                    'fazenda_id' => $arrendamento->fazenda_id,
                    'parcela_arrendamento_id' => $parcela->id,
                    'direcao' => 'a_pagar',
                    'valor' => $valorParcela,
                ]);

                $vencimento = $arrendamento->periodicidade === 'anual'
                    ? Carbon::parse($arrendamento->data_inicio)->addYears($numeroParcela)->toDateString()
                    : Carbon::parse($arrendamento->data_inicio)->addMonths($numeroParcela)->toDateString();

                FormaPagamento::create([
                    'obrigacao_financeira_id' => $obrigacao->id,
                    'nome' => "Parcela {$numeroParcela}",
                    'unidade' => 'dinheiro',
                    'valor' => $valorParcela,
                    'data' => $hoje->dia(),
                    'vencimento' => $vencimento,
                    'pago_em' => null,
                ]);

                $this->registrarEvento('parcela_arrendamento_gerada', $arrendamento->fazenda_id, "arrendamento:{$arrendamento->id}:parcela:{$numeroParcela}:evento", [
                    'tipo' => 'parcela_arrendamento_gerada', 'arrendamento_id' => $arrendamento->id,
                    'numero_parcela' => $numeroParcela, 'obrigacao_financeira_id' => $obrigacao->id,
                ], $usuarioId);

                return ['parcela' => $parcela];
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                return ['parcela' => ParcelaArrendamento::where('arrendamento_id', $arrendamento->id)->where('numero_parcela', $numeroParcela)->firstOrFail(), 'reenvio_detectado' => true];
            }
            throw $e;
        }
    }

    private function calcularNumeroTotalParcelas(Arrendamento $arrendamento): int
    {
        $inicio = Carbon::parse($arrendamento->data_inicio);
        $fim = Carbon::parse($arrendamento->data_fim);

        return max(1, $arrendamento->periodicidade === 'anual' ? $inicio->diffInYears($fim) : $inicio->diffInMonths($fim));
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
