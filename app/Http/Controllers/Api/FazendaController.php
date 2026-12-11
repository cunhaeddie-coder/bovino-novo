<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\FazendaService;
use DomainException;
use Illuminate\Http\Request;

/** Criar (DA10, item 3), editar e apagar a fazenda (DA14 e DA15, item 5). Controller fino: valida a entrada e delega ao FazendaService. */
class FazendaController extends Controller
{
    public function __construct(private readonly FazendaService $fazendas) {}

    public function update(Request $request, int $fazenda)
    {
        $dados = $request->validate([
            'nome' => ['required', 'string', 'min:2', 'max:80'],
            'estado' => ['required', 'string'],
            'fuso' => ['nullable', 'string'],
        ], [
            'nome.*' => 'Informe um nome de 2 a 80 letras.',
            'estado.*' => 'Escolha o estado.',
            'fuso.*' => 'Escolha o horário da fazenda.',
        ]);

        $resultado = $this->fazendas->editar(
            $request->user()->id, $fazenda, trim($dados['nome']), strtoupper(trim($dados['estado'])), $dados['fuso'] ?? null
        );
        $editada = $resultado['fazenda'];

        return response()->json([
            'fazenda' => ['id' => $editada->id, 'nome' => $editada->nome, 'estado' => $editada->estado, 'fuso' => $editada->fuso],
            'horario_mudou' => $resultado['horario_mudou'],
        ]);
    }

    public function apagar(Request $request, int $fazenda)
    {
        $nome = $request->input('nome_confirmacao');

        $this->fazendas->apagar($request->user()->id, $fazenda, is_string($nome) ? $nome : '');

        return response()->json(['sucesso' => true]);
    }

    public function store(Request $request)
    {
        $dados = $request->validate([
            'nome' => ['required', 'string', 'min:2', 'max:80'],
            'estado' => ['nullable', 'string'],
            'fuso' => ['nullable', 'string'],
            'documento' => ['required', 'string'],
            'chave_idempotencia' => ['required', 'string', 'max:80'],
        ], [
            'nome.*' => 'Informe um nome de 2 a 80 letras.',
            'documento.*' => 'CPF ou CNPJ inválido.',
            'estado.*' => 'Escolha o estado.',
            'fuso.*' => 'Escolha o horário da fazenda.',
            'chave_idempotencia.*' => 'Pedido inválido. Recarregue a página e tente de novo.',
        ]);

        if (blank($dados['estado'] ?? null)) {
            throw new DomainException('Escolha o estado.');
        }

        $resultado = $this->fazendas->criar(
            $request->user(), trim($dados['nome']), strtoupper(trim($dados['estado'])), $dados['documento'],
            $dados['chave_idempotencia'], true, $dados['fuso'] ?? null
        );
        $fazenda = $resultado['fazenda'];

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'fazenda' => [
                'id' => $fazenda->id, 'nome' => $fazenda->nome, 'estado' => $fazenda->estado,
                'fuso' => $fazenda->fuso, 'papel' => $resultado['papel'],
            ],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
