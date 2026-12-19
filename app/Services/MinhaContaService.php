<?php

namespace App\Services;

use App\Mail\ConfirmeEmailNovo;
use App\Mail\PedidoDeExclusao;
use App\Mail\SenhaAlterada;
use App\Models\AceiteTermos;
use App\Models\EventoConta;
use App\Models\Fazenda;
use App\Models\LinkDaConta;
use App\Models\Motorista;
use App\Models\PedidoExclusao;
use App\Models\Usuario;
use App\Rules\SenhaNova;
use App\Support\Aparelho;
use App\Support\EnderecoDeEmail;
use App\Support\Genero;
use App\Support\HorarioDaFazenda;
use App\Support\LinkDoSite;
use DomainException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Minha conta (DA6, item 2): tudo é sobre a própria conta, que chega pronta do controller; nenhum método recebe id
 * de pessoa. Cada ação grava os efeitos numa transação e o fato no histórico da conta (DA3), nunca a senha nem o link.
 * O e-mail sai depois do commit, fora da transação (DA4): se falhar, o registro continua e a resposta diz que não saiu.
 */
class MinhaContaService
{
    public function __construct(
        private readonly HistoricoDaConta $historico,
        private readonly LinkDaContaService $links,
        private readonly EncerraAcessos $acessos,
    ) {}

    /** @return array<string, mixed> */
    public function ler(Usuario $conta, ?string $sessaoAtual): array
    {
        $pendente = $this->trocaPendente($conta);

        return [
            'usuario' => [
                'id' => $conta->id,
                'nome' => $conta->nome,
                'genero' => $conta->genero,
                'email' => $conta->email,
                'email_confirmado' => $conta->email_confirmado_em !== null,
            ],
            'troca_de_email' => $pendente === null ? null : [
                'email' => $pendente->email_destino,
                'expira_em' => $pendente->expira_em->toIso8601String(),
            ],
            'fazendas' => $conta->papeis()->ativos()->whereIn('fazenda_id', Fazenda::naoApagadas()->select('id'))->with('fazenda')->orderBy('id')->get()
                ->filter(fn ($papel) => $papel->fazenda !== null)
                ->map(fn ($papel) => ['id' => $papel->fazenda->id, 'nome' => $papel->fazenda->nome, 'papel' => $papel->papel])
                ->values()->all(),
            'aparelhos' => $this->aparelhos($conta, $sessaoAtual),
            'historico' => EventoConta::where('usuario_id', $conta->id)->orderByDesc('id')->limit(10)->get()
                ->map(fn (EventoConta $evento) => [
                    'texto' => $this->texto($evento),
                    'quando' => $evento->created_at->toIso8601String(),
                    'pela_agencia' => $evento->tipo === 'senha_redefinida_pela_agencia',
                ])->all(),
            'termos' => $this->aceiteDosTermos($conta),
        ];
    }

    public function trocarNome(Usuario $conta, string $nome): Usuario
    {
        $nome = trim($nome);
        if (mb_strlen($nome) < 2 || mb_strlen($nome) > 80) {
            throw new DomainException('Informe um nome de 2 a 80 letras.');
        }

        if ($nome === $conta->nome) {
            return $conta;
        }

        DB::transaction(function () use ($conta, $nome) {
            $antes = $conta->nome;
            $conta->forceFill(['nome' => $nome])->save();
            $this->historico->registrar($conta, $conta, 'nome_trocado', ['antes' => $antes, 'depois' => $nome]);
        });

        return $conta;
    }

    /** DA8c: o gênero da própria conta. O mesmo valor de antes não grava nada. */
    public function trocarGenero(Usuario $conta, ?string $genero): Usuario
    {
        if ($genero === null || ! in_array($genero, Genero::VALORES, true)) {
            throw new DomainException('Escolha o gênero.');
        }

        if ($genero === $conta->genero) {
            return $conta;
        }

        DB::transaction(function () use ($conta, $genero) {
            $antes = $conta->genero;
            $conta->forceFill(['genero' => $genero])->save();
            $this->historico->registrar($conta, $conta, 'genero_trocado', ['antes' => $antes, 'depois' => $genero]);
        });

        return $conta;
    }

    /** @return bool se o aviso de senha alterada saiu */
    public function trocarSenha(Usuario $conta, string $atual, string $nova, string $confirmacao, ?string $sessaoAtual, ?int $chaveAtual): bool
    {
        if ($nova !== $confirmacao) {
            throw new DomainException('A confirmação não confere.');
        }
        if (($erro = SenhaNova::erro($nova)) !== null) {
            throw new DomainException($erro);
        }

        $this->conferirSenhaAtual($conta, $atual);

        $quando = now();
        DB::transaction(function () use ($conta, $nova, $sessaoAtual, $chaveAtual) {
            $conta->forceFill(['senha' => Hash::make($nova)])->save();
            $this->acessos->dessaConta($conta, $sessaoAtual, $chaveAtual);
            $this->historico->registrar($conta, $conta, 'senha_trocada');
        });

        return $this->enviar($conta->email, new SenhaAlterada($conta, $quando));
    }

    /** @return bool se o e-mail com o link saiu para o endereço novo */
    public function pedirTrocaDeEmail(Usuario $conta, string $emailNovo, string $senhaAtual): bool
    {
        $novo = EnderecoDeEmail::normalizar($emailNovo) ?? throw new DomainException('Informe um e-mail válido.');

        $this->conferirSenhaAtual($conta, $senhaAtual);

        if ($novo === $conta->email) {
            throw new DomainException('Este já é o seu e-mail.');
        }
        if (Usuario::where('email', $novo)->where('id', '!=', $conta->id)->exists()) {
            throw new DomainException('Este e-mail já é usado por outra conta.');
        }

        $token = DB::transaction(function () use ($conta, $novo) {
            $token = $this->links->emitir($conta, 'trocar_email', $novo);
            $this->historico->registrar($conta, $conta, 'troca_de_email_pedida', ['email' => $novo]);

            return $token;
        });

        return $this->enviar($novo, new ConfirmeEmailNovo($conta, LinkDoSite::para('/confirmar-email', $token)));
    }

    public function cancelarTrocaDeEmail(Usuario $conta): void
    {
        DB::transaction(function () use ($conta) {
            $pendente = $this->trocaPendente($conta) ?? throw new DomainException('Não há troca de e-mail para cancelar.');

            LinkDaConta::where('usuario_id', $conta->id)->where('finalidade', 'trocar_email')
                ->whereNull('usado_em')->whereNull('invalidado_em')->update(['invalidado_em' => now()]);
            $this->historico->registrar($conta, $conta, 'troca_de_email_cancelada', ['email' => $pendente->email_destino]);
        });
    }

    /** @return int quantos aparelhos saíram (sessões e chaves) */
    public function sairDosOutrosAparelhos(Usuario $conta, ?string $sessaoAtual, ?int $chaveAtual): int
    {
        return DB::transaction(function () use ($conta, $sessaoAtual, $chaveAtual) {
            $quantos = $this->acessos->dessaConta($conta, $sessaoAtual, $chaveAtual);
            $this->historico->registrar($conta, $conta, 'sessoes_encerradas', ['quantos' => $quantos]);

            return $quantos;
        });
    }

    /**
     * DA6 (item 3): grava o pedido de exclusão e o fato no histórico, e avisa a agência. Um segundo pedido em 24 horas
     * devolve o primeiro, sem gravar nem mandar nada de novo. Nada da conta nem da fazenda se apaga (INV-025).
     *
     * @return array{pedido_em: string, mensagem: string}
     */
    public function pedirExclusao(Usuario $conta, ?string $motivo): array
    {
        $motivo = $motivo === null || trim($motivo) === '' ? null : trim($motivo);

        [$pedido, $novo] = DB::transaction(function () use ($conta, $motivo) {
            // A linha da conta serializa dois pedidos ao mesmo tempo: só um nasce.
            Usuario::lockForUpdate()->findOrFail($conta->id);

            $recente = PedidoExclusao::where('usuario_id', $conta->id)->where('created_at', '>', now()->subHours(24))
                ->orderBy('id')->first();
            if ($recente !== null) {
                return [$recente, false];
            }

            $pedido = PedidoExclusao::create(['usuario_id' => $conta->id, 'motivo' => $motivo, 'situacao' => 'recebido']);
            $this->historico->registrar($conta, $conta, 'exclusao_de_dados_pedida', ['pedido' => $pedido->id]);

            return [$pedido, true];
        });

        if ($novo) {
            $fazendas = $conta->papeis()->with('fazenda')->orderBy('id')->get()
                ->filter(fn ($papel) => $papel->fazenda !== null)
                ->map(fn ($papel) => $papel->fazenda->nome.' ('.mb_strtolower(Genero::papel($papel->papel, $conta->genero)).')')->values()->all();
            $this->enviar(config('bovino.email.suporte') ?: null, new PedidoDeExclusao($conta, $pedido, $fazendas, Motorista::where('usuario_id', $conta->id)->exists()));
        }

        return [
            'pedido_em' => $pedido->created_at->toIso8601String(),
            'mensagem' => 'Pedido enviado em '.HorarioDaFazenda::emBrasilia($pedido->created_at)->format('d/m/Y')
                .'. A equipe Bovino vai responder no seu e-mail.',
        ];
    }

    /**
     * DA5b: reserva a tentativa ANTES de conferir, compara o valor devolvido e devolve a reserva com a senha certa.
     * Sempre fora da transação da ação: dentro dela, o 422 desfaria a contagem.
     */
    private function conferirSenhaAtual(Usuario $conta, string $senha): void
    {
        $chave = 'senha-atual:'.$conta->id;
        $segundos = (int) config('bovino.conta.senha_atual_minutos') * 60;

        $tentativas = RateLimiter::increment($chave, $segundos);
        if ($tentativas > (int) config('bovino.conta.senha_atual_tentativas')) {
            throw new HttpResponseException(response()->json([
                'mensagem' => 'Muitas tentativas com a senha atual. Espere 15 minutos.',
            ], 429, ['Retry-After' => max(1, RateLimiter::availableIn($chave))]));
        }

        if (! Hash::check($senha, (string) $conta->senha)) {
            throw new DomainException('Senha atual incorreta.');
        }

        RateLimiter::decrement($chave);
    }

    /** @return array{versao: string, aceito_em: string}|null o aceite mais novo da conta */
    private function aceiteDosTermos(Usuario $conta): ?array
    {
        $aceite = AceiteTermos::where('usuario_id', $conta->id)->orderByDesc('id')->first();

        return $aceite === null ? null : ['versao' => $aceite->versao, 'aceito_em' => $aceite->aceito_em->toIso8601String()];
    }

    private function trocaPendente(Usuario $conta): ?LinkDaConta
    {
        return LinkDaConta::where('usuario_id', $conta->id)->where('finalidade', 'trocar_email')
            ->whereNull('usado_em')->whereNull('invalidado_em')->where('expira_em', '>', now())
            ->orderByDesc('id')->first();
    }

    /** @return list<array<string, mixed>> */
    private function aparelhos(Usuario $conta, ?string $sessaoAtual): array
    {
        if (config('session.driver') !== 'database') {
            return [];
        }

        return DB::connection(config('session.connection'))->table((string) config('session.table', 'sessions'))
            ->where('user_id', $conta->id)->orderByDesc('last_activity')->get()
            ->map(fn ($linha) => Aparelho::de($linha->user_agent) + [
                'ultimo_uso' => Carbon::createFromTimestamp((int) $linha->last_activity)->toIso8601String(),
                'este_aparelho' => $sessaoAtual !== null && $linha->id === $sessaoAtual,
            ])->all();
    }

    /** O texto que a Minha conta mostra para cada tipo do histórico (tabela da DA3). */
    private function texto(EventoConta $evento): string
    {
        $dados = $evento->dados ?? [];

        return match ($evento->tipo) {
            'conta_criada' => 'Conta criada',
            'email_confirmado' => 'E-mail confirmado',
            'termos_aceitos' => 'Termos aceitos (versão '.($dados['versao'] ?? '').')',
            'nome_trocado' => 'Nome trocado de '.($dados['antes'] ?? '').' para '.($dados['depois'] ?? ''),
            'genero_trocado' => 'Gênero trocado para '.Genero::rotulo($dados['depois'] ?? null),
            'senha_trocada' => 'Senha trocada',
            'senha_redefinida' => 'Senha nova criada pelo "Esqueci minha senha"',
            'senha_redefinida_pela_agencia' => 'Senha redefinida pela equipe Bovino',
            'troca_de_email_pedida' => 'Troca de e-mail pedida para '.($dados['email'] ?? ''),
            'troca_de_email_cancelada' => 'Troca de e-mail cancelada',
            'email_trocado' => 'E-mail trocado de '.($dados['antes'] ?? '').' para '.($dados['depois'] ?? ''),
            'sessoes_encerradas' => 'Saiu dos outros aparelhos ('.($dados['quantos'] ?? 0).')',
            'exclusao_de_dados_pedida' => 'Pedido de exclusão dos dados enviado',
            // Pacote 6 (FMO1): o histórico do motorista; o que a equipe faz sai "pela equipe Bovino".
            'motorista_cadastrado' => 'Cadastro de motorista enviado',
            'motorista_aprovado' => 'Cadastro de motorista aprovado pela equipe Bovino',
            'motorista_reprovado' => 'Cadastro de motorista não aprovado pela equipe Bovino: '.($dados['motivo'] ?? ''),
            'motorista_cadastro_reenviado' => 'Cadastro de motorista enviado de novo',
            default => $evento->tipo,
        };
    }

    private function enviar(?string $destino, object $email): bool
    {
        if ($destino === null) {
            return false;
        }

        try {
            Mail::to($destino)->send($email);

            return true;
        } catch (Throwable $erro) {
            // Sem o link nem o corpo no registro: só o que falhou.
            Log::warning('Falha ao enviar o e-mail '.class_basename($email).': '.$erro->getMessage());

            return false;
        }
    }
}
