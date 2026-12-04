<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Animal;
use App\Models\EventoSaude;
use App\Models\Usuario;
use App\Services\EventoSaudeService;
use App\Support\ResumoDoAnimal;
use DomainException;
use Illuminate\Http\Request;

/**
 * Thin wrapper — nenhuma regra de domínio aqui (SCHEMA-CONTRATO-
 * AUTENTICACAO.md §5). Toda decisão real mora em EventoSaudeService, já
 * provado (schema+domínio+concorrência real) desde o Vertical 11.
 */
class EventoSaudeController extends Controller
{
    public function __construct(private readonly EventoSaudeService $eventos) {}

    public function index(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        $usuario = Usuario::findOrFail($request->user()->id);
        if (! $usuario->temRelacaoComFazenda((int) $dados['fazenda_id'])) {
            throw new DomainException("Operação recusada: usuário sem relação com a Fazenda {$dados['fazenda_id']}.");
        }

        $eventos = EventoSaude::with('consumoInsumo.insumo')
            ->where('fazenda_id', $dados['fazenda_id'])->orderByDesc('data_aplicacao')->get();

        // DAc8: os animais inteiros, também os que já saíram do rebanho.
        $ids = $eventos->pluck('animal_ids')->flatten()->unique()->all();
        $animais = Animal::with('piquete:id,nome')->where('fazenda_id', $dados['fazenda_id'])->whereIn('id', $ids)->get()->keyBy('id');

        $lista = $eventos->map(function (EventoSaude $evento) use ($animais) {
            $consumo = $evento->consumoInsumo;
            $insumo = $consumo?->insumo;

            return array_merge($evento->toArray(), [
                'insumo' => $insumo ? ['id' => $insumo->id, 'nome' => $insumo->nome, 'unidade' => $insumo->unidade] : null,
                'quantidade' => $consumo?->quantidade,
                'animais' => collect($evento->animal_ids)
                    ->map(fn ($id) => $animais->get($id))->filter()
                    ->map(fn (Animal $a) => ResumoDoAnimal::de($a))->values()->all(),
            ]);
        })->values();

        return response()->json(['eventos' => $lista]);
    }

    public function store(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'animal_ids' => ['required', 'array', 'min:1'],
            'animal_ids.*' => ['integer'],
            'insumo_id' => ['required', 'integer'],
            'quantidade' => ['required', 'numeric'],
            'descricao' => ['required', 'string'],
            'data_aplicacao' => ['required', 'string'],
            'chave_idempotencia' => ['required', 'string'],
            'certificado' => ['nullable', 'string'],
            'tipo_vacina' => ['nullable', 'string'],
            'epoca' => ['nullable', 'string'],
        ]);

        $resultado = $this->eventos->registrar(
            $request->user()->id,
            $dados['fazenda_id'],
            $dados['animal_ids'],
            $dados['insumo_id'],
            (float) $dados['quantidade'],
            $dados['descricao'],
            $dados['data_aplicacao'],
            $dados['chave_idempotencia'],
            $dados['certificado'] ?? null,
            $dados['tipo_vacina'] ?? null,
            $dados['epoca'] ?? null
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'evento' => $resultado['evento'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
