<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RecusaCampoDesconhecido;
use App\Http\Controllers\Controller;
use App\Models\ProtocoloReprodutivo;
use App\Services\Acesso;
use App\Services\Desfazer\DesfazerProtocoloReprodutivoService;
use App\Services\ProtocoloReprodutivoService;
use App\Support\Rebanho\Desfeitos;
use App\Support\Rebanho\SaidaDoRebanho;
use Illuminate\Http\Request;

/**
 * Thin wrapper — nenhuma regra de domínio aqui (SCHEMA-CONTRATO-
 * AUTENTICACAO.md §5). Toda decisão real mora em ProtocoloReprodutivoService,
 * já provado desde o Vertical 13.
 */
class ProtocoloReprodutivoController extends Controller
{
    use RecusaCampoDesconhecido;

    public function __construct(private readonly ProtocoloReprodutivoService $protocolos) {}

    public function index(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        app(Acesso::class)->garantirOperar($request->user()->id, (int) $dados['fazenda_id']);

        $protocolos = ProtocoloReprodutivo::where('fazenda_id', $dados['fazenda_id'])
            ->with('etapas')
            ->orderByDesc('data_inicio')
            ->get();

        // LC26: a frase da etapa fechada pela saída, escrita pela API ("não feita: a vaca nº 17 saiu do rebanho em 05/12/2026").
        $desfeitos = Desfeitos::de((int) $dados['fazenda_id'], 'protocolo_reprodutivo', $protocolos->pluck('id'));
        foreach ($protocolos as $protocolo) {
            $protocolo->setAttribute('desfeita', $desfeitos[$protocolo->id] ?? null);
            foreach ($protocolo->etapas as $etapa) {
                $etapa->setAttribute('nao_feita', SaidaDoRebanho::fraseDaEtapa($etapa, $protocolo->animal_ids ?? []));
            }
        }

        return response()->json(['protocolos' => $protocolos]);
    }

    public function store(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'animal_ids' => ['required', 'array', 'min:1'],
            'animal_ids.*' => ['integer'],
            'data_inicio' => ['required', 'string'],
            'chave_idempotencia' => ['required', 'string'],
            // PA8: a resposta à pergunta dos dias depois do parto.
            'confirma_dias_do_parto' => ['nullable', 'boolean'],
        ]);

        $resultado = $this->protocolos->iniciar(
            $request->user()->id,
            $dados['fazenda_id'],
            $dados['animal_ids'],
            $dados['data_inicio'],
            $dados['chave_idempotencia'],
            (bool) ($dados['confirma_dias_do_parto'] ?? false),
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'protocolo' => $resultado['protocolo']->load('etapas'),
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function cumprirEtapa(Request $request, int $protocolo)
    {
        $dados = $request->validate([
            'tipo_etapa' => ['required', 'string'],
            // LC22: o dia, com ou sem hora (o site de hoje manda "AAAA-MM-DD 00:00:00"); a API grava o dia.
            'data_realizada' => ['required', 'date_format:Y-m-d,Y-m-d H:i:s'],
        ]);

        $resultado = $this->protocolos->cumprirEtapa(
            $request->user()->id,
            $protocolo,
            $dados['tipo_etapa'],
            $dados['data_realizada']
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'protocolo' => $resultado['protocolo']->load('etapas'),
        ]);
    }

    public function desfazer(Request $request, int $protocolo, DesfazerProtocoloReprodutivoService $desfazedor)
    {
        $this->recusarCampoDesconhecido($request, ['fazenda_id', 'chave_idempotencia', 'motivo']);
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);

        $resultado = $desfazedor->desfazer($request->user()->id, (int) $dados['fazenda_id'], $protocolo, $dados['chave_idempotencia'], $dados['motivo'] ?? null);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'desfazer' => $resultado['desfazer'],
            'protocolo' => $resultado['protocolo'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
