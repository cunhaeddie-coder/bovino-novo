<?php

namespace App\Services;

use App\Models\CompraInsumoDesfeita;
use App\Models\CompraInsumoItem;
use App\Models\ConsumoInsumo;
use App\Models\EventoSaude;
use App\Models\Insumo;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * DAc3 (acertos da etapa 2): leitura do estoque de um insumo, com as entradas
 * (compras), as saídas (usos) e o desfazer, do mais novo ao mais antigo. A
 * soma dos movimentos é sempre igual ao saldo.
 */
class EstoqueDoInsumo
{
    private const ORDEM_NO_DIA = ['uso' => 3, 'compra_desfeita' => 2, 'compra' => 1];

    /** @return array<string, mixed> */
    public function ler(int $usuarioId, int $fazendaId, int $insumoId): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        $insumo = Insumo::where('id', $insumoId)->where('fazenda_id', $fazendaId)->first();
        if (! $insumo) {
            throw new DomainException('Insumo não encontrado.');
        }

        $hoje = HojeDaFazenda::de($fazendaId);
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
                'compra_insumo_id' => $compra->id,
                'fornecedor' => $compra->fornecedor?->nome,
                'desfeita' => $compra->desfeita !== null,
                '_ordem' => [self::ORDEM_NO_DIA['compra'], $compra->id],
            ];
            if ($compra->desfeita) {
                /** @var CompraInsumoDesfeita $desfeita */
                $desfeita = $compra->desfeita;
                $movimentos[] = [
                    'data' => $hoje->diaDe($desfeita->created_at),
                    'tipo' => 'compra_desfeita',
                    'quantidade' => $this->decimal(-(float) $item->quantidade),
                    'compra_insumo_id' => $compra->id,
                    '_ordem' => [self::ORDEM_NO_DIA['compra_desfeita'], $desfeita->id],
                ];
            }
        }

        // LC23 (DE12): o uso desfeito (a linha `consumo_insumo` em `desfazeres`) já voltou ao estoque e sai da lista.
        $consumos = ConsumoInsumo::where('insumo_id', $insumo->id)
            ->whereNotIn('id', DB::table('desfazeres')->where('tipo', 'consumo_insumo')->select('registro_id'))->get();
        $eventos = EventoSaude::whereIn('consumo_insumo_id', $consumos->pluck('id'))->get()->keyBy('consumo_insumo_id');
        foreach ($consumos as $consumo) {
            $evento = $eventos->get($consumo->id);
            $movimentos[] = [
                'data' => $consumo->data_consumo->format('Y-m-d'),
                'tipo' => 'uso',
                'quantidade' => $this->decimal(-(float) $consumo->quantidade),
                'evento_saude_id' => $evento?->id,
                'descricao' => $evento?->descricao,
                'animais' => $evento ? count($evento->animal_ids ?? []) : null,
                '_ordem' => [self::ORDEM_NO_DIA['uso'], $consumo->id],
            ];
        }

        usort($movimentos, fn (array $a, array $b) => [$b['data'], $b['_ordem']] <=> [$a['data'], $a['_ordem']]);

        $soma = 0.0;
        foreach ($movimentos as $i => $movimento) {
            $soma += (float) $movimento['quantidade'];
            unset($movimentos[$i]['_ordem']);
        }

        return [
            'insumo' => [
                'id' => $insumo->id,
                'nome' => $insumo->nome,
                'unidade' => $insumo->unidade,
                'quantidade' => $insumo->quantidade,
                'valor_referencia' => $insumo->valor_referencia,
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
                'entrou' => $this->decimal((float) $item->quantidade),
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
