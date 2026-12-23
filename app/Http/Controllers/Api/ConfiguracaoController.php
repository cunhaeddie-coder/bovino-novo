<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ConfiguracaoFazendaService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Configurações da fazenda (DAp4). Controller fino: o validate() cobre só o
 * que a tela nunca manda errado (fazenda, chave, ids); toda recusa de regra
 * sai do serviço como DomainException (422 com {mensagem}).
 */
class ConfiguracaoController extends Controller
{
    public function __construct(private readonly ConfiguracaoFazendaService $configuracoes) {}

    public function index(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        return response()->json($this->configuracoes->ler($request->user()->id, (int) $dados['fazenda_id']));
    }

    public function historico(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        return response()->json(['historico' => $this->configuracoes->historico($request->user()->id, (int) $dados['fazenda_id'])]);
    }

    public function gravarPastagem(Request $request)
    {
        $dados = $request->validate($this->regrasDeAcao());

        // Os campos vão como vieram (inclusive nulos): quem decide o assunto e recusa é o serviço.
        $campos = $request->only([
            'unidade_area', 'unidade_area_nome', 'unidade_area_hectares',
            'capacidade_estacao', 'meses_seca', 'conta_bezerro', 'conta_jovem',
            'conta_bezerro_animais', 'conta_bezerro_cabecas', 'conta_jovem_animais', 'conta_jovem_cabecas',
        ]);

        return response()->json($this->configuracoes->gravarPastagem(
            $request->user()->id, (int) $dados['fazenda_id'], $campos, $dados['chave_idempotencia']
        ));
    }

    /** E4-A2.10 (LC2.3, LC2.11) e VD3: o valor de desmama por sexo ("Outras raças") e por raça; campo desconhecido é 422. */
    public function gravarDesmama(Request $request)
    {
        $this->somenteOsCampos($request, ['valor_macho', 'valor_femea', 'racas', 'racas_tiradas']);
        $dados = $request->validate($this->regrasDeAcao());

        return response()->json($this->configuracoes->gravarDesmama(
            $request->user()->id, (int) $dados['fazenda_id'], $this->camposDaDesmama($request), $dados['chave_idempotencia']
        ));
    }

    public function gravarTamanho(Request $request)
    {
        return $this->gravarCartao($request, ['area_total', 'area_pasto', 'area_outras'], 'gravarTamanho');
    }

    public function gravarValorDaPropriedade(Request $request)
    {
        return $this->gravarCartao($request, ['valor', 'mes'], 'gravarValorDaPropriedade');
    }

    public function gravarIdades(Request $request)
    {
        return $this->gravarCartao($request, ['desmama_de_meses', 'desmama_ate_meses', 'boi_aos_meses'], 'gravarIdades');
    }

    public function gravarInseminacao(Request $request)
    {
        return $this->gravarCartao($request, ['dias_ate_inseminar'], 'gravarInseminacao');
    }

    /** @param  list<string>  $campos */
    private function gravarCartao(Request $request, array $campos, string $metodo)
    {
        $this->somenteOsCampos($request, $campos);
        $dados = $request->validate($this->regrasDeAcao());

        return response()->json($this->configuracoes->{$metodo}(
            $request->user()->id, (int) $dados['fazenda_id'], $request->only($campos), $dados['chave_idempotencia']
        ));
    }

    /** @param  list<string>  $campos */
    private function somenteOsCampos(Request $request, array $campos): void
    {
        $fora = array_diff(array_keys($request->all()), ['fazenda_id', 'chave_idempotencia', ...$campos]);
        if ($fora !== []) {
            throw ValidationException::withMessages([array_values($fora)[0] => 'Campo desconhecido.']);
        }
    }

    public function criarTipo(Request $request)
    {
        $dados = $request->validate($this->regrasDeAcao());

        $resultado = $this->configuracoes->criarTipo(
            $request->user()->id, (int) $dados['fazenda_id'], $this->texto($request), $dados['chave_idempotencia']
        );

        return response()->json($resultado, $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function renomearTipo(Request $request, int $tipo)
    {
        $dados = $request->validate($this->regrasDeAcao());

        return response()->json($this->configuracoes->renomearTipo(
            $request->user()->id, (int) $dados['fazenda_id'], $tipo, $this->texto($request), $dados['chave_idempotencia']
        ));
    }

    public function arquivarTipo(Request $request, int $tipo)
    {
        $dados = $request->validate($this->regrasDeAcao());

        return response()->json($this->configuracoes->arquivarTipo(
            $request->user()->id, (int) $dados['fazenda_id'], $tipo, $dados['chave_idempotencia']
        ));
    }

    public function reativarTipo(Request $request, int $tipo)
    {
        $dados = $request->validate($this->regrasDeAcao());

        return response()->json($this->configuracoes->reativarTipo(
            $request->user()->id, (int) $dados['fazenda_id'], $tipo, $dados['chave_idempotencia']
        ));
    }

    /** O corpo diz `valor_macho` e `valor_femea` (LC2.3); o serviço grava `valor_desmama_macho` e `valor_desmama_femea`. */
    private function camposDaDesmama(Request $request): array
    {
        $campos = [];
        foreach (['valor_macho' => 'valor_desmama_macho', 'valor_femea' => 'valor_desmama_femea'] as $rota => $coluna) {
            if ($request->has($rota)) {
                $campos[$coluna] = $request->input($rota);
            }
        }
        $campos += $request->only(['racas', 'racas_tiradas']);

        return $campos;
    }

    private function regrasDeAcao(): array
    {
        return [
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
        ];
    }

    private function texto(Request $request): string
    {
        $nome = $request->input('nome');

        return is_string($nome) ? $nome : '';
    }
}
