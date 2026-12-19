<?php

namespace App\Services;

use App\Models\Fazenda;
use App\Models\Motorista;
use App\Models\OrdemFrete;
use App\Models\Papel;
use App\Models\PropostaFrete;
use App\Models\Usuario;
use App\Support\DocumentoBrasileiro;
use App\Support\HorarioDaFazenda;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * VERTICAL-FRETE-LOGISTICA.md §3, DE15 e FM7 = A: o motorista é uma conta sem fazenda (uma conta, um papel, como na AL8) que se
 * cadastra sozinha, com CPF, CNH, placa, telefone e cidade; nasce `pendente`. A equipe Bovino aprova ou reprova pelos comandos
 * `motoristas:aprovar` e `motoristas:reprovar` (sem administrador: o autor é a agência, até o painel da etapa 6). Os fatos do
 * motorista vão ao histórico da conta (`HistoricoDaConta`), porque ele não tem fazenda para o `registrarEvento`.
 *
 * A trava da conta é a primeira (AL8), a mesma da criação de fazenda e do aceite de convite. Reprovar: o motorista, depois os lances
 * dele (LFR11), sem travar pedido.
 */
class MotoristaService
{
    public const CONTA_DE_FAZENDA = 'Esta conta é da %s e não se cadastra como motorista. Faça o cadastro de motorista com outro e-mail.';

    public const CONTA_DE_MOTORISTA_NAO_CRIA = 'Esta conta é de motorista e não cria fazenda. Crie a fazenda com outro e-mail.';

    public const CONTA_DE_MOTORISTA_NAO_ENTRA = 'Esta conta é de motorista e não entra na equipe de uma fazenda. Aceite o convite com outro e-mail.';

    public function __construct(private readonly EmailsDoFrete $emails) {}

    /**
     * O cadastro "Sou motorista" (e o reenvio do reprovado, FM6 = A: volta a `pendente`, sem o motivo).
     *
     * @param  array{documento: string, cnh: string, placa: string, telefone: string, cidade: string, uf: string}  $dados
     */
    public function cadastrar(int $usuarioId, array $dados): Motorista
    {
        $conta = Usuario::findOrFail($usuarioId);
        if ($conta->email_confirmado_em === null) {
            throw new DomainException('Confirme o seu e-mail para se cadastrar como motorista.');
        }
        $limpos = $this->conferir($dados);

        try {
            return DB::transaction(function () use ($usuarioId, $limpos) {
                app(Travas::class)->conta($usuarioId);
                $conta = Usuario::findOrFail($usuarioId);

                if (($fazenda = $this->fazendaDaConta($usuarioId)) !== null) {
                    throw new DomainException(sprintf(self::CONTA_DE_FAZENDA, $fazenda));
                }

                $motorista = Motorista::where('usuario_id', $usuarioId)->lockForUpdate()->first();
                if ($motorista === null) {
                    $motorista = Motorista::create(['usuario_id' => $usuarioId, 'status' => 'pendente'] + $limpos);
                    app(HistoricoDaConta::class)->registrar($conta, $conta, 'motorista_cadastrado');

                    return $motorista;
                }
                if ($motorista->status !== 'reprovado') {
                    throw new DomainException('Você já enviou o cadastro de motorista.');
                }

                $motorista->update(['status' => 'pendente', 'motivo_reprovacao' => null, 'aprovado_em' => null, 'aprovado_por' => null] + $limpos);
                app(HistoricoDaConta::class)->registrar($conta, $conta, 'motorista_cadastro_reenviado');

                return $motorista->fresh();
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000') {
                throw new DomainException('Você já enviou o cadastro de motorista.');
            }
            throw $e;
        }
    }

    public function aprovar(int $motoristaId): Motorista
    {
        [$motorista, $mudou] = DB::transaction(function () use ($motoristaId) {
            $motorista = Motorista::lockForUpdate()->find($motoristaId);
            if (! $motorista) {
                throw new DomainException("Motorista #{$motoristaId} não encontrado.");
            }
            if ($motorista->status === 'aprovado') {
                return [$motorista, false];
            }

            $motorista->update(['status' => 'aprovado', 'aprovado_em' => now(), 'aprovado_por' => null, 'motivo_reprovacao' => null]);
            app(HistoricoDaConta::class)->registrar($motorista->usuario, null, 'motorista_aprovado');

            return [$motorista->fresh(), true];
        });

        if ($mudou) {
            $this->emails->motoristaAprovado($motorista);
        }

        return $motorista;
    }

    /** O reprovar recusa, na mesma transação, os lances pendentes do motorista (INV-042). */
    public function reprovar(int $motoristaId, string $motivo): Motorista
    {
        $motivo = trim($motivo);
        if ($motivo === '') {
            throw new DomainException('Diga o motivo: o motorista o recebe por e-mail para corrigir o cadastro.');
        }
        if (mb_strlen($motivo) > 200) {
            throw new DomainException('O motivo tem até 200 letras.');
        }

        $motorista = null;
        // LFR11: a ordem das travas é o pedido, o lance e o motorista. O reprovar sabe o motorista e não os pedidos; ele lê os pedidos dos lances
        // pendentes sem trava, trava esses pedidos (por id) e só depois o motorista. Recusar o lance muda a coluna `pendente` (a chave do UNIQUE com o
        // pedido), e o banco pede uma trava compartilhada no pedido: sem isto, o reprovar com o motorista na mão esperava o pedido que a contratação
        // segurava enquanto esperava o motorista (1213, achado no MySQL pela prova F5). Lance novo que apareceu entre a leitura e a trava: refaz.
        for ($tentativa = 1; $motorista === null; $tentativa++) {
            $pedidos = PropostaFrete::where('motorista_id', $motoristaId)->where('status', 'pendente')->orderBy('ordem_frete_id')->pluck('ordem_frete_id')->unique()->values()->all();
            $motorista = $this->reprovarTrancado($motoristaId, $motivo, $pedidos, $tentativa < 5);
        }
        $this->emails->motoristaReprovado($motorista);

        return $motorista;
    }

    /**
     * @param  array<int, int>  $pedidos
     */
    private function reprovarTrancado(int $motoristaId, string $motivo, array $pedidos, bool $podeRefazer): ?Motorista
    {
        return DB::transaction(function () use ($motoristaId, $motivo, $pedidos, $podeRefazer) {
            if ($pedidos !== []) {
                OrdemFrete::whereIn('id', $pedidos)->orderBy('id')->lockForUpdate()->get();
            }
            $motorista = Motorista::lockForUpdate()->find($motoristaId);
            if (! $motorista) {
                throw new DomainException("Motorista #{$motoristaId} não encontrado.");
            }
            $lances = PropostaFrete::where('motorista_id', $motorista->id)->where('status', 'pendente')->orderBy('id')->lockForUpdate()->get();
            if ($podeRefazer && $lances->pluck('ordem_frete_id')->unique()->diff($pedidos)->isNotEmpty()) {
                return null;
            }

            $motorista->update(['status' => 'reprovado', 'aprovado_em' => now(), 'aprovado_por' => null, 'motivo_reprovacao' => $motivo]);
            foreach ($lances as $lance) {
                $lance->update(['status' => 'recusada']);
            }
            app(HistoricoDaConta::class)->registrar($motorista->usuario, null, 'motorista_reprovado', ['motivo' => $motivo]);

            return $motorista->fresh();
        });
    }

    /** O nome da primeira fazenda (por nome) em que a conta tem papel ativo, ou nulo se não tem nenhum. */
    public function fazendaDaConta(int $usuarioId): ?string
    {
        $nomes = Papel::ativos()->where('usuario_id', $usuarioId)->whereIn('fazenda_id', Fazenda::naoApagadas()->select('id'))->with('fazenda')->get()
            ->map(fn (Papel $p) => $p->fazenda->nomeNaFrase())->sort();

        return $nomes->isEmpty() ? null : (string) $nomes->first();
    }

    /** A conta é de motorista (FM7): ela não cria fazenda nem entra na equipe de uma. */
    public function ehMotorista(int $usuarioId): bool
    {
        return Motorista::where('usuario_id', $usuarioId)->exists();
    }

    /**
     * @param  array<string, mixed>  $dados
     * @return array<string, string>
     */
    private function conferir(array $dados): array
    {
        $digitos = fn (string $campo): string => preg_replace('/\D/', '', (string) ($dados[$campo] ?? '')) ?? '';

        $cpf = $digitos('documento');
        if (! DocumentoBrasileiro::cpfValido($cpf)) {
            throw new DomainException('O CPF não confere. Confira os números.');
        }
        $cnh = $digitos('cnh');
        if (strlen($cnh) !== 11) {
            throw new DomainException('A CNH tem 11 números.');
        }
        $placa = mb_strtoupper(str_replace(['-', ' '], '', trim((string) ($dados['placa'] ?? ''))));
        if (preg_match('/^[A-Z]{3}[0-9]{4}$/', $placa) !== 1 && preg_match('/^[A-Z]{3}[0-9][A-Z][0-9]{2}$/', $placa) !== 1) {
            throw new DomainException('A placa tem de ser como ABC-1D23 ou ABC1D23.');
        }
        $telefone = $digitos('telefone');
        if (strlen($telefone) < 10 || strlen($telefone) > 11) {
            throw new DomainException('O telefone precisa ter o DDD e o número.');
        }
        $cidade = trim((string) ($dados['cidade'] ?? ''));
        $uf = mb_strtoupper(trim((string) ($dados['uf'] ?? '')));
        if ($cidade === '' || ! in_array($uf, [...array_keys(HorarioDaFazenda::POR_ESTADO), 'AM'], true)) {
            throw new DomainException('Informe a cidade e o estado.');
        }

        return ['documento' => $cpf, 'cnh' => $cnh, 'placa' => $placa, 'telefone' => $telefone, 'cidade' => $cidade, 'uf' => $uf];
    }
}
