<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Carteira\LeituraDaCarteira;
use App\Services\ContaService;
use App\Services\LancamentoService;
use Illuminate\Http\Request;

/** A Carteira (CA1, CA2). Controller fino: valida a entrada e delega; a regra mora nos serviços. */
class CarteiraController extends Controller
{
    private const PEDIDO_INVALIDO = 'Pedido inválido. Recarregue a página e tente de novo.';

    public function __construct(
        private readonly LeituraDaCarteira $leitura,
        private readonly ContaService $contas,
        private readonly LancamentoService $lancamentos,
    ) {}

    public function show(Request $request)
    {
        $dados = $request->validate([
            'titular_id' => ['required_without:fazenda_id', 'integer'],
            'fazenda_id' => ['nullable', 'integer'],
        ], ['titular_id.*' => self::PEDIDO_INVALIDO, 'fazenda_id.*' => self::PEDIDO_INVALIDO]);

        return response()->json($this->leitura->carteira(
            $request->user()->id,
            isset($dados['titular_id']) ? (int) $dados['titular_id'] : null,
            isset($dados['fazenda_id']) ? (int) $dados['fazenda_id'] : null,
        ));
    }

    public function conta(Request $request, int $conta)
    {
        return response()->json($this->leitura->contaAberta($request->user()->id, $conta));
    }

    public function criarConta(Request $request)
    {
        $dados = $request->validate([
            'titular_id' => ['required', 'integer'],
            'nome' => ['required', 'string', 'max:255'],
            'saldo_abertura' => ['required', 'numeric'],
            'data_saldo' => ['required', 'date_format:Y-m-d'],
            'chave_idempotencia' => ['required', 'string', 'max:80'],
        ], [
            'titular_id.*' => self::PEDIDO_INVALIDO,
            'nome.*' => ContaService::SEM_NOME,
            'saldo_abertura.*' => ContaService::SEM_SALDO,
            'data_saldo.*' => 'Informe a data.',
            'chave_idempotencia.*' => self::PEDIDO_INVALIDO,
        ]);

        $resultado = $this->contas->criarExterna(
            $request->user()->id,
            (int) $dados['titular_id'],
            $dados['nome'],
            $dados['chave_idempotencia'],
            (float) $dados['saldo_abertura'],
            $dados['data_saldo'],
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'conta' => $this->leitura->resumoDaConta($resultado['conta']),
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function renomear(Request $request, int $conta)
    {
        $dados = $request->validate(['nome' => ['required', 'string', 'max:255']], ['nome.*' => ContaService::SEM_NOME]);

        $renomeada = $this->contas->renomear($request->user()->id, $conta, $dados['nome']);

        return response()->json(['conta' => $this->leitura->resumoDaConta($renomeada)]);
    }

    public function informarSaldo(Request $request, int $conta)
    {
        $dados = $request->validate([
            'saldo_abertura' => ['required', 'numeric'],
            'data_saldo' => ['required', 'date_format:Y-m-d'],
            'chave_idempotencia' => ['required', 'string', 'max:80'],
        ], [
            'saldo_abertura.*' => ContaService::SEM_SALDO,
            'data_saldo.*' => 'Informe a data.',
            'chave_idempotencia.*' => self::PEDIDO_INVALIDO,
        ]);

        $resultado = $this->contas->informarSaldoDeAbertura(
            $request->user()->id, $conta, (float) $dados['saldo_abertura'], $dados['data_saldo'], $dados['chave_idempotencia'],
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'conta' => $this->leitura->resumoDaConta($resultado['conta']),
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function lancar(Request $request)
    {
        $dados = $request->validate([
            'conta_id' => ['required', 'integer'],
            'tipo' => ['required', 'in:entrada,saida'],
            'valor' => ['required', 'numeric'],
            'data' => ['required', 'date_format:Y-m-d'],
            'descricao' => ['required', 'string', 'max:255'],
            'chave_idempotencia' => ['required', 'string', 'max:80'],
        ], [
            'conta_id.*' => 'Escolha a conta.',
            'tipo.*' => LancamentoService::SEM_TIPO,
            'valor.*' => LancamentoService::VALOR_INVALIDO,
            'data.*' => 'Informe a data.',
            'descricao.*' => LancamentoService::SEM_DESCRICAO,
            'chave_idempotencia.*' => self::PEDIDO_INVALIDO,
        ]);

        $resultado = $this->lancamentos->lancarManual(
            $request->user()->id,
            (int) $dados['conta_id'],
            $dados['tipo'],
            (float) $dados['valor'],
            $dados['data'],
            $dados['descricao'],
            $dados['chave_idempotencia'],
        );

        return response()->json(
            ['reenvio_detectado' => $resultado['reenvio_detectado']] + $this->leitura->doLancamento($request->user()->id, $resultado['lancamento']),
            $resultado['reenvio_detectado'] ? 200 : 201,
        );
    }
}
