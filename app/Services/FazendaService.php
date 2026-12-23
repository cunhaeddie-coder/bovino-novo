<?php

namespace App\Services;

use App\Exceptions\FazendaNaoEncontrada;
use App\Models\Conta;
use App\Models\Convite;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\DocumentoBrasileiro;
use App\Support\HorarioDaFazenda;
use App\Support\TabelasDaFazenda;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Criar a fazenda e o titular (DA10, item 3): a fazenda, o papel dono, o titular quando novo e o evento
 * `fazenda_criada`, numa transação só. O limite de fazendas por dia conta fora da transação (DA5b).
 *
 * Editar e apagar (DA14 e DA15, item 5): só o dono; a transação começa com a trava exclusiva da fazenda (a primeira consulta),
 * e o `Acesso` é conferido de novo depois dela. O apagar só vale para a fazenda vazia (`TabelasDaFazenda`), e a frase de
 * "não pode apagar" sai de um lugar só (`motivoDeNaoPoderApagar`), que a leitura da equipe também usa.
 */
class FazendaService
{
    use RegistraEventoDominio;

    public const COM_REGISTROS = 'Esta fazenda já tem registros e não pode ser apagada.';

    public const COM_EQUIPE = 'Tire as outras pessoas da equipe antes de apagar.';

    public const NOME_NAO_CONFERE = 'Digite o nome da fazenda para confirmar.';

    public const CONTA_DE_VAQUEIRO_NAO_CRIA = 'Esta conta é de vaqueiro e não cria fazenda. Crie a fazenda com outro e-mail.';

    public const GERENTE_NAO_CRIA = 'Esta conta é de gerente da %s e não cria fazenda. Para cadastrar a sua fazenda, crie uma conta de produtor com outro e-mail.';

    public static function fraseDoGerente(string $nomeDaFazenda): string
    {
        return sprintf(self::GERENTE_NAO_CRIA, $nomeDaFazenda);
    }

    /**
     * O nome na frase da primeira fazenda (por nome) onde a conta é gerente ativa ou `null` se não é gerente; `$exceto` deixa uma
     * fazenda de fora. É a regra "uma conta não é gerente e dona ao mesmo tempo" (AL8): vale para criar fazenda, aceitar convite de
     * dono e tornar dono. A ferramenta da agência (`$exigirEmailConfirmado` falso, `CriarFazenda`) fica fora dela de propósito: ela
     * cadastra a fazenda de um cliente e não passa por esta conferência.
     */
    public function fazendaOndeEGerente(int $usuarioId, ?int $exceto = null): ?string
    {
        $papeis = Papel::ativos()->where('usuario_id', $usuarioId)->where('papel', 'gerente')
            ->when($exceto !== null, fn ($q) => $q->where('fazenda_id', '!=', $exceto))
            ->whereIn('fazenda_id', Fazenda::naoApagadas()->select('id'))->with('fazenda')->get();

        return $papeis->isEmpty() ? null : (string) $papeis->map(fn (Papel $p) => $p->fazenda->nomeNaFrase())->sort()->first();
    }

    /** O nome na frase da primeira fazenda (por nome) onde a conta é vaqueiro ativo, ou `null` (LVQ2, VC2 = A). */
    public function fazendaOndeEVaqueiro(int $usuarioId): ?string
    {
        $papeis = Papel::ativos()->where('usuario_id', $usuarioId)->where('papel', 'vaqueiro')
            ->whereIn('fazenda_id', Fazenda::naoApagadas()->select('id'))->with('fazenda')->get();

        return $papeis->isEmpty() ? null : (string) $papeis->map(fn (Papel $p) => $p->fazenda->nomeNaFrase())->sort()->first();
    }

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

        // Só o dono cria fazenda (AL8): a conta que é gerente de alguma fazenda cadastra a sua numa conta de produtor.
        if ($exigirEmailConfirmado && ($fazendaDoGerente = $this->fazendaOndeEGerente($usuario->id)) !== null) {
            throw new DomainException(self::fraseDoGerente($fazendaDoGerente));
        }

        // FM7 = A: a conta de motorista não cria fazenda; a recusa vem antes de contar no limite.
        if ($exigirEmailConfirmado && app(MotoristaService::class)->ehMotorista($usuario->id)) {
            throw new DomainException(MotoristaService::CONTA_DE_MOTORISTA_NAO_CRIA);
        }

        // VC2 = A: a conta de vaqueiro não cria fazenda (uma conta, um papel).
        if ($exigirEmailConfirmado && $this->fazendaOndeEVaqueiro($usuario->id) !== null) {
            throw new DomainException(self::CONTA_DE_VAQUEIRO_NAO_CRIA);
        }

        // O limite é do pedido de gente (a ferramenta da agência não passa por ele) e conta aqui, antes da transação.
        $contou = $exigirEmailConfirmado;
        if ($contou) {
            $this->contarNoLimite($usuario->id);
        }

        try {
            $resultado = $this->gravarComNovaTentativa($usuario, $nome, $estado, $fusoGravado, $documentoLimpo, $chaveIdempotencia, $exigirEmailConfirmado);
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
    private function gravarComNovaTentativa(Usuario $usuario, string $nome, ?string $estado, string $fuso, ?string $documento, string $chave, bool $soDono): array
    {
        try {
            return $this->gravar($usuario, $nome, $estado, $fuso, $documento, $chave, $soDono);
        } catch (QueryException $e) {
            if (! $this->violacaoDeUnicidade($e)) {
                throw $e;
            }
            if ($existente = $this->porChave($usuario->id, $chave)) {
                return $this->resposta($existente, true);
            }
        }

        try {
            return $this->gravar($usuario, $nome, $estado, $fuso, $documento, $chave, $soDono);
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e) && ($existente = $this->porChave($usuario->id, $chave))) {
                return $this->resposta($existente, true);
            }
            throw $e;
        }
    }

    /** @return array{reenvio_detectado: bool, fazenda: Fazenda, papel: string} */
    private function gravar(Usuario $usuario, string $nome, ?string $estado, string $fuso, ?string $documento, string $chave, bool $soDono): array
    {
        return DB::transaction(function () use ($usuario, $nome, $estado, $fuso, $documento, $chave, $soDono) {
            // AL8: a trava da conta é a primeira (a mesma do aceite de gerente); a conferência vem depois dela, com a foto atual.
            if ($soDono) {
                app(Travas::class)->conta($usuario->id);
                if (($fazendaDoGerente = $this->fazendaOndeEGerente($usuario->id)) !== null) {
                    throw new DomainException(self::fraseDoGerente($fazendaDoGerente));
                }
                // FM7 = A: a conta de motorista não cria fazenda (uma conta, um papel).
                if (app(MotoristaService::class)->ehMotorista($usuario->id)) {
                    throw new DomainException(MotoristaService::CONTA_DE_MOTORISTA_NAO_CRIA);
                }
                // VC2 = A: a conta de vaqueiro não cria fazenda.
                if ($this->fazendaOndeEVaqueiro($usuario->id) !== null) {
                    throw new DomainException(self::CONTA_DE_VAQUEIRO_NAO_CRIA);
                }
            }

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

    /**
     * Por que a fazenda não pode ser apagada agora, ou `null` se pode: a mesma frase que o apagar daria. Os registros vêm
     * antes da equipe, porque são o impedimento que não se resolve pela tela. `$usuarioId` é quem pede: o papel dele não conta
     * como "outra pessoa".
     */
    public function motivoDeNaoPoderApagar(int $fazendaId, int $usuarioId): ?string
    {
        if (TabelasDaFazenda::temRegistro($fazendaId)) {
            return self::COM_REGISTROS;
        }

        $outras = Papel::ativos()->where('fazenda_id', $fazendaId)->where('usuario_id', '!=', $usuarioId)->exists();

        return $outras ? self::COM_EQUIPE : null;
    }

    /**
     * Editar o nome e o estado (DA14). O horário sai do estado (DAr13); `horario_mudou` compara a hora de agora dos dois
     * horários, não o nome. Sem mudança nenhuma, nada é gravado.
     *
     * @return array{fazenda: Fazenda, horario_mudou: bool}
     */
    public function editar(int $usuarioId, int $fazendaId, string $nome, string $estado, ?string $fuso): array
    {
        app(Acesso::class)->garantirDono($usuarioId, $fazendaId);
        $fusoNovo = HorarioDaFazenda::doEstado($estado, $fuso);

        return DB::transaction(function () use ($usuarioId, $fazendaId, $nome, $estado, $fusoNovo) {
            $fazenda = $this->travarDoDono($usuarioId, $fazendaId);

            $antes = ['nome' => $fazenda->nome, 'estado' => $fazenda->estado, 'fuso' => $fazenda->fuso];
            $depois = ['nome' => $nome, 'estado' => $estado, 'fuso' => $fusoNovo];
            $horarioMudou = ! HorarioDaFazenda::mesmaHora($antes['fuso'], $fusoNovo);

            if ($antes !== $depois) {
                $fazenda->fill($depois)->save();

                $this->registrarEvento('fazenda_editada', $fazendaId, 'fazenda-'.$fazendaId.'-editada-'.bin2hex(random_bytes(8)), [
                    'tipo' => 'fazenda_editada', 'fazenda_id' => $fazendaId, 'antes' => $antes, 'depois' => $depois,
                ], $usuarioId);
            }

            return ['fazenda' => $fazenda->fresh(), 'horario_mudou' => $horarioMudou];
        }, 3);
    }

    /**
     * Apagar a fazenda vazia (DA15): o nome digitado igual ao da fazenda, nenhuma linha nas tabelas de registros e nenhum outro
     * papel ativo. Cancela cada convite pendente (`convite_cancelado`, antes do `fazenda_apagada`), encerra os papéis, solta o titular
     * (o evento guarda qual era) e marca a fazenda como apagada.
     */
    public function apagar(int $usuarioId, int $fazendaId, string $nomeConfirmacao): void
    {
        app(Acesso::class)->garantirDono($usuarioId, $fazendaId);

        DB::transaction(function () use ($usuarioId, $fazendaId, $nomeConfirmacao) {
            $fazenda = $this->travarDoDono($usuarioId, $fazendaId);

            if (trim($nomeConfirmacao) !== $fazenda->nome) {
                throw new DomainException(self::NOME_NAO_CONFERE);
            }
            if ($motivo = $this->motivoDeNaoPoderApagar($fazendaId, $usuarioId)) {
                throw new DomainException($motivo);
            }

            $agora = now();
            foreach (Convite::pendentes()->where('fazenda_id', $fazendaId)->orderBy('id')->get() as $convite) {
                $convite->update(['situacao' => Convite::CANCELADO, 'cancelado_por_id' => $usuarioId, 'cancelado_em' => $agora]);

                $this->registrarEvento('convite_cancelado', $fazendaId, "convite-{$convite->id}-cancelado", [
                    'tipo' => 'convite_cancelado', 'convite_id' => $convite->id, 'motivo' => 'fazenda_apagada',
                ], $usuarioId);
            }

            $papeis = Papel::ativos()->where('fazenda_id', $fazendaId)->orderBy('id')->get();
            $titularId = $fazenda->titular_id;

            // O evento sai antes de a fazenda ganhar a data: o `registrarEvento` só grava em fazenda viva.
            $this->registrarEvento('fazenda_apagada', $fazendaId, "fazenda-{$fazendaId}-apagada", [
                'tipo' => 'fazenda_apagada', 'fazenda_id' => $fazendaId, 'papel_ids' => $papeis->pluck('id')->all(), 'titular_id' => $titularId,
            ], $usuarioId);

            foreach ($papeis as $papel) {
                $papel->update(['ativo' => null, 'encerrado_em' => $agora, 'encerrado_por_id' => $usuarioId, 'motivo_encerramento' => 'fazenda_apagada']);
            }

            $fazenda->forceFill(['apagada_em' => $agora, 'apagada_por_id' => $usuarioId, 'titular_id' => null, 'ativo' => false])->save();
        }, 3);
    }

    /**
     * A primeira consulta da transação (DA14): a fazenda, trava exclusiva. Depois dela, o `Acesso` de novo: a leitura comum que
     * vem agora já enxerga o que a ação anterior da fazenda gravou. Quem foi tirado ou a fazenda apagada nesse meio tempo recebe
     * a recusa uniforme.
     */
    private function travarDoDono(int $usuarioId, int $fazendaId): Fazenda
    {
        $fazenda = app(Travas::class)->fazendaExclusiva($fazendaId);
        if ($fazenda === null || $fazenda->apagada_em !== null) {
            throw new FazendaNaoEncontrada;
        }
        app(Acesso::class)->garantirDono($usuarioId, $fazendaId);

        return $fazenda;
    }

    /** A tabela do titular (DA10). Só devolve ou recusa; nunca diz de quem é o documento. */
    private function titularPara(Usuario $usuario, string $documento): Titular
    {
        $achado = Titular::where('documento', $documento)->first();

        // A trava da linha do titular põe em fila duas contas que disputam o mesmo titular; as leituras de depois também travam (sharedLock),
        // porque a leitura comum, na transação já aberta, vê a foto de antes da outra conta gravar (REPEATABLE READ) e acharia o titular livre.
        // O documento se corrige (TIT2): só vale o titular se a linha travada ainda tem o documento pedido.
        $titular = $achado === null ? null : app(Travas::class)->titular($achado->id);

        if ($titular === null || $titular->documento !== $documento) {
            // O documento novo disputado bate na UNIQUE e o `gravarComNovaTentativa` refaz a transação.
            return Titular::create(['documento' => $documento, 'tipo_documento' => strlen($documento) === 11 ? 'cpf' : 'cnpj']);
        }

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
