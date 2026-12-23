<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ConfereFornecedorDaRota;
use App\Http\Controllers\Controller;
use App\Models\Compra;
use App\Models\Desfazer;
use App\Services\Acesso;
use App\Services\CompraService;
use App\Services\DetalheNegocioService;
use App\Support\Fiscal\ImpostoNaCompra;
use App\Support\GruposDeAnimais;
use App\Support\HojeDaFazenda;
use Illuminate\Http\Request;

/**
 * Thin wrapper — nenhuma regra de domínio aqui. Toda decisão real mora em
 * CompraService, já provado (schema+domínio+concorrência real) desde o
 * Vertical 2.
 */
class CompraController extends Controller
{
    use ConfereFornecedorDaRota;

    public function __construct(private readonly CompraService $compras, private readonly DetalheNegocioService $detalhes) {}

    public function index(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        app(Acesso::class)->garantirOperar($request->user()->id, (int) $dados['fazenda_id']);

        $compras = Compra::where('fazenda_id', $dados['fazenda_id'])
            ->with('fornecedor:id,nome')
            ->withCount('itens as quantidade_animais')
            ->orderByDesc('data_compra')
            ->orderByDesc('id')
            ->get();

        // DA19 — origem pelas ligações gravadas (negociação, fornecedor do sistema).
        $origens = $this->detalhes->origensDasCompras((int) $dados['fazenda_id'], $compras);
        $compras->each(fn (Compra $c) => $c->setAttribute('origem', $origens[$c->id]));

        // PDT-A1: os animais de cada compra, de uma vez só.
        $animais = $this->detalhes->animaisDasCompras($compras);
        $compras->each(fn (Compra $c) => $c->setAttribute('animais', $animais[$c->id]));

        // IM3: a parcela do imposto de cada compra, numa consulta só.
        $impostos = ImpostoNaCompra::parcelas((int) $dados['fazenda_id'], 'compra_id', $compras->pluck('id')->all());
        $compras->each(fn (Compra $c) => $c->setAttribute('imposto_parcela', $impostos[$c->id] ?? null));

        // E4-A1.07 (DE3, DE11): a compra desfeita traz `desfeita: {em, por}` e o imposto lido como zero.
        $desfeitas = $this->desfeitas((int) $dados['fazenda_id'], $compras->pluck('id')->all());
        $compras->each(function (Compra $c) use ($desfeitas) {
            $c->setAttribute('desfeita', $desfeitas[$c->id] ?? null);
            if (isset($desfeitas[$c->id])) {
                $c->setAttribute('deducao_fiscal', '0.00');
            }
        });

        return response()->json(['compras' => $compras]);
    }

    public function show(Request $request, int $compra)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        $detalhe = $this->detalhes->compra($request->user()->id, (int) $dados['fazenda_id'], $compra);
        // DA13: quem registrou fica no topo da resposta, ao lado do registro.
        $registradoPor = $detalhe['registrado_por'];
        unset($detalhe['registrado_por']);
        $detalhe['desfeita'] = $this->desfeitas((int) $dados['fazenda_id'], [$compra])[$compra] ?? null;

        return response()->json([
            'compra' => $detalhe,
            'registrado_por' => $registradoPor,
        ]);
    }

    public function store(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'fornecedor_id' => ['required', 'integer'],
            // Exatamente um dos dois (DA9): `grupos` é o jeito novo; `valores_por_animal`
            // segue valendo para o site atual até o PR dele.
            'valores_por_animal' => ['required_without:grupos', 'prohibits:grupos', 'array', 'min:1'],
            'valores_por_animal.*' => ['numeric'],
            'grupos' => ['required_without:valores_por_animal', 'array', 'min:1'],
            // LP5, LP37: o peso na chegada pede o jeito de pesar; a tela sempre manda os dois. A faixa tem a frase do grupo (`GruposDeAnimais`).
            'grupos.*.peso_chegada' => ['nullable', 'numeric'],
            'grupos.*.peso_chegada_por' => ['required_with:grupos.*.peso_chegada', 'nullable', 'in:total,cabeca'],
            'data_compra' => ['required', 'string'],
            'chave_idempotencia' => ['required', 'string'],
            // IM3: os dois opcionais; vazio é não ter imposto, e sem vencimento vale o dia da compra.
            'imposto_pago' => ['nullable', 'numeric'],
            'imposto_vencimento' => ['nullable', 'date_format:Y-m-d'],
        ], ['imposto_pago.numeric' => 'Valor maior que zero, com até 2 casas.']);

        $this->conferirFornecedorDaFazenda($request->user()->id, (int) $dados['fazenda_id'], (int) $dados['fornecedor_id']);

        $resultado = $this->compras->registrar(
            $request->user()->id,
            $dados['fazenda_id'],
            $dados['fornecedor_id'],
            // Os grupos vêm do pedido inteiro: as regras de `grupos.*.peso_chegada` fariam o `validated()` guardar só as chaves que têm regra.
            $request->has('grupos')
                ? GruposDeAnimais::paraCompra($request->input('grupos'))
                : array_map(fn ($v) => (float) $v, $dados['valores_por_animal']),
            $dados['data_compra'],
            $dados['chave_idempotencia'],
            impostoPago: isset($dados['imposto_pago']) ? (float) $dados['imposto_pago'] : null,
            vencimentoImposto: $dados['imposto_vencimento'] ?? null
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'compra' => $resultado['compra'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    /**
     * Do desfazer de cada compra (uma consulta só, sem N+1): o dia da fazenda e quem desfez.
     *
     * @param  array<int, int>  $compraIds
     * @return array<int, array{em: string, por: ?string}>
     */
    private function desfeitas(int $fazendaId, array $compraIds): array
    {
        if ($compraIds === []) {
            return [];
        }

        $hoje = HojeDaFazenda::de($fazendaId);

        return Desfazer::where('fazenda_id', $fazendaId)->where('tipo', 'compra')->whereIn('registro_id', $compraIds)
            ->with('usuario:id,nome')->get()
            ->mapWithKeys(fn (Desfazer $d) => [(int) $d->registro_id => ['em' => $hoje->diaDe($d->created_at), 'por' => $d->usuario?->nome]])
            ->all();
    }
}
