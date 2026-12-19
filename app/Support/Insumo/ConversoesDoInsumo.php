<?php

namespace App\Support\Insumo;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * O fator de um movimento do estoque do insumo, num lugar só (LP26, LP27): o produto das conversões de unidade não desfeitas que
 * vieram depois dele. O movimento é "de antes" da conversão quando o id dele é até o limite que a conversão guardou
 * (`ultimo_item_compra_id`, `ultimo_consumo_id`, `ultima_compra_desfeita_id`, lidos sob a trava do insumo). Todo escritor de estoque
 * trava o insumo antes de gravar, então o id maior é o que veio depois.
 *
 * Lê sempre depois da trava do insumo (uma consulta só por insumo): quem chama monta com `de()` já sob a trava.
 */
final class ConversoesDoInsumo
{
    /** Onde cada tipo de movimento guarda o limite, na conversão. */
    private const LIMITE = [
        'item' => 'ultimo_item_compra_id',
        'consumo' => 'ultimo_consumo_id',
        'desfeita' => 'ultima_compra_desfeita_id',
    ];

    /** @param  Collection<int, object>  $conversoes  as não desfeitas do insumo, por id */
    private function __construct(private readonly Collection $conversoes) {}

    /** As conversões não desfeitas do insumo. */
    public static function de(int $insumoId): self
    {
        $linhas = DB::table('conversoes_insumo as c')
            ->leftJoin('desfazeres as d', fn ($j) => $j->on('d.registro_id', '=', 'c.id')->where('d.tipo', '=', 'conversao_insumo'))
            ->where('c.insumo_id', $insumoId)
            ->whereNull('d.id')
            ->orderBy('c.id')
            ->get(['c.*']);

        return new self($linhas);
    }

    /**
     * PDT-A2: as conversões de vários insumos numa consulta só (a lista), cada insumo com as suas. Quem não tem nenhuma vem com a coleção vazia.
     *
     * @param  array<int, int>  $insumoIds
     * @return array<int, self> insumo_id => conversões
     */
    public static function dos(array $insumoIds): array
    {
        $insumoIds = array_values(array_unique($insumoIds));
        $porInsumo = array_fill_keys($insumoIds, collect());
        if ($insumoIds === []) {
            return [];
        }

        $linhas = DB::table('conversoes_insumo as c')
            ->leftJoin('desfazeres as d', fn ($j) => $j->on('d.registro_id', '=', 'c.id')->where('d.tipo', '=', 'conversao_insumo'))
            ->whereIn('c.insumo_id', $insumoIds)
            ->whereNull('d.id')
            ->orderBy('c.id')
            ->get(['c.*']);
        foreach ($linhas->groupBy('insumo_id') as $insumoId => $doInsumo) {
            $porInsumo[$insumoId] = $doInsumo->values();
        }

        return array_map(fn (Collection $conversoes) => new self($conversoes), $porInsumo);
    }

    /** O que o item da compra vale na unidade de hoje do insumo: a quantidade vezes o fator, a mesma conta do desfazer da compra (LP27). */
    public function quantidadeHoje(int $itemId, float|string $quantidade): float
    {
        return round((float) $quantidade * $this->fator('item', $itemId), 2);
    }

    /** O produto dos fatores das conversões que vieram depois do movimento (1 se nenhuma). */
    public function fator(string $tipo, int $id): float
    {
        $fator = 1.0;
        foreach ($this->depois($tipo, $id) as $conversao) {
            $fator *= (float) $conversao->quantidade_por_embalagem;
        }

        return $fator;
    }

    /** A unidade em que o movimento se mostra: a de antes da primeira conversão que veio depois dele, ou a de agora. */
    public function unidade(string $tipo, int $id, ?string $unidadeDeAgora): ?string
    {
        $primeira = $this->depois($tipo, $id)->first();

        return $primeira === null ? $unidadeDeAgora : $primeira->unidade_antes;
    }

    /** O fator entre o item da compra e a desfeita dela: as conversões que vieram depois do item e antes do desfazer. */
    public function fatorDoItemAteADesfeita(int $itemId, int $desfeitaId): float
    {
        $fator = 1.0;
        foreach ($this->depois('item', $itemId) as $conversao) {
            $limite = $conversao->{self::LIMITE['desfeita']};
            if ($limite === null || $desfeitaId > (int) $limite) {
                $fator *= (float) $conversao->quantidade_por_embalagem;
            }
        }

        return $fator;
    }

    /** O id da última conversão não desfeita, que ainda se desfaz (a de maior id). */
    public function ultimaId(): ?int
    {
        $ultima = $this->conversoes->last();

        return $ultima === null ? null : (int) $ultima->id;
    }

    /** @return Collection<int, object> */
    private function depois(string $tipo, int $id): Collection
    {
        $coluna = self::LIMITE[$tipo];

        return $this->conversoes->filter(fn (object $c) => $c->{$coluna} !== null && $id <= (int) $c->{$coluna})->values();
    }
}
