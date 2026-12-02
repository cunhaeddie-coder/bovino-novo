<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Fornecedor;
use App\Models\Usuario;
use App\Services\FornecedorService;
use DomainException;
use Illuminate\Http\Request;

/**
 * Fornecedor da fazenda (DA2/DA4 da etapa 2). Controller fino: valida a
 * entrada, confere o acesso à fazenda e delega ao FornecedorService, que
 * guarda toda a regra, o evento e a idempotência.
 */
class FornecedorController extends Controller
{
    public function __construct(private readonly FornecedorService $fornecedores) {}

    public function index(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'incluir_arquivados' => ['nullable', 'boolean'],
        ]);
        $fazendaId = (int) $dados['fazenda_id'];
        $this->conferirAcesso($request, $fazendaId);

        $consulta = Fornecedor::where('fazenda_dona_id', $fazendaId)
            ->withCount(['compras', 'comprasInsumo', 'arrendamentos'])
            ->orderBy('nome')
            ->orderBy('id');

        if (! $request->boolean('incluir_arquivados')) {
            $consulta->whereNull('arquivado_em');
        }

        return response()->json([
            'fornecedores' => $consulta->get()->map(fn (Fornecedor $f) => $this->apresentar($f))->values(),
        ]);
    }

    public function store(Request $request)
    {
        $dados = $request->validate($this->regrasDeDados());

        $resultado = $this->fornecedores->cadastrar(
            $request->user()->id, (int) $dados['fazenda_id'], $dados['nome'],
            $dados['telefone'] ?? null, $dados['documento'] ?? null, $dados['chave_idempotencia']
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'fornecedor' => $this->apresentar($this->comContagens($resultado['fornecedor'])),
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function update(Request $request, int $fornecedor)
    {
        $dados = $request->validate($this->regrasDeDados());

        $atualizado = $this->fornecedores->editar(
            $request->user()->id, (int) $dados['fazenda_id'], $fornecedor, $dados['nome'],
            $dados['telefone'] ?? null, $dados['documento'] ?? null, $dados['chave_idempotencia']
        );

        return response()->json(['fornecedor' => $this->apresentar($this->comContagens($atualizado))]);
    }

    public function arquivar(Request $request, int $fornecedor)
    {
        $dados = $request->validate($this->regrasDeAcao());

        $resultado = $this->fornecedores->arquivar(
            $request->user()->id, (int) $dados['fazenda_id'], $fornecedor, $dados['chave_idempotencia']
        );

        return response()->json(['fornecedor' => $this->apresentar($this->comContagens($resultado))]);
    }

    public function reativar(Request $request, int $fornecedor)
    {
        $dados = $request->validate($this->regrasDeAcao());

        $resultado = $this->fornecedores->reativar(
            $request->user()->id, (int) $dados['fazenda_id'], $fornecedor, $dados['chave_idempotencia']
        );

        return response()->json(['fornecedor' => $this->apresentar($this->comContagens($resultado))]);
    }

    public function excluir(Request $request, int $fornecedor)
    {
        $dados = $request->validate($this->regrasDeAcao());

        $this->fornecedores->excluir(
            $request->user()->id, (int) $dados['fazenda_id'], $fornecedor, $dados['chave_idempotencia']
        );

        return response()->json(['excluido' => true]);
    }

    private function regrasDeAcao(): array
    {
        return [
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
        ];
    }

    private function regrasDeDados(): array
    {
        return $this->regrasDeAcao() + [
            'nome' => ['required', 'string'],
            'telefone' => ['nullable', 'string'],
            'documento' => ['nullable', 'string'],
        ];
    }

    private function conferirAcesso(Request $request, int $fazendaId): void
    {
        $usuario = Usuario::findOrFail($request->user()->id);
        if (! $usuario->temRelacaoComFazenda($fazendaId)) {
            throw new DomainException("Operação recusada: usuário sem relação com a Fazenda {$fazendaId}.");
        }
    }

    private function comContagens(Fornecedor $fornecedor): Fornecedor
    {
        return Fornecedor::withCount(['compras', 'comprasInsumo', 'arrendamentos'])->findOrFail($fornecedor->id);
    }

    private function apresentar(Fornecedor $f): array
    {
        return [
            'id' => $f->id,
            'nome' => $f->nome,
            'telefone' => $f->telefone,
            'documento' => $f->documento,
            'arquivado_em' => $f->arquivado_em,
            'quantidade_compras' => $f->compras_count + $f->compras_insumo_count,
            'pode_excluir' => $f->compras_count + $f->compras_insumo_count + $f->arrendamentos_count === 0,
        ];
    }
}
