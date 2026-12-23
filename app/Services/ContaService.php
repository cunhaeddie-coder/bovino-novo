<?php

namespace App\Services;

use App\Exceptions\FazendaNaoEncontrada;
use App\Models\Conta;
use App\Models\Fazenda;
use App\Models\Lancamento;
use App\Models\Papel;
use App\Models\Titular;
use App\Support\DiaDoNegocio;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * SCHEMA-CONTRATO-CARTEIRA.md — núcleo do Vertical 27 (Carteira/Conta),
 * parte 1. Uma Conta 'externa' nasce por ação explícita do produtor
 * (criarExterna); a Conta 'bovino' nasce sozinha, sob demanda, só quando o
 * consumidor de outbox (LancamentoService) precisa dela pela primeira vez.
 */
class ContaService
{
    public function buscar(int $usuarioId, int $contaId): ?Conta
    {
        $conta = Conta::find($contaId);
        if (! $conta) {
            return null;
        }

        app(Acesso::class)->garantirDonoDoTitular($usuarioId, $conta->titular_id);

        return $conta;
    }

    public const SEM_NOME = 'Escreva o nome da conta.';

    public const NOME_REPETIDO = 'Já existe uma conta com este nome.';

    public const SEM_SALDO = 'Escreva o saldo de abertura. Pode ser zero.';

    public const SALDO_DEPOIS_DE_HOJE = 'A data do saldo não pode ser depois de hoje.';

    /** O maior valor que cabe em decimal(14,2). */
    public const VALOR_MAXIMO = 999999999999.99;

    /**
     * A conta nova (CA1): com o saldo e o dia dele, ela nasce junto com o lançamento de origem `abertura` (o saldo pode ser
     * negativo, SN1, ou zero). Só o dono do titular.
     *
     * @return array{reenvio_detectado: bool, conta: Conta}
     */
    public function criarExterna(int $usuarioId, int $titularId, string $nome, string $chaveIdempotencia, ?float $saldoDeAbertura = null, ?string $dataDoSaldo = null): array
    {
        app(Acesso::class)->garantirDonoDoTitular($usuarioId, $titularId);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        $nome = trim($nome);
        if ($nome === '') {
            throw new DomainException(self::SEM_NOME);
        }

        if (($saldoDeAbertura === null) !== ($dataDoSaldo === null)) {
            throw new DomainException(self::SEM_SALDO);
        }
        $dia = $dataDoSaldo === null ? null : DiaDoNegocio::ler($dataDoSaldo);
        // O horário (DAr13) é leitura comum: antes da transação.
        $hoje = $dia === null ? null : $this->horarioDoTitular($usuarioId, $titularId)['hoje'];

        try {
            return DB::transaction(function () use ($usuarioId, $titularId, $nome, $chaveIdempotencia, $saldoDeAbertura, $dia, $hoje) {
                $this->travarCarteira($usuarioId, $titularId);

                if ($existente = Conta::where('titular_id', $titularId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
                    return ['reenvio_detectado' => true, 'conta' => $existente];
                }

                $this->conferirNomeLivre($titularId, $nome);
                if ($dia !== null) {
                    $this->conferirSaldo($saldoDeAbertura, $dia, $hoje);
                }

                $conta = Conta::create([
                    'titular_id' => $titularId, 'tipo' => 'externa', 'nome' => $nome, 'chave_idempotencia' => $chaveIdempotencia,
                    'usuario_id' => $usuarioId, 'aberta_em' => $dia,
                ]);
                if ($dia !== null) {
                    $this->lancarAbertura($usuarioId, $conta, $saldoDeAbertura, $dia, $chaveIdempotencia);
                }

                return ['reenvio_detectado' => false, 'conta' => $conta];
            }, 3);
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e) && ($existente = Conta::where('titular_id', $titularId)->where('chave_idempotencia', $chaveIdempotencia)->first())) {
                return ['reenvio_detectado' => true, 'conta' => $existente];
            }
            throw $e;
        }
    }

    /**
     * "Informar o saldo" (DL1): o saldo de abertura de uma conta que está sem ele (desfeito, ou conta de antes).
     *
     * @return array{reenvio_detectado: bool, conta: Conta}
     */
    public function informarSaldoDeAbertura(int $usuarioId, int $contaId, float $saldo, string $dataDoSaldo, string $chaveIdempotencia): array
    {
        $conta = $this->contaDoDono($usuarioId, $contaId);
        $this->recusarContaBovino($conta);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }
        $dia = DiaDoNegocio::ler($dataDoSaldo);
        $hoje = $this->horarioDoTitular($usuarioId, $conta->titular_id)['hoje'];

        return DB::transaction(function () use ($usuarioId, $conta, $saldo, $dia, $hoje, $chaveIdempotencia) {
            $this->travarCarteira($usuarioId, $conta->titular_id);

            $repetido = Lancamento::where('conta_id', $conta->id)->where('chave_idempotencia', 'abertura:'.$chaveIdempotencia)->exists();
            $atual = Conta::findOrFail($conta->id);
            if ($repetido) {
                return ['reenvio_detectado' => true, 'conta' => $atual];
            }
            if ($atual->aberta_em !== null) {
                throw new DomainException('Esta conta começa em '.self::dataBr($atual->aberta_em).'.');
            }
            $this->conferirSaldo($saldo, $dia, $hoje);
            $this->recusarDepoisDeLancamento($atual->id, $dia);

            $this->lancarAbertura($usuarioId, $atual, $saldo, $dia, $chaveIdempotencia);
            $atual->update(['aberta_em' => $dia]);

            return ['reenvio_detectado' => false, 'conta' => $atual];
        }, 3);
    }

    /** Mudar o nome (NC1 = A). Repetir o mesmo pedido dá o mesmo resultado. A Conta Bovino não muda de nome. */
    public function renomear(int $usuarioId, int $contaId, string $nome): Conta
    {
        $conta = $this->contaDoDono($usuarioId, $contaId);
        if ($conta->tipo === 'bovino') {
            throw new FazendaNaoEncontrada;
        }
        $nome = trim($nome);
        if ($nome === '') {
            throw new DomainException(self::SEM_NOME);
        }

        return DB::transaction(function () use ($usuarioId, $conta, $nome) {
            $this->travarCarteira($usuarioId, $conta->titular_id);
            $this->conferirNomeLivre($conta->titular_id, $nome, $conta->id);
            $atual = Conta::findOrFail($conta->id);
            $atual->update(['nome' => $nome]);

            return $atual;
        }, 3);
    }

    /** A conta, só para o dono do titular; a que não existe recebe a mesma recusa (INV-029). */
    public function contaDoDono(int $usuarioId, int $contaId): Conta
    {
        $conta = Conta::find($contaId) ?? throw new FazendaNaoEncontrada;
        app(Acesso::class)->garantirDonoDoTitular($usuarioId, $conta->titular_id);

        return $conta;
    }

    /**
     * A trava de toda gravação da Carteira feita por pessoa: a conta de usuário compartilhada (a chave estrangeira de quem
     * lançou) e depois o titular, na ordem do `Travas`. Só dentro de uma transação, antes de qualquer leitura que decide.
     */
    public function travarCarteira(int $usuarioId, int $titularId): void
    {
        $travas = app(Travas::class);
        $travas->contaCompartilhada($usuarioId);
        $travas->titular($titularId) ?? throw new FazendaNaoEncontrada;
    }

    /**
     * O calendário do titular, que tem fazendas em vários fusos: `hoje` é o maior dia entre as fazendas dele de que a pessoa
     * é dona; a fazenda de referência (a de menor número) dá o dia dos instantes e leva o registro do desfazer. Leitura
     * comum: sempre antes da transação (DAr13).
     *
     * @return array{fazenda_id: int, hoje: string, horario: HojeDaFazenda}
     */
    public function horarioDoTitular(int $usuarioId, int $titularId): array
    {
        $minhas = Papel::ativos()->where('usuario_id', $usuarioId)->where('papel', 'dono')->select('fazenda_id');
        $fazendas = Fazenda::naoApagadas()->where('titular_id', $titularId)->whereIn('id', $minhas)->orderBy('id')->get();
        if ($fazendas->isEmpty()) {
            throw new FazendaNaoEncontrada;
        }

        return [
            'fazenda_id' => $fazendas->first()->id,
            'hoje' => $fazendas->map(fn (Fazenda $f) => HojeDaFazenda::de($f)->data())->max(),
            'horario' => HojeDaFazenda::de($fazendas->first()),
        ];
    }

    public static function dataBr(string $dia): string
    {
        return Carbon::createFromFormat('!Y-m-d', substr($dia, 0, 10))->format('d/m/Y');
    }

    private function recusarContaBovino(Conta $conta): void
    {
        if ($conta->tipo === 'bovino') {
            throw new DomainException(LancamentoService::BOVINO_NAO_ACEITA);
        }
    }

    /** O nome é um só por titular, sem olhar maiúsculas; "Conta Bovino" é do sistema, mesmo antes de ela nascer. */
    private function conferirNomeLivre(int $titularId, string $nome, ?int $exceto = null): void
    {
        $nomes = Conta::where('titular_id', $titularId)->when($exceto !== null, fn ($q) => $q->where('id', '!=', $exceto))->pluck('nome');
        $novo = mb_strtolower($nome);
        if ($nomes->push('Conta Bovino')->contains(fn (string $n) => mb_strtolower(trim($n)) === $novo)) {
            throw new DomainException(self::NOME_REPETIDO);
        }
    }

    private function conferirSaldo(float $saldo, string $dia, string $hoje): void
    {
        if (abs($saldo) > self::VALOR_MAXIMO || abs($saldo * 100 - round($saldo * 100)) > 1e-3) {
            throw new DomainException(self::SEM_SALDO);
        }
        if ($dia > $hoje) {
            throw new DomainException(self::SALDO_DEPOIS_DE_HOJE);
        }
    }

    /** O que se lançou antes do dia do saldo já está nele e contaria duas vezes. O lançamento desfeito não conta. */
    private function recusarDepoisDeLancamento(int $contaId, string $dia): void
    {
        $primeiro = Lancamento::where('conta_id', $contaId)->where('origem', '!=', 'desfeito')
            ->whereNotIn('id', Lancamento::where('conta_id', $contaId)->whereNotNull('desfaz_lancamento_id')->select('desfaz_lancamento_id'))
            ->min('data_lancamento');
        if ($primeiro !== null && $dia > substr((string) $primeiro, 0, 10)) {
            throw new DomainException('Já há lançamentos antes desta data. Escolha uma data até '.self::dataBr((string) $primeiro).'.');
        }
    }

    private function lancarAbertura(int $usuarioId, Conta $conta, float $saldo, string $dia, string $chave): void
    {
        Lancamento::create([
            'conta_id' => $conta->id,
            'tipo' => $saldo < 0 ? 'saida' : 'entrada',
            'valor' => abs($saldo),
            'data_lancamento' => $dia,
            'descricao' => 'Saldo de abertura',
            'origem' => 'abertura',
            'usuario_id' => $usuarioId,
            'chave_idempotencia' => 'abertura:'.$chave,
        ]);
    }

    // SCHEMA-CONTRATO-CARTEIRA.md §4 — chamado só pelo consumidor de outbox
    // (LancamentoService), nunca por uma ação direta do usuário. INV-055:
    // no máximo 1 Conta 'bovino' por Titular. Diferente de Kyc/FazendaPerfil/
    // Titular (que têm uma coluna UNIQUE de verdade protegendo o valor que
    // colide), 'bovino' Contas não têm nenhuma coluna assim — o único jeito
    // real de impedir 2 Contas 'bovino' concorrentes pro mesmo Titular é
    // serializar via lock no próprio Titular (a linha-pai), não um
    // catch(QueryException) que nunca dispararia (não existe UNIQUE(titular_id)
    // condicionado a tipo='bovino' portável entre MySQL/SQLite).
    public function buscarOuCriarContaBovino(int $titularId): Conta
    {
        return DB::transaction(function () use ($titularId) {
            Titular::where('id', $titularId)->lockForUpdate()->firstOrFail();

            $contaBovino = Conta::where('titular_id', $titularId)->where('tipo', 'bovino')->first();
            if ($contaBovino) {
                return $contaBovino;
            }

            return Conta::create(['titular_id' => $titularId, 'tipo' => 'bovino', 'nome' => 'Conta Bovino']);
        });
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
