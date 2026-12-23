<?php

namespace App\Services;

use App\Exceptions\FazendaNaoEncontrada;
use App\Models\EnvioDeVerificacao;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Papel;
use App\Models\SuspensaoDeVerificacao;
use App\Models\Titular;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\DeclaracoesDaVerificacao;
use App\Support\DocumentoBrasileiro;
use App\Support\MotivoDaSuspensao;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * VERTICAL-TITULAR.md / SCHEMA-CONTRATO-TITULAR.md — núcleo do Vertical 25, com a tela do titular da etapa 5 (TIT1, TIT2).
 * Vincular só declara quem é o titular jurídico da Fazenda; o titular da fazenda não se troca (A10): o documento errado se
 * corrige no titular inteiro (PL7 = A). Quem muda a verificação ou o documento trava a conta e depois o titular (DQ13-R).
 */
class TitularService
{
    use RegistraEventoDominio;

    public const SUSPENSA = 'A verificação deste titular está suspensa. Fale com o suporte.';

    public const JA_APROVADA = 'Este documento já foi verificado e não se corrige mais por aqui. Fale com o suporte.';

    public const DOCUMENTO_INVALIDO = 'CPF ou CNPJ inválido.';

    public const MESMO_DOCUMENTO = 'Este já é o documento do titular.';

    public const DOCUMENTO_EM_USO = 'Este CPF ou CNPJ já está em uso. Para usar este documento, fale com o suporte.';

    public const FAZENDA_DE_OUTRO = 'Este titular tem uma fazenda de que você não é dono. Para corrigir o documento, fale com o suporte.';

    public const JA_TEM_TITULAR = 'Esta fazenda já tem um titular. Fale com o suporte.';

    /**
     * A leitura do titular, só para o dono: o nome, o documento, a situação da verificação, as fazendas dele de que a pessoa é
     * dona e os textos das duas declarações.
     *
     * @return array<string, mixed>
     */
    public function ler(int $usuarioId, int $titularId): array
    {
        app(Acesso::class)->garantirDonoDoTitular($usuarioId, $titularId);

        $titular = Titular::findOrFail($titularId);
        $minhas = Papel::ativos()->where('usuario_id', $usuarioId)->where('papel', 'dono')->select('fazenda_id');
        $fazendas = Fazenda::naoApagadas()->where('titular_id', $titularId)->whereIn('id', $minhas)->orderBy('nome')->orderBy('id')->get()
            ->map(fn (Fazenda $f) => ['id' => $f->id, 'nome' => $f->nome])->values()->all();

        return [
            'titular' => [
                'id' => $titular->id,
                'nome' => $titular->nome,
                'tipo' => $titular->tipo_documento,
                'documento' => DocumentoBrasileiro::formatar($titular->documento),
            ],
            'verificacao' => $this->verificacao($titularId),
            'fazendas' => $fazendas,
            'declaracoes' => [
                'declara_uso_do_documento' => DeclaracoesDaVerificacao::USO_DO_DOCUMENTO,
                'declara_regularidade_ibama' => DeclaracoesDaVerificacao::REGULARIDADE_IBAMA,
            ],
        ];
    }

    /**
     * Corrigir o documento (TIT2; PL7 = A): muda no titular, e todas as fazendas dele o acompanham, cada uma com o seu evento
     * `titular_corrigido`. O reenvio com a mesma chave é achado por esse evento e não grava nada.
     *
     * @return array{reenvio_detectado: bool}
     */
    public function corrigir(int $usuarioId, int $titularId, string $documento, string $chaveIdempotencia): array
    {
        app(Acesso::class)->garantirDonoDoTitular($usuarioId, $titularId);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }
        $novo = preg_replace('/\D/', '', $documento) ?? '';
        $chaveDoFato = "titular-{$titularId}-corrigido-{$chaveIdempotencia}";

        return DB::transaction(function () use ($usuarioId, $titularId, $novo, $chaveDoFato) {
            $travas = app(Travas::class);
            $travas->contaCompartilhada($usuarioId);
            $titular = $travas->titular($titularId) ?? throw new FazendaNaoEncontrada;

            // Os números vêm de uma leitura comum depois do titular; o `titular_id`, o `apagada_em` e o papel se conferem nas
            // linhas travadas (nunca se trava pelo índice do `titular_id`: DQ13-R, ponto 1).
            $fazendas = $travas->fazendas(Fazenda::where('titular_id', $titularId)->pluck('id')->all())
                ->filter(fn (Fazenda $f) => (int) $f->titular_id === $titularId && $f->apagada_em === null)
                ->values();
            $minhas = $fazendas->filter(fn (Fazenda $f) => $travas->papelAtivoCompartilhado($usuarioId, $f->id, ['dono']));
            if ($minhas->isEmpty()) {
                throw new FazendaNaoEncontrada;
            }

            $reenvio = EventoDominio::whereIn('fazenda_id', $fazendas->pluck('id'))->where('tipo', 'titular_corrigido')
                ->where('chave_idempotencia', $chaveDoFato.':evento')->exists();
            if ($reenvio) {
                return ['reenvio_detectado' => true];
            }

            $status = Kyc::where('titular_id', $titularId)->value('status');
            if ($status === 'suspenso') {
                throw new DomainException(self::SUSPENSA);
            }
            if ($status === 'aprovado') {
                throw new DomainException(self::JA_APROVADA);
            }

            $valido = (strlen($novo) === 11 && DocumentoBrasileiro::cpfValido($novo))
                || (strlen($novo) === 14 && DocumentoBrasileiro::cnpjValido($novo));
            if (! $valido) {
                throw new DomainException(self::DOCUMENTO_INVALIDO);
            }
            if ($novo === $titular->documento) {
                throw new DomainException(self::MESMO_DOCUMENTO);
            }
            if (Titular::where('documento', $novo)->exists()) {
                throw new DomainException(self::DOCUMENTO_EM_USO);
            }
            if ($minhas->count() !== $fazendas->count()) {
                throw new DomainException(self::FAZENDA_DE_OUTRO);
            }

            $antes = ['documento' => $titular->documento, 'tipo_documento' => $titular->tipo_documento];
            $depois = ['documento' => $novo, 'tipo_documento' => strlen($novo) === 11 ? 'cpf' : 'cnpj'];
            try {
                $titular->update($depois);
            } catch (QueryException $e) {
                if (! $this->violacaoDeUnicidade($e)) {
                    throw $e;
                }
                // Outro titular gravou o mesmo documento entre a leitura e aqui.
                throw new DomainException(self::DOCUMENTO_EM_USO);
            }

            foreach ($fazendas as $fazenda) {
                $this->registrarEvento('titular_corrigido', $fazenda->id, $chaveDoFato, [
                    'tipo' => 'titular_corrigido', 'titular_id' => $titularId, 'antes' => $antes, 'depois' => $depois,
                ], $usuarioId);
            }

            return ['reenvio_detectado' => false];
        }, 3);
    }

    public function vincular(int $usuarioId, int $fazendaId, string $documento, string $tipoDocumento): Fazenda
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (! in_array($tipoDocumento, ['cpf', 'cnpj'], true)) {
            throw new DomainException("tipo_documento precisa ser 'cpf' ou 'cnpj' (recebido: {$tipoDocumento}).");
        }

        $documentoLimpo = preg_replace('/\D/', '', $documento) ?? '';
        if ($documentoLimpo === '') {
            throw new DomainException('documento não pode ser vazio.');
        }

        // Antes de criar o titular: a recusa não deixa um titular sem fazenda para trás. A conferência vale sob as travas.
        $atual = Fazenda::with('titular')->findOrFail($fazendaId)->titular;
        if ($atual !== null && $atual->documento !== $documentoLimpo) {
            throw new DomainException(self::JA_TEM_TITULAR);
        }

        $titular = $this->buscarOuCriarTitular($documentoLimpo, $tipoDocumento);

        return DB::transaction(function () use ($usuarioId, $fazendaId, $titular) {
            $travas = app(Travas::class);
            $travas->contaCompartilhada($usuarioId);
            $travas->titular($titular->id);
            $fazenda = $travas->fazendaExclusiva($fazendaId) ?? throw new FazendaNaoEncontrada;
            if ($fazenda->titular_id !== null && (int) $fazenda->titular_id !== $titular->id) {
                throw new DomainException(self::JA_TEM_TITULAR);
            }
            $fazenda->update(['titular_id' => $titular->id]);

            return $fazenda->fresh();
        }, 3);
    }

    /**
     * A situação da verificação do titular: `nao_enviada`, `aprovada` (com o instante e quem declarou) ou `suspensa` (com o
     * instante e o motivo). A aprovação de antes das declarações não tem envio: fica sem quem declarou.
     *
     * @return array<string, ?string>
     */
    private function verificacao(int $titularId): array
    {
        $vazia = ['situacao' => 'nao_enviada', 'aprovada_em' => null, 'declarante' => null, 'suspensa_em' => null, 'motivo' => null];
        $kyc = Kyc::where('titular_id', $titularId)->first();

        if ($kyc?->status === 'aprovado') {
            $envio = EnvioDeVerificacao::with('usuario')->where('titular_id', $titularId)->orderByDesc('id')->first();

            return array_merge($vazia, [
                'situacao' => 'aprovada',
                'aprovada_em' => ($envio?->enviado_em ?? $kyc->verificado_em)?->toIso8601String(),
                'declarante' => $envio?->usuario->nome,
            ]);
        }

        if ($kyc?->status === 'suspenso') {
            $suspensao = SuspensaoDeVerificacao::where('titular_id', $titularId)->whereNull('reativada_em')->orderByDesc('id')->first();

            return array_merge($vazia, [
                'situacao' => 'suspensa',
                'suspensa_em' => $suspensao?->suspensa_em->toIso8601String(),
                'motivo' => $suspensao === null ? null : MotivoDaSuspensao::texto($suspensao->motivo),
            ]);
        }

        return $vazia;
    }

    // Mesmo padrão de captura+retry já corrigido em KycService/
    // FazendaPerfilService (Extensões 24/25 do Spike 007) — firstOrCreate()
    // não é atômico, 2 Fazendas diferentes declarando o mesmo documento
    // pela primeira vez podem colidir em UNIQUE(documento).
    private function buscarOuCriarTitular(string $documento, string $tipoDocumento): Titular
    {
        try {
            return Titular::firstOrCreate(['documento' => $documento], ['tipo_documento' => $tipoDocumento]);
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                return Titular::where('documento', $documento)->firstOrFail();
            }
            throw $e;
        }
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
