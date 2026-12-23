<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Anuncio;
use App\Services\Acesso;
use App\Services\AnuncioService;
use App\Services\KycService;
use Illuminate\Http\Request;

/**
 * Thin wrapper — toda decisão real mora em AnuncioService, já provado
 * desde o Vertical 23 (KYC). Sem fazenda_id, lista o mercado (anúncios
 * ativos de qualquer Fazenda, leitura pública); com fazenda_id, lista só
 * os anúncios da própria Fazenda (qualquer status), isolado por usuário.
 */
class AnuncioController extends Controller
{
    public function __construct(private readonly AnuncioService $anuncios) {}

    public function index(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['nullable', 'integer']]);

        if (! empty($dados['fazenda_id'])) {
            app(Acesso::class)->garantirOperar($request->user()->id, (int) $dados['fazenda_id']);

            $anuncios = Anuncio::where('fazenda_id', $dados['fazenda_id'])
                ->with('animais')
                ->orderByDesc('id')
                ->get()
                ->append('situacao');

            // DQ13-R: a própria fazenda vê a situação da verificação, sem documento nem motivo.
            return response()->json([
                'anuncios' => $anuncios,
                'verificacao' => app(KycService::class)->situacaoDaFazenda((int) $dados['fazenda_id']),
            ]);
        }

        // A3 (§11, DA4) — lista fechada de campos: nunca custo, lote, mãe, datas
        // do animal, Titular nem chave de idempotência.
        $anuncios = Anuncio::disponiveis()
            ->select('id', 'fazenda_id', 'preco_total', 'status', 'publicado_em')
            ->with(['fazenda:id,nome,estado', 'animais:animais.id,raca,categoria'])
            ->orderByDesc('id')
            ->get();

        return response()->json(['anuncios' => $anuncios]);
    }

    public function store(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'preco_total' => ['required', 'numeric'],
            'animal_ids' => ['required', 'array', 'min:1'],
            'animal_ids.*' => ['integer'],
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $resultado = $this->anuncios->publicar(
            $request->user()->id, $dados['fazenda_id'], (float) $dados['preco_total'], $dados['animal_ids'], $dados['chave_idempotencia']
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'anuncio' => $resultado['anuncio']->load('animais'),
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
