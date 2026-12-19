<?php

namespace App\Services\Pastagem;

use App\Models\Animal;
use App\Models\Piquete;
use App\Services\Campo\RelatosDoAlvo;
use App\Support\HojeDaFazenda;
use App\Support\ResumoDoAnimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A leitura do piquete (DAp6, contrato fechado em 04/12/2026): o item da lista e
 * o detalhe, com a linha do tempo, a situação, a lotação e o histórico. Só
 * leitura; nada é guardado.
 */
class LeituraDoPiquete
{
    public const FRASE_JA_RECEBEU = 'Este piquete já recebeu gado: arquive em vez de excluir.';

    public const FRASE_INCENDIO = 'Este piquete tem incêndio registrado: arquive em vez de excluir.';

    /**
     * @param  Collection<int, Piquete>  $piquetes
     * @return array<int, array<string, mixed>> os itens, na ordem recebida
     */
    public static function itens(int $fazendaId, Collection $piquetes): array
    {
        $lista = $piquetes->values()->all();
        $ids = array_map(fn (Piquete $p) => $p->id, $lista);
        $hoje = HojeDaFazenda::de($fazendaId)->dia();

        $configuracao = (array) (DB::table('configuracoes_fazenda')->where('fazenda_id', $fazendaId)->first() ?? []);
        $linhas = LinhaDoTempoDoPiquete::de($fazendaId, $ids);
        $ocupacoes = LotacaoDoPiquete::de($fazendaId, $lista, $configuracao, (int) $hoje->format('n'));
        $tipos = DB::table('tipos_pastagem')->whereIn('id', array_filter(array_map(fn (Piquete $p) => $p->tipo_pastagem_id, $lista)))->get()->keyBy('id');

        return array_map(function (Piquete $p) use ($linhas, $ocupacoes, $tipos, $configuracao, $hoje) {
            $tipo = $p->tipo_pastagem_id === null ? null : $tipos->get($p->tipo_pastagem_id);
            $tamanho = $p->tamanho === null ? null : (float) $p->tamanho;

            return [
                'id' => $p->id,
                'nome' => $p->nome,
                'observacao' => $p->observacao,
                'arquivado' => $p->arquivado_em !== null,
                'tamanho' => $tamanho,
                'tamanho_unidade' => $p->tamanho_unidade,
                'tamanho_unidade_nome' => $p->tamanho_unidade_nome,
                'tamanho_hectares' => $tamanho === null ? null : round($tamanho * (float) $p->tamanho_hectares_por_unidade, 2),
                'tipo' => $tipo ? ['id' => (int) $tipo->id, 'nome' => $tipo->nome, 'arquivado' => $tipo->arquivado_em !== null] : null,
                'capacidade_media' => self::inteiro($p->capacidade_media),
                'capacidade_aguas' => self::inteiro($p->capacidade_aguas),
                'capacidade_seca' => self::inteiro($p->capacidade_seca),
                'dias_descanso' => self::inteiro($p->dias_descanso),
                'dias_uso' => self::inteiro($p->dias_uso),
                'situacao' => SituacaoDoPiquete::de($p, $linhas[$p->id], $hoje->toDateString()),
                'ocupacao' => $ocupacoes[$p->id],
                'falta_informar' => self::faltaInformar($p, $configuracao),
            ];
        }, $lista);
    }

    /** @return array<string, mixed> */
    public static function item(int $fazendaId, Piquete $piquete): array
    {
        return self::itens($fazendaId, collect([$piquete]))[0];
    }

    /** O item mais os animais de agora, a possibilidade de excluir e o histórico. @return array<string, mixed> */
    public static function detalhe(int $fazendaId, Piquete $piquete): array
    {
        $motivo = self::motivoDeNaoExcluir($piquete->id);

        return self::item($fazendaId, $piquete) + [
            'animais' => self::animais($fazendaId, $piquete->id),
            'pode_excluir' => $motivo === null,
            'motivo_nao_exclui' => $motivo,
            'historico' => self::historico($fazendaId, $piquete->id),
        ];
    }

    public static function motivoDeNaoExcluir(int $piqueteId): ?string
    {
        $recebeu = DB::table('movimento_pastagem_destinos')->where('piquete_id', $piqueteId)->exists()
            || DB::table('movimento_pastagem_animais')->where('piquete_origem_id', $piqueteId)->exists()
            || DB::table('trocas_piquete')->where(fn ($q) => $q->where('piquete_destino_id', $piqueteId)->orWhere('piquete_origem_id', $piqueteId))->exists();
        if ($recebeu) {
            return self::FRASE_JA_RECEBEU;
        }

        return DB::table('incendios')->where('piquete_id', $piqueteId)->exists() ? self::FRASE_INCENDIO : null;
    }

    /** @return array<int, array<string, mixed>> */
    private static function animais(int $fazendaId, int $piqueteId): array
    {
        return Animal::with('piquete:id,nome')->where('fazenda_id', $fazendaId)->where('piquete_id', $piqueteId)->where('status', 'ativo')
            ->orderBy('id')->get()->map(function (Animal $a) {
                $lote = $a->lote_id === null ? null : DB::table('lotes')->where('id', $a->lote_id)->first(['id', 'nome']);

                return ResumoDoAnimal::de($a) + ['lote' => $lote ? ['id' => (int) $lote->id, 'nome' => $lote->nome] : null];
            })->all();
    }

    /** @return array<int, array<string, mixed>> */
    private static function historico(int $fazendaId, int $piqueteId): array
    {
        $linhas = [];

        // Entradas: um destino por movimento, os animais que entraram aqui.
        $entradas = DB::table('movimento_pastagem_destinos as d')
            ->join('movimentos_pastagem as m', 'm.id', '=', 'd.movimento_id')
            ->where('m.fazenda_id', $fazendaId)->where('d.piquete_id', $piqueteId)
            ->get(['d.id as destino_id', 'd.movimento_id', 'd.descanso', 'd.dias_vazio', 'd.prazo_descanso', 'm.data', 'm.created_at']);
        $quantidadeDaEntrada = DB::table('movimento_pastagem_animais')->whereIn('destino_id', $entradas->pluck('destino_id')->all())
            ->selectRaw('destino_id, COUNT(*) as qtd')->groupBy('destino_id')->pluck('qtd', 'destino_id');

        // Saídas: as linhas com origem aqui, por movimento, e para onde foram.
        $saidas = DB::table('movimento_pastagem_animais as l')
            ->join('movimentos_pastagem as m', 'm.id', '=', 'l.movimento_id')
            ->join('movimento_pastagem_destinos as d', 'd.id', '=', 'l.destino_id')
            ->join('piquetes as p', 'p.id', '=', 'd.piquete_id')
            ->where('m.fazenda_id', $fazendaId)->where('l.piquete_origem_id', $piqueteId)
            ->selectRaw('l.movimento_id as movimento_id, m.data as data, m.created_at as created_at, d.piquete_id as para_id, p.nome as para_nome, COUNT(*) as qtd')
            ->groupBy('l.movimento_id', 'm.data', 'm.created_at', 'd.piquete_id', 'p.nome')
            ->orderBy('l.movimento_id')->get()->groupBy('movimento_id');

        $movimentos = MovimentoLido::de($fazendaId, $entradas->pluck('movimento_id')->merge($saidas->keys())->map(fn ($v) => (int) $v)->all());

        foreach ($entradas as $e) {
            $linhas[] = [
                'tipo' => 'entrada', 'data' => substr((string) $e->data, 0, 10), 'em' => MovimentoLido::iso($e->created_at),
                'quantidade' => (int) ($quantidadeDaEntrada[$e->destino_id] ?? 0),
                'descanso' => $e->descanso,
                'dias_vazio' => $e->dias_vazio === null ? null : (int) $e->dias_vazio,
                'prazo_descanso' => $e->prazo_descanso === null ? null : (int) $e->prazo_descanso,
                'movimento' => $movimentos[(int) $e->movimento_id] ?? null,
            ];
        }
        foreach ($saidas as $movimentoId => $partes) {
            $primeira = $partes->first();
            $linhas[] = [
                'tipo' => 'saida', 'data' => substr((string) $primeira->data, 0, 10), 'em' => MovimentoLido::iso($primeira->created_at),
                'quantidade' => (int) $partes->sum('qtd'),
                'para' => $partes->map(fn ($x) => ['piquete_id' => (int) $x->para_id, 'nome' => $x->para_nome, 'quantidade' => (int) $x->qtd])->values()->all(),
                'movimento' => $movimentos[(int) $movimentoId] ?? null,
            ];
        }

        // Saída da fazenda: os animais cujo último lugar era este piquete, um dia e um motivo por linha.
        $saidasDaFazenda = DB::table('animais')->where('fazenda_id', $fazendaId)->where('piquete_id', $piqueteId)
            ->where('status', '!=', 'ativo')->whereNotNull('data_saida')->orderBy('id')->get(['status', 'data_saida', 'sexo', 'categoria']);
        foreach ($saidasDaFazenda->groupBy(fn ($a) => substr((string) $a->data_saida, 0, 10).'|'.$a->status) as $chave => $animais) {
            [$dia, $motivo] = explode('|', $chave, 2);
            $linhas[] = [
                'tipo' => 'saida_da_fazenda', 'data' => $dia, 'em' => null,
                'quantidade' => $animais->count(), 'motivo' => $motivo, 'grupos' => MovimentoLido::grupos($animais),
            ];
        }

        // Quem registrou o incêndio vem do evento dele (DA13); o antigo, sem pessoa no evento, fica `null` (F7).
        $incendios = DB::table('incendios')->where('fazenda_id', $fazendaId)->where('piquete_id', $piqueteId)->get();
        $autores = DB::table('eventos_dominio')->where('fazenda_id', $fazendaId)->where('tipo', 'incendio_registrado')
            ->whereIn('chave_idempotencia', $incendios->map(fn ($i) => $i->chave_idempotencia.':evento')->all())
            ->pluck('usuario_id', 'chave_idempotencia');
        $nomesDoIncendio = DB::table('usuarios')->whereIn('id', $autores->filter()->unique()->all())->pluck('nome', 'id');
        foreach ($incendios as $i) {
            $autor = $autores[$i->chave_idempotencia.':evento'] ?? null;
            $linhas[] = [
                'tipo' => 'incendio', 'data' => substr((string) $i->data_incendio, 0, 10), 'em' => MovimentoLido::iso($i->data_incendio),
                'usuario' => $autor === null ? null : ($nomesDoIncendio[$autor] ?? null),
            ];
        }

        $hojeDaFazenda = HojeDaFazenda::de($fazendaId);
        $historico = DB::table('piquete_historico')->where('fazenda_id', $fazendaId)->where('piquete_id', $piqueteId)->orderBy('id')->get();
        $nomes = DB::table('usuarios')->whereIn('id', $historico->pluck('usuario_id')->unique()->all())->pluck('nome', 'id');
        foreach ($historico as $h) {
            $linhas[] = [
                'tipo' => $h->tipo, 'data' => $hojeDaFazenda->diaDe($h->created_at), 'em' => MovimentoLido::iso($h->created_at),
                'usuario' => $nomes[$h->usuario_id] ?? null,
                'alteracoes' => json_decode((string) $h->alteracoes, true),
            ];
        }

        // Pacote 7 (VC6 = A): os relatos do campo guardados sobre este piquete.
        foreach (RelatosDoAlvo::de($fazendaId, 'piquete', $piqueteId) as $relato) {
            $linhas[] = $relato;
        }

        // Do mais novo: o dia, depois a hora; no empate, o que entrou por último na lista.
        $ordenadas = [];
        foreach ($linhas as $i => $linha) {
            $ordenadas[] = [$linha['data'], $linha['em'] ?? '', $i, $linha];
        }
        usort($ordenadas, fn ($a, $b) => [$b[0], $b[1], $b[2]] <=> [$a[0], $a[1], $a[2]]);

        return array_map(fn ($o) => $o[3], $ordenadas);
    }

    /** O que está em branco no cadastro, nesta ordem (DAp6). @return string[] */
    private static function faltaInformar(Piquete $p, array $configuracao): array
    {
        $falta = [];
        if ($p->tamanho === null) {
            $falta[] = 'tamanho';
        }
        if ($p->tipo_pastagem_id === null) {
            $falta[] = 'tipo_pastagem';
        }
        $capacidadeCompleta = match ($configuracao['capacidade_estacao'] ?? null) {
            'media_ano' => $p->capacidade_media !== null,
            'aguas_seca' => $p->capacidade_aguas !== null && $p->capacidade_seca !== null,
            default => false,
        };
        if (! $capacidadeCompleta) {
            $falta[] = 'capacidade';
        }
        if ($p->dias_descanso === null) {
            $falta[] = 'dias_descanso';
        }
        if ($p->dias_uso === null) {
            $falta[] = 'dias_uso';
        }

        return $falta;
    }

    private static function inteiro(mixed $valor): ?int
    {
        return $valor === null ? null : (int) $valor;
    }
}
