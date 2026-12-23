<?php

namespace App\Services\Desfazer;

use App\Exceptions\FazendaNaoEncontrada;
use App\Exceptions\RecusaPorFato;
use App\Models\Conta;
use App\Models\Desfazer;
use App\Models\EventoDominio;
use App\Models\Lancamento;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\ContaService;
use App\Services\OrigemDaConta;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * DQ12: desfazer um lançamento à mão ou o saldo de abertura. Lançamento só se insere: nasce o contrário, de origem
 * `desfeito`, na mesma conta e no mesmo dia, ligado por `desfaz_lancamento_id` (único: uma vez só). O saldo continua a
 * soma (INV-053). O que veio do Financeiro não se desfaz aqui. A linha em `desfazeres` e o evento ficam na fazenda de
 * referência do titular (`ContaService::horarioDoTitular`): a Carteira não é de uma fazenda.
 */
class DesfazerLancamentoCarteiraService
{
    use RegistraEventoDominio;

    public const DO_FINANCEIRO = 'Este veio do Financeiro. Para desfazer, abra a venda, a compra ou a conta paga.';

    private const CHAVE_DE_OUTRA = 'A chave de reenvio já pertence a outra operação: nenhum efeito aplicado.';

    /** @return array{reenvio_detectado: bool, desfazer: Desfazer, lancamento: Lancamento} */
    public function desfazer(int $usuarioId, int $lancamentoId, string $chave, ?string $motivo = null): array
    {
        $original = Lancamento::with('conta')->find($lancamentoId) ?? throw new FazendaNaoEncontrada;
        $contas = app(ContaService::class);
        $contas->contaDoDono($usuarioId, $original->conta_id);

        // O contrário não aparece na tela: não é coisa que se desfaça.
        if ($original->origem === 'desfeito') {
            throw new FazendaNaoEncontrada;
        }
        if ($original->origem === 'automatico') {
            $this->recusarDoFinanceiro($original);
        }
        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        $titularId = (int) $original->conta->titular_id;
        // O horário (DAr13) é leitura comum: antes da transação.
        $calendario = $contas->horarioDoTitular($usuarioId, $titularId);

        try {
            return DB::transaction(fn () => $this->naTransacao($usuarioId, $titularId, $original, $chave, $motivo, $calendario), 3);
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($feito = $this->jaDesfeito($original, $chave, $calendario['horario']))) {
                return $feito;
            }
            throw $e;
        }
    }

    /** @param  array{fazenda_id: int, hoje: string, horario: HojeDaFazenda}  $calendario */
    private function naTransacao(int $usuarioId, int $titularId, Lancamento $original, string $chave, ?string $motivo, array $calendario): array
    {
        app(ContaService::class)->travarCarteira($usuarioId, $titularId);

        if ($feito = $this->jaDesfeito($original, $chave, $calendario['horario'])) {
            return $feito;
        }

        $fazendaId = $calendario['fazenda_id'];
        if (Desfazer::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->exists()
            || EventoDominio::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave.':evento')->exists()) {
            throw new DomainException(self::CHAVE_DE_OUTRA);
        }

        $contrario = Lancamento::create([
            'conta_id' => $original->conta_id,
            'tipo' => $original->tipo === 'entrada' ? 'saida' : 'entrada',
            'valor' => $original->valor,
            'data_lancamento' => $original->data_lancamento,
            'descricao' => $original->descricao,
            'origem' => 'desfeito',
            'usuario_id' => $usuarioId,
            'desfaz_lancamento_id' => $original->id,
            'chave_idempotencia' => "desfaz:{$original->id}",
        ]);

        $linha = Desfazer::create([
            'fazenda_id' => $fazendaId, 'tipo' => 'lancamento_carteira', 'registro_id' => $original->id, 'ocorrencia' => 1,
            'usuario_id' => $usuarioId, 'motivo' => $motivo !== null && trim($motivo) !== '' ? $motivo : null,
            'detalhe' => ['conta_id' => $original->conta_id, 'lancamento_contrario_id' => $contrario->id],
            'chave_idempotencia' => $chave,
        ]);

        // Sem o saldo de abertura, a conta deixa de ter o dia em que começa ("Sem saldo de abertura").
        if ($original->origem === 'abertura') {
            Conta::findOrFail($original->conta_id)->update(['aberta_em' => null]);
        }

        $this->registrarEvento('lancamento_carteira_desfeito', $fazendaId, $chave, [
            'tipo' => 'lancamento_carteira_desfeito', 'lancamento_id' => $original->id, 'conta_id' => $original->conta_id,
            'desfazer_id' => $linha->id, 'fazenda_id' => $fazendaId,
        ], $usuarioId);

        return ['reenvio_detectado' => false, 'desfazer' => $linha, 'lancamento' => $original];
    }

    /** O mesmo pedido de novo devolve o que já foi gravado; outro pedido recebe a frase com o dia. */
    private function jaDesfeito(Lancamento $original, string $chave, HojeDaFazenda $horario): ?array
    {
        $contrario = Lancamento::where('desfaz_lancamento_id', $original->id)->first();
        if ($contrario === null) {
            return null;
        }
        $linha = Desfazer::where('tipo', 'lancamento_carteira')->where('registro_id', $original->id)->first();
        if ($linha !== null && $linha->chave_idempotencia === $chave) {
            return ['reenvio_detectado' => true, 'desfazer' => $linha, 'lancamento' => $original];
        }

        throw new DomainException('Este lançamento já foi desfeito em '.ContaService::dataBr($horario->diaDe($contrario->created_at)).'.');
    }

    /** A recusa leva o negócio ao lado da frase, para o atalho "Abrir" da tela. */
    private function recusarDoFinanceiro(Lancamento $lancamento): never
    {
        $obrigacao = $lancamento->formaPagamento->obrigacaoFinanceira;
        $negocio = app(OrigemDaConta::class)->de($obrigacao);

        throw new RecusaPorFato(self::DO_FINANCEIRO, [
            'tipo' => $negocio['tipo'], 'id' => (int) $negocio['id'], 'animal_id' => null,
            'data' => $lancamento->data_lancamento->toDateString(),
        ]);
    }
}
