<?php

namespace App\Models;

use App\Models\Builders\FatoImutavelBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class ConfiguracaoFazendaHistorico extends Model
{
    protected $table = 'configuracao_fazenda_historico';

    public const UPDATED_AT = null;

    protected $fillable = ['fazenda_id', 'usuario_id', 'assunto', 'alteracoes', 'chave_idempotencia'];

    protected $casts = ['alteracoes' => 'array'];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('Histórico da configuração é um fato: não se altera depois de criado.');
        });
        static::deleting(function () {
            throw new LogicException('Histórico da configuração é um fato: não se apaga.');
        });
    }

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class);
    }

    public function newEloquentBuilder($query): Builder
    {
        return new FatoImutavelBuilder($query);
    }
}
