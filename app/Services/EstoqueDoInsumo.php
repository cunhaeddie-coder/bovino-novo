<?php

namespace App\Services;

use App\Models\CompraInsumoDesfeita;
use App\Models\CompraInsumoItem;
use App\Models\ConsumoInsumo;
use App\Models\ConversaoInsumo;
use App\Models\Desfazer;
use App\Models\EventoSaude;
use App\Models\Insumo;
use App\Support\HojeDaFazenda;
use App\Support\Insumo\ConversoesDoInsumo;
use DomainException;

/**
 * DAc3 (acertos da etapa 2): leitura do estoque de um insumo, com as entradas
 * (compras), as saídas (usos) e o desfazer, do mais novo ao mais antigo. A
 * soma dos movimentos é sempre igual ao saldo.
 */
class EstoqueDoInsumo
{
    private const ORDEM_NO_DIA = ['conversao' => 4, 'uso' => 3, 'compra_desfeita' => 2, 'compra' => 1];

    /** @return array<string, mixed> */
    public function ler(int $usuarioId, int $fazendaId, int $insumoId): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        $insumo = Insumo::where('id', $insumoId)->where('fazenda_id', $fazendaId)->first();
        if (! $insumo) {
            throw new DomainException('Insumo não encontrado.');
        }

        $hoje = HojeDaFazenda::de($fazendaId);
        // LP26, LP30: o fator e a unidade de cada movimento vêm das conversões não desfeitas, lidas uma vez só.
        $conversoes = ConversoesDoInsumo::de($insumo->id);
        $movimentos = [];

        $itens = CompraInsumoItem::where('insumo_id', $insumo->id)
            ->with(['compraInsumo.fornecedor:id,nome', 'compraInsumo.desfeita'])
            ->get();
        foreach ($itens as $item) {
            $compra = $item->compraInsumo;
            $movimentos[] = [
                'data' => $compra->data_compra->format('Y-m-d'),
                'tipo' => 'compra',
                'quantidade' => $this->decimal((float) $item->quantidade),
                'unidade' => $conversoes->unidade('item', $item->id, $insumo->unidade),
                'compra_insumo_id' => $compra->id,
                'fornecedor' => $compra->fornecedor?->nome,
                'desfeita' => $compra->desfeita !== null,
                '_fator' => $conversoes->fator('item', $item->id),
                '_ordem' => [self::ORDEM_NO_DIA['compra'], $compra->id],
            ];
            if ($compra->desfeita) {
                /** @var CompraInsumoDesfeita $desfeita */
                $desfeita = $compra->desfeita;
                // O desfazer se mostra na unidade do lugar dele: o que veio na de antes e foi desfeito depois da conversão sai em unidade nova.
                $movimentos[] = [
                    'data' => $hoje->diaDe($desfeita->created_at),
                    'tipo' => 'compra_desfeita',
                    'quantidade' => $this->decimal(-(float) $item->quantidade * $conversoes->fatorDoItemAteADesfeita($item->id, $desfeita->id)),
                    'unidade' => $conversoes->unidade('desfeita', $desfeita->id, $insumo->unidade),
                    'compra_insumo_id' => $compra->id,
                    '_fator' => $conversoes->fator('desfeita', $desfeita->id),
                    '_ordem' => [self::ORDEM_NO_DIA['compra_desfeita'], $desfeita->id],
                ];
            }
        }

        // LC23 (DE12): o uso da Saúde desfeito (a linha `consumo_insumo` em `desfazeres`) já voltou ao estoque e sai da lista.
        // LP29: o uso direto desfeito fica, marcado `desfeito: {em, por}`, e não conta na soma (DC1).
        $consumos = ConsumoInsumo::where('insumo_id', $insumo->id)->get();
        $eventos = EventoSaude::whereIn('consumo_insumo_id', $consumos->pluck('id'))->get()->keyBy('consumo_insumo_id');
        $desfeitos = Desfazer::where('tipo', 'consumo_insumo')->whereIn('registro_id', $consumos->pluck('id'))
            ->with('usuario:id,nome')->get()->keyBy(fn (Desfazer $d) => (int) $d->registro_id);
        foreach ($consumos as $consumo) {
            $evento = $eventos->get($consumo->id);
            $desfeito = $desfeitos->get($consumo->id);
            if ($evento && $desfeito) {
                continue;
            }
            $movimentos[] = [
                'data' => $consumo->data_consumo->format('Y-m-d'),
                'tipo' => 'uso',
                'quantidade' => $this->decimal(-(float) $consumo->quantidade),
                'unidade' => $conversoes->unidade('consumo', $consumo->id, $insumo->unidade),
                'consumo_insumo_id' => $consumo->id,
                'evento_saude_id' => $evento?->id,
                'finalidade' => $consumo->finalidade,
                'desfeito' => $desfeito ? ['em' => $hoje->diaDe($desfeito->created_at), 'por' => $desfeito->usuario?->nome] : null,
                'descricao' => $evento?->descricao,
                'animais' => $evento ? count($evento->animal_ids ?? []) : null,
                '_fator' => $desfeito ? 0.0 : $conversoes->fator('consumo', $consumo->id),
                '_ordem' => [self::ORDEM_NO_DIA['uso'], $consumo->id],
            ];
        }

        // LP30, LP38: a conversão é um movimento (`antes` e `depois`); a desfeita fica na lista, marcada, e nenhuma soma.
        $mudancas = ConversaoInsumo::where('insumo_id', $insumo->id)->get();
        $desfeitasMudancas = Desfazer::where('tipo', 'conversao_insumo')->whereIn('registro_id', $mudancas->pluck('id'))
            ->with('usuario:id,nome')->get()->keyBy(fn (Desfazer $d) => (int) $d->registro_id);
        foreach ($mudancas as $mudanca) {
            $desfeita = $desfeitasMudancas->get($mudanca->id);
            $movimentos[] = [
                'data' => $hoje->diaDe($mudanca->created_at),
                'tipo' => 'conversao',
                'conversao_id' => $mudanca->id,
                'antes' => ['quantidade' => $this->decimal((float) $mudanca->quantidade_antes), 'unidade' => $mudanca->unidade_antes],
                // A última conversão não desfeita mostra a unidade de agora no `depois`: o Editar corrige o nome e o número fica (QP5).
                'depois' => ['quantidade' => $this->decimal((float) $mudanca->quantidade_depois), 'unidade' => $conversoes->ultimaId() === $mudanca->id ? $insumo->unidade : $mudanca->unidade_depois],
                'desfeito' => $desfeita ? ['em' => $hoje->diaDe($desfeita->created_at), 'por' => $desfeita->usuario?->nome] : null,
                '_fator' => 0.0,
                '_ordem' => [self::ORDEM_NO_DIA['conversao'], $mudanca->id],
            ];
        }

        usort($movimentos, fn (array $a, array $b) => [$b['data'], $b['_ordem']] <=> [$a['data'], $a['_ordem']]);

        // A soma sai na unidade de agora: cada movimento vezes o fator das conversões que vieram depois dele.
        $soma = 0.0;
        foreach ($movimentos as $i => $movimento) {
            $soma += (float) ($movimento['quantidade'] ?? 0) * $movimento['_fator'];
            unset($movimentos[$i]['_ordem'], $movimentos[$i]['_fator']);
        }

        return [
            'insumo' => [
                'id' => $insumo->id,
                'nome' => $insumo->nome,
                'unidade' => $insumo->unidade,
                'quantidade' => $insumo->quantidade,
                'valor_referencia' => $insumo->valor_referencia,
                'embalagem' => $insumo->embalagem,
                'embalagem_plural' => $insumo->embalagem_plural,
                'quantidade_por_embalagem' => $insumo->quantidade_por_embalagem,
                'preco_embalagem_referencia' => $insumo->preco_embalagem_referencia,
                'conversao_id' => $conversoes->ultimaId(),
            ],
            'movimentos' => array_values($movimentos),
            'soma_dos_movimentos' => $this->decimal($soma),
        ];
    }

    /**
     * O que a tela mostra depois de comprar: por insumo, quanto entrou e o saldo de agora.
     *
     * @param  iterable<int, CompraInsumoItem>  $itens
     * @return array<int, array<string, mixed>>
     */
    public function dosItensDaCompra(iterable $itens): array
    {
        $saida = [];
        foreach ($itens as $item) {
            $insumo = Insumo::findOrFail($item->insumo_id);
            $saida[] = [
                'insumo_id' => $insumo->id,
                'nome' => $insumo->nome,
                'unidade' => $insumo->unidade,
                // LP27: a compra de antes de uma conversão entra na unidade de agora.
                'entrou' => $this->decimal((float) $item->quantidade * ConversoesDoInsumo::de($insumo->id)->fator('item', $item->id)),
                'saldo' => $insumo->quantidade,
            ];
        }

        return $saida;
    }

    private function decimal(float $valor): string
    {
        $valor = round($valor, 2);

        return number_format($valor == 0.0 ? 0.0 : $valor, 2, '.', '');
    }
}
