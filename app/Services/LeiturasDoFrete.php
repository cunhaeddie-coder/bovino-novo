<?php

namespace App\Services;

use App\Models\Desfazer;
use App\Models\EventoDominio;
use App\Models\Motorista;
use App\Models\ObrigacaoFinanceira;
use App\Models\OrdemFrete;
use App\Models\PropostaFrete;
use App\Models\Usuario;
use App\Support\HojeDaFazenda;
use App\Support\ResumoDoFrete;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * As leituras do frete, montadas num lugar só (LFR10): a da fazenda (a lista e o pedido aberto) e as do motorista. Regras de quem vê o
 * quê (INV-029, INV-045, FM3, FM4):
 *  - o motorista, antes da contratação, não vê nome, telefone, documento nem id de fazenda; o "Onde embarcar" e o telefone de contato
 *    só chegam ao contratado;
 *  - a fazenda vê do motorista o nome e a placa no lance e, depois de contratar, o telefone; nunca o CPF nem a CNH;
 *  - a comissão da plataforma nunca aparece em nenhuma delas.
 */
class LeiturasDoFrete
{
    /**
     * @param  Collection<int, OrdemFrete>|null  $ordens
     * @return list<array<string, mixed>>
     */
    public function daFazenda(int $fazendaId, ?EloquentCollection $ordens = null): array
    {
        $ordens ??= OrdemFrete::where('fazenda_id', $fazendaId)->orderByDesc('id')->get();
        if ($ordens->isEmpty()) {
            return [];
        }
        $ordens->load(['propostas' => fn ($q) => $q->where('status', 'pendente')->orderBy('id'), 'propostas.motorista.usuario', 'motorista.usuario']);
        $ids = $ordens->pluck('id')->all();

        $obrigacoes = ObrigacaoFinanceira::whereIn('ordem_frete_id', $ids)->with('formasPagamento')->get()->keyBy('ordem_frete_id');
        $desfeitos = Desfazer::where('tipo', 'frete_contratacao')->whereIn('registro_id', $ids)->get()->keyBy('registro_id');

        // Os eventos de cada pedido, pelas chaves que os serviços derivam (LFR2): quem fez cada passo.
        $chaves = [];
        foreach ($ordens as $ordem) {
            $chaves[$ordem->chave_idempotencia.':evento'] = [$ordem->id, 'registrado'];
            $chaves["ordem-frete-{$ordem->id}:cancelamento:evento"] = [$ordem->id, 'cancelado'];
            $chaves["ordem-frete-{$ordem->id}:conclusao:evento"] = [$ordem->id, 'feito'];
            $chaves["ordem-frete-{$ordem->id}:contratacao:evento"] = [$ordem->id, 'contratado'];
        }
        $eventos = EventoDominio::where('fazenda_id', $fazendaId)->whereIn('chave_idempotencia', array_keys($chaves))->get(['chave_idempotencia', 'usuario_id', 'created_at']);
        $porPedido = [];
        foreach ($eventos as $evento) {
            [$id, $passo] = $chaves[$evento->chave_idempotencia];
            $porPedido[$id][$passo] = $evento;
        }
        $nomes = Usuario::whereIn('id', $eventos->pluck('usuario_id')->merge($desfeitos->pluck('usuario_id'))->filter()->unique()->all())->pluck('nome', 'id');

        $hoje = HojeDaFazenda::de($fazendaId);
        $por = fn (?EventoDominio $e): ?string => $e?->usuario_id === null ? null : ($nomes[$e->usuario_id] ?? null);

        return $ordens->map(function (OrdemFrete $o) use ($porPedido, $obrigacoes, $desfeitos, $nomes, $hoje, $por) {
            $eventos = $porPedido[$o->id] ?? [];
            $desfeita = $o->status === 'cancelada' && $o->motorista_id !== null;
            $situacao = match (true) {
                $o->status === 'aguardando_lance' => 'aberto',
                $o->status === 'aceita' => 'contratado',
                $o->status === 'concluida' => 'feito',
                $desfeita => 'desfeito',
                default => 'cancelado',
            };
            $data = $o->data_desejada?->format('Y-m-d');
            $forma = $obrigacoes->get($o->id)?->formasPagamento->first();
            $motorista = $o->motorista;

            return [
                'id' => $o->id,
                'status' => $o->status,
                'situacao' => $situacao,
                'completo' => ResumoDoFrete::completo($o),
                'resumo' => ResumoDoFrete::animais($o),
                'cabecas' => $o->cabecas,
                'sexo' => $o->sexo,
                'categoria' => $o->categoria,
                'origem' => ['cidade' => $o->origem_cidade, 'uf' => $o->origem_uf],
                'destino' => ['cidade' => $o->destino_cidade, 'uf' => $o->destino_uf, 'nome' => $o->destino_nome],
                'data_desejada' => $data,
                'data_passou' => $situacao === 'aberto' && $data !== null && $data < $hoje->data(),
                'observacao' => $o->observacao,
                'embarque' => $o->embarque,
                'telefone_contato' => $o->telefone_contato,
                'motorista_id' => $o->motorista_id,
                'valor_frete' => $o->valor_frete,
                'aceita_em' => $o->aceita_em?->toIso8601String(),
                'concluida_em' => $o->concluida_em?->toIso8601String(),
                'cancelada_em' => $o->cancelada_em?->toIso8601String(),
                'created_at' => $o->created_at?->toIso8601String(),
                // Os lances pendentes: o nome e a placa (FM4), nunca o telefone, o CPF nem a CNH.
                'lances' => $situacao !== 'aberto' ? [] : $o->propostas->map(fn (PropostaFrete $l) => [
                    'id' => $l->id,
                    'valor' => $l->valor_proposto,
                    'em' => $l->created_at?->toIso8601String(),
                    'motorista' => ['nome' => $l->motorista->usuario->nome, 'placa' => $l->motorista->placa],
                ])->values()->all(),
                // O contratado: o telefone só depois de contratar (FM4); o desfeito deixa de ser "contratado".
                'contratado' => $motorista === null || $desfeita ? null : [
                    'nome' => $motorista->usuario->nome, 'placa' => $motorista->placa, 'telefone' => $motorista->telefone,
                    'valor' => $o->valor_frete, 'em' => $o->aceita_em?->toIso8601String(), 'por' => $por($eventos['contratado'] ?? null),
                ],
                'parcela' => $forma === null ? null : [
                    'id' => $forma->id, 'obrigacao_financeira_id' => $forma->obrigacao_financeira_id,
                    'vencimento' => $forma->vencimento?->format('Y-m-d'), 'paga' => $forma->pago_em !== null,
                    'pago_em' => $forma->pago_em?->format('Y-m-d'), 'cancelada' => $forma->cancelada_em !== null,
                ],
                'registrado_por' => ['nome' => $por($eventos['registrado'] ?? null), 'em' => $o->created_at?->toIso8601String()],
                'cancelado' => $situacao === 'cancelado' ? ['em' => $o->cancelada_em?->toIso8601String(), 'por' => $por($eventos['cancelado'] ?? null)] : null,
                'feito' => $situacao === 'feito' ? ['dia' => ResumoDoFrete::diaDaData($o->feito_em), 'por' => $por($eventos['feito'] ?? null)] : null,
                'contratacao_desfeita' => $desfeita ? [
                    'em' => $o->cancelada_em?->toIso8601String(),
                    'por' => isset($desfeitos[$o->id]) ? ($nomes[$desfeitos[$o->id]->usuario_id] ?? null) : null,
                ] : null,
            ];
        })->values()->all();
    }

    /**
     * Um pedido no formato da leitura da fazenda: é o que toda resposta da fazenda no frete devolve, nunca o modelo cru.
     *
     * @return array<string, mixed>
     */
    public function umaDaFazenda(OrdemFrete $ordem): array
    {
        return $this->daFazenda((int) $ordem->fazenda_id, $ordem->newCollection([OrdemFrete::findOrFail($ordem->id)]))[0];
    }

    /** @return array<string, mixed>|null o cadastro da própria conta; nulo se não é motorista */
    public function cadastro(int $usuarioId): ?array
    {
        $m = Motorista::where('usuario_id', $usuarioId)->with('usuario')->first();

        return $m === null ? null : [
            'nome' => $m->usuario->nome, 'status' => $m->status, 'motivo_reprovacao' => $m->status === 'reprovado' ? $m->motivo_reprovacao : null,
            'documento' => $m->documento, 'cnh' => $m->cnh, 'placa' => $m->placa, 'telefone' => $m->telefone, 'cidade' => $m->cidade, 'uf' => $m->uf,
        ];
    }

    /**
     * Os pedidos abertos de todas as fazendas (FR1: a relação explícita da INV-029): nenhum nome, telefone, documento nem id de fazenda,
     * nem o lugar do embarque. O corte da consulta é o menor "hoje" do Brasil; cada pedido se confere pelo "hoje" da fazenda dele.
     *
     * @return list<array<string, mixed>>
     */
    public function fretesAbertos(int $usuarioId): array
    {
        $motorista = Motorista::where('usuario_id', $usuarioId)->first();
        $hojes = [];

        return OrdemFrete::where('status', 'aguardando_lance')->whereNotNull('cabecas')->whereNotNull('origem_cidade')->whereNotNull('destino_cidade')
            ->where('data_desejada', '>=', HojeDaFazenda::menorDiaDoBrasil())->orderBy('data_desejada')->orderBy('id')->get()
            ->filter(function (OrdemFrete $o) use (&$hojes) {
                $hoje = $hojes[$o->fazenda_id] ??= HojeDaFazenda::de($o->fazenda_id)->data();

                return $o->data_desejada->format('Y-m-d') >= $hoje;
            })
            ->map(function (OrdemFrete $o) use ($motorista) {
                $meu = $motorista === null ? null : PropostaFrete::where('ordem_frete_id', $o->id)->where('motorista_id', $motorista->id)->where('status', 'pendente')->first();

                return [
                    'id' => $o->id,
                    'resumo' => ResumoDoFrete::animais($o), 'cabecas' => $o->cabecas, 'sexo' => $o->sexo, 'categoria' => $o->categoria,
                    'origem' => ['cidade' => $o->origem_cidade, 'uf' => $o->origem_uf],
                    'destino' => ['cidade' => $o->destino_cidade, 'uf' => $o->destino_uf, 'nome' => $o->destino_nome],
                    'data_desejada' => $o->data_desejada->format('Y-m-d'),
                    'observacao' => $o->observacao,
                    'meu_lance' => $meu === null ? null : ['id' => $meu->id, 'valor' => $meu->valor_proposto],
                ];
            })->values()->all();
    }

    /**
     * Os lances do motorista, cada um com a situação: pendente, contratado, nao_escolhido, retirado, pedido_cancelado e contratacao_desfeita.
     *
     * @return list<array<string, mixed>>
     */
    public function lances(int $usuarioId): array
    {
        $motorista = Motorista::where('usuario_id', $usuarioId)->first();
        if ($motorista === null) {
            return [];
        }

        return PropostaFrete::where('motorista_id', $motorista->id)->with('ordemFrete')->orderByDesc('id')->get()->map(function (PropostaFrete $l) {
            $o = $l->ordemFrete;
            $situacao = match (true) {
                $l->status === 'pendente' => 'pendente',
                $l->status === 'retirada' => 'retirado',
                $l->status === 'aceita' => $o->status === 'cancelada' ? 'contratacao_desfeita' : 'contratado',
                $o->status === 'cancelada' && $o->motorista_id === null => 'pedido_cancelado',
                default => 'nao_escolhido',
            };

            return [
                'id' => $l->id, 'valor' => $l->valor_proposto, 'situacao' => $situacao, 'em' => $l->created_at?->toIso8601String(),
                'pedido' => [
                    'id' => $o->id, 'resumo' => ResumoDoFrete::animais($o), 'origem' => ['cidade' => $o->origem_cidade, 'uf' => $o->origem_uf],
                    'destino' => ['cidade' => $o->destino_cidade, 'uf' => $o->destino_uf], 'data_desejada' => $o->data_desejada?->format('Y-m-d'),
                    'aberto' => $o->status === 'aguardando_lance',
                ],
            ];
        })->values()->all();
    }

    /**
     * O frete contratado, com os dados da fazenda que o contratou (FM3). Do motorista contratado e de mais ninguém: o pedido de outro, o
     * aberto e o que a contratação desfez respondem com a mesma recusa.
     *
     * @return array<string, mixed>
     */
    public function frete(int $usuarioId, int $ordemFreteId): array
    {
        $motorista = Motorista::where('usuario_id', $usuarioId)->first();
        $o = $motorista === null ? null : OrdemFrete::where('id', $ordemFreteId)->where('motorista_id', $motorista->id)->whereIn('status', ['aceita', 'concluida'])->with('fazenda')->first();
        if ($o === null) {
            throw new DomainException('Este frete não foi encontrado.');
        }

        return [
            'id' => $o->id, 'situacao' => $o->status === 'concluida' ? 'feito' : 'contratado',
            'fazenda' => $o->fazenda->nomeNaFrase(),
            'resumo' => ResumoDoFrete::animais($o), 'cabecas' => $o->cabecas, 'sexo' => $o->sexo, 'categoria' => $o->categoria,
            'origem' => ['cidade' => $o->origem_cidade, 'uf' => $o->origem_uf],
            'destino' => ['cidade' => $o->destino_cidade, 'uf' => $o->destino_uf, 'nome' => $o->destino_nome],
            'data_desejada' => $o->data_desejada?->format('Y-m-d'), 'observacao' => $o->observacao,
            'embarque' => $o->embarque, 'telefone_contato' => ResumoDoFrete::telefone($o->telefone_contato),
            'valor_frete' => $o->valor_frete, 'aceita_em' => $o->aceita_em?->toIso8601String(),
            'feito_em' => ResumoDoFrete::diaDaData($o->feito_em),
        ];
    }
}
