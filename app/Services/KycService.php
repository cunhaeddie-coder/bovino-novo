<?php

namespace App\Services;

use App\Exceptions\FazendaNaoEncontrada;
use App\Models\EnvioDeVerificacao;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\DeclaracoesDaVerificacao;
use App\Support\DocumentoBrasileiro;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * VERTICAL-KYC.md / SCHEMA-CONTRATO-KYC.md, reaberto pelo Vertical 25 (o `Kyc` é 1:1 com o Titular) e pela DQ13-R (etapa 5): a
 * verificação é automática, só com o nome e as duas declarações, aprovada na hora (INV-048: o dígito do CPF ou CNPJ). O Bovino
 * não consulta o IBAMA. Quem muda a verificação trava a conta e depois o titular, de forma exclusiva.
 */
class KycService
{
    use RegistraEventoDominio;

    public const SEM_NOME = 'Escreva o nome ou a razão social.';

    public const SEM_DECLARACOES = 'Marque as duas declarações para enviar.';

    public const JA_VERIFICADA = 'A verificação deste titular já foi aprovada.';

    public const PEDIDO_INVALIDO = 'Pedido inválido. Recarregue a página e tente de novo.';

    /**
     * O envio da verificação (VF1, VF2), só do dono. Aprovado, grava o envio, o nome no titular, o `kycs` e um evento
     * `verificacao_aprovada` em cada fazenda do titular. A mesma chave devolve o envio já gravado, sem repetir nada.
     *
     * @return array{reenvio_detectado: bool, envio: EnvioDeVerificacao}
     */
    public function enviar(int $usuarioId, int $titularId, string $nome, bool $declaraUso, bool $declaraIbama, string $chaveIdempotencia): array
    {
        app(Acesso::class)->garantirDonoDoTitular($usuarioId, $titularId);

        $nome = trim($nome);
        if ($nome === '') {
            throw new DomainException(self::SEM_NOME);
        }
        if (! $declaraUso || ! $declaraIbama) {
            throw new DomainException(self::SEM_DECLARACOES);
        }
        // 150 e 80 são o tamanho das colunas; a tela não deixa passar.
        if (mb_strlen($nome) > 150 || trim($chaveIdempotencia) === '' || mb_strlen($chaveIdempotencia) > 80) {
            throw new DomainException(self::PEDIDO_INVALIDO);
        }

        return DB::transaction(function () use ($usuarioId, $titularId, $nome, $chaveIdempotencia) {
            $travas = app(Travas::class);
            $travas->contaCompartilhada($usuarioId);
            $titular = $travas->titular($titularId) ?? throw new FazendaNaoEncontrada;

            // Como no corrigir: os números vêm de uma leitura comum depois do titular; o resto se confere nas linhas travadas.
            $fazendas = $travas->fazendas(Fazenda::where('titular_id', $titularId)->pluck('id')->all())
                ->filter(fn (Fazenda $f) => (int) $f->titular_id === $titularId && $f->apagada_em === null)
                ->values();
            $minhas = $fazendas->filter(fn (Fazenda $f) => $travas->papelAtivoCompartilhado($usuarioId, $f->id, ['dono']));
            if ($minhas->isEmpty()) {
                throw new FazendaNaoEncontrada;
            }

            $existente = EnvioDeVerificacao::where('titular_id', $titularId)->where('chave_idempotencia', $chaveIdempotencia)->first();
            if ($existente !== null) {
                return ['reenvio_detectado' => true, 'envio' => $existente];
            }

            $status = Kyc::where('titular_id', $titularId)->value('status');
            if ($status === 'suspenso') {
                throw new DomainException(TitularService::SUSPENSA);
            }
            if ($status === 'aprovado') {
                throw new DomainException(self::JA_VERIFICADA);
            }

            $valido = $titular->tipo_documento === 'cpf'
                ? DocumentoBrasileiro::cpfValido($titular->documento)
                : DocumentoBrasileiro::cnpjValido($titular->documento);
            if (! $valido) {
                throw new DomainException(TitularService::DOCUMENTO_INVALIDO);
            }

            $agora = now();
            $envio = EnvioDeVerificacao::create([
                'titular_id' => $titularId,
                'usuario_id' => $usuarioId,
                'nome' => $nome,
                'tipo_documento' => $titular->tipo_documento,
                'documento' => $titular->documento,
                'declaracao_uso' => DeclaracoesDaVerificacao::USO_DO_DOCUMENTO,
                'declaracao_ibama' => DeclaracoesDaVerificacao::REGULARIDADE_IBAMA,
                'enviado_em' => $agora,
                'chave_idempotencia' => $chaveIdempotencia,
            ]);
            $titular->update(['nome' => $nome]);
            // Só quem segura o titular grava o `kycs` dele: não há corrida no `updateOrCreate`.
            Kyc::updateOrCreate(['titular_id' => $titularId], ['status' => 'aprovado', 'motivo_reprovacao' => null, 'verificado_em' => $agora]);

            foreach ($fazendas as $fazenda) {
                $this->registrarEvento('verificacao_aprovada', $fazenda->id, "titular-{$titularId}-verificado-{$envio->id}", [
                    'tipo' => 'verificacao_aprovada', 'titular_id' => $titularId, 'envio_id' => $envio->id,
                ], $usuarioId);
            }

            return ['reenvio_detectado' => false, 'envio' => $envio];
        }, 3);
    }

    /**
     * A fazenda que vai publicar ou propor, lida antes da transação (o titular de uma fazenda não se troca). Sem titular, recusa
     * aqui. `$impedido` é o fim da frase ("publicar Anúncio" ou "propor Negociação").
     */
    public function fazendaParaOMarketplace(int $fazendaId, string $impedido): Fazenda
    {
        $fazenda = Fazenda::findOrFail($fazendaId);
        if ($fazenda->titular_id === null) {
            throw new DomainException("Operação recusada: {$fazenda->nomeNaFrase()} sem Titular vinculado — não pode {$impedido}.");
        }

        return $fazenda;
    }

    /**
     * INV-046 e INV-047: o titular da fazenda precisa estar aprovado. Só vale dentro da transação, depois da trava compartilhada
     * do titular (DQ13-R, ponto 1): assim a suspensão entra antes (e recusa aqui) ou depois (e acha o que foi gravado).
     */
    public function conferirNoMarketplace(Fazenda $fazenda, string $impedido): void
    {
        $status = Kyc::where('titular_id', $fazenda->titular_id)->value('status');
        if ($status === 'suspenso') {
            throw new DomainException(TitularService::SUSPENSA);
        }
        if ($status !== 'aprovado') {
            throw new DomainException("Operação recusada: {$fazenda->nomeNaFrase()} não tem KYC aprovado — não pode {$impedido}.");
        }
    }

    /** A situação para a própria fazenda (`nao_enviada`, `aprovada` ou `suspensa`), sem documento nem motivo. */
    public function situacaoDaFazenda(int $fazendaId): string
    {
        $titularId = Fazenda::whereKey($fazendaId)->value('titular_id');

        return match ($titularId === null ? null : Kyc::where('titular_id', $titularId)->value('status')) {
            'aprovado' => 'aprovada',
            'suspenso' => 'suspensa',
            default => 'nao_enviada',
        };
    }
}
