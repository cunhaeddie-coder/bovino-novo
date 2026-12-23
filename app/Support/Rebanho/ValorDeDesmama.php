<?php

namespace App\Support\Rebanho;

use App\Models\ConfiguracaoFazenda;
use App\Models\ValorDesmamaRaca;
use App\Support\Raca;
use Illuminate\Support\Collection;

/**
 * O valor de desmama pela raça e pelo sexo (VD3, INV-017): a linha da raça do bezerro (sem diferença de maiúscula e acento) ou,
 * sem linha, "Outras raças" (os campos das configurações). A linha com o sexo em branco não cai em "Outras raças": em branco é sem
 * valor. Lê a fazenda uma vez só, para a lista inteira.
 */
final class ValorDeDesmama
{
    /** @param  Collection<string, ValorDesmamaRaca>  $racas  pela `raca_normalizada` */
    private function __construct(private readonly ?ConfiguracaoFazenda $configuracao, private readonly Collection $racas) {}

    /** @param  bool  $travar  trava compartilhada, dentro da transação que grava: as configurações antes das raças */
    public static function da(int $fazendaId, bool $travar = false): self
    {
        $ler = fn ($consulta) => $travar ? $consulta->sharedLock() : $consulta;

        return new self(
            $ler(ConfiguracaoFazenda::where('fazenda_id', $fazendaId))->first(),
            $ler(ValorDesmamaRaca::where('fazenda_id', $fazendaId))->get()->keyBy('raca_normalizada'),
        );
    }

    /** `null`: não informado, ou sexo sem valor. */
    public function de(?string $sexo, ?string $raca): ?float
    {
        $linha = $this->racas->get(Raca::normalizar($raca));
        if ($linha === null) {
            return $this->configuracao?->valorDeDesmama($sexo);
        }

        return (new ConfiguracaoFazenda(['valor_desmama_macho' => $linha->valor_macho, 'valor_desmama_femea' => $linha->valor_femea]))
            ->valorDeDesmama($sexo);
    }
}
