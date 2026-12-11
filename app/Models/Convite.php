<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * O convite para a equipe de uma fazenda (DA14). O token nunca é guardado em claro, só o sha256 em `token_hash`.
 * `situacao` é `pendente`, `aceito` ou `cancelado`; "vencido" não é situação, sai de `expira_em`.
 */
class Convite extends Model
{
    public const PENDENTE = 'pendente';

    public const ACEITO = 'aceito';

    public const CANCELADO = 'cancelado';

    protected $table = 'convites';

    protected $fillable = [
        'fazenda_id', 'email', 'nome', 'papel', 'convidado_por_id', 'token_hash', 'expira_em', 'situacao',
        'aceito_por_id', 'aceito_em', 'cancelado_por_id', 'cancelado_em', 'reenviado_em', 'chave_idempotencia',
    ];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'expira_em' => 'datetime',
        'aceito_em' => 'datetime',
        'cancelado_em' => 'datetime',
        'reenviado_em' => 'datetime',
    ];

    /** @param  Builder<Convite>  $consulta */
    public function scopePendentes(Builder $consulta): void
    {
        $consulta->where('situacao', self::PENDENTE);
    }

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    public function convidadoPor(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'convidado_por_id');
    }

    public function vencido(?\DateTimeInterface $agora = null): bool
    {
        return $this->expira_em->lessThanOrEqualTo($agora ?? now());
    }
}
