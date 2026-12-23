<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Venda;
use App\Services\Acesso;
use App\Services\DetalheNegocioService;
use App\Services\VendaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Thin wrapper — nenhuma regra de domínio aqui (SCHEMA-CONTRATO-
 * AUTENTICACAO.md §5). Toda decisão real mora em VendaService, já provado
 * (schema+domínio+concorrência real) desde o Vertical 1.
 */
class VendaController extends Controller
{
    public function __construct(private readonly VendaService $vendas, private readonly DetalheNegocioService $detalhes) {}

    public function index(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        app(Acesso::class)->garantirOperar($request->user()->id, (int) $dados['fazenda_id']);

        // V1 (28/10/2026): cada venda aparece uma vez, pela versão atual; uma
        // correção traz venda_original_id apontando pra versão que substituiu.
        $vendas = Venda::atuais()->where('fazenda_id', $dados['fazenda_id'])->orderByDesc('data_venda')->get();

        // E4-A1.12 (DE10, LC18): a cadeia anulada aparece pela versão de antes da anulação (o que foi vendido), com
        // `anulada: {em, por, anulacao_id}`. A anulação (zero animais, R$ 0,00, sem obrigação) é a versão atual, mas não é o que se lista.
        $anulacoes = $vendas->where('anulacao', true);
        $anuladas = $this->detalhes->anuladasDasVendas((int) $dados['fazenda_id'], $anulacoes);
        $antes = Venda::whereIn('id', $anulacoes->pluck('venda_original_id'))->get()->keyBy('id');
        $vendas = $vendas->map(fn (Venda $v) => $v->anulacao ? $antes[$v->venda_original_id] : $v)->values();
        $vendas->each(fn (Venda $v) => $v->setAttribute('anulada', $anuladas[$v->id] ?? null));

        // E4-A1.12 (DE9, DF3): a venda da troca desfeita pelo desfazer do pagamento traz `desfeita: {em, por}`.
        $desfeitas = $this->detalhes->desfeitasDasVendas((int) $dados['fazenda_id'], $vendas->pluck('id')->all());
        $vendas->each(fn (Venda $v) => $v->setAttribute('desfeita', $desfeitas[$v->id] ?? null));

        // DA2 — o custo gravado de cada animal da venda, pra prévia da tela
        // de correção: { "<animal_id>": "<custo>" }.
        $custos = DB::table('venda_animal')
            ->whereIn('venda_id', $vendas->pluck('id'))
            ->get(['venda_id', 'animal_id', 'custo'])
            ->groupBy('venda_id');

        $vendas->each(fn (Venda $v) => $v->setAttribute(
            'custos_por_animal',
            (object) ($custos->get($v->id, collect())
                ->mapWithKeys(fn ($l) => [$l->animal_id => $l->custo === null ? null : number_format((float) $l->custo, 2, '.', '')])
                ->all())
        ));

        // T44 — canal e comprador de cada venda, calculados em lote.
        $canais = $this->detalhes->canaisDasVendasDaLista((int) $dados['fazenda_id'], $vendas);
        $vendas->each(function (Venda $v) use ($canais) {
            $v->setAttribute('canal', $canais[$v->id]['canal']);
            $v->setAttribute('comprador', $canais[$v->id]['comprador']);
            $v->setAttribute('separacao', $canais[$v->id]['separacao']);
        });

        // CV2 = A (14/12/2026): quantos animais da venda têm custo estimado ou pendente.
        $marcas = $this->detalhes->marcasDeCustoDasVendas((int) $dados['fazenda_id'], $vendas);
        $vendas->each(function (Venda $v) use ($marcas) {
            $v->setAttribute('custo_estimados', $marcas[$v->id]['custo_estimados']);
            $v->setAttribute('custo_pendentes', $marcas[$v->id]['custo_pendentes']);
        });

        return response()->json(['vendas' => $vendas]);
    }

    public function show(Request $request, int $venda)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        $detalhe = $this->detalhes->venda($request->user()->id, (int) $dados['fazenda_id'], $venda);
        // DA13: quem registrou fica no topo da resposta, ao lado do registro.
        $registradoPor = $detalhe['registrado_por'];
        unset($detalhe['registrado_por']);

        return response()->json([
            'venda' => $detalhe,
            'registrado_por' => $registradoPor,
        ]);
    }

    public function store(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'animal_ids' => ['required', 'array', 'min:1'],
            'animal_ids.*' => ['integer'],
            'valor_bruto' => ['required', 'numeric'],
            'data_venda' => ['required', 'string'],
            'chave_idempotencia' => ['required', 'string'],
            'quem_paga_imposto' => ['nullable', 'string'],
        ]);

        $resultado = $this->vendas->registrar(
            $request->user()->id,
            $dados['fazenda_id'],
            $dados['animal_ids'],
            (float) $dados['valor_bruto'],
            $dados['data_venda'],
            $dados['chave_idempotencia'],
            quemPagaImposto: $dados['quem_paga_imposto'] ?? null
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'venda' => $resultado['venda'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    /** DQ10 (INV-020): a prévia da Nova venda, só de leitura. */
    public function previa(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'animal_ids' => ['required', 'array', 'min:1'],
            'animal_ids.*' => ['integer'],
            'valor_bruto' => ['required', 'numeric'],
            'data_venda' => ['required', 'string'],
            'quem_paga_imposto' => ['nullable', 'string'],
        ]);

        return response()->json(['previa' => $this->vendas->previa(
            $request->user()->id,
            (int) $dados['fazenda_id'],
            $dados['animal_ids'],
            (float) $dados['valor_bruto'],
            $dados['data_venda'],
            $dados['quem_paga_imposto'] ?? null
        )]);
    }

    /** A prévia da Corrigir venda, só de leitura. */
    public function previaDaCorrecao(Request $request, int $venda)
    {
        $dados = $request->validate([
            'novos_animal_ids' => ['required', 'array', 'min:1'],
            'novos_animal_ids.*' => ['integer'],
            'novo_valor_bruto' => ['required', 'numeric'],
            'quem_paga_imposto' => ['nullable', 'string'],
        ]);

        return response()->json(['previa' => $this->vendas->previaDaCorrecao(
            $request->user()->id,
            $venda,
            $dados['novos_animal_ids'],
            (float) $dados['novo_valor_bruto'],
            $dados['quem_paga_imposto'] ?? null
        )]);
    }

    public function anular(Request $request, int $venda)
    {
        $dados = $request->validate([
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $resultado = $this->vendas->anular($request->user()->id, $venda, $dados['chave_idempotencia']);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'venda' => $resultado['venda'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function corrigir(Request $request, int $venda)
    {
        $dados = $request->validate([
            'novos_animal_ids' => ['required', 'array', 'min:1'],
            'novos_animal_ids.*' => ['integer'],
            'novo_valor_bruto' => ['required', 'numeric'],
            'chave_idempotencia' => ['required', 'string'],
            'quem_paga_imposto' => ['nullable', 'string'],
        ]);

        $resultado = $this->vendas->corrigir(
            $request->user()->id,
            $venda,
            $dados['novos_animal_ids'],
            (float) $dados['novo_valor_bruto'],
            $dados['chave_idempotencia'],
            $dados['quem_paga_imposto'] ?? null
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'venda' => $resultado['venda'],
        ]);
    }
}
