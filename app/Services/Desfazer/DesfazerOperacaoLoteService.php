<?php

namespace App\Services\Desfazer;

use App\Models\Desfazer;
use App\Models\Lote;
use App\Models\LoteHistorico;
use App\Models\LoteOperacao;
use App\Services\Acesso;
use App\Services\LoteService;
use App\Services\Travas;
use App\Support\HojeDaFazenda;
use App\Support\RotuloDoAnimal;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * E4-A4.05 (LP16, LP17, LP18): desfazer o dividir ou o juntar de lotes. Grava `desfazeres` (tipo `lote_operacao`), uma linha de
 * histórico em cada lote (`divisao_desfeita` ou `juncao_desfeita`) e o evento `divisao_de_lote_desfeita` ou `juncao_de_lotes_desfeita`.
 *
 * Dividir: os animais da operação voltam à origem e o lote novo fica desfeito. Recusado se, depois da operação, um dos dois lotes foi
 * desfeito, ou um animal dela aparece noutra linha do histórico, ou há no lote novo um animal ativo que entrou depois (nessa ordem, o de
 * menor número). Quem entrou e já saiu do lote ou do rebanho não segura (21/12/2026); o que saiu do rebanho e ainda aponta para o lote novo
 * fica sem lote, como no "Desfazer o lote": nenhum animal aponta para lote desfeito.
 * Juntar: os animais voltam ao outro lote, que reabre (a única reabertura de lote desfeito, LP17). Recusado se um animal dela aparece
 * noutra linha do histórico depois.
 *
 * Ordem das travas (LP14): os dois lotes em ordem de id, os animais (os da operação e, na divisão, os do lote novo) juntos em ordem de id,
 * a fazenda no evento. Os do lote novo se leem antes da transação, só para saber quais são (nota D3), e se conferem depois das travas. A conferência do
 * histórico é em PHP, sob as travas, com as linhas da fazenda de id maior que a última da operação.
 */
class DesfazerOperacaoLoteService
{
    private const FRASES = [
        'dividir' => ['depois' => 'depois da divisão', 'tipo' => 'divisao_desfeita', 'evento' => 'divisao_de_lote_desfeita'],
        'juntar' => ['depois' => 'depois da junção', 'tipo' => 'juncao_desfeita', 'evento' => 'juncao_de_lotes_desfeita'],
    ];

    /** @return array{reenvio_detectado: bool, operacao: LoteOperacao} */
    public function desfazer(int $usuarioId, int $fazendaId, int $operacaoId, string $chave): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        $operacao = LoteOperacao::where('fazenda_id', $fazendaId)->where('id', $operacaoId)->first();
        if (! $operacao) {
            throw new DomainException('Operação de lote não encontrada nesta fazenda.');
        }

        if ($existente = $this->pelaChave($fazendaId, $chave, $operacao)) {
            return ['reenvio_detectado' => true, 'operacao' => $operacao];
        }

        // DAr13: o horário da fazenda é lido antes da transação.
        $hoje = HojeDaFazenda::de($fazendaId);
        $animalIds = collect($operacao->animal_ids)->map(fn ($id) => (int) $id)->sort()->values()->all();
        $dividir = $operacao->tipo === 'dividir';
        $doLoteNovo = $dividir ? $this->idsNoLote((int) $operacao->lote_destino_id) : [];

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $operacao, $chave, $hoje, $animalIds, $dividir, $doLoteNovo) {
                $travas = app(Travas::class);
                $lotes = $travas->lotes([$operacao->lote_origem_id, $operacao->lote_destino_id]);
                $linhas = $travas->animais(array_merge($animalIds, $doLoteNovo))->keyBy('id');

                // Releitura comum depois das últimas travas (DA10).
                if ($this->pelaChave($fazendaId, $chave, $operacao)) {
                    return ['reenvio_detectado' => true, 'operacao' => $operacao];
                }
                if ($jaDesfeita = Desfazer::where('tipo', 'lote_operacao')->where('registro_id', $operacao->id)->first()) {
                    throw new DomainException('Esta operação já foi desfeita em '.$this->data($hoje->diaDe($jaDesfeita->created_at)).'.');
                }

                // Quem está no lote novo sem ser da operação. O `lote_id` só muda sob a trava do lote, que já é nossa.
                $outros = $dividir ? array_values(array_diff($this->idsNoLote((int) $operacao->lote_destino_id), $animalIds)) : [];
                $this->conferir($operacao, $lotes->get($operacao->lote_origem_id), $lotes->get($operacao->lote_destino_id), $linhas, $animalIds, $outros, $hoje);

                $frases = self::FRASES[$operacao->tipo];
                $destino = $lotes->get($operacao->lote_destino_id);
                // Dividir: os animais voltam à origem e o lote novo se desfaz. Juntar: voltam ao outro lote, que reabre.
                DB::table('animais')->whereIn('id', $animalIds)->update(['lote_id' => $dividir ? $operacao->lote_origem_id : $operacao->lote_destino_id]);
                // Os outros que passaram na conferência já saíram do rebanho: ficam sem lote.
                if ($outros !== []) {
                    DB::table('animais')->whereIn('id', $outros)->update(['lote_id' => null]);
                }
                $destino->update(['desfeito_em' => $dividir ? now() : null]);

                $desfazer = Desfazer::create([
                    'fazenda_id' => $fazendaId,
                    'tipo' => 'lote_operacao',
                    'registro_id' => $operacao->id,
                    'ocorrencia' => 1,
                    'usuario_id' => $usuarioId,
                    'detalhe' => ['animal_ids' => $animalIds] + ($outros === [] ? [] : ['ficaram_sem_lote' => $outros]),
                    'chave_idempotencia' => $chave,
                ]);

                app(LoteService::class)->gravarDaOperacao(
                    $usuarioId, $fazendaId, $operacao, [$frases['tipo'], $frases['tipo']], $frases['evento'],
                    "lote-operacao-{$operacao->id}:desfeita", $animalIds, ['desfazer_id' => $desfazer->id],
                );

                return ['reenvio_detectado' => false, 'operacao' => $operacao];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && $this->pelaChave($fazendaId, $chave, $operacao)) {
                return ['reenvio_detectado' => true, 'operacao' => $operacao];
            }
            throw $e;
        }
    }

    /**
     * As recusas, sob as travas. A frase segue a ordem: um dos dois lotes desfeito, o animal da operação que mudou de lote, o animal
     * que entrou no lote novo; em cada uma, o de menor número.
     *
     * @param  Collection<int, object>  $linhas  os animais da operação, travados
     * @param  int[]  $animalIds
     * @param  int[]  $outros  quem está no lote novo sem ser da operação (só na divisão)
     */
    private function conferir(LoteOperacao $operacao, ?Lote $origem, ?Lote $destino, $linhas, array $animalIds, array $outros, HojeDaFazenda $hoje): void
    {
        $dividir = $operacao->tipo === 'dividir';
        $depois = self::FRASES[$operacao->tipo]['depois'];
        $recusa = fn (string $texto) => new DomainException("Não dá para desfazer: {$texto}");
        $fim = ' Para voltar os animais, use Colocar e Tirar.';

        if ($dividir) {
            foreach ([$origem, $destino] as $lote) {
                if ($lote->desfeito_em !== null) {
                    throw $recusa("o lote {$lote->nome} foi desfeito em ".$this->data($hoje->diaDe($lote->desfeito_em)).'.');
                }
            }
        }

        // As linhas do histórico da fazenda depois da última da operação (LP16).
        $ultima = (int) LoteHistorico::where('lote_operacao_id', $operacao->id)->max('id');
        $depoisDela = LoteHistorico::where('fazenda_id', $operacao->fazenda_id)->where('id', '>', $ultima)->orderBy('id')->get();

        // (a) um animal da operação aparece noutra linha, em qualquer lote.
        $mudou = [];
        foreach ($depoisDela as $linha) {
            foreach (array_intersect($animalIds, array_map('intval', $linha->animal_ids ?? [])) as $animal) {
                $mudou[$animal] ??= $linha->created_at;
            }
        }
        if ($mudou !== []) {
            $animal = min(array_keys($mudou));
            $dados = $linhas->get($animal);
            throw $recusa(RotuloDoAnimal::de($dados?->sexo, $dados?->categoria, $animal).' mudou de lote em '.$this->data($hoje->diaDe($mudou[$animal])).", {$depois}.".$fim);
        }

        // Um animal que já não está onde a operação o deixou (mudança que não passou pelo histórico do lote).
        $ondeEstao = $dividir ? $operacao->lote_destino_id : $operacao->lote_origem_id;
        foreach ($animalIds as $animal) {
            $dados = $linhas->get($animal);
            if ($dados !== null && (int) $dados->lote_id !== (int) $ondeEstao) {
                throw $recusa(RotuloDoAnimal::de($dados->sexo, $dados->categoria, $animal)." mudou de lote, {$depois}.".$fim);
            }
        }

        // (b) só na divisão: há no lote novo um animal ativo que entrou depois. O que chegou entre a leitura de antes e a trava do lote
        // não está nas linhas travadas e também segura.
        $presentes = array_values(array_filter($outros, fn (int $id) => ($linhas->get($id)->status ?? 'ativo') === 'ativo'));
        if ($presentes !== []) {
            $animal = min($presentes);
            $entrouEm = null;
            foreach ($depoisDela->where('lote_id', $operacao->lote_destino_id) as $linha) {
                // A última linha dele no lote é a entrada que vale: quem saiu e voltou conta da volta.
                if (in_array($animal, array_map('intval', $linha->animal_ids ?? []), true)) {
                    $entrouEm = $linha->created_at;
                }
            }
            $dados = $linhas->get($animal) ?? DB::table('animais')->where('id', $animal)->first();
            $em = $entrouEm === null ? '' : ' em '.$this->data($hoje->diaDe($entrouEm));
            throw $recusa(RotuloDoAnimal::de($dados?->sexo, $dados?->categoria, $animal)." entrou no lote {$destino->nome}{$em}, {$depois}.".$fim);
        }
    }

    /** Leitura comum, sem trava. @return int[] */
    private function idsNoLote(int $loteId): array
    {
        return DB::table('animais')->where('lote_id', $loteId)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function pelaChave(int $fazendaId, string $chave, LoteOperacao $operacao): ?Desfazer
    {
        $existente = Desfazer::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente && ($existente->tipo !== 'lote_operacao' || (int) $existente->registro_id !== (int) $operacao->id)) {
            throw new DomainException('A chave de reenvio já pertence a outro desfazer: nenhum efeito aplicado.');
        }

        return $existente;
    }

    private function data(string $dia): string
    {
        return Carbon::createFromFormat('!Y-m-d', $dia)->format('d/m/Y');
    }
}
