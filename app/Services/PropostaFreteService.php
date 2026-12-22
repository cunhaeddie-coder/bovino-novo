<?php

namespace App\Services;

use App\Models\Motorista;
use App\Models\OrdemFrete;
use App\Models\PropostaFrete;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * VERTICAL-FRETE-LOGISTICA.md §3/§4, pacote 6 da etapa 4 (DE15): o lance do motorista aprovado (INV-042) e a contratação.
 *
 * Um lance pendente por motorista e pedido (o `UNIQUE` do banco); o motorista retira e dá outro enquanto o pedido está aberto.
 * O reenvio do lance vale pela `chave_idempotencia` do motorista (LFR3). A ordem das travas é a mesma em todas as ações (LFR11): o
 * pedido, o lance, o motorista e, por último, as parcelas. A INV-042 fica presa à trava do motorista, contra o reprovar.
 */
class PropostaFreteService
{
    use RegistraEventoDominio;

    private const FRASE_NAO_ABERTO = 'Este pedido não está mais aberto.';

    private const FRASE_DATA_PASSOU = 'A data deste pedido já passou, e ninguém foi contratado. Cancele o pedido ou peça de novo.';

    private const FRASE_NAO_APROVADO = 'Seu cadastro de motorista ainda não foi aprovado.';

    public function __construct(private readonly EmailsDoFrete $emails) {}

    /** @return array{reenvio_detectado: bool, proposta: PropostaFrete} */
    public function darLance(int $usuarioId, int $ordemFreteId, float $valorProposto, string $chaveIdempotencia): array
    {
        if ($valorProposto <= 0) {
            throw new DomainException('O lance tem de ser maior que zero.');
        }
        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        $previo = Motorista::where('usuario_id', $usuarioId)->first();
        if (! $previo) {
            throw new DomainException(self::FRASE_NAO_APROVADO);
        }

        if ($existente = $this->pelaChave($previo->id, $chaveIdempotencia)) {
            return ['reenvio_detectado' => true, 'proposta' => $this->conferirReenvio($existente, $ordemFreteId, $valorProposto)];
        }

        // O pedido que não existe, o que fechou e o que a data passou recebem a mesma recusa (INV-029, LFR6).
        $ordemPrevia = OrdemFrete::find($ordemFreteId);
        if (! $ordemPrevia) {
            throw new DomainException(self::FRASE_NAO_ABERTO);
        }
        $hoje = HojeDaFazenda::de($ordemPrevia->fazenda_id);

        try {
            $resultado = DB::transaction(function () use ($usuarioId, $ordemFreteId, $valorProposto, $chaveIdempotencia, $previo, $hoje) {
                $ordem = OrdemFrete::lockForUpdate()->find($ordemFreteId);
                if (! $ordem || $ordem->status !== 'aguardando_lance' || ! $this->aberto($ordem, $hoje)) {
                    throw new DomainException(self::FRASE_NAO_ABERTO);
                }

                // INV-042 — o motorista trava depois do pedido e antes de gravar, contra uma reprovação concorrente.
                $motorista = Motorista::where('id', $previo->id)->lockForUpdate()->first();
                if (! $motorista || $motorista->status !== 'aprovado') {
                    throw new DomainException(self::FRASE_NAO_APROVADO);
                }

                // O mesmo lance pedido de novo ao mesmo tempo (a chave é a mesma): sob a trava, o que o outro gravou é o reenvio, não um segundo lance.
                if ($existente = $this->pelaChave($motorista->id, $chaveIdempotencia)) {
                    return ['reenvio_detectado' => true, 'proposta' => $this->conferirReenvio($existente, $ordem->id, $valorProposto)];
                }

                if (PropostaFrete::where('ordem_frete_id', $ordem->id)->where('motorista_id', $motorista->id)->where('status', 'pendente')->exists()) {
                    throw new DomainException('Você já tem um lance neste pedido. Retire o lance antes de dar outro.');
                }

                $lance = PropostaFrete::create([
                    'ordem_frete_id' => $ordem->id, 'motorista_id' => $motorista->id, 'valor_proposto' => $valorProposto,
                    'status' => 'pendente', 'chave_idempotencia' => $chaveIdempotencia,
                ]);

                // A chave que o motorista manda nunca entra no UNIQUE de `eventos_dominio`: a do evento é feita aqui.
                $this->registrarEvento('lance_frete_dado', $ordem->fazenda_id, "proposta-frete-{$lance->id}:lance", [
                    'ordem_frete_id' => $ordem->id, 'proposta_id' => $lance->id, 'valor_proposto' => (float) $valorProposto,
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'proposta' => $lance];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000') {
                if ($existente = $this->pelaChave($previo->id, $chaveIdempotencia)) {
                    return ['reenvio_detectado' => true, 'proposta' => $this->conferirReenvio($existente, $ordemFreteId, $valorProposto)];
                }
                // O outro lance ao mesmo tempo, com outra chave: o UNIQUE do lance pendente segurou.
                throw new DomainException('Você já tem um lance neste pedido. Retire o lance antes de dar outro.');
            }
            throw $e;
        }

        if (! $resultado['reenvio_detectado']) {
            $this->emails->novoLance($resultado['proposta']);
        }

        return $resultado;
    }

    /**
     * O motorista retira o próprio lance pendente. Idempotente pelo estado.
     *
     * @return array{reenvio_detectado: bool, proposta: PropostaFrete}
     */
    public function retirar(int $usuarioId, int $propostaId): array
    {
        $previa = PropostaFrete::whereHas('motorista', fn ($q) => $q->where('usuario_id', $usuarioId))->find($propostaId);
        if (! $previa) {
            throw new DomainException('Este lance não foi encontrado.');
        }
        $fazendaId = (int) OrdemFrete::where('id', $previa->ordem_frete_id)->value('fazenda_id');

        return DB::transaction(function () use ($usuarioId, $previa, $fazendaId) {
            // O pedido primeiro, depois o lance (LFR11).
            $ordem = OrdemFrete::lockForUpdate()->findOrFail($previa->ordem_frete_id);
            $lance = PropostaFrete::lockForUpdate()->findOrFail($previa->id);

            if ($lance->status === 'retirada') {
                return ['reenvio_detectado' => true, 'proposta' => $lance];
            }
            if ($lance->status !== 'pendente') {
                throw new DomainException('Este lance não pode mais ser retirado.');
            }

            $lance->update(['status' => 'retirada', 'retirada_em' => now()]);

            $this->registrarEvento('lance_frete_retirado', $fazendaId, "proposta-frete-{$lance->id}:retirada", [
                'ordem_frete_id' => $ordem->id, 'proposta_id' => $lance->id,
            ], $usuarioId);

            return ['reenvio_detectado' => false, 'proposta' => $lance->fresh()];
        });
    }

    /**
     * Contratar o lance (FFR1). Idempotente pelo estado: o pedido já contratado com o mesmo lance responde como reenvio.
     *
     * @return array{reenvio_detectado: bool, ordem_frete: OrdemFrete, proposta: PropostaFrete}
     */
    public function aceitarProposta(int $usuarioId, int $ordemFreteId, int $propostaId, string $vencimento): array
    {
        $ordemInicial = OrdemFrete::find($ordemFreteId);
        app(Acesso::class)->garantirOperarRegistro($usuarioId, $ordemInicial?->fazenda_id);

        $hoje = HojeDaFazenda::de($ordemInicial->fazenda_id);

        $resultado = DB::transaction(function () use ($usuarioId, $ordemFreteId, $propostaId, $vencimento, $hoje) {
            // 1. O pedido: contra 2 contratações, contratar × cancelar e contratar × desfazer.
            $ordem = OrdemFrete::lockForUpdate()->findOrFail($ordemFreteId);

            // 2. O motorista do lance, lido sem trava (a trava do lance só vem depois da dele): o reprovar trava o motorista e depois os
            //    lances dele, então quem trava o lance e espera o motorista faria a volta (deadlock). O lance se confere no pedido.
            $motoristaId = DB::table('propostas_frete')->where('id', $propostaId)->where('ordem_frete_id', $ordem->id)->value('motorista_id');
            if ($motoristaId === null) {
                throw new DomainException('Este lance não existe neste pedido.');
            }

            // INV-042: o reprovado depois do lance não se contrata (LFR5).
            $motorista = Motorista::where('id', $motoristaId)->lockForUpdate()->first();
            $proposta = PropostaFrete::lockForUpdate()->find($propostaId);

            if (in_array($ordem->status, ['aceita', 'concluida'], true)) {
                if ($proposta->status === 'aceita') {
                    return ['reenvio_detectado' => true, 'ordem_frete' => $ordem, 'proposta' => $proposta, 'nao_escolhidos' => []];
                }
                $nome = (string) $ordem->motorista()->first()?->usuario()->value('nome');
                throw new DomainException("Este pedido já foi contratado com {$nome}.");
            }
            if ($ordem->status !== 'aguardando_lance') {
                throw new DomainException('Este pedido foi cancelado e não pode mais ser contratado.');
            }
            // FR1: o pedido com a data passada não recebe lance nem se contrata; no próprio dia ainda vale. O reenvio de uma contratação
            // já feita respondeu acima, e o pedido antigo, sem a data, segue como era.
            if ($ordem->data_desejada !== null && $ordem->data_desejada->format('Y-m-d') < $hoje->data()) {
                throw new DomainException(self::FRASE_DATA_PASSOU);
            }
            if ($proposta->status === 'retirada') {
                throw new DomainException('Este lance foi retirado pelo motorista.');
            }
            if ($proposta->status !== 'pendente') {
                throw new DomainException('Este lance não vale mais.');
            }

            if (! $motorista || $motorista->status !== 'aprovado') {
                throw new DomainException('Este motorista não está mais liberado no Bovino. Escolha outro lance.');
            }

            $naoEscolhidos = PropostaFrete::where('ordem_frete_id', $ordem->id)->where('id', '!=', $proposta->id)->where('status', 'pendente')->orderBy('id')->lockForUpdate()->get();

            $ordem->update([
                'status' => 'aceita',
                'motorista_id' => $proposta->motorista_id,
                'valor_frete' => $proposta->valor_proposto,
                'aceita_em' => now(),
            ]);

            $proposta->update(['status' => 'aceita']);
            foreach ($naoEscolhidos as $outro) {
                $outro->update(['status' => 'recusada']);
            }

            // 3. As parcelas e o evento (a trava da fazenda por último).
            app(OrdemFreteService::class)->registrarEfeitosDeAceite($usuarioId, $ordem->fresh(), $vencimento, $hoje);

            return ['reenvio_detectado' => false, 'ordem_frete' => $ordem->fresh(), 'proposta' => $proposta->fresh(), 'nao_escolhidos' => $naoEscolhidos];
        });

        if (! $resultado['reenvio_detectado']) {
            $this->emails->contratado($resultado['ordem_frete']);
            $this->emails->naoEscolhidos($resultado['ordem_frete'], $resultado['nao_escolhidos']);
        }

        return ['reenvio_detectado' => $resultado['reenvio_detectado'], 'ordem_frete' => $resultado['ordem_frete'], 'proposta' => $resultado['proposta']];
    }

    /** O pedido completo e com a data de hoje da fazenda dele em diante (LFR7); o antigo, sem os campos novos, nunca está aberto. */
    private function aberto(OrdemFrete $ordem, HojeDaFazenda $hoje): bool
    {
        return $ordem->cabecas !== null && $ordem->data_desejada !== null && $ordem->data_desejada->format('Y-m-d') >= $hoje->data();
    }

    private function pelaChave(int $motoristaId, string $chave): ?PropostaFrete
    {
        return PropostaFrete::where('motorista_id', $motoristaId)->where('chave_idempotencia', $chave)->first();
    }

    private function conferirReenvio(PropostaFrete $existente, int $ordemFreteId, float $valor): PropostaFrete
    {
        if ((int) $existente->ordem_frete_id !== $ordemFreteId || round((float) $existente->valor_proposto, 2) !== round($valor, 2)) {
            throw new DomainException('A chave de reenvio já pertence a outro lance: nenhum efeito aplicado.');
        }

        return $existente;
    }
}
