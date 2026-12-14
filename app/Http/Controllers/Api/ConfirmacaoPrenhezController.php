<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RecusaCampoDesconhecido;
use App\Http\Controllers\Controller;
use App\Models\Animal;
use App\Models\ConfirmacaoPrenhez;
use App\Services\Acesso;
use App\Services\ConfirmacaoPrenhezService;
use App\Services\Desfazer\DesfazerConfirmacaoPrenhezService;
use App\Support\Rebanho\Desfeitos;
use App\Support\Rebanho\PartosDoRebanho;
use App\Support\ResumoDoAnimal;
use Illuminate\Http\Request;

/**
 * Thin wrapper — toda decisão real mora em ConfirmacaoPrenhezService, já
 * provado desde o Vertical 17.
 */
class ConfirmacaoPrenhezController extends Controller
{
    use RecusaCampoDesconhecido;

    public function __construct(private readonly ConfirmacaoPrenhezService $confirmacoes) {}

    public function index(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        app(Acesso::class)->garantirOperar($request->user()->id, (int) $dados['fazenda_id']);

        $confirmacoes = ConfirmacaoPrenhez::where('fazenda_id', $dados['fazenda_id'])->orderByDesc('data_confirmacao')->get();
        $animais = Animal::with('piquete:id,nome')->where('fazenda_id', $dados['fazenda_id'])->whereIn('id', $confirmacoes->pluck('vaca_id')->unique())->get()->keyBy('id');
        // LC2.7: o dia do parto registrado (ou nulo), para o site tirar o parto previsto da lista.
        $partos = PartosDoRebanho::registradoEm((int) $dados['fazenda_id'], $confirmacoes->map(fn (ConfirmacaoPrenhez $c) => (object) [
            'id' => $c->id, 'vaca_id' => $c->vaca_id, 'resultado' => $c->resultado, 'data_confirmacao' => $c->data_confirmacao->format('Y-m-d'),
        ]));
        $desfeitas = Desfeitos::de((int) $dados['fazenda_id'], 'confirmacao_prenhez', $confirmacoes->pluck('id'));
        $confirmacoes = $confirmacoes->map(fn (ConfirmacaoPrenhez $c) => array_merge($c->toArray(), [
            'vaca' => ResumoDoAnimal::de($animais[$c->vaca_id]),
            'parto_registrado_em' => $partos[$c->id] ?? null,
            'desfeita' => $desfeitas[$c->id] ?? null,
        ]));

        return response()->json(['confirmacoes' => $confirmacoes]);
    }

    public function store(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'vaca_id' => ['required', 'integer'],
            'resultado' => ['required', 'string', 'in:positivo,negativo'],
            'tipo_exame' => ['required', 'string'],
            'data_confirmacao' => ['required', 'string'],
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $resultado = $this->confirmacoes->registrar(
            $request->user()->id,
            $dados['fazenda_id'],
            $dados['vaca_id'],
            $dados['resultado'],
            $dados['tipo_exame'],
            $dados['data_confirmacao'],
            $dados['chave_idempotencia']
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'confirmacao' => $resultado['confirmacao'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function desfazer(Request $request, int $confirmacao, DesfazerConfirmacaoPrenhezService $desfazedor)
    {
        $this->recusarCampoDesconhecido($request, ['fazenda_id', 'chave_idempotencia', 'motivo']);
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);

        $resultado = $desfazedor->desfazer($request->user()->id, (int) $dados['fazenda_id'], $confirmacao, $dados['chave_idempotencia'], $dados['motivo'] ?? null);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'desfazer' => $resultado['desfazer'],
            'confirmacao' => $resultado['confirmacao'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
