<?php

namespace App\Services\Desfazer;

use App\Exceptions\RecusaPorFato;
use App\Models\ComissaoPlataforma;
use App\Models\Desfazer;
use App\Models\OrdemFrete;
use App\Services\Acesso;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\EmailsDoFrete;
use App\Support\HojeDaFazenda;
use App\Support\ResumoDoFrete;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * E4-A6.09 (FM2 = A): desfazer a contratação do frete que não acontece. O pedido contratado e ainda não feito fecha como "contratação
 * desfeita" (`cancelada`, com o motorista gravado), a conta do frete fica cancelada, a comissão da plataforma fica com `cancelada_em`
 * (INV-043: o percentual congelado não muda), o motorista recebe o e-mail, e a linha em `desfazeres` (tipo `frete_contratacao`) e o
 * evento `ordem_frete_contratacao_desfeita` dizem quem fez. O pedido não se reabre: a comissão é uma por pedido, e o pedido novo nasce
 * pelo "Pedir de novo" do site.
 * Recusa, sem efeito: o pedido feito ("Feito em"), e a conta do frete já paga (a `RecusaPorFato` leva a parcela para o atalho).
 *
 * Ordem das travas (LFR11): o pedido, a obrigação e a parcela do frete, a comissão; só então as leituras comuns, e por último a trava
 * compartilhada da fazenda, no evento.
 */
class DesfazerContratacaoFreteService
{
    use RegistraEventoDominio;

    public function __construct(private readonly EmailsDoFrete $emails) {}

    /** @return array{reenvio_detectado: bool, desfazer: Desfazer, ordem_frete: OrdemFrete} */
    public function desfazer(int $usuarioId, int $fazendaId, int $ordemFreteId, string $chave, ?string $motivo = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->pelaChave($fazendaId, $chave, $ordemFreteId)) {
            return ['reenvio_detectado' => true, 'desfazer' => $existente, 'ordem_frete' => OrdemFrete::findOrFail($existente->registro_id)];
        }

        if (! OrdemFrete::where('id', $ordemFreteId)->where('fazenda_id', $fazendaId)->exists()) {
            throw new DomainException('Pedido não encontrado.');
        }

        $hoje = HojeDaFazenda::de($fazendaId);

        try {
            $resultado = DB::transaction(function () use ($usuarioId, $fazendaId, $ordemFreteId, $chave, $motivo, $hoje) {
                $ordem = OrdemFrete::where('id', $ordemFreteId)->where('fazenda_id', $fazendaId)->lockForUpdate()->firstOrFail();

                $obrigacao = DB::table('obrigacoes_financeiras')->where('ordem_frete_id', $ordem->id)->lockForUpdate()->first();
                $forma = $obrigacao === null ? null : DB::table('formas_pagamento')->where('obrigacao_financeira_id', $obrigacao->id)->orderBy('id')->lockForUpdate()->first();
                $comissao = ComissaoPlataforma::where('ordem_frete_id', $ordem->id)->lockForUpdate()->first();

                if ($ordem->status === 'cancelada' && $ordem->motorista_id !== null) {
                    $jaDesfeito = Desfazer::where('tipo', 'frete_contratacao')->where('registro_id', $ordem->id)->first();
                    throw new DomainException('Esta contratação já foi desfeita'.($jaDesfeito ? ' em '.ResumoDoFrete::dia($hoje->diaDe($jaDesfeito->created_at)) : '').'.');
                }
                if ($ordem->status === 'concluida') {
                    $dia = ResumoDoFrete::diaDaData($ordem->feito_em) ?? $hoje->diaDe($ordem->concluida_em);
                    throw new DomainException('Não dá para desfazer: este frete foi feito em '.ResumoDoFrete::dia($dia).'.');
                }
                if ($ordem->status !== 'aceita') {
                    throw new DomainException('Este pedido não está contratado.');
                }
                if ($forma !== null && $forma->pago_em !== null) {
                    $dia = substr((string) $forma->pago_em, 0, 10);

                    throw new RecusaPorFato(
                        'Não dá para desfazer: a conta deste frete foi paga em '.ResumoDoFrete::dia($dia).'. Desfaça o pagamento antes.',
                        ['tipo' => 'forma_pagamento', 'id' => (int) $forma->id, 'animal_id' => null, 'data' => $dia],
                    );
                }

                OrdemFrete::$desfazendoContratacao = true;
                try {
                    $ordem->update(['status' => 'cancelada', 'cancelada_em' => now()]);
                } finally {
                    OrdemFrete::$desfazendoContratacao = false;
                }
                if ($forma !== null) {
                    DB::table('formas_pagamento')->where('id', $forma->id)->update(['cancelada_em' => now(), 'updated_at' => now()]);
                }
                $comissao?->update(['cancelada_em' => now()]);

                $desfazer = Desfazer::create([
                    'fazenda_id' => $fazendaId,
                    'tipo' => 'frete_contratacao',
                    'registro_id' => $ordem->id,
                    'ocorrencia' => 1,
                    'usuario_id' => $usuarioId,
                    'motivo' => $motivo !== null && trim($motivo) !== '' ? $motivo : null,
                    'detalhe' => ['motorista_id' => (int) $ordem->motorista_id, 'forma_pagamento_ids' => $forma === null ? [] : [(int) $forma->id]],
                    'chave_idempotencia' => $chave,
                ]);

                $this->registrarEvento('ordem_frete_contratacao_desfeita', $fazendaId, $chave, [
                    'ordem_frete_id' => $ordem->id, 'motorista_id' => (int) $ordem->motorista_id, 'desfazer_id' => $desfazer->id,
                    'forma_pagamento_ids' => $forma === null ? [] : [(int) $forma->id], 'valor_frete' => (float) $ordem->valor_frete,
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'desfazer' => $desfazer, 'ordem_frete' => $ordem->fresh()];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->pelaChave($fazendaId, $chave, $ordemFreteId))) {
                return ['reenvio_detectado' => true, 'desfazer' => $existente, 'ordem_frete' => OrdemFrete::findOrFail($existente->registro_id)];
            }
            throw $e;
        }

        $this->emails->contratacaoDesfeita($resultado['ordem_frete']);

        return $resultado;
    }

    private function pelaChave(int $fazendaId, string $chave, int $ordemFreteId): ?Desfazer
    {
        $existente = Desfazer::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente && ($existente->tipo !== 'frete_contratacao' || (int) $existente->registro_id !== $ordemFreteId)) {
            throw new DomainException('A chave de reenvio já pertence a outro desfazer: nenhum efeito aplicado.');
        }

        return $existente;
    }
}
