<?php

namespace App\Services;

use App\Models\EventoDominio;
use App\Models\Insumo;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\UnidadeDoInsumo;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * DAc3 (acertos da etapa 2): informar a unidade de um insumo antigo, uma vez
 * só. Corrigir uma unidade já informada é o `editar` (E4-A4.06, LP21, QP5 = B).
 */
class InsumoCadastroService
{
    use RegistraEventoDominio;

    /** @return array{insumo: Insumo, efeito: bool} efeito é falso quando a mesma unidade já estava gravada */
    public function informarUnidade(int $usuarioId, int $fazendaId, int $insumoId, string $unidade): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (! UnidadeDoInsumo::valida($unidade)) {
            throw new DomainException('Unidade inválida: use '.UnidadeDoInsumo::listaParaMensagem().'.');
        }

        return DB::transaction(function () use ($usuarioId, $fazendaId, $insumoId, $unidade) {
            $insumo = Insumo::where('id', $insumoId)->where('fazenda_id', $fazendaId)->lockForUpdate()->first();
            if (! $insumo) {
                throw new DomainException('Insumo não encontrado.');
            }

            if ($insumo->unidade === $unidade) {
                return ['insumo' => $insumo, 'efeito' => false];
            }
            if ($insumo->unidade !== null) {
                throw new DomainException("A unidade do insumo {$insumo->nome} já é ".UnidadeDoInsumo::nome($insumo->unidade, false).'. Para corrigir, use o Editar.');
            }

            $insumo->update(['unidade' => $unidade]);

            $this->registrarEvento('insumo_unidade_informada', $fazendaId, "insumo:{$insumo->id}:unidade", [
                'tipo' => 'insumo_unidade_informada', 'insumo_id' => $insumo->id,
                'unidade' => $unidade, 'fazenda_id' => $fazendaId,
            ], $usuarioId);

            return ['insumo' => $insumo, 'efeito' => true];
        });
    }

    /** Os campos que o Editar muda (LP21); o nome do insumo não muda aqui. */
    public const CAMPOS = ['unidade', 'embalagem', 'embalagem_plural', 'quantidade_por_embalagem'];

    public const EMBALAGEM_MAXIMA = 30;

    /**
     * LP21: o Editar do insumo. Muda a unidade (só o nome, o número do estoque fica, QP5 = B), o nome da embalagem, o plural e quanto vem em
     * cada uma. É correção de cadastro, como a do animal: sem desfazer e sem segurar nada; o campo igual ao gravado não é correção (nada é
     * gravado, `alterado: false`). Mudar o "quanto vem" apaga o `preco_embalagem_referencia`, que deixou de valer. O evento
     * `insumo_cadastro_corrigido` traz o antes e o depois só dos campos que mudaram. A chave e o reenvio são os da correção do cadastro do animal.
     * A embalagem se tira mandando os três campos nulos; o nome, o plural e o quanto vem andam juntos (LP38).
     *
     * @param  array<string, mixed>  $campos  só os que mudam
     * @return array{insumo: Insumo, reenvio_detectado: bool, alterado: bool}
     */
    public function editar(int $usuarioId, int $fazendaId, int $insumoId, array $campos, string $chave): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($this->daChave($fazendaId, $chave, $insumoId)) {
            return ['insumo' => Insumo::where('id', $insumoId)->where('fazenda_id', $fazendaId)->firstOrFail(), 'reenvio_detectado' => true, 'alterado' => true];
        }

        $pedido = $this->pedido($campos);

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $insumoId, $pedido, $chave) {
                $insumo = Insumo::where('id', $insumoId)->where('fazenda_id', $fazendaId)->lockForUpdate()->first();
                if (! $insumo) {
                    throw new DomainException('Insumo não encontrado.');
                }

                $antes = [];
                $depois = [];
                foreach (self::CAMPOS as $campo) {
                    if (array_key_exists($campo, $pedido) && $pedido[$campo] !== $this->atual($insumo, $campo)) {
                        $antes[$campo] = $this->atual($insumo, $campo);
                        $depois[$campo] = $pedido[$campo];
                    }
                }
                if ($depois === []) {
                    // Concorrente que ganhou a trava com a mesma chave: reenvio, não "nada mudou".
                    $reenvio = $this->daChave($fazendaId, $chave, $insumoId);

                    return ['insumo' => $insumo, 'reenvio_detectado' => $reenvio, 'alterado' => $reenvio];
                }

                $depoisDeTudo = array_merge(array_combine(self::CAMPOS, array_map(fn (string $c) => $this->atual($insumo, $c), self::CAMPOS)), $depois);
                $this->conferirEmbalagem($depoisDeTudo);

                $gravar = $depois;
                // O quanto vem mudou (ou a embalagem saiu): o preço da embalagem deixou de valer.
                if (array_key_exists('quantidade_por_embalagem', $depois)) {
                    $gravar['preco_embalagem_referencia'] = null;
                }
                $insumo->update($gravar);

                $this->registrarEvento('insumo_cadastro_corrigido', $fazendaId, $chave, [
                    'tipo' => 'insumo_cadastro_corrigido', 'insumo_id' => $insumo->id, 'antes' => $antes, 'depois' => $depois, 'fazenda_id' => $fazendaId,
                ], $usuarioId);

                return ['insumo' => $insumo->fresh(), 'reenvio_detectado' => false, 'alterado' => true];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && $this->daChave($fazendaId, $chave, $insumoId)) {
                return ['insumo' => Insumo::where('id', $insumoId)->where('fazenda_id', $fazendaId)->firstOrFail(), 'reenvio_detectado' => true, 'alterado' => true];
            }
            throw $e;
        }
    }

    /** O reenvio: o evento de mesma chave tem de ser uma correção deste insumo, senão a chave é de outra operação. */
    private function daChave(int $fazendaId, string $chave, int $insumoId): bool
    {
        $evento = EventoDominio::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave.':evento')->first();
        if ($evento === null) {
            return false;
        }
        if ($evento->tipo !== 'insumo_cadastro_corrigido' || (int) ($evento->payload['insumo_id'] ?? 0) !== $insumoId) {
            throw new DomainException('A chave de reenvio já pertence a outra operação: nenhum efeito aplicado.');
        }

        return true;
    }

    /**
     * O corpo, sem tocar no banco: só os campos do Editar, cada um no formato que se grava.
     *
     * @param  array<string, mixed>  $campos
     * @return array<string, mixed>
     */
    private function pedido(array $campos): array
    {
        $pedido = [];
        foreach (self::CAMPOS as $campo) {
            if (! array_key_exists($campo, $campos)) {
                continue;
            }
            $valor = $campos[$campo];
            if ($campo === 'unidade') {
                if (! UnidadeDoInsumo::valida($valor === null ? null : (string) $valor)) {
                    throw new DomainException('Unidade inválida: use '.UnidadeDoInsumo::listaParaMensagem().'.');
                }
                $pedido[$campo] = (string) $valor;
            } elseif ($campo === 'quantidade_por_embalagem') {
                if ($valor !== null && ! is_numeric($valor)) {
                    throw new DomainException('Quanto vem em cada embalagem tem de ser um número.');
                }
                $pedido[$campo] = $valor === null ? null : round((float) $valor, 2);
            } else {
                $texto = $valor === null ? '' : trim((string) $valor);
                if (mb_strlen($texto) > self::EMBALAGEM_MAXIMA) {
                    throw new DomainException('O nome da embalagem pode ter no máximo '.self::EMBALAGEM_MAXIMA.' letras.');
                }
                $pedido[$campo] = $texto === '' ? null : $texto;
            }
        }

        return $pedido;
    }

    /** O valor gravado, no formato do pedido (o decimal vira número). */
    private function atual(Insumo $insumo, string $campo): mixed
    {
        $valor = $insumo->{$campo};

        return $campo === 'quantidade_por_embalagem' && $valor !== null ? round((float) $valor, 2) : $valor;
    }

    /** O nome, o plural e quanto vem em cada embalagem: os três ou nenhum, e o quanto vem maior que zero (LP20, LP38). */
    private function conferirEmbalagem(array $estado): void
    {
        $quanto = $estado['quantidade_por_embalagem'];
        if ($quanto !== null && $quanto <= 0) {
            throw new DomainException('Quanto vem em cada '.($estado['embalagem'] ?? 'embalagem').' tem de ser maior que zero.');
        }
        $preenchidos = count(array_filter([$estado['embalagem'], $estado['embalagem_plural'], $quanto], fn ($v) => $v !== null));
        if ($preenchidos !== 0 && $preenchidos !== 3) {
            throw new DomainException('Informe o nome da embalagem, o plural e quanto vem em cada uma.');
        }
    }
}
