<?php

namespace App\Services;

use App\Exceptions\FazendaNaoEncontrada;
use App\Models\Fazenda;
use App\Models\Papel;
use Illuminate\Support\Collection;

/**
 * Um lugar só decide o acesso à fazenda (DA12). Conta só o papel ativo de uma fazenda não apagada (DA11). Toda recusa é
 * a mesma `FazendaNaoEncontrada`, sem número. Quem confere chama antes da transação (na Pastagem, nunca dentro dela: a
 * regra das travas, `Travas`, não deixa leitura comum antes da última trava).
 */
class Acesso
{
    /** Dono ou gerente com papel ativo numa fazenda não apagada (a operação). */
    public function garantirOperar(int $usuarioId, int $fazendaId): void
    {
        if (! $this->temPapel($usuarioId, $fazendaId, Papel::QUEM_OPERA)) {
            throw new FazendaNaoEncontrada;
        }
    }

    /** Dono, gerente ou vaqueiro com papel ativo numa fazenda não apagada (a tela de campo, LVQ1). */
    public function garantirCampo(int $usuarioId, int $fazendaId): void
    {
        if (! $this->temPapel($usuarioId, $fazendaId, Papel::NO_CAMPO)) {
            throw new FazendaNaoEncontrada;
        }
    }

    /**
     * Como `garantirOperar`, para a ação que recebe o id de um registro: `$fazendaDoRegistro` é a fazenda do registro já
     * buscado, ou `null` se ele não existe. Quem não opera a fazenda do registro e quem pede um registro que não existe
     * recebem a mesma recusa, para não confirmar que o dado de outro produtor existe (INV-029).
     */
    public function garantirOperarRegistro(int $usuarioId, ?int $fazendaDoRegistro): void
    {
        if ($fazendaDoRegistro === null) {
            throw new FazendaNaoEncontrada;
        }

        $this->garantirOperar($usuarioId, $fazendaDoRegistro);
    }

    /** Só o dono ativo de uma fazenda não apagada. */
    public function garantirDono(int $usuarioId, int $fazendaId): void
    {
        if (! $this->temPapel($usuarioId, $fazendaId, ['dono'])) {
            throw new FazendaNaoEncontrada;
        }
    }

    /** Dono ativo de alguma fazenda não apagada do titular (a Carteira, R17). */
    public function garantirDonoDoTitular(int $usuarioId, int $titularId): void
    {
        $passa = Papel::ativos()
            ->where('usuario_id', $usuarioId)
            ->where('papel', 'dono')
            ->whereIn('fazenda_id', Fazenda::naoApagadas()->where('titular_id', $titularId)->select('id'))
            ->exists();

        if (! $passa) {
            throw new FazendaNaoEncontrada;
        }
    }

    /**
     * As fazendas da pessoa com papel ativo, não apagadas: `[{id, nome, estado, papel}]`, em ordem de nome.
     *
     * @return Collection<int, array{id: int, nome: string, estado: string, papel: string}>
     */
    public function fazendasDe(int $usuarioId): Collection
    {
        return Papel::ativos()
            ->where('usuario_id', $usuarioId)
            ->with(['fazenda' => fn ($q) => $q->naoApagadas()])
            ->get()
            ->filter(fn (Papel $papel) => $papel->fazenda !== null)
            ->map(fn (Papel $papel) => [
                'id' => $papel->fazenda->id,
                'nome' => $papel->fazenda->nome,
                'estado' => $papel->fazenda->estado,
                'papel' => $papel->papel,
            ])
            ->sortBy([['nome', 'asc'], ['id', 'asc']])
            ->values();
    }

    /** @param  array<int, string>  $papeis */
    public function temPapel(int $usuarioId, int $fazendaId, array $papeis): bool
    {
        return Papel::ativos()
            ->where('usuario_id', $usuarioId)
            ->where('fazenda_id', $fazendaId)
            ->whereIn('papel', $papeis)
            ->whereIn('fazenda_id', Fazenda::naoApagadas()->select('id'))
            ->exists();
    }
}
