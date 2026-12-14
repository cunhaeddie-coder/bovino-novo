<?php

namespace App\Http\Controllers\Api\Rebanho;

use App\Http\Controllers\Api\Concerns\ConfereFornecedorDaRota;
use App\Http\Controllers\Controller;
use App\Models\Desfazer;
use App\Models\Troca;
use App\Services\Acesso;
use App\Services\Desfazer\DesfazerTrocaService;
use App\Services\TrocaAnimaisService;
use App\Support\HojeDaFazenda;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Thin wrapper (E4-A2.09, LC2.1, LC2.3, LC2.34): toda decisão mora em `TrocaAnimaisService` e `DesfazerTrocaService`. Campo que a rota
 * não conhece é recusado com 422.
 */
class TrocaController extends Controller
{
    use ConfereFornecedorDaRota;

    public function index(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);
        $fazendaId = (int) $dados['fazenda_id'];
        app(Acesso::class)->garantirOperar($request->user()->id, $fazendaId);

        $trocas = Troca::where('fazenda_id', $fazendaId)->orderByDesc('dia')->orderByDesc('id')->get();
        $desfeitas = $this->desfeitas($fazendaId, $trocas->pluck('id')->all());

        return response()->json(['trocas' => $trocas->map(fn (Troca $t) => $this->item($t, $desfeitas[$t->id] ?? null))->values()]);
    }

    public function store(Request $request, TrocaAnimaisService $trocas)
    {
        $this->recusarCampoDesconhecido($request, ['fazenda_id', 'contraparte', 'fornecedor_id', 'data', 'animal_ids', 'grupos', 'valor_combinado', 'chave_idempotencia']);
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            // FR1 e FR2: a falta e o excesso de "Com quem", dos animais, dos grupos e do valor têm a frase do serviço, não a do validador.
            'contraparte' => ['nullable', 'string'],
            'fornecedor_id' => ['nullable', 'integer'],
            'data' => ['required', 'date_format:Y-m-d'],
            'animal_ids' => ['nullable', 'array'],
            'animal_ids.*' => ['integer'],
            'grupos' => ['nullable', 'array'],
            'grupos.*' => ['array'],
            'valor_combinado' => ['nullable'],
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $usuarioId = $request->user()->id;
        $fazendaId = (int) $dados['fazenda_id'];
        if (($dados['fornecedor_id'] ?? null) !== null) {
            $this->conferirFornecedorDaFazenda($usuarioId, $fazendaId, (int) $dados['fornecedor_id']);
        }

        $resultado = $trocas->trocar(
            $usuarioId, $fazendaId, (string) ($dados['contraparte'] ?? ''), isset($dados['fornecedor_id']) ? (int) $dados['fornecedor_id'] : null,
            $dados['animal_ids'] ?? [], $dados['grupos'] ?? [], $dados['valor_combinado'] ?? null, $dados['data'], $dados['chave_idempotencia'],
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'troca' => $this->item($resultado['troca'], null),
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function desfazer(Request $request, int $troca, DesfazerTrocaService $desfazedor)
    {
        $this->recusarCampoDesconhecido($request, ['fazenda_id', 'chave_idempotencia', 'motivo']);
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);

        $resultado = $desfazedor->desfazer($request->user()->id, (int) $dados['fazenda_id'], $troca, $dados['chave_idempotencia'], $dados['motivo'] ?? null);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'desfazer' => $resultado['desfazer'],
            'troca' => $this->item($resultado['troca'], ['em' => HojeDaFazenda::de((int) $dados['fazenda_id'])->diaDe($resultado['desfazer']->created_at), 'por' => $request->user()->nome]),
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    /** LC2.34: `{id, contraparte, fornecedor_id, dia, valor_combinado, saem[{animal_id, valor}], entram[{animal_id, custo}], desfeita}`. */
    private function item(Troca $t, ?array $desfeita): array
    {
        return [
            'id' => $t->id,
            'contraparte' => $t->contraparte,
            'fornecedor_id' => $t->fornecedor_id,
            'dia' => substr((string) $t->getRawOriginal('dia'), 0, 10),
            'valor_combinado' => $t->valor_combinado,
            'saem' => array_map(fn ($s) => ['animal_id' => (int) $s['animal_id'], 'valor' => $s['valor']], $t->saem ?? []),
            'entram' => array_map(fn ($e) => ['animal_id' => (int) $e['animal_id'], 'custo' => $e['custo']], $t->entram ?? []),
            'desfeita' => $desfeita,
        ];
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<int, array{em: string, por: ?string}>
     */
    private function desfeitas(int $fazendaId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $hoje = HojeDaFazenda::de($fazendaId);

        return Desfazer::where('fazenda_id', $fazendaId)->where('tipo', 'troca')->whereIn('registro_id', $ids)->with('usuario:id,nome')->get()
            ->mapWithKeys(fn (Desfazer $d) => [(int) $d->registro_id => ['em' => $hoje->diaDe($d->created_at), 'por' => $d->usuario?->nome]])->all();
    }

    /** @param  list<string>  $conhecidos */
    private function recusarCampoDesconhecido(Request $request, array $conhecidos): void
    {
        $fora = array_diff(array_keys($request->all()), $conhecidos);
        if ($fora !== []) {
            throw ValidationException::withMessages([array_values($fora)[0] => 'Campo desconhecido.']);
        }
    }
}
