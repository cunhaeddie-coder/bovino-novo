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
    /** Tipos de registro da plataforma (não de uma fazenda): o cenário espelhado usa os mesmos da dona. */
    private const DA_PLATAFORMA = ['frete_motorista'];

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

    /**
     * O cenário espelhado (DA23): a pessoa de fora no papel de dona, na fazenda dela, com um registro de cada tipo que ela
     * mesma cria. Os registros da plataforma (o motorista) são os mesmos nos dois cenários.
     */
    public function espelho(): self
    {
        $espelho = new self($this->forasteiroId, $this->fazendaDoForasteiro, $this->donaId, $this->fazendaDaDona, $this->gerenteId, $this->construtores);
        foreach (self::DA_PLATAFORMA as $tipo) {
            if (isset($this->construtores[$tipo])) {
                $espelho->registros[$tipo] = $this->registro($tipo);
            }
        }

        return $espelho;
    }

    /** Chave de idempotência nova, para cada pedido ser único. */
    public function chave(string $prefixo = 'rota'): string
    {
        return $prefixo.'-'.(++$this->chaves);
    }
}
