<?php

namespace App\Support;

use App\Models\Fazenda;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * O "hoje da fazenda" (DAr9, DAr13). O app e o servidor ficam em UTC (os horários gravados
 * são instantes), mas as travas de "não pode ser depois de hoje", os "há N dias" e as contas
 * que nascem no servidor falam do dia da fazenda, no horário do estado dela (`fazendas.fuso`).
 * Não existe "hoje" sem fazenda: o objeto nasce de `de($fazenda)`, sempre ANTES do
 * `DB::transaction` (a leitura comum dentro dela fixaria a foto do REPEATABLE READ).
 *
 * Nunca comparar nem contar dias entre um Carbon do horário da fazenda e um de UTC: a
 * diferença de horas muda a conta. Por isso `dia()` devolve o dia à meia-noite UTC, igual ao
 * que o Eloquent lê de uma coluna DATE.
 */
final class HojeDaFazenda
{
    private function __construct(private readonly string $fuso) {}

    /** Lê o horário da fazenda com leitura comum: sempre ANTES do DB::transaction (DAr13). */
    public static function de(Fazenda|int $fazenda): self
    {
        if ($fazenda instanceof Fazenda) {
            return new self($fazenda->fuso ?? HorarioDaFazenda::BRASILIA);
        }

        $fuso = DB::table('fazendas')->where('id', $fazenda)->value('fuso');
        if ($fuso === null) {
            throw new DomainException('Fazenda não encontrada.');
        }

        return new self($fuso);
    }

    /**
     * O menor "hoje" entre os fusos do Brasil, "AAAA-MM-DD": o corte grosso das consultas que olham fazendas de vários estados
     * (os fretes abertos, LFR7). Cada linha lida se confere depois pelo `HojeDaFazenda` da própria fazenda.
     */
    public static function menorDiaDoBrasil(): string
    {
        $fusos = array_unique([...array_values(HorarioDaFazenda::POR_ESTADO), ...HorarioDaFazenda::AMAZONAS]);

        return min(array_map(fn (string $fuso) => now($fuso)->format('Y-m-d'), $fusos));
    }

    public function fuso(): string
    {
        return $this->fuso;
    }

    /**
     * Data e hora de parede na fazenda, "AAAA-MM-DD HH:MM:SS", para `data_venda` e `data_compra`
     * (DAr11). Nunca para instantes (`*_em`, `data_conclusao`): esses ficam em UTC.
     */
    public function agora(): string
    {
        return now($this->fuso)->format('Y-m-d H:i:s');
    }

    /** O dia de hoje na fazenda, "AAAA-MM-DD". */
    public function data(): string
    {
        return substr($this->agora(), 0, 10);
    }

    /** O mesmo dia, à meia-noite UTC (como as colunas DATE lidas pelo Eloquent). */
    public function dia(): Carbon
    {
        return Carbon::createFromFormat('!Y-m-d', $this->data(), 'UTC');
    }

    /** O dia da fazenda em que caiu um instante gravado em UTC (`created_at`, `*_em`, `data_transferencia`), "AAAA-MM-DD" (DAr12). */
    public function diaDe(\DateTimeInterface|string $instante): string
    {
        return Carbon::parse($instante, 'UTC')->setTimezone($this->fuso)->format('Y-m-d');
    }
}
