<?php

namespace App\Support\Rebanho;

use App\Exceptions\PedeConfirmacao;
use App\Support\RotuloDoAnimal;
use DomainException;
use Illuminate\Support\Carbon;

/**
 * O intervalo entre dois partos da mesma mãe (DPA1, INV-073). Roda dentro da transação, depois da trava da mãe, e acha o parto
 * dela mais perto do dia lançado (no empate, o mais antigo), pelo `PartosDoRebanho::dias` (os partos contam pelo bezerro). Com `d`
 * os dias entre os dois:
 *  - `d = 0`: no Nascimento, a F3 (outro bezerro não entra num parto já registrado); na correção, passa (o bezerro entra no parto);
 *  - `0 < d < 240`: a F1 (com a F2 no Nascimento quando `d <= 2`);
 *  - `240 <= d < 330`: no Nascimento, a pergunta (`PedeConfirmacao`, F4) a menos que `$confirmaCom` seja o dia desse parto; na
 *    correção, passa (P1 = A);
 *  - `d >= 330`: passa.
 * Os meses das frases são os dias divididos por 30, para baixo. Só lê.
 */
final class IntervaloEntrePartos
{
    public const MINIMO_DIAS = 240;

    public const SEM_PERGUNTA_DIAS = 330;

    /**
     * @param  object  $mae  a linha travada da mãe (`id`, `sexo`, `categoria`)
     * @param  string  $dia  o dia do parto lançado (AAAA-MM-DD)
     * @param  bool  $nascimento  true no Nascimento (F3, F2 e pergunta); false na correção da mãe (só a F1)
     * @param  ?string  $confirmaCom  o dia do parto vizinho que o usuário já confirmou (só no Nascimento)
     * @return ?string o dia do parto confirmado, quando a confirmação foi usada (240 a 329 dias); senão `null`
     *
     * @throws DomainException|PedeConfirmacao
     */
    public static function conferir(int $fazendaId, object $mae, string $dia, bool $nascimento = true, ?string $confirmaCom = null): ?string
    {
        $partos = PartosDoRebanho::dias($fazendaId, [(int) $mae->id])[(int) $mae->id] ?? [];
        if ($partos === []) {
            return null;
        }

        $base = Carbon::createFromFormat('!Y-m-d', $dia);
        $vizinho = null;
        $menor = null;
        foreach ($partos as $parto) {   // em ordem crescente: no empate fica o mais antigo
            $d = abs((int) $base->diffInDays(Carbon::createFromFormat('!Y-m-d', $parto), false));
            if ($menor === null || $d < $menor) {
                $menor = $d;
                $vizinho = $parto;
            }
        }

        $rotulo = RotuloDoAnimal::de($mae->sexo ?? null, $mae->categoria ?? null, (int) $mae->id, true);
        $br = Carbon::createFromFormat('!Y-m-d', $vizinho)->format('d/m/Y');

        if ($menor === 0) {
            if ($nascimento) {
                throw new DomainException("{$rotulo} já tem um parto em {$br}. Para acrescentar um bezerro, desfaça esse nascimento e registre de novo, com todos.");
            }

            return null;
        }
        if ($menor < self::MINIMO_DIAS) {
            $frase = "{$rotulo} pariu em {$br}. Entre dois partos da mesma vaca, passam pelo menos 8 meses.";
            if ($nascimento && $menor <= 2) {
                $frase .= " Se este bezerro é do parto de {$br}, desfaça esse nascimento e registre de novo, com todos.";
            }
            throw new DomainException($frase);
        }
        if ($nascimento && $menor < self::SEM_PERGUNTA_DIAS && $confirmaCom !== $vizinho) {
            $lado = $vizinho < $dia ? 'antes' : 'depois';
            throw new PedeConfirmacao("{$rotulo} pariu em {$br}, só ".intdiv($menor, 30)." meses {$lado}. Confirma este parto?", $vizinho);
        }

        return $nascimento && $menor < self::SEM_PERGUNTA_DIAS ? $vizinho : null;
    }
}
