<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class SeparacaoVenda extends Model
{
    protected $table = 'separacoes_venda';

    protected $fillable = [
        'fazenda_id', 'animal_ids', 'valor_total',
        'status', 'data_separacao', 'data_conclusao', 'venda_id', 'chave_idempotencia',
        'valor_final', 'comprador', 'gta_id', 'cancelada_em', 'motivo_cancelamento',
    ];

    protected $casts = [
        'animal_ids' => 'array',
        'valor_total' => 'decimal:2',
        'data_separacao' => 'datetime',
        'data_conclusao' => 'datetime',
        'valor_final' => 'decimal:2',
        'cancelada_em' => 'datetime',
    ];

    protected static function booted(): void
    {
        // SCHEMA-CONTRATO-SEPARACAO-VENDA.md §2 — status=concluida exige
        // venda_id preenchido (mesmo formato de INV-034/INV-037).
        $regraConclusao = function (self $separacao) {
            if ($separacao->status === 'concluida' && $separacao->venda_id === null) {
                throw new LogicException(
                    'SeparacaoVenda só pode ter status=concluida quando venda_id estiver preenchido.'
                );
            }
        };

        // SCHEMA-CONTRATO-SEPARACAO-VENDA.md §7, mudada no pacote 5 (DE18, LSV2, SV1 e SV4 = A): os estados são `aberta`,
        // `concluida`, `cancelada` e `virou_gta`. `concluida` e `virou_gta` são terminais; `cancelada` tem uma única saída, a volta a
        // `aberta` com o cancelamento apagado (só o `DesfazerCancelamentoSeparacaoService`).
        $regraTerminal = function (self $separacao) {
            $antes = $separacao->getOriginal('status');
            if (in_array($antes, ['concluida', 'virou_gta'], true)) {
                throw new LogicException(
                    "SeparacaoVenda com status={$antes} é terminal — nenhuma alteração é permitida."
                );
            }
            if ($antes === 'cancelada') {
                $volta = $separacao->status === 'aberta' && $separacao->cancelada_em === null && $separacao->motivo_cancelamento === null
                    && array_diff(array_keys($separacao->getDirty()), ['status', 'cancelada_em', 'motivo_cancelamento', 'updated_at']) === [];
                if (! $volta) {
                    throw new LogicException(
                        'SeparacaoVenda com status=cancelada é terminal — nenhuma alteração é permitida (só a volta a aberta pelo desfazer).'
                    );
                }
            }
        };

        $regraDosEstados = function (self $separacao) {
            if ($separacao->status === 'cancelada' && $separacao->cancelada_em === null) {
                throw new LogicException('SeparacaoVenda só pode ter status=cancelada quando cancelada_em estiver preenchido.');
            }
            if ($separacao->status === 'virou_gta' && $separacao->gta_id === null) {
                throw new LogicException('SeparacaoVenda só pode ter status=virou_gta quando gta_id estiver preenchido.');
            }
        };

        static::creating($regraConclusao);
        static::updating($regraConclusao);
        static::creating($regraDosEstados);
        static::updating($regraDosEstados);
        static::updating($regraTerminal);
    }

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    public function venda(): BelongsTo
    {
        return $this->belongsTo(Venda::class);
    }

    public function gta(): BelongsTo
    {
        return $this->belongsTo(Gta::class);
    }
}
