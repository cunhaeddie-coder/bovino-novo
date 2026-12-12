<?php

namespace App\Support\Rebanho;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * O protocolo reprodutivo interrompido pela saída do animal (FD1, DE7, LC20, LC27).
 *
 * `fecharProtocolos`: toda saída (venda, conclusão de separação e de GTA, morte, sumiço,
 * transferência, troca, pagamento com animal) o chama na mesma transação. As etapas abertas dos
 * protocolos dos animais que saem ficam "não feitas" (`nao_feita_em`, `saida_tipo`, `saida_id`) e
 * o protocolo ganha `interrompido_em`. O protocolo com mais de um animal só fecha quando nenhum
 * animal dele continua no rebanho (LC27): a saída que tira o último é a que fica gravada.
 * O protocolo já concluído, e a etapa já feita, não mudam (INV-026).
 *
 * `reabrirProtocolos`: todo desfazer de saída o chama. Reabre só as etapas fechadas por aquela
 * saída (`saida_tipo`, `saida_id`), e tira o `interrompido_em` do protocolo que ficou sem etapa
 * fechada. O `animalIds` opcional limita a reabertura aos protocolos desses animais (a correção
 * da venda que devolve só alguns). O tipo `venda` usa o id da RAIZ da cadeia (LC20).
 *
 * Só escreve com `DB::table`: a etapa cumprida é terminal pela guarda do modelo, e aqui nunca se
 * mexe numa cumprida. Não trava nada: o chamador já tem as linhas dos animais travadas (DE6).
 */
final class SaidaDoRebanho
{
    /** @param array<int, int> $animalIds os animais que saem */
    public static function fecharProtocolos(array $animalIds, string $dia, string $tipo, int $id): void
    {
        $animalIds = array_values(array_unique(array_map('intval', $animalIds)));
        if ($animalIds === []) {
            return;
        }

        foreach (self::protocolosDos($animalIds, apenasAbertos: true) as $protocolo) {
            $dele = array_map('intval', json_decode((string) $protocolo->animal_ids, true) ?: []);
            $ficam = array_diff($dele, $animalIds);
            if ($ficam !== [] && DB::table('animais')->whereIn('id', $ficam)->where('status', 'ativo')->exists()) {
                continue;
            }

            $fechadas = DB::table('etapas_protocolo')
                ->where('protocolo_reprodutivo_id', $protocolo->id)
                ->whereNull('data_realizada')->whereNull('nao_feita_em')
                ->update(['nao_feita_em' => $dia, 'saida_tipo' => $tipo, 'saida_id' => $id, 'updated_at' => now()]);

            if ($fechadas > 0) {
                DB::table('protocolos_reprodutivos')->where('id', $protocolo->id)->update(['interrompido_em' => $dia, 'updated_at' => now()]);
            }
        }
    }

    /** @param array<int, int>|null $animalIds só os protocolos que têm algum destes animais */
    public static function reabrirProtocolos(string $tipo, int $id, ?array $animalIds = null): void
    {
        $etapas = DB::table('etapas_protocolo')->where('saida_tipo', $tipo)->where('saida_id', $id)->get(['id', 'protocolo_reprodutivo_id']);
        if ($etapas->isEmpty()) {
            return;
        }

        $protocolos = $etapas->pluck('protocolo_reprodutivo_id')->unique()->all();
        if ($animalIds !== null) {
            $animalIds = array_values(array_unique(array_map('intval', $animalIds)));
            $protocolos = self::protocolosDos($animalIds, apenasAbertos: false, entre: $protocolos)->pluck('id')->map(fn ($p) => (int) $p)->all();
        }
        if ($protocolos === []) {
            return;
        }

        DB::table('etapas_protocolo')->where('saida_tipo', $tipo)->where('saida_id', $id)->whereIn('protocolo_reprodutivo_id', $protocolos)
            ->update(['nao_feita_em' => null, 'saida_tipo' => null, 'saida_id' => null, 'updated_at' => now()]);

        foreach ($protocolos as $protocolo) {
            $aindaFechada = DB::table('etapas_protocolo')->where('protocolo_reprodutivo_id', $protocolo)->whereNotNull('nao_feita_em')->exists();
            if (! $aindaFechada) {
                DB::table('protocolos_reprodutivos')->where('id', $protocolo)->update(['interrompido_em' => null, 'updated_at' => now()]);
            }
        }
    }

    /**
     * Os protocolos que têm algum dos animais (`animal_ids` é JSON; a comparação sai em PHP, só nas
     * linhas da fazenda dos animais).
     *
     * @param  array<int, int>  $animalIds
     * @param  array<int, int>|null  $entre  só estes protocolos
     * @return Collection<int, object>
     */
    private static function protocolosDos(array $animalIds, bool $apenasAbertos, ?array $entre = null)
    {
        $fazendas = DB::table('animais')->whereIn('id', $animalIds)->distinct()->pluck('fazenda_id')->all();
        if ($fazendas === []) {
            return collect();
        }

        $consulta = DB::table('protocolos_reprodutivos')->whereIn('fazenda_id', $fazendas)->orderBy('id');
        if ($apenasAbertos) {
            $consulta->where('status', '!=', 'concluido');
        }
        if ($entre !== null) {
            $consulta->whereIn('id', $entre);
        }

        return $consulta->get(['id', 'animal_ids'])->filter(
            fn ($p) => array_intersect(array_map('intval', json_decode((string) $p->animal_ids, true) ?: []), $animalIds) !== []
        )->values();
    }
}
