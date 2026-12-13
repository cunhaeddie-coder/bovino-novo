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
            throw new DomainException('A identificação tem até '.self::MAXIMO.' caracteres.');
        }

        return $texto;
    }

    /**
     * Recusa, sem efeito, a identificação que já é de outro animal ativo da fazenda: "O brinco 2041 já é da novilha nº 17."
     *
     * @param  int|null  $ignorarAnimalId  o próprio animal, na correção
     */
    public static function conferirLivre(int $fazendaId, string $identificacao, ?int $ignorarAnimalId = null): void
    {
        $dono = DB::table('animais')->where('fazenda_id', $fazendaId)->where('status', 'ativo')
            ->whereRaw('LOWER(identificacao) = ?', [mb_strtolower($identificacao)])
            ->when($ignorarAnimalId !== null, fn ($q) => $q->where('id', '!=', $ignorarAnimalId))
            ->orderBy('id')->first(['id', 'sexo', 'categoria']);
        if ($dono !== null) {
            throw new DomainException(self::fraseDoRepetido($identificacao, $dono));
        }
    }

    /** @param  object{id: int|string, sexo: ?string, categoria: ?string}  $dono */
    public static function fraseDoRepetido(string $identificacao, object $dono): string
    {
        $rotulo = RotuloDoAnimal::de($dono->sexo, $dono->categoria, (int) $dono->id);

        return "O brinco {$identificacao} já é d".$rotulo.'.';
    }
}
