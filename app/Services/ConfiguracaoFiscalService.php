<?php

namespace App\Services;

use App\Models\EventoDominio;
use App\Models\ResponsavelFiscal;
use App\Models\TaxaDaVendaHistorico;
use App\Models\Venda;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\DiaDoNegocio;
use App\Support\Fiscal\TaxaDaVenda;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A taxa da venda com histórico (IM1, DQ10; antes, o Vertical 29). Cada gravação é uma linha nova em `taxas_da_venda`; mudar a taxa
 * não muda nenhum lançamento fiscal gravado (INV-062). O `responsavel_fiscal` continua (INV-063) e é a linha que a venda e a
 * gravação travam; a `taxa_venda_animal` dele não é mais lida nem escrita.
 */
class ConfiguracaoFiscalService
{
    use RegistraEventoDominio;

    private const EVENTO = 'taxa_da_venda_definida';

    /**
     * A leitura do cartão das Configurações (o dono e o gerente): a taxa em vigor hoje, as marcadas para depois e o histórico.
     *
     * @return array{atual: ?array<string, mixed>, proximas: list<array<string, mixed>>, historico: list<array<string, mixed>>}
     */
    public function ler(int $usuarioId, int $fazendaId): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        $hoje = HojeDaFazenda::de($fazendaId)->data();

        $linhas = TaxaDaVendaHistorico::with('usuario:id,nome')->where('fazenda_id', $fazendaId)->orderByDesc('id')->get();

        // A que vale em cada dia é a mais nova daquele dia: as outras foram trocadas por ela (as linhas vêm da mais nova à mais velha).
        $valendo = [];
        $historico = [];
        foreach ($linhas as $linha) {
            $dia = substr((string) $linha->vale_a_partir_de, 0, 10);
            $trocadaPor = isset($valendo[$dia]) ? $valendo[$dia]->usuario?->nome : null;
            $valendo[$dia] ??= $linha;
            $historico[] = $this->apresentar($linha) + ['trocada_no_mesmo_dia_por' => $trocadaPor];
        }
        ksort($valendo);

        $atual = TaxaDaVenda::em($fazendaId, $hoje);

        return [
            'atual' => $atual === null ? null : $this->apresentar($atual->load('usuario:id,nome')),
            'proximas' => array_values(array_map(
                fn (TaxaDaVendaHistorico $l) => $this->apresentar($l),
                array_filter($valendo, fn (string $dia) => $dia > $hoje, ARRAY_FILTER_USE_KEY),
            )),
            'historico' => $historico,
        ];
    }

    /**
     * Só o dono. A taxa é a fração (0.015 = 1,5%), de 0 a 30% com até duas casas na porcentagem (TX1), e o "Vale a partir de" vai até
     * um ano à frente (TX2). O reenvio com a mesma chave devolve a linha já gravada (INV-028), achada pelo evento.
     *
     * @return array{reenvio_detectado: bool, taxa: array<string, mixed>, vendas_ja_lancadas: list<array<string, mixed>>}
     */
    public function definirTaxa(int $usuarioId, int $fazendaId, float $taxa, string $valeAPartirDe, string $quemPagaPadrao, string $chaveIdempotencia): array
    {
        app(Acesso::class)->garantirDono($usuarioId, $fazendaId);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }
        if ($linha = $this->linhaDaChave($fazendaId, $chaveIdempotencia)) {
            return $this->resposta(true, $fazendaId, $linha);
        }

        $emDecimosDeMilesimo = $taxa * 10000;
        if ($taxa < 0 || $taxa > 0.30 || abs($emDecimosDeMilesimo - round($emDecimosDeMilesimo)) > 1e-6) {
            throw new DomainException('Use uma porcentagem de 0 a 30, com até duas casas.');
        }
        if (! in_array($quemPagaPadrao, ['comprador', 'vendedor'], true)) {
            throw new DomainException('Quem paga o imposto?');
        }
        $dia = DiaDoNegocio::ler($valeAPartirDe);
        // O horário (DAr13) é leitura comum: antes da transação.
        $limite = HojeDaFazenda::de($fazendaId)->dia()->addYearNoOverflow()->format('Y-m-d');
        if ($dia > $limite) {
            throw new DomainException('Escolha uma data até '.Carbon::createFromFormat('!Y-m-d', $limite)->format('d/m/Y').'.');
        }

        try {
            // Sem a linha do Responsável Fiscal, duas primeiras gravações juntas podem dar impasse (1213): repete.
            [$reenvio, $linha] = DB::transaction(function () use ($usuarioId, $fazendaId, $taxa, $dia, $quemPagaPadrao, $chaveIdempotencia) {
                // DQ10: a trava do Responsável Fiscal antes de tudo. Sem a linha, ela é criada aqui: a venda que não a achou
                // travou o intervalo, e a inserção espera a venda terminar. Nenhuma leitura comum antes disto.
                if (app(Travas::class)->responsavelFiscalParaMudar($fazendaId) === null) {
                    ResponsavelFiscal::create(['fazenda_id' => $fazendaId, 'usuario_id' => $usuarioId]);
                }
                if ($gravada = $this->linhaDaChave($fazendaId, $chaveIdempotencia)) {
                    return [true, $gravada];
                }

                $linha = TaxaDaVendaHistorico::create([
                    'fazenda_id' => $fazendaId, 'taxa' => number_format($taxa, 4, '.', ''), 'vale_a_partir_de' => $dia,
                    'quem_paga_padrao' => $quemPagaPadrao, 'usuario_id' => $usuarioId,
                ]);
                $this->registrarEvento(self::EVENTO, $fazendaId, $chaveIdempotencia, [
                    'tipo' => self::EVENTO, 'fazenda_id' => $fazendaId, 'taxa_da_venda_id' => $linha->id,
                    'taxa' => number_format($taxa, 4, '.', ''), 'vale_a_partir_de' => $dia, 'quem_paga_padrao' => $quemPagaPadrao,
                ], $usuarioId);

                return [false, $linha];
            }, 3);
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($linha = $this->linhaDaChave($fazendaId, $chaveIdempotencia))) {
                return $this->resposta(true, $fazendaId, $linha);
            }
            throw $e;
        }

        return $this->resposta($reenvio, $fazendaId, $linha);
    }

    /** A linha que esta chave já gravou, pelo evento (a tabela não tem coluna de chave). A chave de outra operação é recusada. */
    private function linhaDaChave(int $fazendaId, string $chave): ?TaxaDaVendaHistorico
    {
        $evento = EventoDominio::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave.':evento')->first();
        if ($evento === null) {
            return null;
        }
        if ($evento->tipo !== self::EVENTO) {
            throw new DomainException('A chave de reenvio já pertence a outra operação: nenhum efeito aplicado.');
        }

        return TaxaDaVendaHistorico::where('fazenda_id', $fazendaId)->findOrFail($evento->payload['taxa_da_venda_id']);
    }

    /** @return array{reenvio_detectado: bool, taxa: array<string, mixed>, vendas_ja_lancadas: list<array<string, mixed>>} */
    private function resposta(bool $reenvio, int $fazendaId, TaxaDaVendaHistorico $linha): array
    {
        return [
            'reenvio_detectado' => $reenvio,
            'taxa' => $this->apresentar($linha->load('usuario:id,nome')),
            'vendas_ja_lancadas' => $this->vendasJaLancadas($fazendaId, $linha),
        ];
    }

    /**
     * As vendas que a frase da IM1 conta: as ativas (a versão atual, nem anulada nem desfeita) com o dia a partir do "Vale a partir
     * de" e a taxa gravada diferente da nova. Sem taxa gravada conta como 0.
     *
     * @return list<array{id: int, data_venda: string, valor_bruto: string, taxa_aplicada: ?string, imposto: string}>
     */
    private function vendasJaLancadas(int $fazendaId, TaxaDaVendaHistorico $linha): array
    {
        $vendas = Venda::atuais()->where('fazenda_id', $fazendaId)->where('anulacao', false)
            ->where('data_venda', '>=', substr((string) $linha->vale_a_partir_de, 0, 10).' 00:00:00')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', 'vendas.id')->where('desfazeres.tipo', 'venda'))
            ->orderBy('data_venda')->orderBy('id')->get();
        $taxas = DB::table('lancamentos_fiscais')->whereIn('venda_id', $vendas->pluck('id')->all())->pluck('taxa_aplicada', 'venda_id');

        return $vendas
            ->filter(fn (Venda $v) => round((float) ($taxas[$v->id] ?? 0), 4) !== round((float) $linha->taxa, 4))
            ->map(fn (Venda $v) => [
                'id' => $v->id,
                'data_venda' => $v->data_venda->toDateString(),
                'valor_bruto' => $v->valor_bruto,
                'taxa_aplicada' => isset($taxas[$v->id]) ? number_format((float) $taxas[$v->id], 4, '.', '') : null,
                'imposto' => $v->deducao_fiscal,
            ])->values()->all();
    }

    /** @return array<string, mixed> */
    private function apresentar(TaxaDaVendaHistorico $linha): array
    {
        return [
            'id' => $linha->id,
            'taxa' => $linha->taxa,
            'vale_a_partir_de' => substr((string) $linha->vale_a_partir_de, 0, 10),
            'quem_paga_padrao' => $linha->quem_paga_padrao,
            'registrado_por' => $linha->usuario?->nome,
            'criado_em' => $linha->created_at?->toJSON(),
        ];
    }
}
