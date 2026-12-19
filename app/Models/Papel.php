<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * O papel de uma pessoa numa fazenda (DA11). Só `dono`, `gerente` e `vaqueiro` (pacote 7). `ativo` é `true` (ativo) ou nulo (encerrado), nunca `false`:
 * a UNIQUE (usuario_id, fazenda_id, ativo) deixa um papel ativo por pessoa e fazenda e guarda quantas linhas encerradas houver.
 * `encerrado_em` está preenchido se e só se `ativo` é nulo. A linha encerrada nunca se apaga.
 */
class Papel extends Model
{
    public const PAPEIS = ['dono', 'gerente', 'vaqueiro'];

    /** Quem opera a fazenda (DE2): lista fechada, não "qualquer papel ativo"; o papel novo só entra aqui por decisão. */
    public const QUEM_OPERA = ['dono', 'gerente'];

    /** Quem usa a tela de campo (LVQ1): quem opera e o vaqueiro. O vaqueiro não está no `QUEM_OPERA`. */
    public const NO_CAMPO = ['dono', 'gerente', 'vaqueiro'];

    public const MOTIVOS_DE_ENCERRAMENTO = ['tirado', 'saiu', 'fazenda_apagada', 'papel_alterado'];

    protected $table = 'papeis';

    protected $fillable = ['usuario_id', 'fazenda_id', 'papel', 'concedido_por_id', 'encerrado_em', 'encerrado_por_id', 'motivo_encerramento', 'ativo', 'convite_id'];

    protected $casts = [
        'encerrado_em' => 'datetime',
        'ativo' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saving(function (Papel $papel) {
            $dados = $papel->getAttributes();

            if (! in_array($dados['papel'] ?? null, self::PAPEIS, true)) {
                throw new LogicException('O papel na fazenda é dono, gerente ou vaqueiro.');
            }

            // Sem o campo, a coluna nasce com o padrão `true` (ativo).
            $ativo = array_key_exists('ativo', $dados) ? $dados['ativo'] : true;
            if ($ativo !== null && $ativo !== true && $ativo !== 1 && $ativo !== '1') {
                throw new LogicException('O papel está ativo (true) ou encerrado (nulo), nunca false.');
            }
            if (($ativo === null) !== (($dados['encerrado_em'] ?? null) !== null)) {
                throw new LogicException('O papel encerrado tem a data de encerramento, e só ele.');
            }

            $motivo = $dados['motivo_encerramento'] ?? null;
            if ($motivo !== null && ! in_array($motivo, self::MOTIVOS_DE_ENCERRAMENTO, true)) {
                throw new LogicException('Motivo de encerramento do papel desconhecido.');
            }
        });
    }

    /** @param  Builder<Papel>  $consulta */
    public function scopeAtivos(Builder $consulta): void
    {
        $consulta->where('ativo', true);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class);
    }

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    /** O convite que deu origem ao papel (nulo: o papel não veio de convite). */
    public function convite(): BelongsTo
    {
        return $this->belongsTo(Convite::class);
    }
}
