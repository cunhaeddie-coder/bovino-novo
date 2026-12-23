<?php

namespace App\Services;

use App\Models\Anuncio;
use App\Models\EnvioDeVerificacao;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Negociacao;
use App\Models\SuspensaoDeVerificacao;
use App\Models\Usuario;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\MotivoDaSuspensao;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A suspensão e a reativação da verificação (SV1, VP1; DQ13-R). Só a equipe Bovino: hoje pelos comandos `verificacoes:*`, na
 * etapa 6 pelo painel.
 *
 * Ordem das travas: conta de quem suspende (compartilhada), titular, todos os anúncios de uma vez em ordem de id, as
 * negociações, as fazendas em ordem de id. As primeiras leituras comuns vêm depois da trava do titular (nenhum anúncio do
 * titular e nenhuma proposta dele nascem com ele travado). A proposta de outra fazenda num anúncio dele pode nascer até a trava
 * do anúncio: por isso essas se leem com trava, depois dos anúncios.
 */
class SuspensaoDaVerificacao
{
    use RegistraEventoDominio;

    public const SO_A_APROVADA = 'Só se suspende uma verificação aprovada.';

    public const SO_A_SUSPENSA = 'Só se reativa uma verificação suspensa.';

    public const SO_A_EQUIPE = 'Só uma conta da equipe Bovino suspende ou reativa uma verificação.';

    public function suspender(int $administradorId, int $titularId, string $motivo): SuspensaoDeVerificacao
    {
        $this->garantirEquipe($administradorId);
        if (! MotivoDaSuspensao::valido($motivo)) {
            throw new DomainException('Motivo inválido. Use um destes: '.implode(', ', array_keys(MotivoDaSuspensao::TEXTOS)).'.');
        }

        $suspensao = DB::transaction(function () use ($administradorId, $titularId, $motivo) {
            $travas = app(Travas::class);
            $travas->contaCompartilhada($administradorId);
            $travas->titular($titularId) ?? throw new DomainException('Titular não encontrado.');

            $envio = EnvioDeVerificacao::where('titular_id', $titularId)->orderByDesc('id')->first();
            if (Kyc::where('titular_id', $titularId)->value('status') !== 'aprovado' || $envio === null) {
                throw new DomainException(self::SO_A_APROVADA);
            }

            $idsDasFazendas = Fazenda::where('titular_id', $titularId)->pluck('id')->all();
            $noAr = Anuncio::whereIn('fazenda_id', $idsDasFazendas)->where('status', 'ativo')->pluck('id')->all();
            // SQ1: as propostas abertas que as fazendas do titular fizeram (id da negociação => id do anúncio).
            $feitas = Negociacao::whereIn('fazenda_compradora_id', $idsDasFazendas)->whereIn('status', ['proposta', 'aceita'])
                ->pluck('anuncio_id', 'id');

            $anuncios = $travas->anuncios([...$noAr, ...$feitas->values()->all()]);
            // `filter` mantém as chaves pelo id; o `only` do Eloquent as perderia.
            $retirar = $anuncios->filter(fn (Anuncio $a) => in_array($a->id, $noAr) && $a->status === 'ativo');
            $abertas = $retirar->map(fn (Anuncio $a) => $travas->negociacoesAbertasDoAnuncio($a->id, 0));
            $semMotivo = $feitas->reject(fn ($anuncioId) => $retirar->has((int) $anuncioId))->keys()->sort()
                ->map(fn ($id) => $travas->negociacao((int) $id))
                ->filter(fn (?Negociacao $n) => $n !== null && in_array($n->status, ['proposta', 'aceita'], true))
                ->values();

            $compradoras = $abertas->flatten(1)->concat($semMotivo)->pluck('fazenda_compradora_id')->all();
            $fazendas = $this->doTitular($travas->fazendas([...$idsDasFazendas, ...$compradoras]), $titularId);

            $suspensao = SuspensaoDeVerificacao::create([
                'titular_id' => $titularId,
                'envio_id' => $envio->id,
                'motivo' => $motivo,
                'suspensa_em' => now(),
                'suspensa_por_usuario_id' => $administradorId,
            ]);
            Kyc::where('titular_id', $titularId)->update(['status' => 'suspenso']);

            foreach ($fazendas as $fazenda) {
                $this->registrarEvento('verificacao_suspensa', $fazenda->id, "titular-{$titularId}-suspenso-{$suspensao->id}", [
                    'tipo' => 'verificacao_suspensa', 'titular_id' => $titularId, 'suspensao_id' => $suspensao->id, 'motivo' => $motivo,
                ], $administradorId);
            }

            $anunciosDoAr = app(AnuncioService::class);
            foreach ($retirar as $anuncio) {
                $anunciosDoAr->retirar($anuncio, $abertas[$anuncio->id], $administradorId, ['motivo' => $motivo, 'suspensao_id' => $suspensao->id]);
            }

            $negociacoes = app(NegociacaoService::class);
            foreach ($semMotivo as $negociacao) {
                $negociacoes->cancelarTravada($negociacao, null, $administradorId);
            }

            return $suspensao;
        }, 3);

        // Depois do commit, fora da transação: o e-mail que falha não desfaz a suspensão.
        app(EmailsDaVerificacao::class)->suspensa($suspensao);

        return $suspensao;
    }

    /** Só devolve a verificação: o anúncio retirado e a proposta cancelada não voltam. */
    public function reativar(int $administradorId, int $titularId): SuspensaoDeVerificacao
    {
        $this->garantirEquipe($administradorId);

        return DB::transaction(function () use ($administradorId, $titularId) {
            $travas = app(Travas::class);
            $travas->contaCompartilhada($administradorId);
            $travas->titular($titularId) ?? throw new DomainException('Titular não encontrado.');

            $suspensao = SuspensaoDeVerificacao::where('titular_id', $titularId)->whereNull('reativada_em')->orderByDesc('id')->first();
            if (Kyc::where('titular_id', $titularId)->value('status') !== 'suspenso' || $suspensao === null) {
                throw new DomainException(self::SO_A_SUSPENSA);
            }

            $fazendas = $this->doTitular($travas->fazendas(Fazenda::where('titular_id', $titularId)->pluck('id')->all()), $titularId);

            $suspensao->update(['reativada_em' => now(), 'reativada_por_usuario_id' => $administradorId]);
            Kyc::where('titular_id', $titularId)->update(['status' => 'aprovado']);

            foreach ($fazendas as $fazenda) {
                $this->registrarEvento('verificacao_reativada', $fazenda->id, "titular-{$titularId}-reativado-{$suspensao->id}", [
                    'tipo' => 'verificacao_reativada', 'titular_id' => $titularId, 'suspensao_id' => $suspensao->id,
                ], $administradorId);
            }

            return $suspensao;
        }, 3);
    }

    /** As fazendas do titular entre as travadas: o `titular_id` e o `apagada_em` se conferem na linha. */
    private function doTitular(Collection $travadas, int $titularId): Collection
    {
        return $travadas->filter(fn (Fazenda $f) => (int) $f->titular_id === $titularId && $f->apagada_em === null)->values();
    }

    private function garantirEquipe(int $usuarioId): void
    {
        if (! Usuario::whereKey($usuarioId)->where('eh_administrador', true)->exists()) {
            throw new DomainException(self::SO_A_EQUIPE);
        }
    }
}
