<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * O que a tela de campo manda (DE16): uma pesagem ou uma ocorrência. Passa pela validação de quem opera (`ValidacaoService`).
 * A situação muda só pelos serviços, sob a trava da linha; `rodada` soma 1 a cada volta para "A validar" (VC4).
 */
class EnvioCampo extends Model
{
    public const TIPOS = ['pesagem', 'ocorrencia'];

    public const SITUACOES = ['a_validar', 'validado', 'lancado', 'relato', 'juntado', 'descartado'];

    public const ALVOS = ['animal', 'lote', 'piquete', 'outro'];

    protected $table = 'envios_campo';

    protected $fillable = [
        'fazenda_id', 'usuario_id', 'tipo', 'chave_idempotencia', 'dia', 'conteudo', 'alvo_tipo', 'alvo_id', 'terminado_em',
        'situacao', 'rodada', 'resolvido_por', 'resolvido_em', 'motivo_descarte', 'texto', 'juntado_a_id', 'fato_tipo', 'fato_id',
    ];

    protected $casts = [
        'dia' => 'date:Y-m-d',
        'conteudo' => 'array',
        'terminado_em' => 'datetime',
        'resolvido_em' => 'datetime',
        'rodada' => 'integer',
    ];

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class);
    }

    public function resolvedor(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'resolvido_por');
    }

    public function fotos(): HasMany
    {
        return $this->hasMany(EnvioFoto::class, 'envio_id')->orderBy('ordem');
    }
}
