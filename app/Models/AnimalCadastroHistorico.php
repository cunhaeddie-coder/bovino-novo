<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// DA7 — trilha do "completar dados" do animal: quem mudou, quando, e o antes
// e o depois de cada animal. Write-only de auditoria, sem guarda de domínio.
class AnimalCadastroHistorico extends Model
{
    protected $table = 'animal_cadastro_historico';

    protected $fillable = ['fazenda_id', 'usuario_id', 'alteracoes', 'chave_idempotencia'];

    protected $casts = [
        'alteracoes' => 'array',
    ];

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class);
    }
}
