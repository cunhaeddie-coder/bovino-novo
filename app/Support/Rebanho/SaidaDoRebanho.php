<?php

namespace App\Support\Rebanho;

use App\Support\RotuloDoAnimal;
use Illuminate\Support\Carbon;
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
 * O protocolo já concluído, e a etapa já feita, não mudam (INV-026). A etapa fechada ainda se marca como feita, com a data até
 * o dia da saída (QL4, `cumprirEtapa`): aí ela perde os campos de "não feita", e o desfazer da saída não toca nela.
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
        $desfeitos = DB::table('desfazeres')->where('tipo', 'protocolo_reprodutivo')->whereIn('registro_id', $protocolos)->pluck('registro_id')->map(fn ($p) => (int) $p)->all();
        $protocolos = array_values(array_filter($protocolos, fn ($p) => ! in_array((int) $p, $desfeitos, true)));
        if ($protocolos !== [] && $animalIds !== null) {
            $animalIds = array_values(array_unique(array_map('intval', $animalIds)));
            $protocolos = self::protocolosDos($animalIds, apenasAbertos: false, entre: $protocolos)->pluck('id')->map(fn ($p) => (int) $p)->all();
        }
        if ($protocolos === []) {
            return;
        }

        DB::table('etapas_protocolo')->where('saida_tipo', $tipo)->where('saida_id', $id)->whereIn('protocolo_reprodutivo_id', $protocolos)
            ->update(['nao_feita_em' => null, 'saida_tipo' => null, 'saida_id' => null, 'updated_at' => now()]);

        foreach ($protocolos as $protocolo) {
            // Leitura com trava, que no MySQL lê o valor de agora: o chamador já fez leituras comuns antes de esperar a trava
            // dos animais, e a foto dele pode ser de antes de o `cumprirEtapa` marcar uma etapa fechada (QL4). Uma etapa por
            // vez, pela chave: trava só a linha, sem segurar o intervalo do índice. As etapas nascem com o protocolo.
            $aindaFechada = DB::table('etapas_protocolo')->where('protocolo_reprodutivo_id', $protocolo)->orderBy('id')->pluck('id')
                ->contains(fn ($etapa) => DB::table('etapas_protocolo')->where('id', $etapa)->lockForUpdate()->value('nao_feita_em') !== null);
            if (! $aindaFechada) {
                DB::table('protocolos_reprodutivos')->where('id', $protocolo)->update(['interrompido_em' => null, 'updated_at' => now()]);
            }
        }
    }

    /**
     * O dia da saída que fechou a etapa, "AAAA-MM-DD", ou null. `nao_feita_em` é coluna DATE, o dia da fazenda já pronto, e não
     * um instante em UTC como os outros `*_em`: passar por `HojeDaFazenda::diaDe()` devolveria o dia anterior.
     */
    public static function diaDaSaida(object $etapa): ?string
    {
        return $etapa->nao_feita_em === null ? null : Carbon::parse((string) $etapa->nao_feita_em)->toDateString();
    }

    /**
     * A frase da etapa fechada pela saída (LC26): "não feita: a vaca nº 17 saiu do rebanho em 05/12/2026". O animal é o do
     * protocolo que saiu por aquela saída (LC27: a que tirou o último); com mais de um, o de menor id. `$comPrefixo` falso
     * devolve só "a vaca nº 17 saiu do rebanho em 05/12/2026", para a recusa de cumprir a etapa com data depois desse dia.
     *
     * @param  object  $etapa  a linha da etapa (`nao_feita_em`, `saida_tipo`, `saida_id`)
     * @param  array<int, int>  $animalIdsDoProtocolo
     */
    public static function fraseDaEtapa(object $etapa, array $animalIdsDoProtocolo, bool $comPrefixo = true): ?string
    {
        if ($etapa->nao_feita_em === null) {
            return null;
        }

        $quemSaiu = match ($etapa->saida_tipo) {
            'venda' => json_decode((string) DB::table('vendas')->where('id', $etapa->saida_id)->value('animal_ids'), true),
            'morte', 'sumico' => json_decode((string) DB::table('mortes')->where('id', $etapa->saida_id)->value('animal_ids'), true),
            'transferencia' => DB::table('transferencia_animal')->where('transferencia_id', $etapa->saida_id)->pluck('animal_origem_id')->all(),
            'troca' => array_map(fn ($s) => (int) ($s['animal_id'] ?? 0), json_decode((string) DB::table('trocas_animais')->where('id', $etapa->saida_id)->value('saem'), true) ?: []),
            default => [],
        };
        $candidatos = array_values(array_intersect(array_map('intval', $animalIdsDoProtocolo), array_map('intval', $quemSaiu ?: [])));
        sort($candidatos);
        $animalId = $candidatos[0] ?? (min($animalIdsDoProtocolo) ?: 0);
        $animal = DB::table('animais')->where('id', $animalId)->first(['id', 'sexo', 'categoria']);

        $rotulo = RotuloDoAnimal::de($animal->sexo ?? null, $animal->categoria ?? null, $animalId);
        $dia = Carbon::createFromFormat('!Y-m-d', self::diaDaSaida($etapa))->format('d/m/Y');

        return ($comPrefixo ? 'não feita: ' : '')."{$rotulo} saiu do rebanho em {$dia}";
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

        // DE21: o protocolo desfeito não fecha nem reabre etapa na saída.
        $consulta = DB::table('protocolos_reprodutivos')->whereIn('fazenda_id', $fazendas)->orderBy('id')
            ->whereNotExists(fn ($d) => $d->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', 'protocolos_reprodutivos.id')->where('desfazeres.tipo', 'protocolo_reprodutivo'));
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
