<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Animal;
use App\Services\Acesso;
use App\Services\AnimalCadastroService;
use App\Services\FichaDoAnimal;
use App\Services\FuncaoReprodutivaService;
use App\Services\NomeDoAnimalService;
use App\Services\Rebanho\PendenciasDoRebanho;
use App\Support\HojeDaFazenda;
use App\Support\Rebanho\IdadeDoAnimal;
use App\Support\Rebanho\ReservaDeVenda;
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
        private readonly PendenciasDoRebanho $pendencias,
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
            'busca' => ['nullable', 'string', 'max:100'],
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
                $q->where('sexo', Animal::SEXO_A_SEXAR)->orWhereNull('categoria')
                    ->orWhere(fn ($valor) => PendenciasDoRebanho::valorPendente($valor));
            });
        }
        // LC2.30: o número exato (só quando a busca tem só dígitos) e a identificação ou o nome que contêm o texto.
        if (! empty($dados['busca'])) {
            $texto = trim($dados['busca']);
            $contem = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($texto)).'%';
            $query->where(function ($q) use ($texto, $contem) {
                if (ctype_digit($texto)) {
                    $q->orWhere('id', (int) $texto);
                }
                $q->orWhereRaw("LOWER(identificacao) LIKE ? ESCAPE '!'", [$contem])->orWhereRaw("LOWER(nome) LIKE ? ESCAPE '!'", [$contem]);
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

        // DC2: do mais novo ao mais antigo, pelo dia em que entrou na fazenda (o rebanho existente, que não tem `data_entrada`, pelo dia do
        // cadastro) e, no empate, pelo maior id.
        // Resumo (DA7): animais ativos da fazenda, sem os filtros do pedido.
        $pendencias = $this->pendencias->ler($fazendaId);

        $animais = $query->orderByRaw('COALESCE(data_entrada, DATE(created_at)) DESC')->orderByDesc('id')->get();
        // E4-A5.05 (LSV11, FGT1): a marca "separada para venda" e "na GTA", numa consulta para a lista inteira.
        $reservas = ReservaDeVenda::dosAnimais($animais->where('status', 'ativo')->pluck('id')->map(fn ($id) => (int) $id)->all());
        $animais->each(fn (Animal $a) => $a->setAttribute('reserva', $reservas[(int) $a->id] ?? null));
        // DN1: a idade de hoje, em lote para a lista inteira; a de quem saiu para no dia da saída (TP6).
        $idades = IdadeDoAnimal::dosAnimais($animais, HojeDaFazenda::de($fazendaId)->data());
        $animais->each(fn (Animal $a) => $a->setAttribute('idade', $idades[(int) $a->id] ?? null));

        return response()->json([
            'animais' => $animais,
            'pendencias' => [
                'a_sexar' => $pendencias['a_sexar'], 'sem_categoria' => $pendencias['sem_categoria'],
                'valor_de_desmama' => count($pendencias['valor_de_desmama']), 'sugestoes' => $pendencias['sugestoes'],
                'sugestoes_de_idade' => $pendencias['sugestoes_de_idade'],
            ],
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
        app(Acesso::class)->garantirOperar($request->user()->id, $fazendaId);
    }
}
