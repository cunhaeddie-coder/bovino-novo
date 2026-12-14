<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RecusaCampoDesconhecido;
use App\Http\Controllers\Controller;
use App\Models\Animal;
use App\Models\MarcacaoCio;
use App\Services\Acesso;
use App\Services\Desfazer\DesfazerMarcacaoCioService;
use App\Services\MarcacaoCioService;
use App\Support\Rebanho\Desfeitos;
use App\Support\ResumoDoAnimal;
use Illuminate\Http\Request;

/**
 * Thin wrapper — toda decisão real mora em MarcacaoCioService, já provado
 * desde o Vertical 17.
 */
class MarcacaoCioController extends Controller
{
    use RecusaCampoDesconhecido;

    public function __construct(private readonly MarcacaoCioService $marcacoes) {}

    public function index(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        app(Acesso::class)->garantirOperar($request->user()->id, (int) $dados['fazenda_id']);

        $marcacoes = MarcacaoCio::where('fazenda_id', $dados['fazenda_id'])->orderByDesc('data_marcacao')->get();
        $animais = Animal::with('piquete:id,nome')->where('fazenda_id', $dados['fazenda_id'])
            ->whereIn('id', $marcacoes->pluck('vaca_id')->merge($marcacoes->pluck('rufiao_id'))->unique())->get()->keyBy('id');
        $desfeitas = Desfeitos::de((int) $dados['fazenda_id'], 'marcacao_cio', $marcacoes->pluck('id'));
        $marcacoes = $marcacoes->map(fn (MarcacaoCio $m) => array_merge($m->toArray(), [
            'vaca' => ResumoDoAnimal::de($animais[$m->vaca_id]),
            'quem_montou' => ResumoDoAnimal::de($animais[$m->rufiao_id]),
            'desfeita' => $desfeitas[$m->id] ?? null,
        ]));

        return response()->json(['marcacoes' => $marcacoes]);
    }

    public function store(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'vaca_id' => ['required', 'integer'],
            'rufiao_id' => ['required', 'integer'],
            'data_marcacao' => ['required', 'string'],
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $resultado = $this->marcacoes->registrar(
            $request->user()->id,
            $dados['fazenda_id'],
            $dados['vaca_id'],
            $dados['rufiao_id'],
            $dados['data_marcacao'],
            $dados['chave_idempotencia']
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'marcacao' => $resultado['marcacao'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function desfazer(Request $request, int $marcacao, DesfazerMarcacaoCioService $desfazedor)
    {
        $this->recusarCampoDesconhecido($request, ['fazenda_id', 'chave_idempotencia', 'motivo']);
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);

        $resultado = $desfazedor->desfazer($request->user()->id, (int) $dados['fazenda_id'], $marcacao, $dados['chave_idempotencia'], $dados['motivo'] ?? null);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'desfazer' => $resultado['desfazer'],
            'marcacao' => $resultado['marcacao'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
