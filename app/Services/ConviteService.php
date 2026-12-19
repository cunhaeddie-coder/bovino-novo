<?php

namespace App\Services;

use App\Exceptions\FazendaNaoEncontrada;
use App\Mail\Convite as EmailDoConvite;
use App\Models\Convite;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\Genero;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * O convite para a equipe (DA14, item 5): convidar, reenviar, cancelar (só o dono), consultar (sem login), aceitar (logado) e
 * aceitar criando a conta. O link vale 7 dias e serve uma vez; o token só existe em claro no e-mail (no banco fica o sha256).
 *
 * Toda ação que grava começa a transação com a trava exclusiva da fazenda (a primeira consulta, DA14), salvo o aceite de gerente,
 * que antes pega a trava da conta (AL8: a mesma que a criação de fazenda pega, sempre antes de qualquer fazenda, sem volta); o convite se lê e trava
 * depois dela (a ordem é fazenda, papéis, convites). O e-mail sai depois do commit. O convite que não vale (inexistente, vencido,
 * cancelado, aceito ou de fazenda apagada) responde sempre a mesma coisa, e a validade vem antes do "outro e-mail".
 */
class ConviteService
{
    use RegistraEventoDominio;

    public const MENSAGEM_NAO_VALE = 'Este convite não vale mais. Peça um novo a quem convidou você.';

    public const DIAS_DE_VALIDADE = 7;

    public function __construct(
        private readonly HistoricoDaConta $historico,
        private readonly TermosService $termos,
    ) {}

    /**
     * @return array{reenvio_detectado: bool, email_enviado: bool, convite: array<string, mixed>}
     */
    public function convidar(int $usuarioId, int $fazendaId, string $nome, string $email, string $papel, string $chave): array
    {
        app(Acesso::class)->garantirDono($usuarioId, $fazendaId);

        if ($existente = $this->porChave($fazendaId, $chave)) {
            return $this->respostaDeReenvio($existente);
        }

        $token = $this->novoToken();

        try {
            [$convite, $criado] = DB::transaction(function () use ($usuarioId, $fazendaId, $nome, $email, $papel, $chave, $token) {
                $this->travarDaFazenda($usuarioId, $fazendaId);

                if ($concorrente = $this->porChave($fazendaId, $chave)) {
                    return [$concorrente, false];
                }

                $jaNaEquipe = Papel::ativos()->where('fazenda_id', $fazendaId)
                    ->whereIn('usuario_id', Usuario::where('email', $email)->select('id'))->exists();
                if ($jaNaEquipe) {
                    throw new DomainException('Esta pessoa já faz parte da equipe.');
                }
                if (Convite::pendentes()->where('fazenda_id', $fazendaId)->where('email', $email)->exists()) {
                    throw new DomainException('Já existe um convite pendente para este e-mail.');
                }

                $convite = Convite::create([
                    'fazenda_id' => $fazendaId, 'email' => $email, 'nome' => $nome, 'papel' => $papel, 'convidado_por_id' => $usuarioId,
                    'token_hash' => hash('sha256', $token), 'expira_em' => now()->addDays(self::DIAS_DE_VALIDADE),
                    'chave_idempotencia' => $chave,
                ]);

                $this->registrarEvento('convite_enviado', $fazendaId, "convite-{$convite->id}-enviado", [
                    'tipo' => 'convite_enviado', 'convite_id' => $convite->id, 'email' => $email, 'papel' => $papel,
                ], $usuarioId);

                return [$convite, true];
            }, 3);
        } catch (QueryException $erro) {
            // A UNIQUE (fazenda, chave): a mesma chave ao mesmo tempo devolve o convite que o outro pedido criou.
            if ($erro->getCode() === '23000' && ($existente = $this->porChave($fazendaId, $chave))) {
                return $this->respostaDeReenvio($existente);
            }
            throw $erro;
        }

        if (! $criado) {
            return $this->respostaDeReenvio($convite);
        }

        return [
            'reenvio_detectado' => false,
            'email_enviado' => $this->enviarEmail($convite, $token),
            'convite' => EquipeService::apresentarConvite($convite->fresh()),
        ];
    }

    /**
     * Token novo, mais 7 dias, e o link antigo para de valer (DA14).
     *
     * @return array{email_enviado: bool, convite: array<string, mixed>}
     */
    public function reenviar(int $usuarioId, int $fazendaId, int $conviteId): array
    {
        app(Acesso::class)->garantirDono($usuarioId, $fazendaId);
        $token = $this->novoToken();

        $convite = DB::transaction(function () use ($usuarioId, $fazendaId, $conviteId, $token) {
            $this->travarDaFazenda($usuarioId, $fazendaId);
            $convite = $this->convitePendenteDaFazenda($fazendaId, $conviteId);
            $agora = now();

            $convite->update(['token_hash' => hash('sha256', $token), 'expira_em' => $agora->copy()->addDays(self::DIAS_DE_VALIDADE), 'reenviado_em' => $agora]);

            $this->registrarEvento('convite_reenviado', $fazendaId, "convite-{$convite->id}-reenviado-".substr(hash('sha256', $token), 0, 16), [
                'tipo' => 'convite_reenviado', 'convite_id' => $convite->id, 'email' => $convite->email,
            ], $usuarioId);

            return $convite;
        }, 3);

        return ['email_enviado' => $this->enviarEmail($convite, $token), 'convite' => EquipeService::apresentarConvite($convite->fresh())];
    }

    /** O dono cancela o convite pendente. O payload do evento é o mesmo do apagar da fazenda: `convite_id` e `motivo`. */
    public function cancelar(int $usuarioId, int $fazendaId, int $conviteId): void
    {
        app(Acesso::class)->garantirDono($usuarioId, $fazendaId);

        DB::transaction(function () use ($usuarioId, $fazendaId, $conviteId) {
            $this->travarDaFazenda($usuarioId, $fazendaId);
            $convite = $this->convitePendenteDaFazenda($fazendaId, $conviteId);

            $convite->update(['situacao' => Convite::CANCELADO, 'cancelado_por_id' => $usuarioId, 'cancelado_em' => now()]);

            $this->registrarEvento('convite_cancelado', $fazendaId, "convite-{$convite->id}-cancelado", [
                'tipo' => 'convite_cancelado', 'convite_id' => $convite->id, 'motivo' => 'cancelado_a_mao',
            ], $usuarioId);
        }, 3);
    }

    /**
     * O que a tela do convite mostra, sem login. Convite que não vale: sempre a mesma recusa.
     *
     * @return array<string, mixed>
     */
    public function consultar(string $token): array
    {
        $convite = $this->valido($this->porToken($token));

        return [
            'fazenda' => ['id' => $convite->fazenda->id, 'nome' => $convite->fazenda->nome, 'estado' => $convite->fazenda->estado],
            'vale_ate' => HojeDaFazenda::de($convite->fazenda)->diaDe($convite->expira_em),
            'convidado_por' => ['nome' => $convite->convidadoPor->nome],
            'papel' => $convite->papel,
            'email' => $convite->email,
            'nome' => $convite->nome,
            'conta_existe' => Usuario::where('email', $convite->email)->exists(),
        ];
    }

    /** O e-mail do convite, se ele ainda vale (o limite de criar conta conta por ele); `null` se não vale. */
    public function emailDoConviteValido(string $token): ?string
    {
        $convite = $this->porToken($token);

        return $this->estaValido($convite) ? $convite->email : null;
    }

    /**
     * Aceitar logado: a conta tem de ser a do e-mail do convite. Nasce o papel do convite (com quem concedeu e o convite),
     * o convite vira `aceito` e grava `membro_entrou`.
     *
     * @return array{fazenda: Fazenda, papel: string}
     */
    public function aceitar(Usuario $usuario, string $token): array
    {
        $previo = $this->valido($this->porToken($token));
        $this->conferirContaDoConvite($usuario, $previo);

        return DB::transaction(function () use ($usuario, $previo) {
            // AL8: a conta primeiro (nos dois papéis), depois a fazenda e o convite. A mesma trava da conta põe em fila a criação de
            // fazenda, o outro aceite e o tornar dono dela; as conferências "é dono?" e "é gerente?" vêm depois das travas, com a foto atual.
            app(Travas::class)->conta($usuario->id);
            $fazenda = $this->travarDoConvite($previo);
            $convite = $this->valido(app(Travas::class)->convite($previo->id));
            $this->conferirContaDoConvite($usuario, $convite);

            return $this->entrar($usuario, $convite, $fazenda);
        }, 3);
    }

    /**
     * Aceitar criando a conta: a conta nasce com o e-mail do convite já confirmado (o link chegou lá), o gênero mandado e o
     * aceite dos termos, e o papel do convite. O controle abre a sessão. Os campos já chegam validados.
     *
     * @return array{usuario: Usuario, fazenda: Fazenda, papel: string}
     */
    public function aceitarCriandoConta(string $token, string $nome, string $genero, string $senha): array
    {
        $previo = $this->valido($this->porToken($token));
        $this->recusarSeJaTemConta($previo->email);
        $hash = Hash::make($senha);

        try {
            return DB::transaction(function () use ($previo, $nome, $genero, $hash) {
                $fazenda = $this->travarDoConvite($previo);
                $convite = $this->valido(app(Travas::class)->convite($previo->id));
                $this->recusarSeJaTemConta($convite->email);

                $conta = new Usuario(['nome' => trim($nome), 'genero' => $genero, 'email' => $convite->email, 'senha' => $hash, 'eh_administrador' => false]);
                $conta->forceFill(['email_confirmado_em' => now()])->save();
                $this->historico->registrar($conta, $conta, 'conta_criada');
                $this->termos->gravarAceite($conta);
                $this->historico->registrar($conta, $conta, 'email_confirmado', ['email' => $conta->email]);

                return ['usuario' => $conta] + $this->entrar($conta, $convite, $fazenda);
            }, 3);
        } catch (QueryException $erro) {
            // A UNIQUE do e-mail: duas contas ao mesmo tempo, a segunda cai no caminho de "já tem conta".
            if ($erro->getCode() === '23000') {
                $this->recusarSeJaTemConta($previo->email);
            }
            throw $erro;
        }
    }

    /** Nasce o papel, o convite vira aceito e grava `membro_entrou`. A fazenda já está travada. */
    private function entrar(Usuario $usuario, Convite $convite, Fazenda $fazenda): array
    {
        $papel = Papel::create([
            'usuario_id' => $usuario->id, 'fazenda_id' => $convite->fazenda_id, 'papel' => $convite->papel,
            'concedido_por_id' => $convite->convidado_por_id, 'convite_id' => $convite->id,
        ]);
        $convite->update(['situacao' => Convite::ACEITO, 'aceito_por_id' => $usuario->id, 'aceito_em' => now()]);

        $this->registrarEvento('membro_entrou', $convite->fazenda_id, "papel-{$papel->id}-entrou", [
            'tipo' => 'membro_entrou', 'papel_id' => $papel->id, 'usuario_id' => $usuario->id, 'papel' => $papel->papel, 'convite_id' => $convite->id,
        ], $usuario->id);

        return ['fazenda' => $fazenda, 'papel' => $papel->papel];
    }

    /** O e-mail da conta é o do convite, e a pessoa ainda não está na equipe. */
    private function conferirContaDoConvite(Usuario $usuario, Convite $convite): void
    {
        if ($usuario->email !== $convite->email) {
            throw new DomainException('Este convite é para outro e-mail.');
        }
        if (Papel::ativos()->where('usuario_id', $usuario->id)->where('fazenda_id', $convite->fazenda_id)->exists()) {
            throw new DomainException('Você já faz parte da equipe desta fazenda.');
        }
        // FM7 = A: a conta de motorista não entra na equipe de uma fazenda. O convite segue aberto para outro e-mail.
        if (app(MotoristaService::class)->ehMotorista($usuario->id)) {
            throw new DomainException(MotoristaService::CONTA_DE_MOTORISTA_NAO_ENTRA);
        }
        // AL8: quem é dono de fazenda não entra como gerente com o mesmo login. O convite segue aberto para outra conta.
        if ($convite->papel === 'gerente' && ($donoDe = $this->fazendaOndeEDono($usuario->id)) !== null) {
            throw new DomainException("Esta conta é dona da {$donoDe} e não entra como gerente em outra fazenda. Aceite o convite com outro e-mail.");
        }
        // VC2 = A (LVQ2): uma conta, um papel. A conta de vaqueiro só entra como vaqueiro; as outras contas não entram como vaqueiro.
        $fazendas = app(FazendaService::class);
        if (in_array($convite->papel, ['gerente', 'dono'], true) && ($vaqueiroDe = $fazendas->fazendaOndeEVaqueiro($usuario->id)) !== null) {
            $papel = Genero::mencaoGeral($convite->papel);

            throw new DomainException("Esta conta é de vaqueiro da {$vaqueiroDe} e não entra como {$papel} em outra fazenda. Aceite o convite com outro e-mail.");
        }
        if ($convite->papel === 'vaqueiro') {
            if (($donoDe = $this->fazendaOndeEDono($usuario->id)) !== null) {
                throw new DomainException("Esta conta é dona da {$donoDe} e não entra como vaqueiro em outra fazenda. Aceite o convite com outro e-mail.");
            }
            if (($gerenteDe = $fazendas->fazendaOndeEGerente($usuario->id)) !== null) {
                throw new DomainException("Esta conta é de gerente da {$gerenteDe} e não entra como vaqueiro em outra fazenda. Aceite o convite com outro e-mail.");
            }
        }
        // AL8: quem é gerente de uma fazenda não entra como dono de outra com o mesmo login. O convite segue aberto para outra conta.
        if ($convite->papel === 'dono' && ($gerenteDe = app(FazendaService::class)->fazendaOndeEGerente($usuario->id)) !== null) {
            $produtor = Genero::mencaoGeral('dono');

            throw new DomainException("Esta conta é de gerente da {$gerenteDe} e não entra como {$produtor} em outra fazenda. Aceite o convite com outro e-mail.");
        }
    }

    /** O nome na frase da primeira fazenda (por nome) onde a conta é dona ativa, ou `null` se não é dona de nenhuma. */
    private function fazendaOndeEDono(?int $usuarioId): ?string
    {
        if ($usuarioId === null) {
            return null;
        }

        $nomes = Papel::ativos()->where('usuario_id', $usuarioId)->where('papel', 'dono')
            ->whereIn('fazenda_id', Fazenda::naoApagadas()->select('id'))->with('fazenda')->get()
            ->map(fn (Papel $p) => $p->fazenda->nomeNaFrase())->sort();

        return $nomes->isEmpty() ? null : (string) $nomes->first();
    }

    private function recusarSeJaTemConta(string $email): void
    {
        if (Usuario::where('email', $email)->exists()) {
            throw new DomainException('Já existe uma conta com este e-mail. Entre para aceitar.');
        }
    }

    /** A primeira consulta da transação (DA14): a fazenda do convite, exclusiva. Fazenda apagada: o convite não vale mais. */
    private function travarDoConvite(Convite $previo): Fazenda
    {
        $fazenda = app(Travas::class)->fazendaExclusiva($previo->fazenda_id);
        if ($fazenda === null || $fazenda->apagada_em !== null) {
            throw new DomainException(self::MENSAGEM_NAO_VALE);
        }

        return $fazenda;
    }

    /** A primeira consulta da transação do dono: a fazenda, exclusiva, e o `Acesso` de novo depois dela. */
    private function travarDaFazenda(int $usuarioId, int $fazendaId): Fazenda
    {
        $fazenda = app(Travas::class)->fazendaExclusiva($fazendaId);
        if ($fazenda === null || $fazenda->apagada_em !== null) {
            throw new FazendaNaoEncontrada;
        }
        app(Acesso::class)->garantirDono($usuarioId, $fazendaId);

        return $fazenda;
    }

    /** O convite pendente da fazenda, trava exclusiva; o de outra fazenda ou que não existe recebe a recusa uniforme (INV-029). */
    private function convitePendenteDaFazenda(int $fazendaId, int $conviteId): Convite
    {
        $convite = app(Travas::class)->convite($conviteId);
        if ($convite === null || $convite->fazenda_id !== $fazendaId) {
            throw new FazendaNaoEncontrada;
        }
        if ($convite->situacao !== Convite::PENDENTE) {
            throw new DomainException($convite->situacao === Convite::ACEITO ? 'Este convite já foi aceito.' : 'Este convite já foi cancelado.');
        }

        return $convite;
    }

    private function porToken(string $token): ?Convite
    {
        return $token === '' ? null : Convite::with(['fazenda', 'convidadoPor'])->where('token_hash', hash('sha256', $token))->first();
    }

    private function porChave(int $fazendaId, string $chave): ?Convite
    {
        return Convite::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
    }

    private function estaValido(?Convite $convite): bool
    {
        return $convite !== null
            && $convite->situacao === Convite::PENDENTE
            && ! $convite->vencido()
            && $convite->fazenda !== null
            && $convite->fazenda->apagada_em === null;
    }

    private function valido(?Convite $convite): Convite
    {
        $convite?->loadMissing(['fazenda', 'convidadoPor']);
        if (! $this->estaValido($convite)) {
            throw new DomainException(self::MENSAGEM_NAO_VALE);
        }

        return $convite;
    }

    private function novoToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** @return array{reenvio_detectado: bool, email_enviado: bool, convite: array<string, mixed>} */
    private function respostaDeReenvio(Convite $convite): array
    {
        return ['reenvio_detectado' => true, 'email_enviado' => false, 'convite' => EquipeService::apresentarConvite($convite)];
    }

    /** O e-mail sai depois do commit, fora da transação; se falhar, o convite continua e a resposta diz `email_enviado: false`. */
    private function enviarEmail(Convite $convite, string $token): bool
    {
        try {
            $convite->loadMissing(['fazenda', 'convidadoPor']);
            Mail::to($convite->email)->send(new EmailDoConvite($convite, $convite->fazenda, $convite->convidadoPor, $token));

            return true;
        } catch (Throwable $erro) {
            Log::warning('Falha ao enviar o e-mail do convite: '.$erro->getMessage());

            return false;
        }
    }
}
