<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class Notificacao extends Model
{
    protected $table = 'notificacoes';

    protected $fillable = ['usuario_id', 'para_administrador', 'tipo', 'mensagem', 'sugestao_id', 'conversa_suporte_id', 'lida_em', 'fazenda_id', 'link', 'chave_do_aviso'];

    protected $casts = [
        'para_administrador' => 'boolean',
        'lida_em' => 'datetime',
    ];

    // SCHEMA-CONTRATO-SUPORTE-SUGESTOES-ADMIN.md §3 — INV-066:
    // para_administrador/usuario_id mutuamente coerentes; sugestao_id/
    // conversa_suporte_id mutuamente exclusivos (mesmo padrão de
    // ObrigacaoFinanceira::booted()). Etapa 5 (AVI1): o aviso sem sugestão e
    // sem conversa vale quando tem a chave_do_aviso.
    protected static function booted(): void
    {
        $regra = function (self $notificacao) {
            if ($notificacao->para_administrador && $notificacao->usuario_id !== null) {
                throw new LogicException('Notificacao para_administrador=true nunca pode ter usuario_id preenchido.');
            }
            if (! $notificacao->para_administrador && $notificacao->usuario_id === null) {
                throw new LogicException('Notificacao para_administrador=false precisa de usuario_id preenchido.');
            }

            $temSugestao = $notificacao->sugestao_id !== null;
            $temConversaSuporte = $notificacao->conversa_suporte_id !== null;
            if ($temSugestao && $temConversaSuporte) {
                throw new LogicException('Notificacao não pode ter sugestao_id e conversa_suporte_id ao mesmo tempo.');
            }
            if (! $temSugestao && ! $temConversaSuporte && blank($notificacao->chave_do_aviso)) {
                throw new LogicException('Notificacao precisa de sugestao_id, conversa_suporte_id ou chave_do_aviso.');
            }
        };

        static::creating($regra);
        static::updating($regra);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class);
    }

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    public function sugestao(): BelongsTo
    {
        return $this->belongsTo(Sugestao::class);
    }

    public function conversaSuporte(): BelongsTo
    {
        return $this->belongsTo(ConversaSuporte::class);
    }
}
