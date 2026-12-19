<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class Gta extends Model
{
    protected $table = 'gtas';

    protected $fillable = [
        'fazenda_id', 'animal_ids', 'destino', 'quantidade_declarada', 'valor_bruto',
        'status', 'data_emissao', 'data_conclusao', 'venda_id', 'chave_idempotencia', 'cancelada_em', 'motivo_cancelamento',
    ];

    protected $casts = [
        'animal_ids' => 'array',
        'valor_bruto' => 'decimal:2',
        'data_emissao' => 'datetime',
        'data_conclusao' => 'datetime',
        'cancelada_em' => 'datetime',
    ];

    protected static function booted(): void
    {
        // SCHEMA-CONTRATO-GTA.md §3 — INV-036: quantidade_declarada sempre
        // bate com os animal_ids de fato vinculados, verificado na criação.
        $regraQuantidade = function (self $gta) {
            if ($gta->quantidade_declarada !== count($gta->animal_ids ?? [])) {
                throw new LogicException(
                    'Gta.quantidade_declarada precisa bater exatamente com a quantidade de animal_ids vinculados (INV-036).'
                );
            }
        };

        // SCHEMA-CONTRATO-GTA.md §2/§5 — INV-037: status=concluida exige
        // venda_id preenchido.
        $regraConclusao = function (self $gta) {
            if ($gta->status === 'concluida' && $gta->venda_id === null) {
                throw new LogicException(
                    'Gta só pode ter status=concluida quando venda_id estiver preenchido (INV-037).'
                );
            }
        };

        // SCHEMA-CONTRATO-GTA.md §7, mudada no pacote 5 (DE18, LSV2): a concluída tem uma única saída, a volta a `emitida` com
        // `venda_id` e `data_conclusao` nulos (só o `DesfazerConclusaoGtaService` a faz); a cancelada, uma única saída, a volta a
        // `emitida` com o cancelamento apagado (só o `DesfazerCancelamentoGtaService`). Fora isso, as duas são terminais.
        $regraTerminal = function (self $gta) {
            $antes = $gta->getOriginal('status');
            if (! in_array($antes, ['concluida', 'cancelada'], true)) {
                return;
            }

            $soEstes = $antes === 'concluida' ? ['status', 'venda_id', 'data_conclusao'] : ['status', 'cancelada_em', 'motivo_cancelamento'];
            $volta = $gta->status === 'emitida'
                && $gta->venda_id === null && $gta->data_conclusao === null && $gta->cancelada_em === null && $gta->motivo_cancelamento === null
                && array_diff(array_keys($gta->getDirty()), array_merge($soEstes, ['updated_at'])) === [];

            if (! $volta) {
                throw new LogicException(
                    "Gta com status={$antes} é terminal — nenhuma alteração é permitida (só a volta a emitida pelo desfazer)."
                );
            }
        };

        // A cancelada tem o instante do cancelamento.
        $regraCancelamento = function (self $gta) {
            if ($gta->status === 'cancelada' && $gta->cancelada_em === null) {
                throw new LogicException('Gta só pode ter status=cancelada quando cancelada_em estiver preenchido.');
            }
        };

        static::creating($regraQuantidade);
        static::creating($regraConclusao);
        static::updating($regraConclusao);
        static::updating($regraCancelamento);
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
}
