<?php

namespace App\Support\Rebanho;

use App\Support\RotuloDoAnimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A frase da recusa de um desfazer por fato (DE5, LC6, nota "Frases" da rodada 1): "Não dá para desfazer:
 * o garrote nº 59 foi pesado em 05/12/2026. Desfaça a pesagem antes." Recebe o `fato` do `FatoQueSegura`
 * (`tipo`, `id`, `animal_id`, `data`) e escreve a frase pronta, com o `RotuloDoAnimal`. Só lê. Os fatos dos
 * pacotes seguintes entram aqui junto com o `FatoQueSegura`.
 */
final class FraseDoFato
{
    /**
     * QD1 = A (recomendada, DE21): o desfazer do exame se chama "exame", e a frase aprovada "Desfaça a confirmação antes." passou a
     * "Desfaça o exame antes.". Se o produtor escolher a B, é só trocar aqui por 'a confirmação' (e o artigo da frase vem junto).
     */
    public const DESFACA_O_EXAME = 'Desfaça o exame antes.';

    /**
     * @param  array{tipo: string, id: int, animal_id: ?int, data: string}  $fato
     * @param  string  $negocio  o negócio que se desfaz, para a frase da parcela ("da compra")
     */
    public static function de(array $fato, string $negocio = 'compra'): string
    {
        return 'Não dá para desfazer: '.self::corpo($fato, $negocio);
    }

    /**
     * A frase da SAÍDA recusada por um fato com data depois do dia dela (E4-A1.10b, nota "Lacunas da E4-A1.10"): "A vaca nº 17
     * foi pesada em 05/12/2026. A data não pode ser antes disso." O verbo é o do fato; só os tipos de `FatoQueSegura::DA_SAIDA`.
     *
     * @param  array{tipo: string, id: int, animal_id: ?int, data: string}  $fato
     */
    public static function daSaida(array $fato): string
    {
        $dia = Carbon::createFromFormat('!Y-m-d', $fato['data'])->format('d/m/Y');
        if ($fato['tipo'] === 'cria_transferida') {
            $frase = self::criaTransferida($fato, "chegou por outra transferência em {$dia}");

            return mb_strtoupper(mb_substr($frase, 0, 1)).mb_substr($frase, 1).'. A data não pode ser antes disso.';
        }
        $animal = DB::table('animais')->where('id', $fato['animal_id'])->first(['id', 'sexo', 'categoria']);
        $r = RotuloDoAnimal::de($animal->sexo, $animal->categoria, (int) $animal->id, true);
        $o = str_starts_with($r, 'A ') ? 'a' : 'o';

        $o_que = match ($fato['tipo']) {
            'evento_saude' => 'tomou '.DB::table('eventos_saude')->where('id', $fato['id'])->value('descricao')." em {$dia}",
            'pesagem' => "foi pesad{$o} em {$dia}",
            'marcacao_cio' => self::foiORufiao($fato) ? "foi o rufião de um cio em {$dia}" : "teve cio marcado em {$dia}",
            'confirmacao_prenhez' => "teve a prenhez conferida em {$dia}",
            'protocolo_reprodutivo' => "entrou num protocolo em {$dia}",
            'etapa_protocolo' => "teve uma etapa do protocolo feita em {$dia}",
            'producao_leiteira' => "teve leite lançado em {$dia}",
            'nascimento' => "teve um parto em {$dia}",
            'movimento_pastagem' => "foi movid{$o} em {$dia}",
            // A2.07 (INV-072): a desmama, a mudança de categoria e de finalidade e a volta ao rebanho limitam a data de uma saída.
            'desmama' => "foi desmamad{$o} em {$dia}",
            'reclassificacao_categoria' => "mudou de categoria em {$dia}",
            'reclassificacao_finalidade' => "mudou de finalidade em {$dia}",
            'volta' => "voltou ao rebanho em {$dia}",
        };

        return "{$r} {$o_que}. A data não pode ser antes disso.";
    }

    /**
     * A recusa do desfazer da transferência (desenho 8): o fato do animal no destino, com o nome da fazenda e sem o "Desfaça…":
     * "Não dá para desfazer: a novilha nº 61 foi pesada na Fazenda Santa Luzia em 05/12/2026."
     *
     * @param  array{tipo: string, id: int, animal_id: ?int, data: string}  $fato
     */
    public static function daTransferencia(array $fato, string $fazenda): string
    {
        $dia = Carbon::createFromFormat('!Y-m-d', $fato['data'])->format('d/m/Y');
        if ($fato['tipo'] === 'cria_transferida') {
            return 'Não dá para desfazer: '.self::criaTransferida($fato, "chegou à {$fazenda} em {$dia} por outra transferência").'. Desfaça essa transferência antes.';
        }

        $corpo = (string) preg_replace('/\. (Desfaça|Anule|Cancele|Registre) .*$/u', '', self::corpo($fato, 'transferência'));
        $corpo = (string) preg_replace('/ (em|desde) '.preg_quote($dia, '/').'/u', " na {$fazenda} $1 {$dia}", $corpo, 1);

        return "Não dá para desfazer: {$corpo}.";
    }

    /** @param  array{tipo: string, id: int, animal_id: ?int, data: string}  $fato */
    private static function corpo(array $fato, string $negocio): string
    {
        $dia = Carbon::createFromFormat('!Y-m-d', $fato['data'])->format('d/m/Y');

        if ($fato['tipo'] === 'forma_pagamento' && $fato['animal_id'] === null) {
            return 'a '.self::posicaoDaParcela($fato['id'])."ª parcela da {$negocio} foi paga em {$dia}. Desfaça o pagamento antes.";
        }

        $animal = $fato['animal_id'] === null ? null : DB::table('animais')->where('id', $fato['animal_id'])->first(['id', 'sexo', 'categoria']);
        $r = $animal === null ? 'o animal' : RotuloDoAnimal::de($animal->sexo, $animal->categoria, (int) $animal->id);
        $o = str_starts_with($r, 'a ') ? 'a' : 'o';

        if ($fato['tipo'] === 'cria_transferida') {
            return self::criaTransferida($fato, "chegou por outra transferência em {$dia}").'. Desfaça essa transferência antes.';
        }

        return match ($fato['tipo']) {
            'evento_saude' => "{$r} tomou ".DB::table('eventos_saude')->where('id', $fato['id'])->value('descricao')." em {$dia}. Desfaça a vacina antes.",
            'pesagem' => "{$r} foi pesad{$o} em {$dia}. Desfaça a pesagem antes.",
            'marcacao_cio' => $r.(self::foiORufiao($fato) ? " foi o rufião de um cio em {$dia}" : " teve cio marcado em {$dia}").'. Desfaça a marcação do cio antes.',
            'confirmacao_prenhez' => "{$r} teve a prenhez conferida em {$dia}. ".self::DESFACA_O_EXAME,
            'protocolo_reprodutivo' => "{$r} entrou num protocolo em {$dia}. Desfaça o protocolo antes.",
            'producao_leiteira' => "{$r} teve leite lançado em {$dia}. Desfaça o lançamento do leite antes.",
            'desmama' => "{$r} foi desmamad{$o} em {$dia}. Desfaça a desmama antes.",
            'nascimento' => "{$r} teve um parto em {$dia}. Desfaça o nascimento antes.",
            'reclassificacao_categoria' => "{$r} mudou de categoria em {$dia}. Desfaça a mudança antes.",
            'reclassificacao_finalidade' => "{$r} mudou de finalidade em {$dia}. Desfaça a mudança antes.",
            'venda' => "{$r} foi vendid{$o} em {$dia}. Anule a venda antes.",
            'separacao_venda' => "{$r} está separad{$o} para venda desde {$dia}. Cancele a separação antes.",
            // LSV7 (FGT1): a GTA concluída vendeu o animal, e a concluída não se cancela: manda desfazer a conclusão.
            'gta' => self::fraseDaGta($fato, $r, $o, $dia),
            'morte' => "{$r} morreu em {$dia}. Desfaça a morte antes.",
            'sumico' => "{$r} sumiu em {$dia}. Registre a volta ".($o === 'a' ? 'dela' : 'dele').' antes.',
            'transferencia' => "{$r} foi transferid{$o} em {$dia}. Desfaça a transferência antes.",
            'troca' => "{$r} foi trocad{$o} em {$dia}. Desfaça a troca antes.",
            'forma_pagamento' => "{$r} foi entregue em pagamento de '".DB::table('formas_pagamento')->where('id', $fato['id'])->value('nome')."' em {$dia}. Desfaça o pagamento antes.",
        };
    }

    /** PT1.03: "o bezerro nº 81, cria da vaca nº 80, chegou … " (o `animal_id` do fato é a cria; a mãe é o `mae_id` dela). */
    private static function criaTransferida(array $fato, string $resto): string
    {
        $cria = DB::table('animais')->where('id', $fato['animal_id'])->first(['id', 'sexo', 'categoria', 'mae_id']);
        $mae = DB::table('animais')->where('id', $cria->mae_id)->first(['id', 'sexo', 'categoria']);

        return RotuloDoAnimal::de($cria->sexo, $cria->categoria, (int) $cria->id).', cria '.($mae === null ? 'da mãe' : 'd'.RotuloDoAnimal::de($mae->sexo, $mae->categoria, (int) $mae->id)).", {$resto}";
    }

    /** O animal do fato é o rufião do cio, e não a vaca (DE21, FR1): "foi o rufião de um cio em …". */
    private static function foiORufiao(array $fato): bool
    {
        $cio = DB::table('marcacoes_cio')->where('id', $fato['id'])->first(['vaca_id', 'rufiao_id']);

        return $cio !== null && (int) $cio->rufiao_id === (int) $fato['animal_id'] && (int) $cio->vaca_id !== (int) $fato['animal_id'];
    }

    /** A posição da parcela na conta dela (por vencimento, depois id), nunca o nome (LC4, desenho 3). */
    private static function posicaoDaParcela(int $formaId): int
    {
        $obrigacao = DB::table('formas_pagamento')->where('id', $formaId)->value('obrigacao_financeira_id');
        $ids = DB::table('formas_pagamento')->where('obrigacao_financeira_id', $obrigacao)->orderBy('vencimento')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();

        return array_search($formaId, $ids, true) + 1;
    }

    /** A GTA aparece pelo dia da emissão (FGT1), mesmo quando ela segura pelo dia da conclusão (o `fato['data']`). */
    private static function fraseDaGta(array $fato, string $r, string $o, string $dia): string
    {
        $gta = DB::table('gtas')->where('id', $fato['id'])->first(['status', 'data_emissao']);
        if ($gta !== null && $gta->status === 'concluida') {
            $emissao = Carbon::createFromFormat('!Y-m-d', substr((string) $gta->data_emissao, 0, 10))->format('d/m/Y');

            return "{$r} foi vendid{$o} pela GTA de {$emissao}. Desfaça a conclusão da GTA antes.";
        }

        return "{$r} está na GTA de {$dia}. Cancele a GTA antes.";
    }
}
