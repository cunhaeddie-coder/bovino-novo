<?php

namespace App\Http\Controllers\Api\Campo;

use App\Http\Controllers\Api\Concerns\RecusaCampoDesconhecido;
use App\Http\Controllers\Controller;
use App\Services\Campo\ApresentaEnvio;
use App\Services\Campo\EnvioDoCampoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** Thin wrapper (pacote 7, DE16): o envio da tela de campo (multipart, com as fotos) e a leitura da foto. */
class EnviosDoCampoController extends Controller
{
    use RecusaCampoDesconhecido;

    public function store(Request $request, EnvioDoCampoService $envios)
    {
        $this->recusarCampoDesconhecido($request, [
            'fazenda_id', 'tipo', 'chave_idempotencia', 'dia', 'terminado_em', 'lote_id', 'pesagens', 'alvo_tipo', 'alvo_id', 'texto', 'fotos',
        ]);
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
            'pesagens' => ['nullable', 'array'],
            'pesagens.*' => ['array'],
            'fotos' => ['nullable', 'array'],
        ]);
        $this->recusarChaveDesconhecida($dados['pesagens'] ?? [], ['animal_id', 'peso'], 'pesagens');

        $r = $envios->receber(
            $request->user()->id, (int) $dados['fazenda_id'],
            $request->only(['tipo', 'chave_idempotencia', 'dia', 'terminado_em', 'lote_id', 'pesagens', 'alvo_tipo', 'alvo_id', 'texto']),
            array_values($request->file('fotos', []) ?? []),
        );

        return response()->json([
            'reenvio_detectado' => $r['reenvio_detectado'],
            'envio' => ApresentaEnvio::um($r['envio']),
        ], $r['reenvio_detectado'] ? 200 : 201);
    }

    /** A foto, só pela rota (nunca por endereço público): `private` e `no-store`, para nenhum cache a guardar. */
    public function foto(Request $request, int $envio, int $ordem, EnvioDoCampoService $envios)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);
        $foto = $envios->foto($request->user()->id, (int) $dados['fazenda_id'], $envio, $ordem);

        return Storage::disk('campo')->response($foto['caminho'], null, [
            'Content-Type' => $foto['tipo'] === 'jpeg' ? 'image/jpeg' : 'image/'.$foto['tipo'],
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
