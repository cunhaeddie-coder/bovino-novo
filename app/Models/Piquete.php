<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class Piquete extends Model
{
    public const SITUACOES_MANUAIS = ['reforma', 'vedado', 'queimado'];

    public const UNIDADES_TAMANHO = ['alqueire_paulista', 'alqueire_mineiro', 'hectare', 'outra'];

    protected $table = 'piquetes';

    protected $fillable = [
        'fazenda_id', 'nome', 'dias_descanso',
        'tamanho', 'tamanho_unidade', 'tamanho_hectares_por_unidade', 'tamanho_unidade_nome',
        'tipo_pastagem_id', 'capacidade_media', 'capacidade_aguas', 'capacidade_seca', 'dias_uso',
        'situacao_manual', 'situacao_manual_desde', 'observacao', 'arquivado_em',
    ];

    // DAp3 (Princípio 4b): tudo anulável no banco, a guarda exige o conjunto.
    // Olha o estado inteiro da linha, na criação e na atualização.
    protected static function booted(): void
    {
        $regra = function (self $p) {
            $a = $p->getAttributes();

            $situacao = $a['situacao_manual'] ?? null;
            $desde = $a['situacao_manual_desde'] ?? null;
            if ($situacao !== null && ! in_array($situacao, self::SITUACOES_MANUAIS, true)) {
                throw new LogicException('Situação à mão inválida: use reforma, vedado ou queimado.');
            }
            if (($situacao === null) !== ($desde === null)) {
                throw new LogicException('A situação à mão e a data em que começou andam juntas.');
            }

            $tamanho = $a['tamanho'] ?? null;
            $unidade = $a['tamanho_unidade'] ?? null;
            $hectares = $a['tamanho_hectares_por_unidade'] ?? null;
            if (($tamanho === null) !== ($unidade === null) || ($unidade === null) !== ($hectares === null)) {
                throw new LogicException('O tamanho, a unidade e os hectares por unidade andam juntos.');
            }
            if ($unidade !== null && ! in_array($unidade, self::UNIDADES_TAMANHO, true)) {
                throw new LogicException('Unidade do tamanho inválida.');
            }
            $nomeUnidade = $a['tamanho_unidade_nome'] ?? null;
            if ($nomeUnidade !== null && $nomeUnidade !== '' && $unidade !== 'outra') {
                throw new LogicException('O nome da unidade só vale para a unidade "outra".');
            }
        };
        static::creating($regra);
        static::updating($regra);
    }

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    public function tipoPastagem(): BelongsTo
    {
        return $this->belongsTo(TipoPastagem::class, 'tipo_pastagem_id');
    }

    public function trocasComoOrigem(): HasMany
    {
        return $this->hasMany(TrocaPiquete::class, 'piquete_origem_id');
    }

    public function trocasComoDestino(): HasMany
    {
        return $this->hasMany(TrocaPiquete::class, 'piquete_destino_id');
    }
}
