<?php

namespace App\Support\Rebanho;

use App\Support\HojeDaFazenda;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * O fato que segura um desfazer (DE5, LC4, LC6), num lugar só: o primeiro fato de um conjunto de
 * animais a partir de um dia, com o animal, o tipo, a data e o id, para a frase e o atalho da tela.
 *
 * "A partir de um dia" é `>=` (LC4): o fato no mesmo dia da compra segura, porque todo fato num
 * animal é um registro feito de propósito. O "primeiro" é o de menor data, depois a ordem fixa
 * dos tipos (`TIPOS`), depois o menor id. Cada tipo é o nome do modelo.
 *
 * Seguram (pacote 1): saúde (a desfeita não), pesagem, cio, prenhez, protocolo (pelo `data_inicio`),
 * leite, mudança de categoria e de finalidade, venda (a versão atual, não a desfeita), separação
 * aberta, GTA emitida ou concluída, morte, transferência e o animal entregue em pagamento. Do pacote 2: a desmama, o sumiço sem
 * volta, a troca (pelo animal que saiu, a não desfeita) e o parto como mãe (vivo ou nascido morto, não desfeito, LC2.9).
 * NÃO seguram: o lote e o piquete (DF1), e o nome, a identificação e a correção de cadastro.
 * Só a etapa feita do protocolo, o movimento de pastagem e a volta ficam de fora do desfazer (`SO_PELO_FILTRO`).
 *
 * Só lê. Roda sob a trava dos animais (DE6): quem chama já os travou. O `fato` devolvido é o da
 * LC6: `{tipo, id, animal_id, data}` (`data` em AAAA-MM-DD; `animal_id` nulo no que não é de um animal).
 */
final class FatoQueSegura
{
    /** A ordem fixa dos tipos, para o empate de data (LC6). @var list<string> */
    public const TIPOS = [
        'evento_saude', 'pesagem', 'marcacao_cio', 'confirmacao_prenhez', 'protocolo_reprodutivo', 'etapa_protocolo', 'producao_leiteira',
        'nascimento', 'cria_transferida', 'desmama', 'movimento_pastagem', 'reclassificacao_categoria', 'reclassificacao_finalidade', 'venda', 'separacao_venda', 'gta', 'morte', 'sumico',
        'transferencia', 'troca', 'forma_pagamento', 'volta',
    ];

    /**
     * Os tipos que valem para o dia da SAÍDA (E4-A1.10b): os sete lugares da INV-072, a etapa feita do protocolo, a mãe do
     * nascimento e o movimento de pastagem. Os negócios (venda, separação, GTA, parcela) e a mudança de categoria e de
     * finalidade ficam de fora. `etapa_protocolo`, `nascimento` e `movimento_pastagem` só entram quando o chamador pede.
     *
     * @var list<string>
     */
    public const DA_SAIDA = [
        'evento_saude', 'pesagem', 'marcacao_cio', 'confirmacao_prenhez', 'protocolo_reprodutivo', 'etapa_protocolo',
        'producao_leiteira', 'nascimento', 'movimento_pastagem',
        // Pacote 2 (INV-072, A2.07): a desmama, a mudança de categoria e de finalidade (as não desfeitas) e a volta ao rebanho
        // (a saída com dia antes da volta é recusada, LC2.17).
        'desmama', 'reclassificacao_categoria', 'reclassificacao_finalidade', 'volta',
    ];

    /** Os tipos de sempre (o desfazer): os três que só valem para a saída vêm pelo filtro. A volta não segura desfazer (LC2.5). */
    private const SO_PELO_FILTRO = ['etapa_protocolo', 'movimento_pastagem', 'volta'];

    /** @var array{tipo: string, id: int}|null o registro do próprio desfazer, que não conta como fato que segura (a mudança que se desfaz) */
    private ?array $exceto = null;

    /** @var array<int, HojeDaFazenda> */
    private array $horarios = [];

    /**
     * @param  array<int, int>  $animalIds
     * @param  list<array{tipo: string, id: int, animal_id: ?int, data: string}>  $tambem  fatos que o chamador já achou (a parcela
     *                                                                                     paga noutro dia, por exemplo) e que disputam o "primeiro"
     * @param  list<string>|null  $tipos  só estes tipos (o filtro da saída, `DA_SAIDA`); nulo = os tipos de sempre
     * @param  list<string>  $menos  tipos que não contam (o fato do próprio desfazer: a desmama não se segura)
     * @param  array{tipo: string, id: int}|null  $exceto  um registro que não conta (a mudança de categoria que se desfaz não se segura)
     * @return array{tipo: string, id: int, animal_id: ?int, data: string}|null
     */
    public static function primeiro(array $animalIds, string $desdeODia, array $tambem = [], ?array $tipos = null, array $menos = [], ?array $exceto = null): ?array
    {
        $instancia = new self;
        $instancia->exceto = $exceto;

        return $instancia->achar(array_values(array_unique(array_map('intval', $animalIds))), $desdeODia, $tambem, $tipos, $menos);
    }

    /**
     * A primeira parcela das obrigações que segura o desfazer da compra (LC4): a paga em dia diferente de `$dia` (antes
     * ou depois) e a paga com animal (`meio_liquidacao = especie`) em qualquer dia. A paga em dinheiro na data volta como
     * recebida e não segura; a paga com animal não volta assim, porque o animal entregue não é dinheiro e só volta pelo
     * desfazer do pagamento (DF3, sessão principal, 12/12/2026). Devolve o fato da LC6 (`forma_pagamento`, sem animal).
     *
     * Decide pelas linhas que quem chama já travou, sem consulta nova: a leitura comum, sob o REPEATABLE READ, usaria a foto de
     * antes da trava e não veria o pagamento que terminou enquanto o desfazer esperava.
     *
     * @param  iterable<object>  $parcelas  as linhas travadas de `formas_pagamento`
     * @return array{tipo: string, id: int, animal_id: ?int, data: string}|null
     */
    public static function parcelaQueSegura(iterable $parcelas, string $dia): ?array
    {
        $linha = collect($parcelas)
            ->filter(fn (object $p) => $p->pago_em !== null && (substr((string) $p->pago_em, 0, 10) !== $dia || $p->meio_liquidacao === 'especie'))
            ->sortBy([['pago_em', 'asc'], ['id', 'asc']])->first();

        return $linha === null ? null : ['tipo' => 'forma_pagamento', 'id' => (int) $linha->id, 'animal_id' => null, 'data' => substr((string) $linha->pago_em, 0, 10)];
    }

    /**
     * O exame positivo não desfeito que contou a cobertura (DE21, QD2 = A): o `base_parto` dele é `$base` (`cio` ou `inseminacao`) e a
     * `data_base_parto` é `$dia`, de uma das vacas. Segura o desfazer do cio ou do protocolo que deu essa cobertura. A vaca que tem
     * outra cobertura igual no mesmo dia (outro cio, ou outra `retirada_ia` feita de outro protocolo, não desfeitos e fora de
     * `$exceto`, os registros que se desfazem) não prende: o lançado em dobro sai. Devolve o fato da LC6 (`confirmacao_prenhez`, a
     * vaca e o dia do exame), o mais antigo. Só lê; quem chama já travou as vacas.
     *
     * @param  array<int, int>  $vacaIds
     * @param  array<int, int>  $exceto  os ids do cio (ou do protocolo) que se desfaz
     * @return array{tipo: string, id: int, animal_id: ?int, data: string}|null
     */
    public static function exameContadoDe(string $base, array $vacaIds, string $dia, array $exceto): ?array
    {
        $exceto = array_map('intval', $exceto);
        $candidatos = [];
        foreach (array_values(array_unique(array_map('intval', $vacaIds))) as $vaca) {
            if (self::outraCoberturaNoDia($base, $vaca, $dia, $exceto)) {
                continue;
            }
            $linha = DB::table('confirmacoes_prenhez')->where('vaca_id', $vaca)->where('resultado', 'positivo')
                ->where('base_parto', $base)->whereDate('data_base_parto', $dia)
                ->whereNotExists(fn ($d) => $d->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', 'confirmacoes_prenhez.id')->where('desfazeres.tipo', 'confirmacao_prenhez'))
                ->orderBy('data_confirmacao')->orderBy('id')->first(['id', 'vaca_id', 'data_confirmacao']);
            if ($linha !== null) {
                $candidatos[] = ['tipo' => 'confirmacao_prenhez', 'id' => (int) $linha->id, 'animal_id' => (int) $linha->vaca_id, 'data' => substr((string) $linha->data_confirmacao, 0, 10)];
            }
        }
        usort($candidatos, fn (array $a, array $b) => [$a['data'], $a['id']] <=> [$b['data'], $b['id']]);

        return $candidatos[0] ?? null;
    }

    /** Outra cobertura não desfeita da vaca no mesmo dia, fora do que se desfaz. */
    private static function outraCoberturaNoDia(string $base, int $vaca, string $dia, array $exceto): bool
    {
        if ($base === 'cio') {
            return DB::table('marcacoes_cio')->where('vaca_id', $vaca)->whereDate('data_marcacao', $dia)->whereNotIn('id', $exceto)
                ->whereNotExists(fn ($d) => $d->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', 'marcacoes_cio.id')->where('desfazeres.tipo', 'marcacao_cio'))
                ->exists();
        }

        $protocolos = DB::table('etapas_protocolo')->join('protocolos_reprodutivos', 'protocolos_reprodutivos.id', '=', 'etapas_protocolo.protocolo_reprodutivo_id')
            ->where('etapas_protocolo.tipo', 'retirada_ia')->whereNotNull('etapas_protocolo.data_realizada')->whereDate('etapas_protocolo.data_realizada', $dia)
            ->whereNotIn('protocolos_reprodutivos.id', $exceto)
            ->whereNotExists(fn ($d) => $d->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', 'protocolos_reprodutivos.id')->where('desfazeres.tipo', 'protocolo_reprodutivo'))
            ->get(['protocolos_reprodutivos.animal_ids as animal_ids']);

        return $protocolos->contains(fn ($p) => in_array($vaca, array_map('intval', json_decode((string) $p->animal_ids, true) ?: []), true));
    }

    /** @return array{tipo: string, id: int, animal_id: ?int, data: string}|null */
    private function achar(array $ids, string $desde, array $tambem, ?array $tipos = null, array $menos = []): ?array
    {
        $candidatos = $tambem;
        if ($ids !== []) {
            $fazendas = DB::table('animais')->whereIn('id', $ids)->distinct()->pluck('fazenda_id')->map(fn ($f) => (int) $f)->all();
            $produtores = [
                'evento_saude' => fn () => $this->saude($fazendas, $ids, $desde),
                'pesagem' => fn () => $this->deUmAnimal('pesagem', 'pesagens', 'animal_id', 'data_pesagem', $fazendas, $ids, $desde, $this->pesagemNaoDesfeita()),
                'marcacao_cio' => fn () => $this->cio($fazendas, $ids, $desde),
                'confirmacao_prenhez' => fn () => $this->deUmAnimal('confirmacao_prenhez', 'confirmacoes_prenhez', 'vaca_id', 'data_confirmacao', $fazendas, $ids, $desde, $this->semDesfeito('confirmacoes_prenhez', 'confirmacao_prenhez')),
                'protocolo_reprodutivo' => fn () => $this->deVarios('protocolo_reprodutivo', 'protocolos_reprodutivos', 'data_inicio', $fazendas, $ids, $desde, $this->semDesfeito('protocolos_reprodutivos', 'protocolo_reprodutivo')),
                'etapa_protocolo' => fn () => $this->etapaFeita($fazendas, $ids, $desde),
                'producao_leiteira' => fn () => $this->deUmAnimal('producao_leiteira', 'producoes_leiteiras', 'animal_id', 'data_producao', $fazendas, $ids, $desde, $this->semDesfeito('producoes_leiteiras', 'producao_leiteira')),
                'nascimento' => fn () => $this->nascimentoComMae($fazendas, $ids, $desde),
                'desmama' => fn () => $this->deVarios('desmama', 'desmamas', 'dia', $fazendas, $ids, $desde, fn ($q) => $q->whereNotExists(
                    fn ($d) => $d->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', 'desmamas.id')->where('desfazeres.tipo', 'desmama')
                )),
                'movimento_pastagem' => fn () => $this->movimento($fazendas, $ids, $desde),
                'reclassificacao_categoria' => fn () => $this->reclassificacao('reclassificacao_categoria', 'reclassificacoes_categoria', $fazendas, $ids, $desde),
                'reclassificacao_finalidade' => fn () => $this->reclassificacao('reclassificacao_finalidade', 'reclassificacoes_finalidade', $fazendas, $ids, $desde),
                'venda' => fn () => $this->venda($fazendas, $ids, $desde),
                'separacao_venda' => fn () => $this->deVarios('separacao_venda', 'separacoes_venda', 'data_separacao', $fazendas, $ids, $desde, fn ($q) => $q->where('status', 'aberta')),
                'gta' => fn () => $this->gta($fazendas, $ids, $desde),
                'morte' => fn () => $this->morte($fazendas, $ids, $desde),
                'sumico' => fn () => $this->sumico($fazendas, $ids, $desde),
                'transferencia' => fn () => $this->transferencia($ids, $desde),
                'troca' => fn () => $this->troca($fazendas, $ids, $desde),
                'forma_pagamento' => fn () => $this->animalEntregueEmPagamento($ids, $desde),
                'volta' => fn () => $this->volta($fazendas, $ids, $desde),
            ];
            foreach ($produtores as $tipo => $produzir) {
                if (in_array($tipo, $menos, true)) {
                    continue;
                }
                if ($tipos === null ? in_array($tipo, self::SO_PELO_FILTRO, true) : ! in_array($tipo, $tipos, true)) {
                    continue;
                }
                $doTipo = $produzir();
                if ($doTipo !== null) {
                    $candidatos[] = $doTipo;
                }
            }
        }
        if ($candidatos === []) {
            return null;
        }

        usort($candidatos, fn (array $a, array $b) => [$a['data'], array_search($a['tipo'], self::TIPOS, true), $a['id']] <=> [$b['data'], array_search($b['tipo'], self::TIPOS, true), $b['id']]);

        return $candidatos[0];
    }

    // ---- um tipo por vez: cada um devolve o seu primeiro, ou nulo ---------------------------------

    private function saude(array $fazendas, array $ids, string $desde): ?array
    {
        return $this->deVarios('evento_saude', 'eventos_saude', 'data_aplicacao', $fazendas, $ids, $desde, fn ($q) => $q->whereNotExists(
            fn ($d) => $d->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', 'eventos_saude.id')->where('desfazeres.tipo', 'evento_saude')
        ));
    }

    /** A etapa do protocolo FEITA (`data_realizada`): o animal citado é o de menor id entre os do protocolo. */
    private function etapaFeita(array $fazendas, array $ids, string $desde): ?array
    {
        $linhas = DB::table('etapas_protocolo')->join('protocolos_reprodutivos', 'protocolos_reprodutivos.id', '=', 'etapas_protocolo.protocolo_reprodutivo_id')
            ->whereIn('etapas_protocolo.fazenda_id', $fazendas)->whereNotNull('etapas_protocolo.data_realizada')->where('etapas_protocolo.data_realizada', '>=', $desde.' 00:00:00')
            ->where($this->semDesfeito('protocolos_reprodutivos', 'protocolo_reprodutivo'))
            ->orderBy('etapas_protocolo.data_realizada')->orderBy('etapas_protocolo.id')
            ->get(['etapas_protocolo.id as id', 'protocolos_reprodutivos.animal_ids as animal_ids', 'etapas_protocolo.data_realizada as dia']);

        return $this->primeiroComAnimal('etapa_protocolo', $linhas, $ids, fn ($l) => substr((string) $l->dia, 0, 10), $desde);
    }

    /** O parto como mãe: o filhote nascido na fazenda (não desfeito) que tem um dos animais por mãe, no dia da entrada dele. */
    private function nascimentoComMae(array $fazendas, array $ids, string $desde): ?array
    {
        // PT1.02: o dia é o do nascimento na raiz da cadeia de transferências; o `data_entrada >= desde` é só a peneira (a raiz nunca é depois).
        $filhotes = DB::table('animais')->whereIn('fazenda_id', $fazendas)->whereIn('mae_id', $ids)->where('tipo_origem', 'nascido_na_fazenda')
            ->where('status', '!=', 'desfeito')->where('data_entrada', '>=', $desde)
            ->get(['id', 'mae_id']);
        $filhoteIds = $filhotes->pluck('id')->map(fn ($id) => (int) $id)->all();
        $dias = DiaDoNascimento::dasCrias($filhoteIds);
        // PT1.03: a cria que chegou por outra transferência que a da mãe prende o vínculo no dia daquela transferência.
        $trouxe = $this->transferenciaQueTrouxe(array_merge($filhoteIds, $filhotes->pluck('mae_id')->map(fn ($id) => (int) $id)->all()));
        $candidatos = [];
        foreach ($filhotes as $f) {
            $daCria = $trouxe[(int) $f->id] ?? null;
            $daMae = $trouxe[(int) $f->mae_id] ?? null;
            if ($daCria !== null && $daMae !== null && $daCria['id'] !== $daMae['id']) {
                if ($daCria['data'] >= $desde && ! $daCria['desfeita']) {
                    $candidatos[] = $this->fato('cria_transferida', $daCria['id'], (int) $f->id, $daCria['data']);
                }

                continue;
            }
            $dia = $dias[(int) $f->id] ?? null;
            if ($dia !== null && $dia >= $desde) {
                $candidatos[] = $this->fato('nascimento', (int) $f->id, (int) $f->mae_id, $dia);
            }
        }

        // O parto do nascido morto (LC2.9) não tem animal: lê-se a mãe da linha do nascimento (o não desfeito).
        $morto = DB::table('nascimentos')->whereIn('fazenda_id', $fazendas)->whereIn('mae_id', $ids)->where('mortos', '>', 0)
            ->where('data_nascimento', '>=', $desde.' 00:00:00')
            ->whereNotExists(fn ($d) => $d->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', 'nascimentos.id')->where('desfazeres.tipo', 'nascimento'))
            ->orderBy('data_nascimento')->orderBy('id')->first(['id', 'mae_id', 'data_nascimento']);
        if ($morto !== null) {
            $candidatos[] = $this->fato('nascimento', (int) $morto->id, (int) $morto->mae_id, $morto->data_nascimento);
        }
        usort($candidatos, fn ($a, $b) => [$a['data'], $a['id']] <=> [$b['data'], $b['id']]);

        return $candidatos[0] ?? null;
    }

    /**
     * A transferência que trouxe cada animal (o último salto), numa consulta só.
     *
     * @param  list<int>  $animalIds
     * @return array<int, array{id: int, data: string, desfeita: bool}> animal de destino => a transferência
     */
    private function transferenciaQueTrouxe(array $animalIds): array
    {
        $trouxe = [];
        $linhas = DB::table('transferencia_animal as t')->join('transferencias_fazenda as f', 'f.id', '=', 't.transferencia_id')
            ->whereIn('t.animal_destino_id', array_values(array_unique($animalIds)))->orderBy('t.id')
            ->selectRaw("t.animal_destino_id as animal, f.id as id, f.data as data, exists (select 1 from desfazeres d where d.registro_id = f.id and d.tipo = 'transferencia') as desfeita")
            ->get();
        foreach ($linhas as $l) {
            $trouxe[(int) $l->animal] = ['id' => (int) $l->id, 'data' => substr((string) $l->data, 0, 10), 'desfeita' => (bool) $l->desfeita];
        }

        return $trouxe;
    }

    /** O movimento de pastagem não desfeito. */
    private function movimento(array $fazendas, array $ids, string $desde): ?array
    {
        $linha = DB::table('movimento_pastagem_animais as l')->join('movimentos_pastagem as m', 'm.id', '=', 'l.movimento_id')
            ->whereIn('m.fazenda_id', $fazendas)->whereIn('l.animal_id', $ids)->whereNull('m.desfeito_em')->where('m.data', '>=', $desde)
            ->orderBy('m.data')->orderBy('m.id')->orderBy('l.animal_id')->first(['m.id as id', 'l.animal_id as animal', 'm.data as dia']);

        return $linha === null ? null : $this->fato('movimento_pastagem', (int) $linha->id, (int) $linha->animal, $linha->dia);
    }

    /** A morte não desfeita (o sumiço é outro tipo: só segura enquanto o animal não voltou). */
    private function morte(array $fazendas, array $ids, string $desde): ?array
    {
        return $this->deVarios('morte', 'mortes', 'data_morte', $fazendas, $ids, $desde, fn ($q) => $q->where('tipo', 'morte')->whereNotExists(
            fn ($d) => $d->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', 'mortes.id')->where('desfazeres.tipo', 'morte')
        ));
    }

    /** O sumiço sem volta depois: o par sumiço e volta se anula, como a venda anulada (LC2.5). O animal citado é o de menor id que ainda não voltou. */
    private function sumico(array $fazendas, array $ids, string $desde): ?array
    {
        $linhas = DB::table('mortes')->whereIn('fazenda_id', $fazendas)->where('tipo', 'sumico')->where('data_morte', '>=', $desde)
            ->orderBy('data_morte')->orderBy('id')->get(['id', 'animal_ids', 'data_morte']);

        foreach ($linhas as $linha) {
            $quemSumiu = array_values(array_intersect(array_map('intval', json_decode((string) $linha->animal_ids, true) ?: []), $ids));
            if ($quemSumiu === []) {
                continue;
            }
            $voltaram = DB::table('voltas_ao_rebanho')->where('morte_id', $linha->id)->whereIn('animal_id', $quemSumiu)->pluck('animal_id')->map(fn ($a) => (int) $a)->all();
            $faltam = array_diff($quemSumiu, $voltaram);
            if ($faltam !== []) {
                return $this->fato('sumico', (int) $linha->id, min($faltam), $linha->data_morte);
            }
        }

        return null;
    }

    /** A volta ao rebanho: só para a saída (a saída com dia antes da volta é recusada). */
    private function volta(array $fazendas, array $ids, string $desde): ?array
    {
        $linha = DB::table('voltas_ao_rebanho')->whereIn('fazenda_id', $fazendas)->whereIn('animal_id', $ids)->where('dia', '>=', $desde)
            ->orderBy('dia')->orderBy('id')->first(['id', 'animal_id', 'dia']);

        return $linha === null ? null : $this->fato('volta', (int) $linha->id, (int) $linha->animal_id, $linha->dia);
    }

    private function cio(array $fazendas, array $ids, string $desde): ?array
    {
        $linhas = DB::table('marcacoes_cio')->whereIn('fazenda_id', $fazendas)->where('data_marcacao', '>=', $desde)
            ->where($this->semDesfeito('marcacoes_cio', 'marcacao_cio'))
            ->where(fn ($q) => $q->whereIn('vaca_id', $ids)->orWhereIn('rufiao_id', $ids))
            ->orderBy('data_marcacao')->orderBy('id')->get(['id', 'vaca_id', 'rufiao_id', 'data_marcacao']);
        $linha = $linhas->first();

        return $linha === null ? null : $this->fato('marcacao_cio', (int) $linha->id, in_array((int) $linha->vaca_id, $ids, true) ? (int) $linha->vaca_id : (int) $linha->rufiao_id, $linha->data_marcacao);
    }

    /** A tabela com uma coluna de animal (`animal_id`, `vaca_id`). */
    private function deUmAnimal(string $tipo, string $tabela, string $coluna, string $data, array $fazendas, array $ids, string $desde, ?callable $filtro = null): ?array
    {
        $consulta = DB::table($tabela)->whereIn('fazenda_id', $fazendas)->whereIn($coluna, $ids)->where($data, '>=', $desde);
        if ($filtro !== null) {
            $filtro($consulta);
        }
        $linha = $consulta
            ->orderBy($data)->orderBy('id')->first(['id', $coluna.' as animal', $data.' as dia']);

        return $linha === null ? null : $this->fato($tipo, (int) $linha->id, (int) $linha->animal, $linha->dia);
    }

    /** A tabela com a lista `animal_ids` (JSON): o animal citado é o de menor id entre os que o fato tem. */
    private function deVarios(string $tipo, string $tabela, string $data, array $fazendas, array $ids, string $desde, ?callable $filtro = null): ?array
    {
        $consulta = DB::table($tabela)->whereIn('fazenda_id', $fazendas)->where($data, '>=', $desde);
        if ($filtro !== null) {
            $filtro($consulta);
        }

        return $this->primeiroComAnimal($tipo, $consulta->orderBy($data)->orderBy('id')->get(['id', 'animal_ids', $data.' as dia']), $ids, fn ($l) => substr((string) $l->dia, 0, 10), $desde);
    }

    /** Mudança de categoria e de finalidade: o dia da coluna `data` (pacote 2) ou, até lá, o do `created_at` na fazenda (LC6). */
    private function reclassificacao(string $tipo, string $tabela, array $fazendas, array $ids, string $desde): ?array
    {
        if (Schema::hasColumn($tabela, 'data')) {
            return $this->deVarios($tipo, $tabela, 'data', $fazendas, $ids, $desde, function ($q) use ($tipo, $tabela) {
                $q->whereNotExists(fn ($d) => $d->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', "{$tabela}.id")->where('desfazeres.tipo', $tipo));
                if ($this->exceto !== null && $this->exceto['tipo'] === $tipo) {
                    $q->where("{$tabela}.id", '!=', $this->exceto['id']);
                }
            });
        }

        // O instante em UTC: o dia da fazenda pode ser o anterior ao do UTC, por isso a folga de um dia.
        $limite = Carbon::createFromFormat('!Y-m-d', $desde, 'UTC')->subDay()->format('Y-m-d').' 00:00:00';
        $linhas = DB::table($tabela)->whereIn('fazenda_id', $fazendas)->where('created_at', '>=', $limite)->orderBy('created_at')->orderBy('id')
            ->get(['id', 'fazenda_id', 'animal_ids', 'created_at as dia']);

        return $this->primeiroComAnimal($tipo, $linhas, $ids, fn ($l) => $this->horario((int) $l->fazenda_id)->diaDe($l->dia), $desde);
    }

    /**
     * A GTA emitida segura pelo dia da emissão; a concluída, pelo dia da venda que ela fez (a conclusão pode cair dias depois da
     * emissão, e é nela que a GTA passa a valer para o fato). Como a venda da GTA não segura sozinha (LSV7), é esta linha que segura.
     */
    private function gta(array $fazendas, array $ids, string $desde): ?array
    {
        $dia = 'case when gtas.status = \'concluida\' and vendas.data_venda is not null then vendas.data_venda else gtas.data_emissao end';
        $linhas = DB::table('gtas')->leftJoin('vendas', 'vendas.id', '=', 'gtas.venda_id')
            ->whereIn('gtas.fazenda_id', $fazendas)->whereIn('gtas.status', ['emitida', 'concluida'])
            ->whereRaw("{$dia} >= ?", [$desde])
            ->orderByRaw($dia)->orderBy('gtas.id')
            ->get(['gtas.id as id', 'gtas.animal_ids as animal_ids', DB::raw("{$dia} as dia")]);

        return $this->primeiroComAnimal('gta', $linhas, $ids, fn ($l) => substr((string) $l->dia, 0, 10), $desde);
    }

    private function venda(array $fazendas, array $ids, string $desde): ?array
    {
        $linhas = DB::table('venda_animal')->join('vendas', 'vendas.id', '=', 'venda_animal.venda_id')
            ->whereIn('vendas.fazenda_id', $fazendas)->whereIn('venda_animal.animal_id', $ids)->where('vendas.data_venda', '>=', $desde)
            ->whereNotIn('vendas.id', fn ($q) => $q->select('venda_original_id')->from('vendas')->whereNotNull('venda_original_id'))
            ->whereNotExists(fn ($d) => $d->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', 'vendas.id')->where('desfazeres.tipo', 'venda'))
            ->orderBy('vendas.data_venda')->orderBy('vendas.id')->orderBy('venda_animal.animal_id')
            ->get(['vendas.id as id', 'venda_animal.animal_id as animal', 'vendas.data_venda as dia']);

        // LSV7: a venda cuja raiz é de uma GTA não segura sozinha: a GTA concluída já segura o mesmo animal, com a frase certa
        // ("Desfaça a conclusão da GTA antes."), e no empate de dia a venda viria primeiro e diria "Anule a venda antes.".
        foreach ($linhas as $linha) {
            if (! $this->raizEDeGta((int) $linha->id)) {
                return $this->fato('venda', (int) $linha->id, (int) $linha->animal, $linha->dia);
            }
        }

        return null;
    }

    /** A raiz da cadeia de versões da venda nasceu da conclusão de uma GTA (a chave dela é `{chave da GTA}:venda` ou `:venda-2`). */
    private function raizEDeGta(int $vendaId): bool
    {
        $raiz = DB::table('vendas')->where('id', $vendaId)->first(['id', 'fazenda_id', 'venda_original_id', 'chave_idempotencia']);
        while ($raiz !== null && $raiz->venda_original_id !== null) {
            $raiz = DB::table('vendas')->where('id', $raiz->venda_original_id)->first(['id', 'fazenda_id', 'venda_original_id', 'chave_idempotencia']);
        }
        if ($raiz === null || preg_match('/^(.+):venda(?:-2)?$/s', (string) $raiz->chave_idempotencia, $achado) !== 1) {
            return false;
        }

        return DB::table('gtas')->where('fazenda_id', $raiz->fazenda_id)->where('chave_idempotencia', $achado[1])->exists();
    }

    /** Pelo animal de ORIGEM, no dia da transferência (`data`, DE8), a não desfeita. */
    private function transferencia(array $ids, string $desde): ?array
    {
        $linha = DB::table('transferencia_animal')->join('transferencias_fazenda', 'transferencias_fazenda.id', '=', 'transferencia_animal.transferencia_id')
            ->whereIn('transferencia_animal.animal_origem_id', $ids)->where('transferencias_fazenda.data', '>=', $desde)
            ->whereNotExists(fn ($d) => $d->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', 'transferencias_fazenda.id')->where('desfazeres.tipo', 'transferencia'))
            ->orderBy('transferencias_fazenda.data')->orderBy('transferencias_fazenda.id')->orderBy('transferencia_animal.animal_origem_id')
            ->first(['transferencias_fazenda.id as id', 'transferencia_animal.animal_origem_id as animal', 'transferencias_fazenda.data as dia']);

        return $linha === null ? null : $this->fato('transferencia', (int) $linha->id, (int) $linha->animal, $linha->dia);
    }

    /** Pelo animal que SAIU na troca (`saem`), no dia dela, a não desfeita: quem saiu não se desfaz de onde veio (LC2.5). */
    private function troca(array $fazendas, array $ids, string $desde): ?array
    {
        $linhas = DB::table('trocas_animais')->whereIn('fazenda_id', $fazendas)->where('dia', '>=', $desde)
            ->whereNotExists(fn ($d) => $d->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', 'trocas_animais.id')->where('desfazeres.tipo', 'troca'))
            ->orderBy('dia')->orderBy('id')->get(['id', 'saem', 'dia']);

        foreach ($linhas as $linha) {
            $quemSaiu = array_map(fn ($s) => (int) ($s['animal_id'] ?? 0), json_decode((string) $linha->saem, true) ?: []);
            $comuns = array_intersect($quemSaiu, $ids);
            if ($comuns !== []) {
                return $this->fato('troca', (int) $linha->id, min($comuns), $linha->dia);
            }
        }

        return null;
    }

    /** O animal que pagou uma parcela, ou que a parcela entregou (o recebido): a parcela paga com `animal_id`. */
    private function animalEntregueEmPagamento(array $ids, string $desde): ?array
    {
        $linha = DB::table('formas_pagamento')->whereIn('animal_id', $ids)->whereNotNull('pago_em')->where('pago_em', '>=', $desde)
            ->orderBy('pago_em')->orderBy('id')->first(['id', 'animal_id', 'pago_em']);

        return $linha === null ? null : $this->fato('forma_pagamento', (int) $linha->id, (int) $linha->animal_id, $linha->pago_em);
    }

    // ---- apoio -----------------------------------------------------------------------------------

    /**
     * A pesagem cuja sessão não foi desfeita (LP6) e que não é de uma sessão do `exceto` (LP7: a chegada que o desfazer da compra leva
     * junto). A pesagem sem sessão (de antes da migração) conta sempre.
     */
    private function pesagemNaoDesfeita(): \Closure
    {
        return function ($q) {
            $q->whereNotExists(fn ($d) => $d->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', 'pesagens.sessao_pesagem_id')->where('desfazeres.tipo', 'sessao_pesagem'));
            if ($this->exceto !== null && $this->exceto['tipo'] === 'sessao_pesagem') {
                $q->where(fn ($w) => $w->whereNull('pesagens.sessao_pesagem_id')->orWhere('pesagens.sessao_pesagem_id', '!=', $this->exceto['id']));
            }
        };
    }

    /** O filtro do registro que não foi desfeito (DE21): a linha em `desfazeres` do tipo dele tira o registro de quem lê. */
    private function semDesfeito(string $tabela, string $tipo): \Closure
    {
        return fn ($q) => $q->whereNotExists(
            fn ($d) => $d->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', "{$tabela}.id")->where('desfazeres.tipo', $tipo)
        );
    }

    /**
     * Do que já vem ordenado por data, o primeiro registro cujo `animal_ids` tem algum dos animais, com o dia lido por `$dia`.
     *
     * @param  iterable<object>  $linhas
     */
    private function primeiroComAnimal(string $tipo, iterable $linhas, array $ids, callable $dia, string $desde): ?array
    {
        foreach ($linhas as $linha) {
            $comuns = array_intersect(array_map('intval', json_decode((string) $linha->animal_ids, true) ?: []), $ids);
            $data = $dia($linha);
            if ($comuns !== [] && $data >= $desde) {
                return ['tipo' => $tipo, 'id' => (int) $linha->id, 'animal_id' => min($comuns), 'data' => $data];
            }
        }

        return null;
    }

    private function fato(string $tipo, int $id, ?int $animal, mixed $data): array
    {
        return ['tipo' => $tipo, 'id' => $id, 'animal_id' => $animal, 'data' => substr((string) $data, 0, 10)];
    }

    private function horario(int $fazendaId): HojeDaFazenda
    {
        return $this->horarios[$fazendaId] ??= HojeDaFazenda::de($fazendaId);
    }
}
