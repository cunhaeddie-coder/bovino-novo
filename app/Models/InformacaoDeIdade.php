<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * A idade informada (DN1): a operação, com os animais em `informacao_idade_animais`. Imutável: o desfazer é um fato novo, na
 * tabela `desfazeres`, com o tipo `TIPO_DESFAZER`.
 */
class InformacaoDeIdade extends Model
{
    public const ORIGENS = ['compra', 'troca', 'rebanho_existente', 'correcao', 'informar'];

    public const TIPO_DESFAZER = 'idade_informada';

    protected $table = 'informacoes_de_idade';

    protected $fillable = ['fazenda_id', 'usuario_id', 'origem', 'dia', 'chave_idempotencia'];

    protected $casts = [
        'dia' => 'date',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $informacao) {
            if (! in_array($informacao->origem, self::ORIGENS, true)) {
                throw new LogicException('InformacaoDeIdade.origem precisa ser uma de: '.implode(', ', self::ORIGENS).'.');
            }
        });
        static::updating(function () {
            throw new LogicException('A idade informada é um fato: não se altera depois de criada.');
        });
        static::deleting(function () {
            throw new LogicException('A idade informada é um fato: não se apaga.');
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

    public function animais(): HasMany
    {
        return $this->hasMany(InformacaoIdadeAnimal::class, 'informacao_id');
    }
}
