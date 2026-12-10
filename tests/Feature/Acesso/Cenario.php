<?php

namespace Tests\Feature\Acesso;

use Closure;
use PHPUnit\Framework\Assert;

/**
 * O elenco do teste de todas as rotas (DOP3): a dona (fazenda e um registro de cada tipo), o gerente da fazenda dela (DA12)
 * e a pessoa de outra fazenda. Os arquivos de grupo em `Rotas/` recebem este objeto nos construtores de registro e nos
 * pedidos. Cada registro nasce uma vez só, na primeira vez que alguma linha o pede.
 */
final class Cenario
{
    private int $chaves = 0;

    /** @var array<string,int> */
    private array $registros = [];

    /**
     * @param  array<string,Closure(self):int>  $construtores  tipo => cria o registro na fazenda da dona e devolve o id
     */
    public function __construct(
        public readonly int $donaId,
        public readonly int $fazendaDaDona,
        public readonly int $forasteiroId,
        public readonly int $fazendaDoForasteiro,
        public readonly int $gerenteId,
        private readonly array $construtores,
    ) {}

    /** Id do registro do tipo, na fazenda da dona. */
    public function registro(string $tipo): int
    {
        if (! isset($this->construtores[$tipo])) {
            Assert::fail("Nenhum construtor de registro para o tipo '{$tipo}' (declare em 'registros' do arquivo de grupo).");
        }

        return $this->registros[$tipo] ??= ($this->construtores[$tipo])($this);
    }

    /** Chave de idempotência nova, para cada pedido ser único. */
    public function chave(string $prefixo = 'rota'): string
    {
        return $prefixo.'-'.(++$this->chaves);
    }
}
