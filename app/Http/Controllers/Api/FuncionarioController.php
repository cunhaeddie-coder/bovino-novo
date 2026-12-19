<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EventoDominio;
use App\Models\Funcionario;
use App\Models\Usuario;
use App\Services\Acesso;
use App\Services\FuncionarioService;
use Illuminate\Http\Request;

/**
 * Thin wrapper — toda decisão real mora em FuncionarioService, já provado
 * desde o Vertical 10 (+ extensão Vertical 32, Acerto de Rescisão).
 */
class FuncionarioController extends Controller
{
    public function __construct(private readonly FuncionarioService $funcionarios) {}

    public function index(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        app(Acesso::class)->garantirOperar($request->user()->id, (int) $dados['fazenda_id']);

        $funcionarios = Funcionario::where('fazenda_id', $dados['fazenda_id'])
            ->with('acertosRescisao.itens')
            ->orderBy('nome')
            ->get();

        // LFR8: quem contratou e quem desligou, lidos do evento do próprio registro (a chave do fato + ':evento').
        $eventos = EventoDominio::where('fazenda_id', $dados['fazenda_id'])
            ->whereIn('chave_idempotencia', $funcionarios->flatMap(fn (Funcionario $f) => [$f->chave_idempotencia.':evento', $f->chave_idempotencia.':desligamento:evento'])->all())
            ->pluck('usuario_id', 'chave_idempotencia');
        $nomes = Usuario::whereIn('id', $eventos->filter()->unique()->all())->pluck('nome', 'id');
        $por = fn (string $chave): ?string => isset($eventos[$chave]) ? ($nomes[$eventos[$chave]] ?? null) : null;

        return response()->json(['funcionarios' => $funcionarios->map(fn (Funcionario $f) => $f->toArray() + [
            'registrado_por' => $por($f->chave_idempotencia.':evento'),
            'desligado' => $f->status === 'desligado' ? ['em' => $f->data_desligamento?->format('Y-m-d'), 'por' => $por($f->chave_idempotencia.':desligamento:evento')] : null,
        ])->values()]);
    }

    public function store(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'nome' => ['required', 'string'],
            'cargo' => ['nullable', 'string'],
            'salario' => ['required', 'numeric'],
            // LFR8: o dia, com ou sem hora (o site de hoje manda "AAAA-MM-DD 08:00:00"); a API grava o dia.
            'data_contratacao' => ['required', 'date_format:Y-m-d,Y-m-d H:i:s'],
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $resultado = $this->funcionarios->contratar(
            $request->user()->id,
            $dados['fazenda_id'],
            $dados['nome'],
            $dados['cargo'] ?? null,
            (float) $dados['salario'],
            $dados['data_contratacao'],
            $dados['chave_idempotencia']
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'funcionario' => $resultado['funcionario'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function desligar(Request $request, int $funcionario)
    {
        $dados = $request->validate([
            // LC22: o dia, com ou sem hora (o site de hoje manda "AAAA-MM-DD 08:00:00"); a API grava o dia.
            'data_desligamento' => ['required', 'date_format:Y-m-d,Y-m-d H:i:s'],
        ]);

        $resultado = $this->funcionarios->desligar($request->user()->id, $funcionario, $dados['data_desligamento']);

        return response()->json(['funcionario' => $resultado]);
    }

    public function registrarAcertoRescisao(Request $request, int $funcionario)
    {
        $dados = $request->validate([
            'itens' => ['required', 'array', 'min:1'],
            'itens.*.nome' => ['required', 'string'],
            'itens.*.valor' => ['required', 'numeric'],
            'itens.*.vencimento' => ['required', 'string'],
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $resultado = $this->funcionarios->registrarCustoDesligamento(
            $request->user()->id,
            $funcionario,
            $dados['itens'],
            $dados['chave_idempotencia']
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'acerto' => $resultado['acerto'],
            'itens' => $resultado['itens'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
