<?php

namespace App\Support\Rebanho;

use App\Support\RotuloDoAnimal;
use DomainException;
use Illuminate\Support\Carbon;

/**
 * A INV-072: o fato de um animal só vale num dia em que ele estava no rebanho (DE6). Recebe os
 * animais já travados (as linhas de `Travas::animais`, com `status`, `sexo`, `categoria`,
 * `data_entrada` e `data_saida`) e o dia do fato (AAAA-MM-DD), e recusa, sem gravar nada:
 *  - o animal `desfeito`, em qualquer dia (DE4);
 *  - o dia antes da `data_entrada` (FD2). O animal sem `data_entrada` (o rebanho que já existia)
 *    não tem limite;
 *  - o dia depois da `data_saida`, no animal que saiu (DP3); o que saiu sem `data_saida` (dado antigo) não está no
 *    rebanho para dia nenhum.
 * Vale na saúde, no leite, no protocolo (cumprir etapa), no cio, na prenhez, na pesagem e na mãe
 * do nascimento. O animal de menor id que falha é o que a frase cita.
 */
final class PresencaNoRebanho
{
    /** @param iterable<object> $animais as linhas travadas dos animais do fato */
    public static function conferir(iterable $animais, string $dia): void
    {
        $linhas = collect($animais)->sortBy('id');

        foreach ($linhas as $animal) {
            $rotulo = fn (bool $inicio) => RotuloDoAnimal::de($animal->sexo ?? null, $animal->categoria ?? null, (int) $animal->id, $inicio);

            if (($animal->status ?? null) === 'desfeito') {
                // A frase da nota "Lacunas da rodada 1" (FP1 da conversa-lacunas-pacote1): o dia
                // do desfazer é a `data_saida` do animal desfeito (DE4).
                $dele = ($animal->sexo ?? null) === 'femea' ? 'dela' : 'dele';
                $desfeitaEm = self::dia($animal->data_saida ?? null);
                throw new DomainException($rotulo(true).' não está no rebanho: a entrada '.$dele.' foi desfeita'
                    .($desfeitaEm !== null ? ' em '.self::br($desfeitaEm) : '').'.');
            }

            $entrada = self::dia($animal->data_entrada ?? null);
            if ($entrada !== null && $dia < $entrada) {
                throw new DomainException($rotulo(true).' chegou à fazenda em '.self::br($entrada).'. A data não pode ser antes disso.');
            }

            $saida = self::dia($animal->data_saida ?? null);
            if ($saida === null && ($animal->status ?? 'ativo') !== 'ativo') {
                // Saiu sem o dia gravado (dado antigo): não há como dizer que o fato é de antes. Recusa, como o "ativo hoje" de antes.
                throw new DomainException($rotulo(true).' não está no rebanho.');
            }
            if ($saida !== null && ($animal->status ?? 'ativo') !== 'ativo' && $dia > $saida) {
                throw new DomainException($rotulo(true).' saiu do rebanho em '.self::br($saida).'. A data não pode ser depois disso.');
            }
        }
    }

    /**
     * O dia da SAÍDA (venda, morte, transferência), sobre as linhas já travadas dos animais que saem (E4-A1.10b). Recusa, sem
     * efeito: o dia antes da `data_entrada` (a frase da FD2) e o primeiro fato do animal com data DEPOIS do dia, pela frase de
     * `FraseDoFato::daSaida`. O fato no mesmo dia da saída passa. O fato é o do `FatoQueSegura` com o filtro `DA_SAIDA`
     * (a saúde, o leite, a pesagem, o cio e a prenhez não desfeitos, o começo do protocolo e as etapas feitas, a mãe do
     * nascimento e o movimento de pastagem não desfeito). As mudanças de categoria e de finalidade ficam para o pacote 2.
     * Só lê; roda depois da conferência de fazenda e de `status`, sob a trava dos animais.
     *
     * @param  iterable<object>  $linhas  as linhas travadas dos animais que saem
     */
    public static function conferirSaida(iterable $linhas, string $dia): void
    {
        $animais = collect($linhas)->sortBy('id')->values();

        foreach ($animais as $animal) {
            $entrada = self::dia($animal->data_entrada ?? null);
            if ($entrada !== null && $dia < $entrada) {
                throw new DomainException(RotuloDoAnimal::de($animal->sexo ?? null, $animal->categoria ?? null, (int) $animal->id, true).' chegou à fazenda em '.self::br($entrada).'. A data não pode ser antes disso.');
            }
        }

        $depois = Carbon::createFromFormat('!Y-m-d', $dia)->addDay()->format('Y-m-d');
        $fato = FatoQueSegura::primeiro($animais->pluck('id')->map(fn ($id) => (int) $id)->all(), $depois, [], FatoQueSegura::DA_SAIDA);
        if ($fato !== null) {
            throw new DomainException(FraseDoFato::daSaida($fato));
        }
    }

    /** O dia (AAAA-MM-DD) de uma data de fato, como ela foi escrita (o texto, sem trocar de fuso). */
    public static function diaDoFato(string $data): string
    {
        return Carbon::parse($data)->format('Y-m-d');
    }

    private static function dia(mixed $valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        return $valor instanceof \DateTimeInterface ? $valor->format('Y-m-d') : substr((string) $valor, 0, 10);
    }

    private static function br(string $dia): string
    {
        return Carbon::createFromFormat('!Y-m-d', $dia)->format('d/m/Y');
    }
}
