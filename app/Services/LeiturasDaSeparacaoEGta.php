<?php

namespace App\Services;

use App\Models\Desfazer;
use App\Models\EventoDominio;
use App\Models\Gta;
use App\Models\SeparacaoVenda;
use App\Models\Usuario;
use App\Support\HojeDaFazenda;
use App\Support\RotuloDoAnimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * As leituras da separação e da GTA (E4-A5.05, LSV11), montadas num lugar só: a lista e o registro aberto trazem o que a tela mostra,
 * sem uma consulta por registro. Só lê. Os rótulos e o resumo dos animais ("22 bois"); `concluida_no_dia` (o dia da venda);
 * `cancelada {em, por, motivo}`, `conclusao_desfeita {em, por, dia_da_conclusao}` e `cancelamento_desfeito {em, por}` (o dia na fazenda
 * e o nome de quem fez); o valor da versão atual da venda quando foi corrigido; na separação concluída, `venda_anulada {em, por}`
 * (SV5 = A); na que virou GTA, a GTA, com o dia e o destino; e, no animal que já não está no rebanho, `saiu {dia, motivo}` (SV2 = A).
 */
class LeiturasDaSeparacaoEGta
{
    /** @return array{gtas: list<array<string, mixed>>} */
    public function gtas(int $usuarioId, int $fazendaId): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        $gtas = Gta::where('fazenda_id', $fazendaId)->orderByDesc('data_emissao')->orderByDesc('id')->get();

        return ['gtas' => $this->montarGtas($fazendaId, $gtas)];
    }

    /** @return array{gta: array<string, mixed>} */
    public function gta(int $usuarioId, int $gtaId): array
    {
        $gta = Gta::find($gtaId);
        app(Acesso::class)->garantirOperarRegistro($usuarioId, $gta?->fazenda_id);

        return ['gta' => $this->montarGtas((int) $gta->fazenda_id, collect([$gta]))[0]];
    }

    /** @return array{separacoes: list<array<string, mixed>>} */
    public function separacoes(int $usuarioId, int $fazendaId): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        $separacoes = SeparacaoVenda::where('fazenda_id', $fazendaId)->orderByDesc('data_separacao')->orderByDesc('id')->get();

        return ['separacoes' => $this->montarSeparacoes($fazendaId, $separacoes)];
    }

    /** @return array{separacao: array<string, mixed>} */
    public function separacao(int $usuarioId, int $separacaoId): array
    {
        $separacao = SeparacaoVenda::find($separacaoId);
        app(Acesso::class)->garantirOperarRegistro($usuarioId, $separacao?->fazenda_id);

        return ['separacao' => $this->montarSeparacoes((int) $separacao->fazenda_id, collect([$separacao]))[0]];
    }

    /**
     * @param  Collection<int, Gta>  $gtas
     * @return list<array<string, mixed>>
     */
    private function montarGtas(int $fazendaId, Collection $gtas): array
    {
        $base = $this->base($fazendaId, $gtas);
        $deSeparacao = DB::table('separacoes_venda')->where('fazenda_id', $fazendaId)->whereIn('gta_id', $gtas->pluck('id')->all())->pluck('data_separacao', 'gta_id');

        return $gtas->map(function (Gta $gta) use ($base, $deSeparacao) {
            $linha = $gta->toArray();
            $linha['animais'] = $base['animais']($gta->animal_ids, $gta->status === 'emitida');
            $linha['resumo'] = $base['resumo']($gta->animal_ids);
            $linha['data_emissao_dia'] = $gta->data_emissao->toDateString();
            $linha['emitida_por'] = $base['quem']('gta_emitida', 'gta_id', (int) $gta->id);
            $linha['concluida_no_dia'] = $gta->venda_id === null ? null : $base['diaDaVenda']((int) $gta->venda_id);
            $linha['cancelada'] = $gta->status === 'cancelada' ? [
                'em' => $base['dia']($gta->cancelada_em), 'por' => $base['quem']('gta_cancelada', 'gta_id', (int) $gta->id), 'motivo' => $gta->motivo_cancelamento,
            ] : null;
            $desfeita = $base['desfazer']('gta_conclusao', (int) $gta->id);
            $linha['conclusao_desfeita'] = $desfeita === null ? null : $desfeita + ['dia_da_conclusao' => $desfeita['detalhe']['dia_da_conclusao'] ?? null];
            unset($linha['conclusao_desfeita']['detalhe']);
            $desfeito = $base['desfazer']('gta_cancelamento', (int) $gta->id);
            $linha['cancelamento_desfeito'] = $desfeito === null ? null : ['em' => $desfeito['em'], 'por' => $desfeito['por']];
            $linha['valor_corrigido'] = $gta->venda_id === null ? null : $base['valorCorrigido']((int) $gta->venda_id, (float) $gta->valor_bruto);
            $linha['da_separacao'] = $deSeparacao->has($gta->id) ? ['id' => (int) DB::table('separacoes_venda')->where('gta_id', $gta->id)->value('id'), 'data_separacao' => substr((string) $deSeparacao[$gta->id], 0, 10)] : null;

            return $linha;
        })->values()->all();
    }

    /**
     * @param  Collection<int, SeparacaoVenda>  $separacoes
     * @return list<array<string, mixed>>
     */
    private function montarSeparacoes(int $fazendaId, Collection $separacoes): array
    {
        $base = $this->base($fazendaId, $separacoes);
        $gtas = DB::table('gtas')->whereIn('id', $separacoes->pluck('gta_id')->filter()->all())->get(['id', 'data_emissao', 'destino'])->keyBy('id');

        return $separacoes->map(function (SeparacaoVenda $s) use ($base, $gtas) {
            $linha = $s->toArray();
            $linha['animais'] = $base['animais']($s->animal_ids, $s->status === 'aberta');
            $linha['resumo'] = $base['resumo']($s->animal_ids);
            $linha['data_separacao_dia'] = $s->data_separacao->toDateString();
            $linha['separada_por'] = $base['quem']('separacao_venda_registrada', 'separacao_venda_id', (int) $s->id);
            $linha['concluida_no_dia'] = $s->venda_id === null ? null : $base['diaDaVenda']((int) $s->venda_id);
            $linha['cancelada'] = $s->status === 'cancelada' ? [
                'em' => $base['dia']($s->cancelada_em), 'por' => $base['quem']('separacao_venda_cancelada', 'separacao_venda_id', (int) $s->id), 'motivo' => $s->motivo_cancelamento,
            ] : null;
            $desfeito = $base['desfazer']('separacao_cancelamento', (int) $s->id);
            $linha['cancelamento_desfeito'] = $desfeito === null ? null : ['em' => $desfeito['em'], 'por' => $desfeito['por']];
            $linha['venda_anulada'] = $s->venda_id === null ? null : $base['anulada']((int) $s->venda_id);
            $linha['valor_corrigido'] = $s->venda_id === null ? null : $base['valorCorrigido']((int) $s->venda_id, (float) ($s->valor_final ?? $s->valor_total));
            $g = $s->gta_id === null ? null : $gtas->get($s->gta_id);
            $linha['gta'] = $g === null ? null : ['id' => (int) $g->id, 'data_emissao' => substr((string) $g->data_emissao, 0, 10), 'destino' => $g->destino];

            return $linha;
        })->values()->all();
    }

    /**
     * As leituras comuns, feitas uma vez para a lista inteira.
     *
     * @param  Collection<int, Gta|SeparacaoVenda>  $registros
     * @return array<string, \Closure>
     */
    private function base(int $fazendaId, Collection $registros): array
    {
        $hoje = HojeDaFazenda::de($fazendaId);
        $ids = $registros->flatMap(fn ($r) => array_map('intval', $r->animal_ids))->unique()->values()->all();
        $animais = DB::table('animais')->whereIn('id', $ids)->get(['id', 'sexo', 'categoria', 'identificacao', 'nome', 'status', 'data_saida'])->keyBy('id');
        $vendaIds = $registros->pluck('venda_id')->filter()->map(fn ($id) => (int) $id)->all();
        // As cadeias das vendas dos registros (a raiz e as versões que vieram dela), sem ler as vendas da fazenda inteira.
        $vendas = collect();
        for ($busca = $vendaIds; $busca !== [];) {
            $lidas = DB::table('vendas')->where('fazenda_id', $fazendaId)->whereIn('id', $busca)->get(['id', 'venda_original_id', 'valor_bruto', 'data_venda', 'anulacao', 'created_at', 'chave_idempotencia']);
            $vendas = $vendas->concat($lidas);
            $busca = DB::table('vendas')->where('fazenda_id', $fazendaId)->whereIn('venda_original_id', $lidas->pluck('id')->all())->pluck('id')->map(fn ($id) => (int) $id)->all();
        }
        $porPai = $vendas->whereNotNull('venda_original_id')->keyBy('venda_original_id');
        $eventos = EventoDominio::where('fazenda_id', $fazendaId)->whereIn('tipo', ['gta_cancelada', 'separacao_venda_cancelada', 'separacao_venda_registrada', 'gta_emitida'])->orderBy('id')->get();
        $desfazeres = Desfazer::where('fazenda_id', $fazendaId)->whereIn('tipo', ['gta_conclusao', 'gta_cancelamento', 'separacao_cancelamento'])->orderBy('id')->get();
        $usuarioIds = $eventos->pluck('usuario_id')->merge($desfazeres->pluck('usuario_id'))->filter()->unique()->all();
        $anulacoesPorEvento = $vendas->where('anulacao', true)->pluck('chave_idempotencia')->map(fn ($c) => $c.':evento')->all();
        $eventosDaAnulacao = DB::table('eventos_dominio')->where('fazenda_id', $fazendaId)->whereIn('chave_idempotencia', $anulacoesPorEvento)->pluck('usuario_id', 'chave_idempotencia');
        $nomes = Usuario::whereIn('id', array_merge($usuarioIds, $eventosDaAnulacao->filter()->values()->all()))->pluck('nome', 'id');

        // A versão atual de uma cadeia de vendas, a partir da raiz.
        $atual = function (int $raizId) use ($porPai, $vendas) {
            $v = $vendas->firstWhere('id', $raizId);
            while ($v !== null && $porPai->has($v->id)) {
                $v = $porPai->get($v->id);
            }

            return $v;
        };

        return [
            'dia' => fn ($instante) => $instante === null ? null : $hoje->diaDe($instante),
            'animais' => function (array $animalIds, bool $registroAberto) use ($animais) {
                $lista = [];
                foreach (array_map('intval', $animalIds) as $id) {
                    $a = $animais->get($id);
                    if ($a === null) {
                        continue;
                    }
                    $saiu = null;
                    if ($registroAberto && $a->status !== 'ativo') {
                        $saiu = ['dia' => $a->data_saida === null ? null : substr((string) $a->data_saida, 0, 10), 'motivo' => match ($a->status) {
                            'morto' => 'morreu', 'sumido' => 'sumiu', 'vendido' => 'vendido', default => 'saiu',
                        }];
                    }
                    $lista[] = [
                        'id' => $id, 'rotulo' => RotuloDoAnimal::de($a->sexo, $a->categoria, $id), 'identificacao' => $a->identificacao, 'nome' => $a->nome,
                        'sexo' => $a->sexo, 'categoria' => $a->categoria, 'status' => $a->status, 'saiu' => $saiu,
                    ];
                }

                return $lista;
            },
            'resumo' => fn (array $animalIds) => RotuloDoAnimal::grupo(collect($animalIds)->map(fn ($id) => $animais->get((int) $id))->filter()->values()->all()),
            'diaDaVenda' => fn (int $vendaId) => ($v = $vendas->firstWhere('id', $vendaId)) === null ? null : substr((string) $v->data_venda, 0, 10),
            'quem' => function (string $tipo, string $campo, int $registroId) use ($eventos, $nomes) {
                $e = $eventos->where('tipo', $tipo)->filter(fn (EventoDominio $e) => (int) ($e->payload[$campo] ?? 0) === $registroId)->last();

                return $e === null ? null : ($nomes[$e->usuario_id] ?? null);
            },
            'desfazer' => function (string $tipo, int $registroId) use ($desfazeres, $nomes, $hoje) {
                $d = $desfazeres->where('tipo', $tipo)->where('registro_id', $registroId)->last();

                return $d === null ? null : ['em' => $hoje->diaDe($d->created_at), 'por' => $nomes[$d->usuario_id] ?? null, 'detalhe' => $d->detalhe ?? []];
            },
            'valorCorrigido' => function (int $vendaId, float $combinado) use ($atual) {
                $v = $atual($vendaId);
                if ($v === null || $v->anulacao || round((float) $v->valor_bruto, 2) === round($combinado, 2)) {
                    return null;
                }

                return ['atual' => number_format((float) $v->valor_bruto, 2, '.', ''), 'era' => number_format($combinado, 2, '.', '')];
            },
            'anulada' => function (int $vendaId) use ($atual, $hoje, $eventosDaAnulacao, $nomes) {
                $v = $atual($vendaId);
                if ($v === null || ! $v->anulacao) {
                    return null;
                }

                return ['em' => $hoje->diaDe($v->created_at), 'por' => $nomes[$eventosDaAnulacao[$v->chave_idempotencia.':evento'] ?? null] ?? null];
            },
        ];
    }
}
