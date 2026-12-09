<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// DA2/DA6 (etapa 3): pedido de exclusão dos dados, tratado pela agência.
class PedidoExclusao extends Model
{
    protected $table = 'pedidos_exclusao';

    protected $fillable = ['usuario_id', 'motivo', 'situacao'];

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class);
    }
}
