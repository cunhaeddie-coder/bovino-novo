<?php

namespace App\Services\Carteira;

use App\Models\Conta;
use App\Models\Fazenda;
use App\Models\Lancamento;
use App\Models\Papel;
use App\Models\Titular;
use App\Services\Acesso;
use App\Services\ContaService;
use App\Services\OrigemDaConta;
use App\Support\DocumentoBrasileiro;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * As leituras da Carteira (CA1, DQ12), só para o dono do titular. O saldo é sempre a soma dos lançamentos (INV-053). O
 * lançamento contrário de um desfazer não aparece: o original aparece marcado como desfeito. As duas pernas de um
 * pagamento com animal aparecem numa linha só.
 */
class LeituraDaCarteira
{
    public const SEM_TITULAR = 'Informe o titular da fazenda para usar a Carteira.';

    public function __construct(private readonly ContaService $contas) {}

    /**
     * O total, as contas com o saldo e os titulares de que a pessoa é dona. Sem `$titularId`, o titular é o da fazenda.
     *
     * @return array<string, mixed>
     */
    public function carteira(int $usuarioId, ?int $titularId, ?int $fazendaId): array
    {
        if ($titularId === null) {
            app(Acesso::class)->garantirDono($usuarioId, (int) $fazendaId);
            $titularId = Fazenda::findOrFail($fazendaId)->titular_id ?? throw new DomainException(self::SEM_TITULAR);
        }
        app(Acesso::class)->garantirDonoDoTitular($usuarioId, $titularId);

        $contas = Conta::where('titular_id', $titularId)->orderBy('id')->get();
        $resumos = $this->resumos($contas);
        // A Conta Bovino primeiro. Antes do primeiro lançamento ela ainda não nasceu: aparece zerada, sem número.
        [$bovino, $externas] = $resumos->partition(fn (array $c) => $c['tipo'] === 'bovino');
        if ($bovino->isEmpty()) {
            $bovino = collect([['id' => null, 'tipo' => 'bovino', 'nome' => 'Conta Bovino', 'saldo' => '0.00', 'abertura' => null]]);
        }

        $minhas = Papel::ativos()->where('usuario_id', $usuarioId)->where('papel', 'dono')->select('fazenda_id');
        $titulares = Titular::whereIn('id', Fazenda::naoApagadas()->whereIn('id', $minhas)->whereNotNull('titular_id')->select('titular_id'))
            ->orderBy('id')->get();

        return [
            'titular' => $this->titular($titulares->firstWhere('id', $titularId)),
            'titulares' => $titulares->map(fn (Titular $t) => $this->titular($t))->values()->all(),
            'total' => $this->dinheiro($resumos->sum(fn (array $c) => (float) $c['saldo'])),
            'hoje' => $this->contas->horarioDoTitular($usuarioId, $titularId)['hoje'],
            'contas' => $bovino->concat($externas)->values()->all(),
        ];
    }

    /**
     * A conta aberta: os lançamentos do mais novo ao mais antigo.
     *
     * @return array<string, mixed>
     */
    public function contaAberta(int $usuarioId, int $contaId): array
    {
        $conta = $this->contas->contaDoDono($usuarioId, $contaId);
        $horario = $this->contas->horarioDoTitular($usuarioId, $conta->titular_id)['horario'];

        return ['conta' => $this->resumoDaConta($conta), 'lancamentos' => $this->itens($conta->id, $horario)->all()];
    }

    /**
     * A resposta de quem acabou de lançar ou desfazer: a linha e a conta com o saldo novo.
     *
     * @return array{lancamento: array<string, mixed>, conta: array<string, mixed>}
     */
    public function doLancamento(int $usuarioId, Lancamento $lancamento): array
    {
        $conta = $this->contas->contaDoDono($usuarioId, $lancamento->conta_id);
        $horario = $this->contas->horarioDoTitular($usuarioId, $conta->titular_id)['horario'];

        return [
            'lancamento' => $this->itens($conta->id, $horario)->firstWhere('id', $lancamento->id),
            'conta' => $this->resumoDaConta($conta),
        ];
    }

    /** @return array<string, mixed> */
    public function resumoDaConta(Conta $conta): array
    {
        return $this->resumos(collect([$conta]))->first();
    }

    /**
     * @param  Collection<int, Conta>  $contas
     * @return Collection<int, array<string, mixed>>
     */
    private function resumos(Collection $contas): Collection
    {
        $ids = $contas->pluck('id')->all();
        $saldos = DB::table('lancamentos')->whereIn('conta_id', $ids)
            ->selectRaw("conta_id, SUM(CASE WHEN tipo = 'entrada' THEN valor ELSE -valor END) AS saldo")
            ->groupBy('conta_id')->pluck('saldo', 'conta_id');
        $aberturas = Lancamento::whereIn('conta_id', $ids)->where('origem', 'abertura')
            ->whereNotIn('id', Lancamento::whereIn('conta_id', $ids)->whereNotNull('desfaz_lancamento_id')->select('desfaz_lancamento_id'))
            ->get()->keyBy('conta_id');

        return $contas->map(function (Conta $conta) use ($saldos, $aberturas) {
            $abertura = $aberturas->get($conta->id);
            $valor = $abertura === null ? null : $this->comSinal($abertura);

            return [
                'id' => $conta->id,
                'tipo' => $conta->tipo,
                'nome' => $conta->nome,
                'saldo' => $this->dinheiro((float) ($saldos[$conta->id] ?? 0)),
                'abertura' => $abertura === null ? null : [
                    'lancamento_id' => $abertura->id,
                    'valor' => $this->dinheiro($valor),
                    'data' => $abertura->data_lancamento->toDateString(),
                    // SN1: a conta que começa no vermelho leva a marca.
                    'no_vermelho' => $valor < 0,
                ],
            ];
        })->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    private function itens(int $contaId, HojeDaFazenda $horario): Collection
    {
        $todos = Lancamento::with(['usuario:id,nome', ...array_map(fn (string $r) => "formaPagamento.{$r}", OrigemDaConta::RELACOES)])
            ->where('conta_id', $contaId)->orderByDesc('data_lancamento')->orderByDesc('id')->get();

        $contrarios = $todos->where('origem', 'desfeito')->keyBy('desfaz_lancamento_id');
        $visiveis = $todos->where('origem', '!=', 'desfeito')->values();
        [$saemComAnimal, $pares] = $this->paresComAnimal($visiveis);

        return $visiveis->reject(fn (Lancamento $l) => isset($saemComAnimal[$l->id]))->values()->map(function (Lancamento $l) use ($contrarios, $pares, $horario) {
            $contrario = $contrarios->get($l->id);
            $par = $pares[$l->id] ?? null;
            $obrigacao = $l->formaPagamento?->obrigacaoFinanceira;

            return [
                'id' => $l->id,
                // A linha "com animal" não entra nem sai: não muda o saldo.
                'tipo' => $par === null ? $l->tipo : null,
                'valor' => $this->dinheiro((float) $l->valor),
                'data' => $l->data_lancamento->toDateString(),
                'descricao' => $l->descricao,
                'origem' => $l->origem,
                'negocio' => $obrigacao === null ? null : app(OrigemDaConta::class)->de($obrigacao) + ['fazenda_id' => (int) $obrigacao->fazenda_id],
                'com_animal' => $par,
                'lancado_por' => $l->usuario?->nome,
                'lancado_em' => $l->created_at?->toJSON(),
                'desfeito' => $contrario === null ? null : [
                    'por' => $contrario->usuario?->nome,
                    'em' => $horario->diaDe($contrario->created_at),
                    'instante' => $contrario->created_at->toJSON(),
                ],
                'pode_desfazer' => $contrario === null && in_array($l->origem, ['manual', 'abertura'], true),
            ];
        });
    }

    /**
     * O pagamento com animal: a parcela paga (F) e a parcela "Troca" da venda ou da compra que nasceu dela (chave
     * `<chave do pagamento F>:especie` ou `:recebimento`) são o mesmo dinheiro, uma saída e uma entrada. A diferença paga em
     * dinheiro fica de fora (tem `diferenca_de_forma_pagamento_id`). O mesmo vale para os dois contrários (`…:desfeito`).
     *
     * @param  Collection<int, Lancamento>  $lancamentos
     * @return array{0: array<int, bool>, 1: array<int, array{animal_id: ?int, lancamento_ids: list<int>}>}
     *                                                                                                      os que somem na linha do outro, e os dados da linha que fica, pelo id dela
     */
    private function paresComAnimal(Collection $lancamentos): array
    {
        $porChave = $lancamentos->where('origem', 'automatico')->keyBy('chave_idempotencia');
        $somem = [];
        $pares = [];

        foreach ($porChave as $perna) {
            $forma = $perna->formaPagamento;
            $obrigacao = $forma?->obrigacaoFinanceira;
            $negocio = $obrigacao?->venda ?? $obrigacao?->compra;
            if ($negocio === null || $forma->diferenca_de_forma_pagamento_id !== null
                || preg_match('/^(forma-pagamento-\d+(?::pagamento-\d+)?):(?:especie|recebimento)$/', (string) $negocio->chave_idempotencia, $achado) !== 1) {
                continue;
            }
            $principal = $porChave->get($achado[1].(str_ends_with($perna->chave_idempotencia, ':desfeito') ? ':desfeito' : ''));
            if ($principal === null || $principal->tipo === $perna->tipo || (float) $principal->valor !== (float) $perna->valor) {
                continue;
            }

            $somem[$perna->id] = true;
            $pares[$principal->id] = [
                'animal_id' => app(OrigemDaConta::class)->de($obrigacao)['animal_ids'][0] ?? null,
                'lancamento_ids' => [$principal->id, $perna->id],
            ];
        }

        return [$somem, $pares];
    }

    /** @return array{id: int, nome: ?string, tipo: string, documento: string} */
    private function titular(Titular $titular): array
    {
        return [
            'id' => $titular->id,
            'nome' => $titular->nome,
            'tipo' => $titular->tipo_documento,
            'documento' => DocumentoBrasileiro::formatar($titular->documento),
        ];
    }

    private function comSinal(Lancamento $lancamento): float
    {
        return $lancamento->tipo === 'entrada' ? (float) $lancamento->valor : -(float) $lancamento->valor;
    }

    private function dinheiro(float $valor): string
    {
        // O `+ 0.0` tira o "-0.00".
        return number_format(round($valor, 2) + 0.0, 2, '.', '');
    }
}
