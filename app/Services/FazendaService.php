<?php

namespace App\Services;

use App\Models\Conta;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\DocumentoBrasileiro;
use App\Support\HorarioDaFazenda;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Criar a fazenda e o titular (DA10, item 3): a fazenda, o papel dono, o titular quando novo e o evento
 * `fazenda_criada`, numa transação só. O limite de fazendas por dia conta fora da transação (DA5b).
 */
class FazendaService
{
    use RegistraEventoDominio;

    /**
     * @return array{reenvio_detectado: bool, fazenda: Fazenda, papel: string}
     */
    public function criar(
        Usuario $usuario,
        string $nome,
        ?string $estado,
        ?string $documento,
        string $chaveIdempotencia,
        bool $exigirEmailConfirmado = true,
        ?string $fuso = null,
    ): array {
        if ($exigirEmailConfirmado && $usuario->email_confirmado_em === null) {
            throw new DomainException('Confirme o seu e-mail para criar a fazenda.');
        }

        $fusoGravado = HorarioDaFazenda::doEstado($estado, $fuso);
        $documentoLimpo = $this->conferirDocumento($documento);

        if ($existente = $this->porChave($usuario->id, $chaveIdempotencia)) {
            return $this->resposta($existente, true);
        }

        // O limite é do pedido de gente (a ferramenta da agência não passa por ele) e conta aqui, antes da transação.
        $contou = $exigirEmailConfirmado;
        if ($contou) {
            $this->contarNoLimite($usuario->id);
        }

        try {
            $resultado = $this->gravarComNovaTentativa($usuario, $nome, $estado, $fusoGravado, $documentoLimpo, $chaveIdempotencia);
        } catch (Throwable $e) {
            if ($contou) {
                RateLimiter::decrement($this->chaveDoLimite($usuario->id));
            }
            throw $e;
        }

        if ($contou && $resultado['reenvio_detectado']) {
            RateLimiter::decrement($this->chaveDoLimite($usuario->id));
        }

        return $resultado;
    }

    /**
     * A UNIQUE de `titulares.documento` segura o documento novo disputado: no `catch`, a transação inteira roda de
     * novo uma vez, e a tabela do titular decide com o titular já gravado. A UNIQUE da chave (a mesma chave ao mesmo
     * tempo) devolve a fazenda que o outro pedido criou.
     *
     * @return array{reenvio_detectado: bool, fazenda: Fazenda, papel: string}
     */
    private function gravarComNovaTentativa(Usuario $usuario, string $nome, ?string $estado, string $fuso, ?string $documento, string $chave): array
    {
        try {
            return $this->gravar($usuario, $nome, $estado, $fuso, $documento, $chave);
        } catch (QueryException $e) {
            if (! $this->violacaoDeUnicidade($e)) {
                throw $e;
            }
            if ($existente = $this->porChave($usuario->id, $chave)) {
                return $this->resposta($existente, true);
            }
        }

        try {
            return $this->gravar($usuario, $nome, $estado, $fuso, $documento, $chave);
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e) && ($existente = $this->porChave($usuario->id, $chave))) {
                return $this->resposta($existente, true);
            }
            throw $e;
        }
    }

    /** @return array{reenvio_detectado: bool, fazenda: Fazenda, papel: string} */
    private function gravar(Usuario $usuario, string $nome, ?string $estado, string $fuso, ?string $documento, string $chave): array
    {
        return DB::transaction(function () use ($usuario, $nome, $estado, $fuso, $documento, $chave) {
            $titular = $documento !== null ? $this->titularPara($usuario, $documento) : null;

            $fazenda = new Fazenda(['nome' => $nome, 'estado' => $estado, 'fuso' => $fuso, 'titular_id' => $titular?->id, 'ativo' => false]);
            $fazenda->forceFill(['criada_por_id' => $usuario->id, 'chave_idempotencia' => $chave])->save();

            Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $fazenda->id, 'papel' => 'dono']);

            $this->registrarEvento('fazenda_criada', $fazenda->id, $chave, [
                'tipo' => 'fazenda_criada', 'fazenda_id' => $fazenda->id, 'nome' => $nome, 'estado' => $estado, 'fuso' => $fuso,
                'titular_id' => $titular?->id, 'criada_por_id' => $usuario->id,
            ], $usuario->id);

            return $this->resposta($fazenda, false);
        });
    }

    /** A tabela do titular (DA10). Só devolve ou recusa; nunca diz de quem é o documento. */
    private function titularPara(Usuario $usuario, string $documento): Titular
    {
        $titular = Titular::where('documento', $documento)->first();

        if ($titular === null) {
            return Titular::create(['documento' => $documento, 'tipo_documento' => strlen($documento) === 11 ? 'cpf' : 'cnpj']);
        }

        // A trava da linha do titular põe em fila duas contas que disputam o mesmo titular; as leituras de depois também travam (sharedLock),
        // porque a leitura comum, na transação já aberta, vê a foto de antes da outra conta gravar (REPEATABLE READ) e acharia o titular livre.
        Titular::lockForUpdate()->findOrFail($titular->id);

        $fazendaIds = Fazenda::where('titular_id', $titular->id)->sharedLock()->pluck('id');

        // "Dono ativo" (DA10): papel `dono` ativo de fazenda não apagada.
        $ehDono = $fazendaIds->isNotEmpty() && Papel::ativos()->where('usuario_id', $usuario->id)->where('papel', 'dono')
            ->whereIn('fazenda_id', Fazenda::naoApagadas()->whereIn('id', $fazendaIds)->select('id'))->sharedLock()->exists();
        if ($ehDono) {
            return $titular;
        }

        $temFazenda = $fazendaIds->isNotEmpty();
        $temConferencia = Kyc::where('titular_id', $titular->id)->sharedLock()->exists() || Conta::where('titular_id', $titular->id)->sharedLock()->exists();

        if ($temFazenda || $temConferencia) {
            throw new DomainException('Este CPF ou CNPJ já é titular de uma fazenda de outra conta. Para usar este documento, fale com o suporte: '.config('bovino.email.suporte').'.');
        }

        return $titular;
    }

    private function conferirDocumento(?string $documento): ?string
    {
        if ($documento === null || trim($documento) === '') {
            return null;
        }

        $limpo = preg_replace('/\D/', '', $documento) ?? '';
        $valido = (strlen($limpo) === 11 && DocumentoBrasileiro::cpfValido($limpo))
            || (strlen($limpo) === 14 && DocumentoBrasileiro::cnpjValido($limpo));

        if (! $valido) {
            throw new DomainException('CPF ou CNPJ inválido.');
        }

        return $limpo;
    }

    /** Até `bovino.fazenda.criar_por_dia` fazendas por dia por conta (DA5). Fora da transação. */
    private function contarNoLimite(int $usuarioId): void
    {
        $chave = $this->chaveDoLimite($usuarioId);

        if (RateLimiter::increment($chave, 86400) > (int) config('bovino.fazenda.criar_por_dia')) {
            RateLimiter::decrement($chave);

            throw new HttpResponseException(response()->json([
                'mensagem' => 'Você já criou '.(int) config('bovino.fazenda.criar_por_dia').' fazendas hoje. Tente amanhã.',
            ], 429, ['Retry-After' => max(1, RateLimiter::availableIn($chave))]));
        }
    }

    private function chaveDoLimite(int $usuarioId): string
    {
        return 'criar-fazenda:'.$usuarioId;
    }

    private function porChave(int $usuarioId, string $chave): ?Fazenda
    {
        return Fazenda::where('criada_por_id', $usuarioId)->where('chave_idempotencia', $chave)->first();
    }

    /** @return array{reenvio_detectado: bool, fazenda: Fazenda, papel: string} */
    private function resposta(Fazenda $fazenda, bool $reenvio): array
    {
        return ['reenvio_detectado' => $reenvio, 'fazenda' => $fazenda, 'papel' => 'dono'];
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
