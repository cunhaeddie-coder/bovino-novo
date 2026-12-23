<?php

namespace App\Services;

use App\Models\Animal;
use App\Models\AnimalCadastroHistorico;
use App\Models\ConfirmacaoPrenhez;
use App\Models\Desfazer;
use App\Models\Desmama;
use App\Models\EtapaProtocolo;
use App\Models\EventoSaude;
use App\Models\InformacaoDeIdade;
use App\Models\Insumo;
use App\Models\MarcacaoCio;
use App\Models\Nascimento;
use App\Models\ReclassificacaoCategoria;
use App\Models\ReclassificacaoFinalidade;
use App\Models\Troca;
use App\Models\Usuario;
use App\Services\Campo\LigacaoDoEnvio;
use App\Services\Campo\RelatosDoAlvo;
use App\Support\HojeDaFazenda;
use App\Support\Rebanho\Desfeitos;
use App\Support\Rebanho\DiaDoNascimento;
use App\Support\Rebanho\IdadeDoAnimal;
use App\Support\Rebanho\ReservaDeVenda;
use App\Support\ResumoDoAnimal;
use App\Support\RotuloDoAnimal;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * DAc7 (B10): a ficha do animal, com os dados e o histórico (cio, montou,
 * prenhez, protocolo, saúde, cadastro) do mais novo ao mais antigo. Leitura
 * pura, sem escrita. Outra fazenda e animal que não existe dão a mesma resposta.
 */
class FichaDoAnimal
{
    /** @return array{animal: array, historico: array, pesos: array} */
    public function de(int $usuarioId, int $fazendaId, int $animalId): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        $animal = Animal::with(['lote:id,nome', 'piquete:id,nome', 'mae.piquete:id,nome'])->where('fazenda_id', $fazendaId)->where('id', $animalId)->first();
        if ($animal === null) {
            throw new DomainException('Animal não encontrado.');
        }

        $itens = array_map(fn (array $i) => $i + ['fazenda' => null], array_merge(
            $this->itensDoAnimal($animal),
            $this->compraDesfeita($animal),
            $this->vendaAnulada($animal),
            // Pacote 7 (VC6 = A): o relato do campo guardado sobre este animal, com o `_id` do envio para a ordem.
            array_map(fn (array $r) => $r + ['_id' => $r['envio_id']], RelatosDoAlvo::de($fazendaId, 'animal', $animalId)),
        ));

        // E4-A2.08 (LC2.24, RB5): o histórico de antes segue a cadeia de transferências (A, B, C), marcado com a fazenda de cada
        // trecho; as contas e as vendas de antes (`compra_desfeita`, `venda_anulada`) ficam de fora.
        $vieDa = null;
        $origens = [];
        $atual = $animal;
        while ($elo = $this->transferenciaQueTrouxe($atual)) {
            $origem = Animal::find($elo->animal_origem_id);
            if ($origem === null) {
                break;
            }
            $nomeDaFazenda = (string) DB::table('fazendas')->where('id', $origem->fazenda_id)->value('nome');
            $origens[(int) $origem->id] = $nomeDaFazenda;
            $vieDa ??= [
                'fazenda' => $nomeDaFazenda,
                'data' => substr((string) $elo->data, 0, 10),
                'animal_id' => (int) $origem->id,
                'categoria' => $origem->categoria,
                'sexo' => $origem->sexo,
                'frase' => "Veio da {$nomeDaFazenda} em ".Carbon::createFromFormat('!Y-m-d', substr((string) $elo->data, 0, 10))->format('d/m/Y').', onde era '.RotuloDoAnimal::de($origem->sexo, $origem->categoria, (int) $origem->id).'.',
            ];
            foreach ($this->itensDoAnimal($origem) as $item) {
                // O "saiu" desta mesma transferência já é o "chegou" do animal de agora: não se repete com a marca da origem.
                if ($item['tipo'] === 'transferencia' && $item['transferencia_id'] === (int) $elo->transferencia_id) {
                    continue;
                }
                $itens[] = $item + ['fazenda' => $nomeDaFazenda];
            }
            $atual = $origem;
        }

        // Do mais novo ao mais antigo: data, depois id da origem.
        usort($itens, fn ($a, $b) => [$b['data'], $b['_id']] <=> [$a['data'], $a['_id']]);
        $historico = array_map(function ($i) {
            unset($i['_id']);

            return $i;
        }, $itens);

        $hojeDaFazenda = HojeDaFazenda::de($animal->fazenda_id)->data();

        return [
            'animal' => [
                'id' => $animal->id,
                'nome' => $animal->nome,
                'identificacao' => $animal->identificacao,
                'sexo' => $animal->sexo,
                'categoria' => $animal->categoria,
                'raca' => $animal->raca,
                // DN1: `{dia, meses, estimada}` de hoje, ou do dia da saída (TP6); nulo sem idade.
                'idade' => IdadeDoAnimal::dosAnimais([$animal], $hojeDaFazenda)[(int) $animal->id],
                'status' => $animal->status,
                'tipo_origem' => $animal->tipo_origem,
                'custo_aquisicao' => $animal->custo_aquisicao,
                'custo_e_estimativa' => (bool) $animal->custo_e_estimativa,
                'lote' => $animal->lote ? ['id' => $animal->lote->id, 'nome' => $animal->lote->nome] : null,
                'piquete' => $animal->piquete ? ['id' => $animal->piquete->id, 'nome' => $animal->piquete->nome] : null,
                'mae' => $animal->mae ? ResumoDoAnimal::de($animal->mae) : null,
                'funcao_reprodutiva' => $animal->funcao_reprodutiva,
                'data_saida' => $animal->data_saida?->format('Y-m-d'),
                'veio_da' => $vieDa,
                // A marca "separado para venda" / "na GTA", no mesmo formato da lista (FGT1); nulo se o animal não está reservado.
                'reserva' => $animal->status === 'ativo' ? (ReservaDeVenda::dosAnimais([(int) $animal->id])[(int) $animal->id] ?? null) : null,
            ],
            'historico' => array_values($historico),
            'pesos' => $this->pesos($animal, $origens),
        ];
    }

    /**
     * LP11: a aba "Pesos", do mais novo ao mais antigo: dia, peso, `media`, `na_chegada`, ganho por dia (LP9), a sessão e o desfeito. Segue
     * a origem da transferência como os outros itens (`fazenda` com o nome da fazenda de antes). A pesagem desfeita fica, marcada, e não
     * entra na conta do ganho das outras. A pesagem não entra no Histórico: ela tem a aba própria.
     *
     * @param  array<int, string>  $origens  o animal de antes => o nome da fazenda dele
     */
    private function pesos(Animal $animal, array $origens): array
    {
        $leituras = app(LeiturasDaPesagem::class);
        $pesagens = $leituras->pesagensDosAnimais([$animal->id, ...array_keys($origens)]);
        if ($pesagens->isEmpty()) {
            return [];
        }
        $ganhos = LeiturasDaPesagem::ganhos($pesagens);
        $modos = DB::table('sessoes_pesagem')->whereIn('id', $pesagens->pluck('sessao_pesagem_id')->filter()->unique()->all())->pluck('modo', 'id');

        $desfeitas = [];
        foreach ($pesagens->filter(fn ($p) => $p->sessao_pesagem_id !== null)->groupBy('fazenda_id') as $fazendaId => $doFazenda) {
            $desfeitas += Desfeitos::de((int) $fazendaId, 'sessao_pesagem', $doFazenda->pluck('sessao_pesagem_id')->unique()->all());
        }

        // Pacote 7 (FVL1): "Registrada por José Pereira · validada por Bruno Costa" e a ligação com o envio, só nas pesagens que passaram pela validação.
        $sessoes = DB::table('sessoes_pesagem')->whereIn('id', $pesagens->pluck('sessao_pesagem_id')->filter()->unique()->all())->whereNotNull('validado_por')->get(['id', 'fazenda_id', 'usuario_id', 'validado_por'])->keyBy('id');
        $nomes = Usuario::whereIn('id', $sessoes->pluck('usuario_id')->merge($sessoes->pluck('validado_por'))->unique()->all())->pluck('nome', 'id');
        $doCampo = [];
        foreach ($sessoes->groupBy('fazenda_id') as $fazendaId => $doFazenda) {
            $doCampo += LigacaoDoEnvio::dos((int) $fazendaId, 'sessao_pesagem', $doFazenda->pluck('id')->all());
        }

        return $pesagens->sortBy([['dia', 'desc'], ['id', 'desc']])->map(fn ($p) => [
            'dia' => $p->dia,
            'peso' => (float) $p->peso,
            'media' => (bool) $p->media,
            'na_chegada' => $p->sessao_pesagem_id !== null && ($modos[$p->sessao_pesagem_id] ?? null) === 'chegada',
            'ganho' => $ganhos[(int) $p->id]['ganho'],
            'ganho_media' => $ganhos[(int) $p->id]['ganho_media'],
            'sessao_pesagem_id' => $p->sessao_pesagem_id === null ? null : (int) $p->sessao_pesagem_id,
            'desfeita' => $p->sessao_pesagem_id === null ? null : ($desfeitas[(int) $p->sessao_pesagem_id] ?? null),
            'registrada_por' => ($s = $sessoes->get($p->sessao_pesagem_id)) === null ? null : $nomes->get($s->usuario_id),
            'validada_por' => $s === null ? null : $nomes->get($s->validado_por),
            'do_campo' => $p->sessao_pesagem_id === null ? null : ($doCampo[(int) $p->sessao_pesagem_id] ?? null),
            'fazenda' => (int) $p->animal_id === $animal->id ? null : ($origens[(int) $p->animal_id] ?? null),
        ])->values()->all();
    }

    /** O que o animal tem de histórico próprio, sem as contas e as vendas (que só valem na fazenda dele). */
    private function itensDoAnimal(Animal $animal): array
    {
        return array_merge(
            $this->cios($animal),
            $this->montou($animal),
            $this->prenhezes($animal),
            $this->protocolos($animal),
            $this->saude($animal),
            $this->partos($animal),
            $this->saidas($animal),
            $this->cadastro($animal),
            $this->desmamas($animal),
            $this->reclassificacoes($animal, ReclassificacaoCategoria::class, 'categoria', 'categoria_nova', 'reclassificacao_categoria'),
            $this->reclassificacoes($animal, ReclassificacaoFinalidade::class, 'finalidade', 'finalidade_nova', 'reclassificacao_finalidade'),
            $this->trocas($animal),
            $this->transferencias($animal),
            $this->idadesInformadas($animal),
        );
    }

    /** O registro que não foi desfeito (LC23): usado só na cadeia "Veio da…", onde um desfeito não vira origem. */
    private function naoDesfeito(string $tabela, string $tipo): \Closure
    {
        return fn ($d) => $d->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', "{$tabela}.id")->where('desfazeres.tipo', $tipo);
    }

    /**
     * DC1: o desfazer de cada registro (`{em, por}`, o dia da fazenda e quem desfez), pela chave do registro; o fato desfeito fica no
     * histórico, riscado, como na troca e na morte.
     *
     * @param  iterable<int>  $ids
     * @return array<int, array{em: string, por: ?string}>
     */
    private function desfeitas(int $fazendaId, string $tipo, iterable $ids): array
    {
        $ids = collect($ids)->map(fn ($id) => (int) $id)->all();
        if ($ids === []) {
            return [];
        }

        return Desfeitos::de($fazendaId, $tipo, $ids);
    }

    /** O nome de quem registrou o fato, pelo evento dele (`<chave>:evento`) na fazenda dada. */
    private function quemFez(int $fazendaId, string $chave): ?string
    {
        $usuario = DB::table('eventos_dominio')->where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave.':evento')->value('usuario_id');

        return $usuario === null ? null : Usuario::whereKey($usuario)->value('nome');
    }

    private function contem(?array $ids, int $animalId): bool
    {
        return in_array($animalId, array_map('intval', $ids ?? []), true);
    }

    /**
     * E4-A2.10 (LC2.2): a desmama do animal, com o que era e o que ficou (categoria, custo, "estimado"). DI4: a idade no dia da
     * desmama (`meses` e `estimada`, nulos sem idade), o `valor` estimado que ela pôs (nulo se não pôs) e o `motivo`.
     */
    private function desmamas(Animal $animal): array
    {
        $desmamas = Desmama::with('usuario:id,nome')->where('fazenda_id', $animal->fazenda_id)->get()
            ->filter(fn (Desmama $d) => $this->contem($d->animal_ids, $animal->id));
        $desfeitas = $this->desfeitas($animal->fazenda_id, 'desmama', $desmamas->pluck('id'));

        // O dia do nascimento não depende do dia pedido: uma leitura só, e os meses saem do dia de cada desmama.
        $nascimento = $desmamas->isEmpty() ? null
            : IdadeDoAnimal::de([(int) $animal->id], $desmamas->first()->dia->format('Y-m-d'))[(int) $animal->id];

        return $desmamas
            ->map(function (Desmama $d) use ($animal, $desfeitas, $nascimento) {
                $valor = collect($d->valores ?? [])->first(fn ($v) => (int) ($v['animal_id'] ?? 0) === $animal->id) ?? [];

                return [
                    'data' => $d->dia->format('Y-m-d'), '_id' => $d->id, 'tipo' => 'desmama', 'desmama_id' => $d->id,
                    'antes' => $valor['antes'] ?? null, 'depois' => $valor['depois'] ?? null, 'por' => $d->usuario?->nome,
                    'meses' => $nascimento === null ? null : IdadeDoAnimal::meses($nascimento['dia'], $d->dia->format('Y-m-d')),
                    'estimada' => $nascimento['estimada'] ?? null,
                    'valor' => ($valor['depois']['estimado'] ?? false) && $valor['depois']['custo'] != $valor['antes']['custo']
                        ? (float) $valor['depois']['custo'] : null,
                    'motivo' => $d->motivo,
                    'desfeita' => $desfeitas[$d->id] ?? null,
                ];
            })->values()->all();
    }

    /** E4-A2.10: a mudança de categoria (`categoria`) e a de finalidade (`finalidade`), com o valor de antes e o de depois. */
    private function reclassificacoes(Animal $animal, string $modelo, string $tipo, string $colunaNova, string $tipoDesfazer): array
    {
        $registros = $modelo::where('fazenda_id', $animal->fazenda_id)->get()->filter(fn ($r) => $this->contem($r->animal_ids, $animal->id));
        $desfeitas = $this->desfeitas($animal->fazenda_id, $tipoDesfazer, $registros->pluck('id'));

        return $registros
            ->map(function ($r) use ($animal, $tipo, $colunaNova, $desfeitas) {
                $antes = collect($r->antes ?? [])->first(fn ($a) => (int) ($a['animal_id'] ?? 0) === $animal->id) ?? [];

                return [
                    'data' => $r->data->format('Y-m-d'), '_id' => $r->id, 'tipo' => $tipo, 'reclassificacao_id' => $r->id,
                    'de' => $antes[$tipo] ?? null, 'para' => $r->{$colunaNova}, 'por' => $this->quemFez($animal->fazenda_id, $r->chave_idempotencia),
                    'desfeita' => $desfeitas[$r->id] ?? null,
                ];
            })->values()->all();
    }

    /**
     * DN1: cada idade informada do animal (na chegada ou em "Informar a idade"), com os meses de então, os de antes (nulo sem idade)
     * e o desfazer. A da correção aparece no item `cadastro` (`idade_meses`). Só o "Informar a idade" se desfaz (`pode_desfazer`).
     */
    private function idadesInformadas(Animal $animal): array
    {
        $linhas = DB::table('informacao_idade_animais as a')->join('informacoes_de_idade as i', 'i.id', '=', 'a.informacao_id')
            ->where('a.animal_id', $animal->id)->where('i.fazenda_id', $animal->fazenda_id)->where('i.origem', '!=', 'correcao')
            ->get(['i.id', 'i.origem', 'i.dia', 'i.usuario_id', 'a.nascimento_estimado', 'a.nascimento_antes']);
        $desfeitas = $this->desfeitas($animal->fazenda_id, InformacaoDeIdade::TIPO_DESFAZER, $linhas->pluck('id'));
        $nomes = Usuario::whereIn('id', $linhas->pluck('usuario_id')->unique()->all())->pluck('nome', 'id');
        // FT5: quantos animais a informação tem e quantos deles não tinham idade antes, para a pergunta do desfazer.
        $grupos = DB::table('informacao_idade_animais')->whereIn('informacao_id', $linhas->pluck('id'))->groupBy('informacao_id')
            ->selectRaw('informacao_id, COUNT(*) as quantidade, COUNT(*) - COUNT(nascimento_antes) as sem_idade_antes')->get()->keyBy('informacao_id');

        return $linhas->map(function ($l) use ($desfeitas, $nomes, $grupos) {
            $dia = substr((string) $l->dia, 0, 10);

            return [
                'data' => $dia, '_id' => (int) $l->id, 'tipo' => 'idade', 'informacao_id' => (int) $l->id, 'origem' => $l->origem,
                'meses' => IdadeDoAnimal::meses(substr((string) $l->nascimento_estimado, 0, 10), $dia),
                'meses_antes' => $l->nascimento_antes === null ? null : IdadeDoAnimal::meses(substr((string) $l->nascimento_antes, 0, 10), $dia),
                'quantidade' => (int) $grupos[$l->id]->quantidade, 'sem_idade_antes' => (int) $grupos[$l->id]->sem_idade_antes,
                'por' => $nomes->get($l->usuario_id),
                'pode_desfazer' => $l->origem === 'informar' && ! isset($desfeitas[(int) $l->id]),
                'desfeita' => $desfeitas[(int) $l->id] ?? null,
            ];
        })->all();
    }

    /** E4-A2.10: a troca em que o animal saiu (`saiu`) ou entrou (`entrou`), com a contraparte. */
    private function trocas(Animal $animal): array
    {
        $trocas = Troca::with('usuario:id,nome')->where('fazenda_id', $animal->fazenda_id)->get();
        $desfeitas = $this->desfeitas($animal->fazenda_id, 'troca', $trocas->pluck('id'));

        return $trocas
            ->flatMap(function (Troca $t) use ($animal, $desfeitas) {
                $saiu = collect($t->saem ?? [])->contains(fn ($s) => (int) ($s['animal_id'] ?? 0) === $animal->id);
                $entrou = collect($t->entram ?? [])->contains(fn ($e) => (int) ($e['animal_id'] ?? 0) === $animal->id);
                $dia = substr((string) $t->getRawOriginal('dia'), 0, 10);

                return collect([$saiu ? 'saiu' : null, $entrou ? 'entrou' : null])->filter()->map(fn (string $sentido) => [
                    'data' => $dia, '_id' => $t->id, 'tipo' => 'troca', 'troca_id' => $t->id, 'sentido' => $sentido,
                    'contraparte' => $t->contraparte, 'por' => $t->usuario?->nome,
                    'desfeita' => $desfeitas[$t->id] ?? null,
                ]);
            })->values()->all();
    }

    /** E4-A2.10: a transferência que levou o animal (`saiu`, para a fazenda de destino) ou o trouxe (`chegou`, da fazenda de origem). */
    private function transferencias(Animal $animal): array
    {
        $linhas = DB::table('transferencia_animal')->join('transferencias_fazenda', 'transferencias_fazenda.id', '=', 'transferencia_animal.transferencia_id')
            ->where(fn ($q) => $q->where('transferencia_animal.animal_origem_id', $animal->id)->orWhere('transferencia_animal.animal_destino_id', $animal->id))
            ->get([
                'transferencias_fazenda.id', 'transferencias_fazenda.data', 'transferencias_fazenda.chave_idempotencia',
                'transferencias_fazenda.fazenda_origem_id', 'transferencias_fazenda.fazenda_destino_id', 'transferencia_animal.animal_origem_id',
            ]);

        // O desfazer mora na fazenda de origem da transferência: é ela que o leitor do outro lado também consulta.
        $desfeitas = [];
        foreach ($linhas->groupBy('fazenda_origem_id') as $origemId => $grupo) {
            $desfeitas += $this->desfeitas((int) $origemId, 'transferencia', $grupo->pluck('id'));
        }

        return $linhas->map(function ($l) use ($animal, $desfeitas) {
            $saiu = (int) $l->animal_origem_id === $animal->id;
            $outra = (int) ($saiu ? $l->fazenda_destino_id : $l->fazenda_origem_id);

            return [
                'data' => substr((string) $l->data, 0, 10), '_id' => (int) $l->id, 'tipo' => 'transferencia', 'transferencia_id' => (int) $l->id,
                'sentido' => $saiu ? 'saiu' : 'chegou', 'outra_fazenda' => (string) DB::table('fazendas')->where('id', $outra)->value('nome'),
                'por' => $this->quemFez((int) $l->fazenda_origem_id, $l->chave_idempotencia),
                'desfeita' => $desfeitas[(int) $l->id] ?? null,
            ];
        })->values()->all();
    }

    /** A transferência (não desfeita) que trouxe o animal: o animal de origem e o dia dela. */
    private function transferenciaQueTrouxe(Animal $animal): ?object
    {
        return DB::table('transferencia_animal')->join('transferencias_fazenda', 'transferencias_fazenda.id', '=', 'transferencia_animal.transferencia_id')
            ->where('transferencia_animal.animal_destino_id', $animal->id)
            ->whereNotExists(fn ($d) => $d->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', 'transferencias_fazenda.id')->where('desfazeres.tipo', 'transferencia'))
            ->first(['transferencia_animal.animal_origem_id', 'transferencias_fazenda.data', 'transferencias_fazenda.id as transferencia_id']);
    }

    /** DE21 (DC1): o cio, o exame e o protocolo desfeitos ficam, riscados com `desfeita`. */
    private function cios(Animal $animal): array
    {
        $marcacoes = MarcacaoCio::with('rufiao.piquete:id,nome')->where('fazenda_id', $animal->fazenda_id)->where('vaca_id', $animal->id)->get();
        $desfeitas = $this->desfeitas($animal->fazenda_id, 'marcacao_cio', $marcacoes->pluck('id'));

        return $marcacoes
            ->map(fn (MarcacaoCio $m) => [
                'data' => $m->data_marcacao->format('Y-m-d'), '_id' => $m->id, 'tipo' => 'cio',
                'marcacao_id' => $m->id, 'quem_montou' => $m->rufiao ? ResumoDoAnimal::de($m->rufiao) : null,
                'desfeita' => $desfeitas[$m->id] ?? null,
            ])->all();
    }

    private function montou(Animal $animal): array
    {
        $marcacoes = MarcacaoCio::with('vaca.piquete:id,nome')->where('fazenda_id', $animal->fazenda_id)->where('rufiao_id', $animal->id)->get();
        $desfeitas = $this->desfeitas($animal->fazenda_id, 'marcacao_cio', $marcacoes->pluck('id'));

        return $marcacoes
            ->map(fn (MarcacaoCio $m) => [
                'data' => $m->data_marcacao->format('Y-m-d'), '_id' => $m->id, 'tipo' => 'montou',
                'marcacao_id' => $m->id, 'vaca' => $m->vaca ? ResumoDoAnimal::de($m->vaca) : null,
                'desfeita' => $desfeitas[$m->id] ?? null,
            ])->all();
    }

    private function prenhezes(Animal $animal): array
    {
        $exames = ConfirmacaoPrenhez::where('fazenda_id', $animal->fazenda_id)->where('vaca_id', $animal->id)->get();
        $desfeitas = $this->desfeitas($animal->fazenda_id, 'confirmacao_prenhez', $exames->pluck('id'));

        return $exames
            ->map(fn (ConfirmacaoPrenhez $c) => [
                'data' => $c->data_confirmacao->format('Y-m-d'), '_id' => $c->id, 'tipo' => 'prenhez',
                'confirmacao_id' => $c->id, 'resultado' => $c->resultado, 'tipo_exame' => $c->tipo_exame,
                'data_parto_estimada' => $c->data_parto_estimada?->format('Y-m-d'),
                'base_parto' => $c->base_parto,
                'data_base_parto' => $c->data_base_parto?->format('Y-m-d'),
                'desfeita' => $desfeitas[$c->id] ?? null,
            ])->all();
    }

    /** Cada etapa cumprida de um protocolo que inclui o animal. */
    private function protocolos(Animal $animal): array
    {
        $etapas = EtapaProtocolo::with('protocoloReprodutivo')
            ->where('fazenda_id', $animal->fazenda_id)->whereNotNull('data_realizada')->get()
            ->filter(fn (EtapaProtocolo $e) => in_array($animal->id, $e->protocoloReprodutivo->animal_ids ?? [], true));
        $desfeitas = $this->desfeitas($animal->fazenda_id, 'protocolo_reprodutivo', $etapas->pluck('protocolo_reprodutivo_id')->unique());

        return $etapas
            ->map(fn (EtapaProtocolo $e) => [
                'data' => $e->data_realizada->format('Y-m-d'), '_id' => $e->id, 'tipo' => 'protocolo',
                'protocolo_id' => $e->protocolo_reprodutivo_id, 'etapa' => $e->tipo,
                'desfeita' => $desfeitas[$e->protocolo_reprodutivo_id] ?? null,
            ])->values()->all();
    }

    private function saude(Animal $animal): array
    {
        $eventos = EventoSaude::with('consumoInsumo')->where('fazenda_id', $animal->fazenda_id)->get()
            ->filter(fn (EventoSaude $e) => in_array($animal->id, $e->animal_ids ?? [], true));
        // LC23 (DE12): o evento de saúde desfeito sai do histórico do animal.
        $desfeitos = DB::table('desfazeres')->where('fazenda_id', $animal->fazenda_id)->where('tipo', 'evento_saude')
            ->whereIn('registro_id', $eventos->pluck('id'))->pluck('registro_id')->map(fn ($id) => (int) $id)->all();
        $eventos = $eventos->reject(fn (EventoSaude $e) => in_array($e->id, $desfeitos, true));
        $insumos = Insumo::whereIn('id', $eventos->pluck('consumoInsumo.insumo_id')->filter()->unique())->get()->keyBy('id');
        $doCampo = LigacaoDoEnvio::dos((int) $animal->fazenda_id, 'evento_saude', $eventos->pluck('id'));

        return $eventos->map(function (EventoSaude $e) use ($insumos, $doCampo) {
            $insumo = $insumos->get($e->consumoInsumo?->insumo_id);

            return [
                'data' => $e->data_aplicacao->format('Y-m-d'), '_id' => $e->id, 'tipo' => 'saude',
                'evento_saude_id' => $e->id, 'descricao' => $e->descricao,
                'insumo' => $insumo ? ['nome' => $insumo->nome, 'unidade' => $insumo->unidade] : null,
                'quantidade' => $e->consumoInsumo?->quantidade,
                'animais' => count($e->animal_ids ?? []),
                'do_campo' => $doCampo[(int) $e->id] ?? null,
            ];
        })->values()->all();
    }

    /**
     * LC2.8, DPA5, P3: o parto acompanha o bezerro. Cada nascimento com a mãe (vivo ou morto) é um item, o desfeito com `desfeita`
     * (DC1): `{data, nascimento_id, filhotes, mortos, nasceu_morto, prematuro, pela_correcao: false, filhotes_que_sairam, desfeita}`.
     * `filhotes_que_sairam` são os bezerros do parto que a correção passou para outra mãe: `{id, sexo, categoria, para_mae_id,
     * para_mae_sexo, para_mae_categoria}` (o site monta "Mãe corrigida: o bezerro nº 45 é da vaca nº 23."; a mãe é nula se a correção a tirou).
     * A mãe nova ganha o item `pela_correcao: true`, sem `nascimento_id` e sem desfazer, no dia da raiz, um só para os bezerros do mesmo dia.
     */
    private function partos(Animal $animal): array
    {
        $nascimentos = Nascimento::where('fazenda_id', $animal->fazenda_id)->where('mae_id', $animal->id)->get();
        $desfeitas = $this->desfeitas($animal->fazenda_id, 'nascimento', $nascimentos->pluck('id'));
        $doCampo = LigacaoDoEnvio::dos((int) $animal->fazenda_id, 'nascimento', $nascimentos->pluck('id'));

        // As duas leituras ficam na fazenda da ficha (R4 do PR #131, defesa extra): um `mae_id` de outra fazenda não mostra nada dela.
        $cria = DB::table('animais')->where('fazenda_id', $animal->fazenda_id)
            ->whereIn('id', $nascimentos->flatMap(fn (Nascimento $n) => $n->animal_ids ?? [])->map(fn ($id) => (int) $id)->all())
            ->get(['id', 'sexo', 'categoria', 'mae_id', 'status'])->keyBy('id');
        $maesNovas = DB::table('animais')->where('fazenda_id', $animal->fazenda_id)
            ->whereIn('id', $cria->pluck('mae_id')->filter()->unique()->all())->get(['id', 'sexo', 'categoria'])->keyBy('id');

        $itens = $nascimentos
            ->map(function (Nascimento $n) use ($animal, $desfeitas, $cria, $maesNovas, $doCampo) {
                $sairam = [];
                foreach (array_map('intval', $n->animal_ids ?? []) as $id) {
                    $c = $cria->get($id);
                    if ($c === null || $c->status === 'desfeito' || (int) $c->mae_id === $animal->id) {
                        continue;
                    }
                    $nova = $c->mae_id === null ? null : $maesNovas->get($c->mae_id);
                    $sairam[] = [
                        'id' => $id, 'sexo' => $c->sexo, 'categoria' => $c->categoria,
                        'para_mae_id' => $nova?->id === null ? null : (int) $nova->id,
                        'para_mae_sexo' => $nova?->sexo, 'para_mae_categoria' => $nova?->categoria,
                    ];
                }

                return [
                    'data' => $n->data_nascimento->format('Y-m-d'), '_id' => $n->id, 'tipo' => 'parto',
                    'nascimento_id' => $n->id, 'filhotes' => array_map('intval', $n->animal_ids ?? []),
                    'mortos' => (int) $n->mortos, 'nasceu_morto' => (int) $n->mortos > 0,
                    'prematuro' => (bool) $n->prematuro, 'pela_correcao' => false, 'filhotes_que_sairam' => $sairam,
                    'desfeita' => $desfeitas[$n->id] ?? null,
                    'do_campo' => $doCampo[(int) $n->id] ?? null,
                ];
            })->all();

        return array_merge($itens, $this->partosPelaCorrecao($animal));
    }

    /** P3: os bezerros que vieram para esta mãe pela correção (o nascimento deles é de outra mãe, ou de nenhuma), um item por dia da raiz. */
    private function partosPelaCorrecao(Animal $animal): array
    {
        $cria = DB::table('animais')->where('fazenda_id', $animal->fazenda_id)->where('mae_id', $animal->id)
            ->where('tipo_origem', 'nascido_na_fazenda')->where('status', '!=', 'desfeito')->get(['id', 'sexo', 'categoria'])->keyBy('id');
        if ($cria->isEmpty()) {
            return [];
        }
        $ids = $cria->keys()->map(fn ($id) => (int) $id)->all();

        $linhas = Nascimento::where('fazenda_id', $animal->fazenda_id)
            ->where(fn ($q) => array_map(fn (int $id) => $q->orWhereJsonContains('animal_ids', $id), $ids))
            ->where(fn ($q) => $q->whereNull('mae_id')->orWhere('mae_id', '!=', $animal->id))
            ->get();
        $desfeitas = $this->desfeitas($animal->fazenda_id, 'nascimento', $linhas->pluck('id'));

        $dias = DiaDoNascimento::dasCrias($ids);
        $porDia = [];
        foreach ($ids as $id) {
            $linha = $linhas->first(fn (Nascimento $n) => in_array($id, array_map('intval', $n->animal_ids ?? []), true));
            if ($linha === null || isset($desfeitas[$linha->id])) {
                continue;
            }
            $dia = $dias[$id] ?? $linha->data_nascimento->format('Y-m-d');
            $porDia[$dia]['ids'][] = $id;
            $porDia[$dia]['prematuro'] = ($porDia[$dia]['prematuro'] ?? false) || (bool) $linha->prematuro;
        }

        $itens = [];
        foreach ($porDia as $dia => $p) {
            $itens[] = [
                'data' => $dia, '_id' => min($p['ids']), 'tipo' => 'parto',
                'nascimento_id' => null, 'filhotes' => $p['ids'], 'mortos' => 0, 'nasceu_morto' => false,
                'prematuro' => $p['prematuro'], 'pela_correcao' => true, 'filhotes_que_sairam' => [], 'desfeita' => null,
                // O bezerro que entrou neste parto pela correção (o site diz "o bezerro nº 61 entrou neste parto pela correção do cadastro dele").
                'filhotes_que_entraram' => array_map(fn (int $id) => ['id' => $id, 'sexo' => $cria[$id]->sexo, 'categoria' => $cria[$id]->categoria], $p['ids']),
            ];
        }

        return $itens;
    }

    /** E4-A1.12 (DE11): a compra que trouxe o animal e foi desfeita (a cria ao pé entra pela mesma compra). `por` é quem desfez. */
    private function compraDesfeita(Animal $animal): array
    {
        $hoje = HojeDaFazenda::de($animal->fazenda_id);
        $compras = DB::table('compra_itens')->where('animal_id', $animal->id)->pluck('compra_id');

        return Desfazer::with('usuario:id,nome')->where('fazenda_id', $animal->fazenda_id)->where('tipo', 'compra')->whereIn('registro_id', $compras)->get()
            ->map(fn (Desfazer $d) => [
                'data' => $hoje->diaDe($d->created_at), '_id' => $d->id, 'tipo' => 'compra_desfeita',
                'compra_id' => (int) $d->registro_id, 'por' => $d->usuario?->nome,
            ])->all();
    }

    /**
     * E4-A1.12 (DE10, LC18): a venda do animal que foi anulada. A anulação substitui a versão que o tinha (`venda_id`, o que
     * foi vendido); `anulacao_id` leva à aba Versões. `por` vem do usuário do evento `venda_anulada`.
     */
    private function vendaAnulada(Animal $animal): array
    {
        $hoje = HojeDaFazenda::de($animal->fazenda_id);
        $linhas = DB::table('venda_animal')
            ->join('vendas as antes', 'antes.id', '=', 'venda_animal.venda_id')
            ->join('vendas as anulacao', fn ($j) => $j->on('anulacao.venda_original_id', '=', 'antes.id')->where('anulacao.anulacao', true))
            ->where('venda_animal.animal_id', $animal->id)->where('antes.fazenda_id', $animal->fazenda_id)
            ->get(['antes.id as venda_id', 'anulacao.id as anulacao_id', 'anulacao.created_at', 'anulacao.chave_idempotencia']);
        if ($linhas->isEmpty()) {
            return [];
        }

        $usuarios = DB::table('eventos_dominio')->where('fazenda_id', $animal->fazenda_id)
            ->whereIn('chave_idempotencia', $linhas->map(fn ($l) => $l->chave_idempotencia.':evento')->all())->pluck('usuario_id', 'chave_idempotencia');
        $nomes = Usuario::whereIn('id', $usuarios->filter()->unique()->all())->pluck('nome', 'id');

        return $linhas->map(fn ($l) => [
            'data' => $hoje->diaDe($l->created_at), '_id' => (int) $l->anulacao_id, 'tipo' => 'venda_anulada',
            'venda_id' => (int) $l->venda_id, 'anulacao_id' => (int) $l->anulacao_id,
            'por' => $nomes[$usuarios[$l->chave_idempotencia.':evento'] ?? null] ?? null,
        ])->all();
    }

    /**
     * E4-A2.07 (LC2.2, RB3): a morte e o sumiço do animal (`morreu`, `sumiu`), a volta (`voltou`) e o desfazer da morte
     * (`morte_desfeita`). O histórico guarda os dois fatos: a morte desfeita continua em `morreu`.
     */
    private function saidas(Animal $animal): array
    {
        $hoje = HojeDaFazenda::de($animal->fazenda_id);
        $itens = [];

        $mortes = DB::table('mortes')->where('fazenda_id', $animal->fazenda_id)->orderBy('id')->get(['id', 'animal_ids', 'tipo', 'causa', 'data_morte'])
            ->filter(fn ($m) => in_array($animal->id, array_map('intval', json_decode((string) $m->animal_ids, true) ?: []), true));
        $doCampo = LigacaoDoEnvio::dos((int) $animal->fazenda_id, 'morte', $mortes->pluck('id'));
        foreach ($mortes as $m) {
            $itens[] = [
                'data' => substr((string) $m->data_morte, 0, 10), '_id' => (int) $m->id, 'tipo' => $m->tipo === 'sumico' ? 'sumiu' : 'morreu',
                'morte_id' => (int) $m->id, 'causa' => $m->causa,
                'do_campo' => $doCampo[(int) $m->id] ?? null,
            ];
        }

        $desfeitas = Desfazer::with('usuario:id,nome')->where('fazenda_id', $animal->fazenda_id)->where('tipo', 'morte')->whereIn('registro_id', $mortes->pluck('id'))->get();
        foreach ($desfeitas as $d) {
            $itens[] = [
                'data' => $hoje->diaDe($d->created_at), '_id' => (int) $d->id, 'tipo' => 'morte_desfeita',
                'morte_id' => (int) $d->registro_id, 'por' => $d->usuario?->nome,
            ];
        }

        foreach (DB::table('voltas_ao_rebanho')->where('fazenda_id', $animal->fazenda_id)->where('animal_id', $animal->id)->get(['id', 'morte_id', 'dia']) as $v) {
            $itens[] = ['data' => substr((string) $v->dia, 0, 10), '_id' => (int) $v->id, 'tipo' => 'voltou', 'volta_id' => (int) $v->id, 'morte_id' => (int) $v->morte_id];
        }

        return $itens;
    }

    /**
     * A trilha do cadastro (sexo, categoria, raça, mãe, identificação, nome, marca de reprodução); a data é a do registro.
     * A linha da marca traz `categoria_do_dia`: a gravada com a marca ou, no registro antigo, a que a história de categoria do animal
     * diz (o "antes" da primeira mudança de categoria depois da marca; sem mudança depois, a de hoje).
     */
    private function cadastro(Animal $animal): array
    {
        $hoje = HojeDaFazenda::de($animal->fazenda_id);
        $historicos = AnimalCadastroHistorico::with('usuario:id,nome')->where('fazenda_id', $animal->fazenda_id)->get();
        $mudancas = null;

        return $historicos
            ->flatMap(function (AnimalCadastroHistorico $h) use ($animal, $hoje, $historicos, &$mudancas) {
                $linhas = [];
                foreach ($h->alteracoes ?? [] as $alteracao) {
                    if (($alteracao['animal_id'] ?? null) === $animal->id) {
                        $categoriaDoDia = $alteracao['categoria_do_dia'] ?? null;
                        if ($categoriaDoDia === null && array_key_exists('funcao_reprodutiva', $alteracao['depois'] ?? [])) {
                            $mudancas ??= $this->mudancasDeCategoria($animal, $historicos);
                            $categoriaDoDia = $this->categoriaDoDia($animal, $h, $mudancas);
                        }
                        $linhas[] = [
                            'data' => $hoje->diaDe($h->created_at), '_id' => $h->id, 'tipo' => 'cadastro',
                            'antes' => $alteracao['antes'] ?? [], 'depois' => $alteracao['depois'] ?? [],
                            'acao' => $alteracao['acao'] ?? 'completar', 'motivo' => $alteracao['motivo'] ?? null,
                            'por' => $h->usuario?->nome,
                            'categoria_do_dia' => $categoriaDoDia,
                        ];
                    }
                }

                return $linhas;
            })->values()->all();
    }

    /**
     * As mudanças de categoria do animal que valem (a reclassificação não desfeita e a trilha do cadastro que mudou a categoria):
     * `[instante, categoria de antes]`, para achar a categoria de um dia passado.
     *
     * @return list<array{0: CarbonInterface, 1: ?string}>
     */
    private function mudancasDeCategoria(Animal $animal, $historicos): array
    {
        $registros = ReclassificacaoCategoria::where('fazenda_id', $animal->fazenda_id)->get()->filter(fn ($r) => $this->contem($r->animal_ids, $animal->id));
        $desfeitas = $this->desfeitas($animal->fazenda_id, 'reclassificacao_categoria', $registros->pluck('id'));
        $mudancas = [];
        foreach ($registros as $r) {
            if (isset($desfeitas[$r->id])) {
                continue;
            }
            $antes = collect($r->antes ?? [])->first(fn ($a) => (int) ($a['animal_id'] ?? 0) === $animal->id) ?? [];
            $mudancas[] = [$r->created_at, $antes['categoria'] ?? null];
        }
        foreach ($historicos as $h) {
            foreach ($h->alteracoes ?? [] as $alteracao) {
                if (($alteracao['animal_id'] ?? null) === $animal->id && array_key_exists('categoria', $alteracao['depois'] ?? []) && ($alteracao['antes']['categoria'] ?? null) !== null) {
                    $mudancas[] = [$h->created_at, $alteracao['antes']['categoria']];
                }
            }
        }
        usort($mudancas, fn ($x, $y) => $x[0] <=> $y[0]);

        return $mudancas;
    }

    private function categoriaDoDia(Animal $animal, AnimalCadastroHistorico $marca, array $mudancas): ?string
    {
        foreach ($mudancas as [$instante, $antes]) {
            if ($instante > $marca->created_at) {
                return $antes;
            }
        }

        return $animal->categoria;
    }
}
