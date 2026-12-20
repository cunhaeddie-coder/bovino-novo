<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Animal;
use App\Models\Desfazer;
use App\Models\EventoSaude;
use App\Services\Acesso;
use App\Services\Campo\LigacaoDoEnvio;
use App\Services\EventoSaudeService;
use App\Support\HojeDaFazenda;
use App\Support\ResumoDoAnimal;
use Illuminate\Http\Request;

/**
 * Thin wrapper — nenhuma regra de domínio aqui (SCHEMA-CONTRATO-
 * AUTENTICACAO.md §5). Toda decisão real mora em EventoSaudeService, já
 * provado (schema+domínio+concorrência real) desde o Vertical 11.
 */
class EventoSaudeController extends Controller
{
    public function __construct(private readonly EventoSaudeService $eventos) {}

    public function index(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        app(Acesso::class)->garantirOperar($request->user()->id, (int) $dados['fazenda_id']);

        $eventos = EventoSaude::with('consumoInsumo.insumo')
            ->where('fazenda_id', $dados['fazenda_id'])->orderByDesc('data_aplicacao')->get();

        // DAc8: os animais inteiros, também os que já saíram do rebanho.
        $ids = $eventos->pluck('animal_ids')->flatten()->unique()->all();
        $animais = Animal::with('piquete:id,nome')->where('fazenda_id', $dados['fazenda_id'])->whereIn('id', $ids)->get()->keyBy('id');

        // LC23 (DE12): `desfeito` é nulo, ou {em, por} no padrão da compra de insumo.
        $hoje = HojeDaFazenda::de((int) $dados['fazenda_id']);
        $desfeitos = Desfazer::where('fazenda_id', $dados['fazenda_id'])->where('tipo', 'evento_saude')->whereIn('registro_id', $eventos->pluck('id'))
            ->with('usuario:id,nome')->get()->keyBy(fn (Desfazer $d) => (int) $d->registro_id);

        // Pacote 7 (FVL1): o evento lançado a partir de um relato do campo traz `do_campo` (envio, quem relatou, a linha do desfazer).
        $doCampo = LigacaoDoEnvio::dos((int) $dados['fazenda_id'], 'evento_saude', $eventos->pluck('id'));

        $lista = $eventos->map(function (EventoSaude $evento) use ($animais, $desfeitos, $hoje, $doCampo) {
            $consumo = $evento->consumoInsumo;
            $insumo = $consumo?->insumo;

            $desfeito = $desfeitos->get($evento->id);

            return array_merge($evento->toArray(), [
                'desfeito' => $desfeito ? ['em' => $hoje->diaDe($desfeito->created_at), 'por' => $desfeito->usuario?->nome] : null,
                'insumo' => $insumo ? ['id' => $insumo->id, 'nome' => $insumo->nome, 'unidade' => $insumo->unidade] : null,
                'quantidade' => $consumo?->quantidade,
                'do_campo' => $doCampo[(int) $evento->id] ?? null,
                'animais' => collect($evento->animal_ids)
                    ->map(fn ($id) => $animais->get($id))->filter()
                    ->map(fn (Animal $a) => ResumoDoAnimal::de($a))->values()->all(),
            ]);
        })->values();

        return response()->json(['eventos' => $lista]);
    }

    public function store(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'animal_ids' => ['required', 'array', 'min:1'],
            'animal_ids.*' => ['integer'],
            'insumo_id' => ['required', 'integer'],
            'quantidade' => ['required', 'numeric'],
            // LP24: a unidade que a tela mostrou; opcional, o site velho não a manda.
            'unidade' => ['nullable', 'string'],
            'descricao' => ['required', 'string'],
            'data_aplicacao' => ['required', 'string'],
            'chave_idempotencia' => ['required', 'string'],
            'certificado' => ['nullable', 'string'],
            'tipo_vacina' => ['nullable', 'string'],
            'epoca' => ['nullable', 'string'],
            'envio_id' => ['nullable', 'integer'],
        ]);

        $resultado = $this->eventos->registrar(
            $request->user()->id,
            $dados['fazenda_id'],
            $dados['animal_ids'],
            $dados['insumo_id'],
            (float) $dados['quantidade'],
            $dados['descricao'],
            $dados['data_aplicacao'],
            $dados['chave_idempotencia'],
            $dados['certificado'] ?? null,
            $dados['tipo_vacina'] ?? null,
            $dados['epoca'] ?? null,
            $dados['unidade'] ?? null,
            isset($dados['envio_id']) ? (int) $dados['envio_id'] : null
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'evento' => $resultado['evento'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
