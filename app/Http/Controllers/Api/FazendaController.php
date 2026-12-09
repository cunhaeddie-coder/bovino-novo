<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\FazendaService;
use DomainException;
use Illuminate\Http\Request;

/** Criar a fazenda (DA10, item 3). Controller fino: valida a entrada e delega ao FazendaService. */
class FazendaController extends Controller
{
    public function __construct(private readonly FazendaService $fazendas) {}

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
