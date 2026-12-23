<?php

namespace App\Services;

use App\Models\Animal;
use App\Models\Compra;
use App\Models\Desfazer;
use App\Models\Fornecedor;
use App\Models\Usuario;
use App\Models\Venda;
use App\Support\Fiscal\ImpostoNaCompra;
use App\Support\HojeDaFazenda;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Etapa 1c (DA16 a DA23): leitura do detalhe de uma compra e de uma venda,
 * com os animais negociados e a situação de hoje de cada um. Só leitura:
 * nenhuma transação, nenhum evento, nenhuma escrita.
 *
 * A conferência da fazenda vem antes de qualquer outra tabela: relação do
 * usuário com a fazenda e negócio da mesma fazenda. "Não existe" e "é de
 * outra fazenda" têm a mesma resposta (DA21). Nenhum dado do outro lado de
 * uma negociação do Marketplace sai daqui além do nome da fazenda.
 */
class DetalheNegocioService
{
    public function compra(int $usuarioId, int $fazendaId, int $compraId): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        $compra = Compra::where('id', $compraId)->where('fazenda_id', $fazendaId)->first();
        if (! $compra) {
            throw new DomainException("Compra #{$compraId} não encontrada nesta fazenda.");
        }

        $itens = DB::table('compra_itens')->where('compra_id', $compra->id)->orderBy('id')->get(['animal_id', 'valor']);
        $animais = Animal::where('fazenda_id', $fazendaId)->whereIn('id', $itens->pluck('animal_id'))->get()->keyBy('id');
        $situacoes = $this->situacoes($fazendaId, $animais);
        // DA12 — mãe e crias só valem dentro da mesma compra.
        $criasPorMae = $animais->filter(fn (Animal $a) => $a->mae_id !== null && $animais->has($a->mae_id))
            ->groupBy('mae_id')->map(fn ($crias) => $crias->pluck('id')->sort()->values()->all());

        return [
            'id' => $compra->id,
            'data_compra' => $compra->data_compra?->toJSON(),
            'valor_total' => $compra->valor_total,
            // IM3: o imposto informado e a parcela dele (ou a do imposto descontado no Marketplace, PL6).
            'imposto_pago' => $compra->imposto_pago,
            'imposto_parcela' => ImpostoNaCompra::parcelas($fazendaId, 'compra_id', [$compra->id])[$compra->id] ?? null,
            'registrado_por' => $this->registradoPor($fazendaId, $compra->chave_idempotencia),
            'fornecedor' => ['nome' => Fornecedor::where('id', $compra->fornecedor_id)->value('nome')],
            'origem' => $this->origensDasCompras($fazendaId, collect([$compra]))[$compra->id],
            'animais' => $itens->filter(fn ($i) => $animais->has($i->animal_id))->map(function ($i) use ($animais, $situacoes, $criasPorMae) {
                $animal = $animais[$i->animal_id];

                return [
                    'id' => $animal->id,
                    'valor_pago' => $this->dinheiro($i->valor),
                    'lote_id' => $animal->lote_id,
                    'sexo' => $animal->sexo,
                    'mae_id' => $animal->mae_id !== null && $animais->has($animal->mae_id) ? $animal->mae_id : null,
                    'crias' => $criasPorMae->get($animal->id, []),
                    'categoria' => $animal->categoria,
                    'raca' => $animal->raca,
                    'finalidade' => $animal->finalidade,
                    'situacao' => $situacoes[$animal->id],
                ];
            })->values()->all(),
        ];
    }

    public function venda(int $usuarioId, int $fazendaId, int $vendaId): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        $venda = Venda::where('id', $vendaId)->where('fazenda_id', $fazendaId)->first();
        if (! $venda) {
            throw new DomainException("Venda #{$vendaId} não encontrada nesta fazenda.");
        }

        // A cadeia de versões, da mais antiga até a que foi pedida.
        $cadeia = [$venda];
        $atual = $venda;
        while ($atual->venda_original_id !== null && $anterior = Venda::where('id', $atual->venda_original_id)->where('fazenda_id', $fazendaId)->first()) {
            array_unshift($cadeia, $anterior);
            $atual = $anterior;
        }

        $versaoIds = array_map(fn (Venda $v) => $v->id, $cadeia);
        $custos = DB::table('venda_animal')->whereIn('venda_id', $versaoIds)->get(['venda_id', 'animal_id', 'custo', 'custo_era_media_do_lote'])->groupBy('venda_id');
        $custosDe = fn (int $id) => $custos->get($id, collect())->mapWithKeys(fn ($l) => [$l->animal_id => $l->custo])->all();

        $idsDosAnimais = [];
        foreach ($cadeia as $v) {
            $idsDosAnimais = array_merge($idsDosAnimais, $v->animal_ids ?? []);
        }
        $animais = Animal::where('fazenda_id', $fazendaId)->whereIn('id', array_unique($idsDosAnimais))->get()->keyBy('id');
        $situacoes = $this->situacoes($fazendaId, $animais);
        $origens = $this->origensDosAnimais($fazendaId, $animais);

        // DA11 — "custo era a média do lote" vem da linha da venda (a migração marca as
        // vendas antigas de animal de lote); venda nova sai sempre com false.
        $mediaDe = fn (int $id) => $custos->get($id, collect())->mapWithKeys(fn ($l) => [$l->animal_id => (bool) $l->custo_era_media_do_lote])->all();

        $montar = fn (array $ids, array $custosDaVersao, array $mediasDaVersao) => collect($ids)
            ->filter(fn ($id) => $animais->has($id))
            ->map(function ($id) use ($animais, $situacoes, $origens, $custosDaVersao, $mediasDaVersao) {
                $animal = $animais[$id];

                return [
                    'id' => $animal->id,
                    'custo' => isset($custosDaVersao[$id]) ? $this->dinheiro($custosDaVersao[$id]) : null,
                    'lote_id' => $animal->lote_id,
                    'custo_e_media_do_lote' => $mediasDaVersao[$id] ?? false,
                    'custo_e_estimativa' => (bool) $animal->custo_e_estimativa,
                    'sexo' => $animal->sexo,
                    'categoria' => $animal->categoria,
                    'raca' => $animal->raca,
                    'finalidade' => $animal->finalidade,
                    'origem' => $origens[$id],
                    'situacao' => $situacoes[$id],
                ];
            })->values()->all();

        $correcoes = [];
        for ($i = 1; $i < count($cadeia); $i++) {
            $antes = $cadeia[$i - 1];
            $depois = $cadeia[$i];
            $correcoes[] = [
                'em' => $depois->created_at?->toJSON(),
                // E4-A1.12 (DE10, LC18): a versão que é a anulação (zero animais, R$ 0,00) e quem a fez.
                'anulacao' => (bool) $depois->anulacao,
                'por' => $this->registradoPor($fazendaId, $depois->chave_idempotencia),
                'valor_bruto_antes' => $antes->valor_bruto,
                'valor_bruto_depois' => $depois->valor_bruto,
                'animais_que_sairam' => $montar(
                    array_values(array_diff($antes->animal_ids ?? [], $depois->animal_ids ?? [])),
                    $custosDe($antes->id),
                    $mediaDe($antes->id)
                ),
            ];
        }

        // A cadeia para a frente: a anulação, se ela existe depois desta versão (LC18, LC19: é terminal).
        $anulacao = null;
        for ($seguinte = $venda; $seguinte !== null; $seguinte = Venda::where('venda_original_id', $seguinte->id)->where('fazenda_id', $fazendaId)->first()) {
            if ($seguinte->anulacao) {
                $anulacao = $seguinte;
                break;
            }
        }
        $anuladas = $anulacao ? $this->anuladasDasVendas($fazendaId, collect([$anulacao])) : [];

        return [
            'id' => $venda->id,
            'data_venda' => $venda->data_venda?->toJSON(),
            'valor_bruto' => $venda->valor_bruto,
            'registrado_por' => $this->registradoPor($fazendaId, $venda->chave_idempotencia),
            'cpv' => $venda->cpv,
            'deducao_fiscal' => $venda->deducao_fiscal,
            // IM2: a venda de antes conta como `vendedor`.
            'quem_paga_imposto' => $venda->quem_paga_imposto ?? 'vendedor',
            'valor_a_receber' => $this->dinheiro($venda->valorAReceber()),
            'receita_liquida' => $venda->receita_liquida,
            'venda_original_id' => $venda->venda_original_id,
            'substituida_por_id' => Venda::where('venda_original_id', $venda->id)->value('id'),
            'anulacao' => (bool) $venda->anulacao,
            'anulada' => $anulacao ? $anuladas[$anulacao->venda_original_id] : null,
            'desfeita' => $this->desfeitasDasVendas($fazendaId, [$venda->id])[$venda->id] ?? null,
            'origem' => $this->canaisDasVendas($fazendaId, [$venda->id])[$venda->id],
            ...($this->marcasDeCustoDasVendas($fazendaId, collect([$venda]))[$venda->id]),
            'animais' => $montar($venda->animal_ids ?? [], $custosDe($venda->id), $mediaDe($venda->id)),
            'correcoes' => $correcoes,
        ];
    }

    /**
     * CV2 = A (14/12/2026): a marca do custo de cada venda, pelo cadastro do animal. `custo_estimados`: animais da venda com
     * `custo_e_estimativa`; `custo_pendentes`: nascido na fazenda, categoria não nula e não bezerro, custo gravado na venda
     * igual a 0 e sem estimativa (a regra do valor pendente, LC2.12, sem exigir o animal ativo). Duas consultas para todas
     * as vendas, nunca uma por venda.
     *
     * @param  Collection<int,Venda>  $vendas
     * @return array<int,array{custo_estimados:int,custo_pendentes:int}> venda_id => contagens
     */
    public function marcasDeCustoDasVendas(int $fazendaId, Collection $vendas): array
    {
        $ids = $vendas->flatMap(fn (Venda $v) => $v->animal_ids ?? [])->unique()->values()->all();
        $animais = $ids === [] ? collect() : Animal::where('fazenda_id', $fazendaId)->whereIn('id', $ids)
            ->get(['id', 'tipo_origem', 'categoria', 'custo_e_estimativa'])->keyBy('id');
        $custos = $ids === [] ? collect() : DB::table('venda_animal')->whereIn('venda_id', $vendas->pluck('id')->all())
            ->get(['venda_id', 'animal_id', 'custo'])->groupBy('venda_id');

        $resultado = [];
        foreach ($vendas as $v) {
            $custosDaVenda = ($custos->get($v->id) ?? collect())->mapWithKeys(fn ($l) => [$l->animal_id => (float) $l->custo]);
            $estimados = 0;
            $pendentes = 0;
            foreach ($v->animal_ids ?? [] as $id) {
                $a = $animais->get($id);
                if (! $a) {
                    continue;
                }
                if ($a->custo_e_estimativa) {
                    $estimados++;
                } elseif ($a->tipo_origem === 'nascido_na_fazenda' && $a->categoria !== null && $a->categoria !== 'bezerro'
                    && (float) ($custosDaVenda[$id] ?? 0) === 0.0) {
                    $pendentes++;
                }
            }
            $resultado[$v->id] = ['custo_estimados' => $estimados, 'custo_pendentes' => $pendentes];
        }

        return $resultado;
    }

    /**
     * E4-A1.12 (DE10, LC18): "Anulada em … por …" de cada anulação, pelo dia na fazenda do `created_at` da anulação e pelo
     * usuário do evento `venda_anulada` (a chave da anulação + ':evento'). A chave do resultado é a versão que a anulação
     * substituiu (a que foi vendida); `anulacao_id` leva ao detalhe com a aba Versões.
     *
     * @param  Collection<int,Venda>  $anulacoes
     * @return array<int,array{em:string,por:?string,anulacao_id:int}> versao_anulada_id => anulação
     */
    public function anuladasDasVendas(int $fazendaId, Collection $anulacoes): array
    {
        if ($anulacoes->isEmpty()) {
            return [];
        }

        $hoje = HojeDaFazenda::de($fazendaId);
        $usuarios = DB::table('eventos_dominio')->where('fazenda_id', $fazendaId)
            ->whereIn('chave_idempotencia', $anulacoes->map(fn (Venda $a) => $a->chave_idempotencia.':evento')->all())
            ->pluck('usuario_id', 'chave_idempotencia');
        $nomes = Usuario::whereIn('id', $usuarios->filter()->unique()->all())->pluck('nome', 'id');

        return $anulacoes->mapWithKeys(fn (Venda $a) => [(int) $a->venda_original_id => [
            'em' => $hoje->diaDe($a->created_at),
            'por' => $nomes[$usuarios[$a->chave_idempotencia.':evento'] ?? null] ?? null,
            'anulacao_id' => (int) $a->id,
        ]])->all();
    }

    /**
     * E4-A1.12 (DE9, DF3): "Desfeita em … por …" da venda da troca desfeita pelo desfazer do pagamento (linha `venda` em
     * `desfazeres`), no molde do `desfeita` da compra de insumo: `em` é o dia na fazenda, `por` o nome.
     *
     * @param  array<int,int>  $vendaIds
     * @return array<int,array{em:string,por:?string}> venda_id => desfeita
     */
    public function desfeitasDasVendas(int $fazendaId, array $vendaIds): array
    {
        if ($vendaIds === []) {
            return [];
        }

        $hoje = HojeDaFazenda::de($fazendaId);

        return Desfazer::where('fazenda_id', $fazendaId)->where('tipo', 'venda')->whereIn('registro_id', $vendaIds)
            ->with('usuario:id,nome')->get()
            ->mapWithKeys(fn (Desfazer $d) => [(int) $d->registro_id => ['em' => $hoje->diaDe($d->created_at), 'por' => $d->usuario?->nome]])
            ->all();
    }

    /** DA13: o nome de quem registrou, lido do evento do próprio registro (a chave do fato + ':evento'); `null` se não consta. */
    private function registradoPor(int $fazendaId, ?string $chaveDoFato): ?string
    {
        if ($chaveDoFato === null) {
            return null;
        }

        $usuarioId = DB::table('eventos_dominio')->where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveDoFato.':evento')->value('usuario_id');

        return $usuarioId === null ? null : Usuario::whereKey($usuarioId)->value('nome');
    }

    /**
     * Origem de cada compra da lista (DA19): marketplace, pagamento_em_animal
     * ou direta, pelas ligações gravadas, nunca pelo nome do fornecedor.
     *
     * @param  Collection<int,Compra>  $compras
     * @return array<int,string> compra_id => origem
     */
    public function origensDasCompras(int $fazendaId, Collection $compras): array
    {
        $ids = $compras->pluck('id')->all();
        $doMarketplace = DB::table('negociacoes')->whereIn('compra_id', $ids)->pluck('compra_id')->flip();
        $genericas = Fornecedor::whereIn('id', $compras->pluck('fornecedor_id')->unique())
            ->where('chave_sistema', Fornecedor::CHAVE_ANIMAL_RECEBIDO)->pluck('id')->flip();

        return $compras->mapWithKeys(fn (Compra $c) => [
            $c->id => $doMarketplace->has($c->id)
                ? 'marketplace'
                : ($genericas->has($c->fornecedor_id) ? 'pagamento_em_animal' : 'direta'),
        ])->all();
    }

    /**
     * PDT-A1 (DPT6): os animais de cada compra da lista, numa consulta só, por número crescente. Entram os da compra desfeita e os que
     * já saíram da fazenda, com o sexo e a categoria de hoje. A fazenda vem das compras, já lidas dela.
     *
     * @param  Collection<int,Compra>  $compras
     * @return array<int,list<array{id:int,sexo:?string,categoria:?string}>> compra_id => animais
     */
    public function animaisDasCompras(Collection $compras): array
    {
        $porCompra = $compras->mapWithKeys(fn (Compra $c) => [$c->id => []])->all();
        if ($porCompra === []) {
            return [];
        }

        // Os animais ficam na fazenda das compras (defesa extra). A transferência cria uma linha nova no destino e deixa a de
        // origem nesta fazenda, então o animal que saiu continua na lista.
        $linhas = DB::table('compra_itens')
            ->join('animais', 'animais.id', '=', 'compra_itens.animal_id')
            ->where('animais.fazenda_id', (int) $compras->first()->fazenda_id)
            ->whereIn('compra_itens.compra_id', array_keys($porCompra))
            ->orderBy('animais.id')
            ->get(['compra_itens.compra_id', 'animais.id', 'animais.sexo', 'animais.categoria']);
        foreach ($linhas as $l) {
            $porCompra[$l->compra_id][] = ['id' => (int) $l->id, 'sexo' => $l->sexo, 'categoria' => $l->categoria];
        }

        return $porCompra;
    }

    /**
     * Situação de hoje de cada animal (DA18), em lote.
     *
     * @param  Collection<int,Animal>  $animais  keyBy id
     * @return array<int,array<string,mixed>>
     */
    private function situacoes(int $fazendaId, Collection $animais): array
    {
        $vendidos = $animais->where('status', 'vendido')->keys()->all();
        $vendaDoAnimal = [];
        if ($vendidos) {
            // Só a versão atual de cada venda desta fazenda.
            $linhas = DB::table('venda_animal')
                ->join('vendas', 'vendas.id', '=', 'venda_animal.venda_id')
                ->where('vendas.fazenda_id', $fazendaId)
                ->whereIn('venda_animal.animal_id', $vendidos)
                ->whereNotIn('vendas.id', fn ($q) => $q->select('venda_original_id')->from('vendas')->whereNotNull('venda_original_id'))
                ->orderBy('vendas.id')
                ->get(['venda_animal.animal_id', 'vendas.id as venda_id', 'vendas.data_venda']);
            foreach ($linhas as $l) {
                $vendaDoAnimal[$l->animal_id] = $l;
            }
        }
        $canais = $vendaDoAnimal ? $this->canaisDasVendas($fazendaId, collect($vendaDoAnimal)->pluck('venda_id')->unique()->all()) : [];

        $destinos = [];
        $transferidos = $animais->where('status', 'transferido')->keys()->all();
        if ($transferidos) {
            $destinos = DB::table('transferencia_animal')
                ->join('transferencias_fazenda', 'transferencias_fazenda.id', '=', 'transferencia_animal.transferencia_id')
                ->join('fazendas', 'fazendas.id', '=', 'transferencias_fazenda.fazenda_destino_id')
                ->whereIn('transferencia_animal.animal_origem_id', $transferidos)
                ->pluck('fazendas.nome', 'transferencia_animal.animal_origem_id')->all();
        }

        $resultado = [];
        foreach ($animais as $id => $animal) {
            $s = ['tipo' => $animal->status, 'data' => null, 'venda_id' => null, 'canal' => null, 'comprador' => null, 'destino' => null, 'lote_id' => null];
            switch ($animal->status) {
                case 'ativo':
                    $s['tipo'] = 'no_rebanho';
                    $s['lote_id'] = $animal->lote_id;
                    break;
                case 'vendido':
                    if ($linha = $vendaDoAnimal[$id] ?? null) {
                        $s['data'] = Carbon::parse($linha->data_venda)->toDateString();
                        $s['venda_id'] = $linha->venda_id;
                        $s['canal'] = $canais[$linha->venda_id]['canal'];
                        $s['comprador'] = $s['canal'] === 'marketplace' ? $canais[$linha->venda_id]['comprador'] : null;
                    }
                    break;
                case 'morto':
                case 'sumido':
                    $s['data'] = $animal->data_saida?->toDateString();
                    break;
                case 'transferido':
                    $s['data'] = $animal->data_saida?->toDateString();
                    $s['destino'] = $destinos[$id] ?? null;
                    break;
                case 'desfeito':
                    // LC2 (DE4): a entrada foi desfeita. Não é venda, morte nem transferência: a situação é
                    // `desfeito`, no dia em que o desfazer aconteceu.
                    $s['data'] = $animal->data_saida?->toDateString();
                    break;
            }
            $resultado[$id] = $s;
        }

        return $resultado;
    }

    /**
     * Origem de cada animal da venda (DA17): compra, transferência,
     * troca, patrimônio inicial, nascimento ou sem registro, nesta ordem.
     *
     * @param  Collection<int,Animal>  $animais  keyBy id
     * @return array<int,array<string,mixed>>
     */
    private function origensDosAnimais(int $fazendaId, Collection $animais): array
    {
        $ids = $animais->keys()->all();

        $compras = [];
        foreach (DB::table('compra_itens')
            ->join('compras', 'compras.id', '=', 'compra_itens.compra_id')
            ->join('fornecedores', 'fornecedores.id', '=', 'compras.fornecedor_id')
            ->where('compras.fazenda_id', $fazendaId)
            ->whereIn('compra_itens.animal_id', $ids)
            ->orderBy('compras.id')
            ->get(['compra_itens.animal_id', 'compras.data_compra', 'fornecedores.nome']) as $l) {
            $compras[$l->animal_id] ??= $l;
        }

        $transferencias = DB::table('transferencia_animal')
            ->join('transferencias_fazenda', 'transferencias_fazenda.id', '=', 'transferencia_animal.transferencia_id')
            ->whereIn('transferencia_animal.animal_destino_id', $ids)
            ->pluck('transferencias_fazenda.data', 'transferencia_animal.animal_destino_id')->all();

        // E4-A2.10: o animal que entrou por uma troca (`tipo_origem` `troca`): o dia da troca e a contraparte, que a troca desfeita não perde.
        $trocas = [];
        $dasTrocas = $animais->contains(fn (Animal $a) => $a->tipo_origem === 'troca')
            ? DB::table('trocas_animais')->where('fazenda_id', $fazendaId)->orderBy('id')->get(['dia', 'contraparte', 'entram']) : collect();
        foreach ($dasTrocas as $t) {
            foreach (json_decode((string) $t->entram, true) ?: [] as $entrou) {
                $trocas[(int) $entrou['animal_id']] ??= ['dia' => substr((string) $t->dia, 0, 10), 'contraparte' => $t->contraparte];
            }
        }

        $entradas = DB::table('entrada_patrimonio_inicial_animais')
            ->join('entradas_patrimonio_inicial', 'entradas_patrimonio_inicial.id', '=', 'entrada_patrimonio_inicial_animais.entrada_id')
            ->where('entradas_patrimonio_inicial.fazenda_id', $fazendaId)
            ->whereIn('entrada_patrimonio_inicial_animais.animal_id', $ids)
            ->pluck('entradas_patrimonio_inicial.data_referencia', 'entrada_patrimonio_inicial_animais.animal_id')->all();

        // A chegada é o dia da transferência (`data`, DE8): o dia escolhido, igual nas duas fazendas.
        $resultado = [];
        foreach ($animais as $id => $animal) {
            if (isset($compras[$id])) {
                $resultado[$id] = ['tipo' => 'compra', 'data' => Carbon::parse($compras[$id]->data_compra)->toDateString(), 'fornecedor' => $compras[$id]->nome];
            } elseif (isset($transferencias[$id])) {
                $resultado[$id] = ['tipo' => 'transferencia', 'data' => substr((string) $transferencias[$id], 0, 10), 'fornecedor' => null];
            } elseif (isset($trocas[$id])) {
                $resultado[$id] = ['tipo' => 'troca', 'data' => $trocas[$id]['dia'], 'fornecedor' => null, 'contraparte' => $trocas[$id]['contraparte']];
            } elseif (isset($entradas[$id])) {
                $resultado[$id] = ['tipo' => 'patrimonio_inicial', 'data' => Carbon::parse($entradas[$id])->toDateString(), 'fornecedor' => null];
            } elseif ($animal->tipo_origem === 'nascido_na_fazenda') {
                $resultado[$id] = ['tipo' => 'nascimento', 'data' => null, 'fornecedor' => null];
            } else {
                $resultado[$id] = ['tipo' => 'sem_registro', 'data' => null, 'fornecedor' => null];
            }
        }

        return $resultado;
    }

    /**
     * Canal de cada venda (DA19), pela venda raiz da cadeia de correções:
     * negociação, GTA e separação apontam para a venda que criaram, não para
     * as correções.
     *
     * @param  int[]  $vendaIds
     * @return array<int,array{canal:string,comprador:?string,destino:?string,conta:?string,separacao:?array}>
     */
    private function canaisDasVendas(int $fazendaId, array $vendaIds): array
    {
        return $this->canaisEmLote($fazendaId, $vendaIds);
    }

    /**
     * Canal e comprador de cada venda da lista (T44): uma consulta por tipo
     * de ligação, nunca uma por venda.
     *
     * @param  Collection<int,Venda>  $vendas
     * @return array<int,array{canal:string,comprador:?string,separacao:?array}> venda_id => canal, comprador e separação de origem
     */
    public function canaisDasVendasDaLista(int $fazendaId, Collection $vendas): array
    {
        $canais = $this->canaisEmLote($fazendaId, $vendas->pluck('id')->all());

        return array_map(fn (array $c) => ['canal' => $c['canal'], 'comprador' => $c['comprador'], 'separacao' => $c['separacao']], $canais);
    }

    private function canaisEmLote(int $fazendaId, array $vendaIds): array
    {
        if (! $vendaIds) {
            return [];
        }

        // venda -> raiz, andando venda_original_id até o começo.
        $raizDe = [];
        $paiDe = [];
        $buscar = $vendaIds;
        while ($buscar) {
            $linhas = DB::table('vendas')->where('fazenda_id', $fazendaId)->whereIn('id', $buscar)->get(['id', 'venda_original_id']);
            $buscar = [];
            foreach ($linhas as $l) {
                $paiDe[$l->id] = $l->venda_original_id;
                if ($l->venda_original_id !== null && ! array_key_exists($l->venda_original_id, $paiDe)) {
                    $buscar[] = $l->venda_original_id;
                }
            }
        }
        foreach ($vendaIds as $id) {
            $raiz = $id;
            while (($paiDe[$raiz] ?? null) !== null) {
                $raiz = $paiDe[$raiz];
            }
            $raizDe[$id] = $raiz;
        }
        $raizes = array_values(array_unique($raizDe));

        $negociacoes = DB::table('negociacoes')
            ->join('fazendas', 'fazendas.id', '=', 'negociacoes.fazenda_compradora_id')
            ->whereIn('negociacoes.venda_id', $raizes)
            ->pluck('fazendas.nome', 'negociacoes.venda_id')->all();
        $gtas = DB::table('gtas')->where('fazenda_id', $fazendaId)->whereIn('venda_id', $raizes)->pluck('destino', 'venda_id')->all();
        // E4-A5.04 (LSV8): a GTA reaberta zera o `venda_id`; a venda que o desfazer da conclusão anulou continua no canal "gta". O
        // `desfazeres` (tipo `gta_conclusao`) guarda a venda de antes no `detalhe`.
        foreach (DB::table('desfazeres')->where('fazenda_id', $fazendaId)->where('tipo', 'gta_conclusao')->get(['registro_id', 'detalhe']) as $d) {
            $vendaDeAntes = (int) (json_decode((string) $d->detalhe, true)['venda_id'] ?? 0);
            if (in_array($vendaDeAntes, $raizes, true)) {
                $gtas[$vendaDeAntes] ??= (string) DB::table('gtas')->where('id', $d->registro_id)->value('destino');
            }
        }
        // SV6 = A: a separação com o nome de quem compra, como o Marketplace.
        $separacoes = DB::table('separacoes_venda')->where('fazenda_id', $fazendaId)->whereIn('venda_id', $raizes)->get(['id', 'venda_id', 'comprador', 'data_separacao', 'valor_total'])->keyBy('venda_id');

        // Pagamento em animal: a chave da raiz aponta para uma parcela da
        // mesma fazenda, liquidada em espécie com um animal que está na venda.
        $contas = [];
        $chaves = [];
        foreach (DB::table('vendas')->whereIn('id', $raizes)->get(['id', 'chave_idempotencia', 'animal_ids']) as $r) {
            if (preg_match('/^forma-pagamento-(\d+)(?::pagamento-\d+)?:especie$/', (string) $r->chave_idempotencia, $m)) {
                $chaves[(int) $m[1]] = [$r->id, json_decode($r->animal_ids, true) ?? []];
            }
        }
        if ($chaves) {
            $formas = DB::table('formas_pagamento')
                ->join('obrigacoes_financeiras', 'obrigacoes_financeiras.id', '=', 'formas_pagamento.obrigacao_financeira_id')
                ->where('obrigacoes_financeiras.fazenda_id', $fazendaId)
                ->whereIn('formas_pagamento.id', array_keys($chaves))
                ->where('formas_pagamento.meio_liquidacao', 'especie')
                ->get(['formas_pagamento.id', 'formas_pagamento.nome', 'formas_pagamento.animal_id']);
            foreach ($formas as $f) {
                [$raizId, $animaisDaRaiz] = $chaves[$f->id];
                if ($f->animal_id !== null && in_array((int) $f->animal_id, $animaisDaRaiz, true)) {
                    $contas[$raizId] = $f->nome;
                }
            }
        }

        $resultado = [];
        foreach ($vendaIds as $id) {
            $raiz = $raizDe[$id];
            $o = ['canal' => 'direta', 'comprador' => null, 'destino' => null, 'conta' => null, 'separacao' => null];
            if (isset($negociacoes[$raiz])) {
                $o['canal'] = 'marketplace';
                $o['comprador'] = $negociacoes[$raiz];
            } elseif (isset($gtas[$raiz])) {
                $o['canal'] = 'gta';
                $o['destino'] = $gtas[$raiz];
            } elseif ($separacoes->has($raiz)) {
                $o['canal'] = 'separacao';
                $o['comprador'] = $separacoes->get($raiz)->comprador;
                // A separação de origem, achada pela raiz da cadeia: a venda corrigida (qualquer versão) continua apontando para ela.
                $sep = $separacoes->get($raiz);
                $o['separacao'] = [
                    'id' => (int) $sep->id, 'data_separacao' => substr((string) $sep->data_separacao, 0, 10), 'comprador' => $sep->comprador,
                    'valor_combinado' => number_format((float) $sep->valor_total, 2, '.', ''),
                ];
            } elseif (isset($contas[$raiz])) {
                $o['canal'] = 'pagamento_em_animal';
                $o['conta'] = $contas[$raiz];
            }
            $resultado[$id] = $o;
        }

        return $resultado;
    }

    private function dinheiro(mixed $valor): string
    {
        return number_format((float) $valor, 2, '.', '');
    }
}
