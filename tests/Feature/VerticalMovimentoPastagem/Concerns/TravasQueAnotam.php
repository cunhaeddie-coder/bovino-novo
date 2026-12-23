<?php

namespace Tests\Feature\VerticalMovimentoPastagem\Concerns;

use App\Models\Anuncio;
use App\Models\Fornecedor;
use App\Models\Lote;
use App\Models\MovimentoPastagem;
use App\Models\Negociacao;
use App\Models\Titular;
use App\Services\Travas;
use Illuminate\Support\Collection;

/**
 * A espiã da DAp15 (PG16a): a `Travas` de verdade, que anota "trava:<método>"
 * antes de cada trava e "fim" depois, na mesma lista onde o teste põe o SQL de
 * fora das travas (`DB::listen` só anota quando `$dentro` é falso). Assim a
 * lista mostra a ordem real: travas, gravações e leituras comuns.
 */
class TravasQueAnotam extends Travas
{
    /** @var array<int, string> */
    public array $lista = [];

    public bool $dentro = false;

    /** @var array<int, array{0: string, 1: array<int, mixed>}> o método e os argumentos de cada trava, na ordem */
    public array $chamadas = [];

    public function lote(int $fazendaId, int $loteId): ?Lote
    {
        return $this->anotando('lote', fn () => parent::lote($fazendaId, $loteId));
    }

    public function idsDoLote(int $loteId): array
    {
        return $this->anotando('idsDoLote', fn () => parent::idsDoLote($loteId));
    }

    public function animais(array $ids): Collection
    {
        return $this->anotando('animais', fn () => parent::animais($ids));
    }

    public function piquetes(array $ids): Collection
    {
        return $this->anotando('piquetes', fn () => parent::piquetes($ids));
    }

    public function movimento(int $id): ?MovimentoPastagem
    {
        return $this->anotando('movimento', fn () => parent::movimento($id));
    }

    // As travas do Marketplace (DA23, decisão 4). Os argumentos ficam em `$chamadas` para o teste conferir.
    public function anuncio(int $id, bool $compartilhada = false): ?Anuncio
    {
        return $this->anotando('anuncio', fn () => parent::anuncio($id, $compartilhada), [$id, $compartilhada]);
    }

    public function anuncios(array $ids): Collection
    {
        return $this->anotando('anuncios', fn () => parent::anuncios($ids), [$ids]);
    }

    public function negociacao(int $id): ?Negociacao
    {
        return $this->anotando('negociacao', fn () => parent::negociacao($id), [$id]);
    }

    public function negociacoesAbertasDoAnuncio(int $anuncioId, int $exceto): Collection
    {
        return $this->anotando('negociacoesAbertasDoAnuncio', fn () => parent::negociacoesAbertasDoAnuncio($anuncioId, $exceto), [$anuncioId, $exceto]);
    }

    public function fornecedor(int $id): ?Fornecedor
    {
        return $this->anotando('fornecedor', fn () => parent::fornecedor($id), [$id]);
    }

    public function fazendas(array $ids): Collection
    {
        $fazendas = $this->anotando('fazendas', fn () => parent::fazendas($ids), [$ids]);
        // O que ficou travado, na ordem em que a consulta devolveu (a ordem de id é da `Travas`, não de quem chama).
        $this->chamadas[array_key_last($this->chamadas)][1] = [$fazendas->pluck('id')->all()];

        return $fazendas;
    }

    // As travas do titular (DQ13-R).
    public function contaCompartilhada(int $id): void
    {
        $this->anotando('contaCompartilhada', function () use ($id) {
            parent::contaCompartilhada($id);
        }, [$id]);
    }

    public function titular(int $id, bool $compartilhada = false): ?Titular
    {
        return $this->anotando('titular', fn () => parent::titular($id, $compartilhada), [$id, $compartilhada]);
    }

    public function papelAtivoCompartilhado(int $usuarioId, int $fazendaId, array $papeis): bool
    {
        return $this->anotando('papelAtivoCompartilhado', fn () => parent::papelAtivoCompartilhado($usuarioId, $fazendaId, $papeis), [$fazendaId]);
    }

    private function anotando(string $metodo, callable $trava, array $argumentos = []): mixed
    {
        $this->chamadas[] = [$metodo, $argumentos];
        $this->lista[] = "trava:{$metodo}";
        $this->dentro = true;
        try {
            return $trava();
        } finally {
            $this->dentro = false;
            $this->lista[] = 'fim';
        }
    }
}
