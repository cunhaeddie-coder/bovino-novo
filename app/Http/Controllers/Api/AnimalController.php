<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Animal;
use App\Models\Usuario;
use App\Services\AnimalCadastroService;
use App\Services\FichaDoAnimal;
use App\Services\FuncaoReprodutivaService;
use App\Services\NomeDoAnimalService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Leitura de apoio pras telas (seleção de animal, pendências, raças) e o
 * "completar dados" (DA7), cuja regra mora no AnimalCadastroService.
 * Isolamento por Fazenda igual a todo Service de domínio (INV-029).
 */
class AnimalController extends Controller
{
    public function __construct(
        private readonly AnimalCadastroService $cadastro,
        private readonly NomeDoAnimalService $nomes,
        private readonly FuncaoReprodutivaService $funcoes,
        private readonly FichaDoAnimal $ficha,
    ) {}

    public function index(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'status' => ['nullable', 'string'],
            'categoria' => ['nullable', 'string'],
            'finalidade' => ['nullable', 'string'],
            'raca' => ['nullable', 'string'],
            'tipo_origem' => ['nullable', 'string'],
            'lote_id' => ['nullable', 'integer'],
            'piquete_id' => ['nullable', 'integer'],
            'sem_piquete' => ['nullable', Rule::in(['0', '1', 0, 1, true, false, 'true', 'false'])],
            'sexo' => ['nullable', 'string', Rule::in(Animal::SEXOS)],
            'pendente' => ['nullable', Rule::in(['0', '1', 0, 1, true, false, 'true', 'false'])],
        ]);

        $fazendaId = (int) $dados['fazenda_id'];
        $this->garantirRelacao($request, $fazendaId);

        $query = Animal::where('fazenda_id', $fazendaId)->with(['lote:id,nome', 'piquete:id,nome']);
        if (! empty($dados['status'])) {
            $query->where('status', $dados['status']);
        }
        if (! empty($dados['categoria'])) {
            // Código exato; "sem" = sem categoria.
            if ($dados['categoria'] === 'sem') {
                $query->whereNull('categoria');
            } else {
                $query->where('categoria', $dados['categoria']);
            }
        }
        if (! empty($dados['sexo'])) {
            $query->where('sexo', $dados['sexo']);
        }
        if ($request->boolean('pendente')) {
            $query->where('status', 'ativo')->where(function ($q) {
                $q->where('sexo', Animal::SEXO_A_SEXAR)->orWhereNull('categoria');
            });
        }
        if (! empty($dados['finalidade'])) {
            $query->where('finalidade', 'like', '%'.$dados['finalidade'].'%');
        }
        if (! empty($dados['raca'])) {
            $query->where('raca', 'like', '%'.$dados['raca'].'%');
        }
        if (! empty($dados['tipo_origem'])) {
            $query->where('tipo_origem', $dados['tipo_origem']);
        }
        if (array_key_exists('lote_id', $dados) && $dados['lote_id'] !== null) {
            $query->where('lote_id', $dados['lote_id']);
        }
        // DAp9: com o filtro de lugar a lista traz só os ativos; o piquete de outra fazenda dá lista vazia.
        if (array_key_exists('piquete_id', $dados) && $dados['piquete_id'] !== null) {
            $query->where('status', 'ativo')->where('piquete_id', $dados['piquete_id']);
        }
        if ($request->boolean('sem_piquete')) {
            $query->where('status', 'ativo')->whereNull('piquete_id');
        }

        // Resumo (DA7): animais ativos da fazenda, sem os filtros do pedido.
        $resumo = DB::table('animais')->where('fazenda_id', $fazendaId)->where('status', 'ativo')
            ->selectRaw('COALESCE(SUM(CASE WHEN sexo = ? THEN 1 ELSE 0 END), 0) as a_sexar', [Animal::SEXO_A_SEXAR])
            ->selectRaw('COALESCE(SUM(CASE WHEN categoria IS NULL THEN 1 ELSE 0 END), 0) as sem_categoria')
            ->first();

        return response()->json([
            'animais' => $query->orderBy('id')->get(),
            'pendencias' => ['a_sexar' => (int) $resumo->a_sexar, 'sem_categoria' => (int) $resumo->sem_categoria],
        ]);
    }

    /** DAc7: a ficha do animal com o histórico. */
    public function show(Request $request, int $animal)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        return response()->json($this->ficha->de($request->user()->id, (int) $dados['fazenda_id'], $animal));
    }

    /** Raças já usadas pela fazenda (qualquer situação), sem repetir por caixa, mais usadas primeiro. */
    public function racas(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);
        $this->garantirRelacao($request, (int) $dados['fazenda_id']);

        $racas = DB::table('animais')
            ->where('fazenda_id', $dados['fazenda_id'])
            ->whereNotNull('raca')->where('raca', '!=', '')
            ->selectRaw('MIN(raca) as raca, COUNT(*) as usos')
            ->groupByRaw('LOWER(raca)')
            ->orderByDesc('usos')->orderByRaw('LOWER(raca)')
            ->limit(30)
            ->pluck('raca')
            ->all();

        return response()->json(['racas' => $racas]);
    }

    public function completar(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
            'alteracoes' => ['required', 'array', 'min:1'],
        ]);

        $resultado = $this->cadastro->completar(
            $request->user()->id,
            (int) $dados['fazenda_id'],
            $dados['alteracoes'],
            $dados['chave_idempotencia']
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'quantidade' => count($resultado['historico']->alteracoes),
            'historico_id' => $resultado['historico']->id,
        ]);
    }

    /** DAc5 (P4): dar, trocar e apagar o nome (nome nulo apaga). */
    public function nomear(Request $request, int $animal)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'nome' => ['nullable', 'string'],
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $resultado = $this->nomes->nomear(
            $request->user()->id, (int) $dados['fazenda_id'], $animal, $dados['nome'] ?? null, $dados['chave_idempotencia']
        );

        return response()->json(['reenvio_detectado' => $resultado['reenvio_detectado']]);
    }

    /** DAc5 (P3): marcar (rufiao|touro) ou tirar (funcao nula) a marca de reprodução. */
    public function funcaoReprodutiva(Request $request, int $animal)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'funcao' => ['nullable', 'string'],
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $usuarioId = $request->user()->id;
        $fazendaId = (int) $dados['fazenda_id'];
        $resultado = ($dados['funcao'] ?? null) === null
            ? $this->funcoes->tirar($usuarioId, $fazendaId, $animal, $dados['chave_idempotencia'])
            : $this->funcoes->marcar($usuarioId, $fazendaId, $animal, $dados['funcao'], $dados['chave_idempotencia']);

        return response()->json(['reenvio_detectado' => $resultado['reenvio_detectado']]);
    }

    private function garantirRelacao(Request $request, int $fazendaId): void
    {
        $usuario = Usuario::findOrFail($request->user()->id);
        if (! $usuario->temRelacaoComFazenda($fazendaId)) {
            throw new DomainException("Operação recusada: usuário sem relação com a Fazenda {$fazendaId}.");
        }
    }
}
