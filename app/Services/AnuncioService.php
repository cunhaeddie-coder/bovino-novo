<?php

namespace App\Services;

use App\Models\Animal;
use App\Models\Anuncio;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Services\Rebanho\PendenciasDoRebanho;
use App\Support\Rebanho\ReservaDeVenda;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * VERTICAL-MARKETPLACE.md §10 / SCHEMA-CONTRATO-MARKETPLACE.md §10 —
 * Marketplace (Vertical 4, já fechado) nunca teve Service próprio pra
 * Anúncio, só Anuncio::create() direto. Reaberto pelo Vertical 23 (KYC):
 * publicar() é a primeira camada de autorização que a criação de um
 * Anúncio ganha — exige Kyc.status=aprovado do Titular da Fazenda
 * vendedora (INV-046). SCHEMA-CONTRATO-TITULAR.md §4 (reabertura):
 * checagem passa a resolver via fazenda.titular_id, nunca mais direto por
 * fazenda_id.
 */
class AnuncioService
{
    /** VP3 = A (aprovada): o valor de desmama do sexo não está nas Configurações. */
    public const CUSTO_PENDENTE_SEM_VALOR = '%s está com o custo pendente. Informe o valor de desmama nas Configurações antes de anunciar.';

    /** VP3 = A (derivada da CV1-F2 aprovada, "vender" trocado por "anunciar"): o valor do sexo já está nas Configurações. */
    public const CUSTO_PENDENTE_COM_VALOR = '%s está com o custo pendente. Use o valor de desmama das Configurações antes de anunciar.';

    public function publicar(int $usuarioId, int $fazendaId, float $precoTotal, array $animalIds, string $chaveIdempotencia): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        $this->garantirKycAprovado($fazendaId);

        // C12 (30/11/2026) — mesmo padrão de NegociacaoService::propor(): a
        // chave é escopada pela Fazenda e o reenvio devolve o anúncio já criado.
        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->buscarPorChave($fazendaId, $chaveIdempotencia)) {
            return ['reenvio_detectado' => true, 'anuncio' => $existente];
        }

        if ($precoTotal <= 0) {
            throw new DomainException("publicar exige preco_total positivo (recebido: {$precoTotal}).");
        }

        if (empty($animalIds)) {
            throw new DomainException('publicar exige ao menos 1 animal.');
        }

        // INV-029/INV-023 — só animais ativos da própria Fazenda (conferência
        // das invariantes, 27/10/2026: antes qualquer id era aceito, e a
        // vitrine mostrava o animal de outra Fazenda).
        $animalIds = array_values(array_unique($animalIds));
        $linhas = DB::table('animais')->whereIn('id', $animalIds)->orderBy('id')->get();
        $validos = $linhas->filter(fn (object $a) => (int) $a->fazenda_id === $fazendaId && $a->status === 'ativo');
        if ($validos->count() !== count($animalIds)) {
            throw new DomainException('Anúncio só aceita animais ativos da própria Fazenda: um ou mais animais pedidos são de outra Fazenda ou já saíram do rebanho.');
        }

        // DE18 (SV2 = A): o animal separado para venda ou na GTA emitida não se anuncia. Lê sem trava, como a conferência acima (o
        // anúncio não trava os animais); quem confirma a venda confere de novo, sob a trava, no núcleo da venda (LSV6).
        ReservaDeVenda::conferir($validos);

        // VP3 = A (DCV13): o animal com o custo pendente não se anuncia. Lê sem trava, como a conferência acima; o que ficar
        // pendente depois é pego na confirmação do vendedor (DCV14, DCV15).
        PendenciasDoRebanho::recusarCustoPendente($fazendaId, $validos, self::CUSTO_PENDENTE_SEM_VALOR, self::CUSTO_PENDENTE_COM_VALOR);

        try {
            return DB::transaction(function () use ($fazendaId, $precoTotal, $animalIds, $chaveIdempotencia) {
                $anuncio = Anuncio::create([
                    'fazenda_id' => $fazendaId,
                    'preco_total' => $precoTotal,
                    'status' => 'ativo',
                    'publicado_em' => now(),
                    'chave_idempotencia' => $chaveIdempotencia,
                ]);

                $anuncio->animais()->attach($animalIds);

                return ['reenvio_detectado' => false, 'anuncio' => $anuncio->fresh()];
            });
        } catch (QueryException $e) {
            // A chave única (fazenda_id, chave_idempotencia) segura a corrida de
            // dois envios iguais: o que perdeu devolve o anúncio do vencedor.
            if ($e->getCode() === '23000' && ($existente = $this->buscarPorChave($fazendaId, $chaveIdempotencia))) {
                return ['reenvio_detectado' => true, 'anuncio' => $existente];
            }
            throw $e;
        }
    }

    private function buscarPorChave(int $fazendaId, string $chave): ?Anuncio
    {
        return Anuncio::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
    }

    // INV-046 — nunca satisfeito por temRelacaoComFazenda; o Titular da
    // Fazenda vendedora precisa ter Kyc aprovado antes de publicar. Sem
    // Titular vinculado, falha direto — nunca chega a consultar Kyc.
    private function garantirKycAprovado(int $fazendaId): void
    {
        $fazenda = Fazenda::findOrFail($fazendaId);
        if ($fazenda->titular_id === null) {
            throw new DomainException("Operação recusada: {$fazenda->nomeNaFrase()} sem Titular vinculado — não pode publicar Anúncio.");
        }

        $aprovado = Kyc::where('titular_id', $fazenda->titular_id)->where('status', 'aprovado')->exists();
        if (! $aprovado) {
            throw new DomainException("Operação recusada: {$fazenda->nomeNaFrase()} não tem KYC aprovado — não pode publicar Anúncio.");
        }
    }
}
