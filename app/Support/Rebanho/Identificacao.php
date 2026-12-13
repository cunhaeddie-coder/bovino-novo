<?php

namespace App\Support\Rebanho;

use App\Support\RotuloDoAnimal;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * A identificação do animal (brinco, tatuagem; LC2.30, desenho 9), num lugar só: como se grava (sem espaços nas
 * pontas, os do meio juntados, vazia vale nula, até 40) e como se confere que não se repete entre os animais ativos
 * da fazenda, sem ligar para maiúsculas (o UNIQUE do MySQL já compara assim). A conferência é em PHP, sob a trava;
 * o 23000 do UNIQUE só pega o que escapar dela.
 */
final class Identificacao
{
    public const MAXIMO = 40;

    public static function normalizar(mixed $valor): ?string
    {
        if ($valor === null) {
            return null;
        }
        $texto = trim((string) preg_replace('/\s+/u', ' ', (string) $valor));
        if ($texto === '') {
            return null;
        }
        if (mb_strlen($texto) > self::MAXIMO) {
            throw new DomainException('A identificação tem no máximo '.self::MAXIMO.' letras e números.');
        }

        return $texto;
    }

    /**
     * Recusa, sem efeito, a identificação que já é de outro animal ativo da fazenda: "O brinco 2041 já é da novilha nº 17."
     * (na transferência, com a fazenda: "O brinco 2041 já é da novilha nº 17 na Fazenda Santa Luzia.").
     *
     * @param  int|list<int>|null  $ignorarAnimalId  o próprio animal, na correção; os que saem, na troca
     */
    public static function conferirLivre(int $fazendaId, string $identificacao, int|array|null $ignorarAnimalId = null, ?string $naFazenda = null): void
    {
        $dono = self::donoAtivo($fazendaId, $identificacao, $ignorarAnimalId);
        if ($dono !== null) {
            throw new DomainException(self::fraseDoRepetido($identificacao, $dono).($naFazenda !== null ? " na {$naFazenda}" : '').'.');
        }
    }

    /**
     * O animal que volta ao rebanho (LC2.6, FR1): recusa, sem efeito, quando a identificação dele já é de outro ativo da fazenda.
     * "A novilha nº 40 volta com o brinco 2041, que já é da novilha nº 38. Corrija o brinco de uma delas antes."
     *
     * @param  object{id: int|string, sexo: ?string, categoria: ?string, identificacao: ?string}  $animal  a linha do animal que volta
     * @param  list<int>  $tambemIgnorar  os que saem do rebanho no mesmo desfazer (a troca)
     */
    public static function conferirVolta(int $fazendaId, object $animal, array $tambemIgnorar = []): void
    {
        $identificacao = (string) ($animal->identificacao ?? '');
        if ($identificacao === '') {
            return;
        }
        $dono = self::donoAtivo($fazendaId, $identificacao, array_merge([(int) $animal->id], $tambemIgnorar));
        if ($dono !== null) {
            $rotulo = RotuloDoAnimal::de($animal->sexo ?? null, $animal->categoria ?? null, (int) $animal->id, true);
            $doDono = RotuloDoAnimal::de($dono->sexo, $dono->categoria, (int) $dono->id);

            throw new DomainException("{$rotulo} volta com o brinco {$identificacao}, que já é d{$doDono}. Corrija o brinco de uma delas antes.");
        }
    }

    /**
     * Os animais que voltam juntos (o anular e a correção da venda, o desfazer da morte, da transferência e da troca): dois com o
     * mesmo brinco, sem ligar para maiúsculas, são recusados, sem efeito, antes de o UNIQUE do banco estourar.
     * "A novilha nº 40 volta com o brinco 2041, que também é da novilha nº 41, que volta junto. Corrija o brinco de uma delas antes."
     *
     * @param  iterable<object{id: int|string, sexo: ?string, categoria: ?string, identificacao: ?string}>  $animais  as linhas dos que voltam
     */
    public static function conferirVoltaJunta(iterable $animais): void
    {
        $porBrinco = [];
        foreach ($animais as $animal) {
            $identificacao = (string) ($animal->identificacao ?? '');
            if ($identificacao === '') {
                continue;
            }
            $porBrinco[mb_strtolower($identificacao)][] = $animal;
        }
        foreach ($porBrinco as $grupo) {
            if (count($grupo) > 1) {
                usort($grupo, fn ($a, $b) => (int) $a->id <=> (int) $b->id);
                [$primeiro, $segundo] = $grupo;
                $rotulo = RotuloDoAnimal::de($primeiro->sexo ?? null, $primeiro->categoria ?? null, (int) $primeiro->id, true);
                $doOutro = RotuloDoAnimal::de($segundo->sexo ?? null, $segundo->categoria ?? null, (int) $segundo->id);

                throw new DomainException("{$rotulo} volta com o brinco {$primeiro->identificacao}, que também é d{$doOutro}, que volta junto. Corrija o brinco de uma delas antes.");
            }
        }
    }

    /** @param  int|list<int>|null  $ignorar */
    private static function donoAtivo(int $fazendaId, string $identificacao, int|array|null $ignorar): ?object
    {
        $ignorar = $ignorar === null ? [] : array_map('intval', (array) $ignorar);

        return DB::table('animais')->where('fazenda_id', $fazendaId)->where('status', 'ativo')
            ->whereRaw('LOWER(identificacao) = ?', [mb_strtolower($identificacao)])
            ->when($ignorar !== [], fn ($q) => $q->whereNotIn('id', $ignorar))
            ->orderBy('id')->first(['id', 'sexo', 'categoria']);
    }

    /** @param  object{id: int|string, sexo: ?string, categoria: ?string}  $dono */
    public static function fraseDoRepetido(string $identificacao, object $dono): string
    {
        $rotulo = RotuloDoAnimal::de($dono->sexo, $dono->categoria, (int) $dono->id);

        return "O brinco {$identificacao} já é d".$rotulo;
    }
}
