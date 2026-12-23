<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class ConfiguracaoFazenda extends Model
{
    public const UNIDADES_AREA = ['alqueire_paulista', 'alqueire_mineiro', 'hectare', 'outra'];

    public const CAPACIDADES = ['media_ano', 'aguas_seca'];

    /** As idades do rebanho e os dias até a inseminação nascem preenchidos (PL1 = A, a exceção da INV-070). */
    public const PADRAO_IDADES = ['desmama_de_meses' => 6, 'desmama_ate_meses' => 10, 'boi_aos_meses' => 24, 'dias_ate_inseminar' => 45];

    protected $table = 'configuracoes_fazenda';

    // A fazenda sem linha gravada lê os mesmos números: `$linha ?? new ConfiguracaoFazenda`.
    protected $attributes = self::PADRAO_IDADES;

    protected $fillable = [
        'fazenda_id', 'unidade_area', 'unidade_area_nome', 'unidade_area_hectares',
        'capacidade_estacao', 'meses_seca', 'conta_bezerro', 'conta_jovem', 'valor_desmama_macho', 'valor_desmama_femea',
        'area_total_ha', 'area_pasto_ha', 'area_outras_ha', 'valor_propriedade', 'valor_propriedade_mes',
        'desmama_de_meses', 'desmama_ate_meses', 'boi_aos_meses', 'dias_ate_inseminar',
        'conta_bezerro_animais', 'conta_bezerro_cabecas', 'conta_jovem_animais', 'conta_jovem_cabecas',
    ];

    protected $casts = [
        'unidade_area_hectares' => 'decimal:4',
        'conta_bezerro' => 'decimal:2',
        'conta_jovem' => 'decimal:2',
        'valor_desmama_macho' => 'decimal:2',
        'valor_desmama_femea' => 'decimal:2',
        'area_total_ha' => 'decimal:6',
        'area_pasto_ha' => 'decimal:6',
        'area_outras_ha' => 'decimal:6',
        'valor_propriedade' => 'decimal:2',
        'desmama_de_meses' => 'integer',
        'desmama_ate_meses' => 'integer',
        'boi_aos_meses' => 'integer',
        'dias_ate_inseminar' => 'integer',
        'conta_bezerro_animais' => 'integer',
        'conta_bezerro_cabecas' => 'integer',
        'conta_jovem_animais' => 'integer',
        'conta_jovem_cabecas' => 'integer',
    ];

    // meses_seca: lista de 1 a 12, sempre lida como lista (ou nulo). Aceita
    // também o JSON já em texto, como a coluna guarda.
    protected function mesesSeca(): Attribute
    {
        return Attribute::make(
            get: function ($valor) {
                if ($valor === null) {
                    return null;
                }

                return is_array($valor) ? $valor : json_decode((string) $valor, true);
            },
            set: fn ($valor) => $valor === null || is_string($valor) ? $valor : json_encode(array_values($valor)),
        );
    }

    // DAp3 (Princípio 4b: anulável no banco, obrigatório por guarda). A guarda
    // olha o estado inteiro da linha, na criação e na atualização.
    protected static function booted(): void
    {
        $regra = function (self $c) {
            self::guardaUnidade($c);
            self::guardaCapacidade($c);
            foreach (['conta_bezerro', 'conta_jovem'] as $campo) {
                self::guardaConta($campo, $c->getAttributes()[$campo] ?? null);
            }
        };
        static::creating($regra);
        static::updating($regra);
    }

    private static function guardaUnidade(self $c): void
    {
        $unidade = $c->getAttribute('unidade_area');
        $nome = $c->getAttributes()['unidade_area_nome'] ?? null;
        $hectares = $c->getAttributes()['unidade_area_hectares'] ?? null;
        $nomeVazio = $nome === null || $nome === '';

        if ($unidade !== null && ! in_array($unidade, self::UNIDADES_AREA, true)) {
            throw new LogicException('Unidade de área inválida: use '.implode(', ', self::UNIDADES_AREA).'.');
        }
        if ($unidade === 'outra') {
            if ($nomeVazio || $hectares === null || ! is_numeric($hectares) || (float) $hectares <= 0) {
                throw new LogicException('Informe o nome da unidade e quantos hectares ela tem.');
            }

            return;
        }
        if (! $nomeVazio || $hectares !== null) {
            throw new LogicException('O nome e os hectares da unidade só valem para a unidade "outra".');
        }
    }

    private static function guardaCapacidade(self $c): void
    {
        $estacao = $c->getAttribute('capacidade_estacao');
        $meses = $c->meses_seca;

        if ($estacao !== null && ! in_array($estacao, self::CAPACIDADES, true)) {
            throw new LogicException('Estação da capacidade inválida: use media_ano ou aguas_seca.');
        }
        if ($estacao === 'aguas_seca') {
            $valido = is_array($meses) && count($meses) >= 1 && count($meses) <= 11
                && count($meses) === count(array_unique($meses))
                && collect($meses)->every(fn ($m) => is_int($m) && $m >= 1 && $m <= 12);
            if (! $valido) {
                throw new LogicException('Marque de 1 a 11 meses de seca.');
            }

            return;
        }
        if ($meses !== null && $meses !== []) {
            throw new LogicException('Os meses de seca só valem com a capacidade águas e seca.');
        }
    }

    private static function guardaConta(string $campo, mixed $valor): void
    {
        if ($valor === null) {
            return;
        }
        if (! is_numeric($valor) || (float) $valor < 0 || (float) $valor > 1 || abs((float) $valor * 100 - round((float) $valor * 100)) > 1e-6) {
            throw new LogicException("Use um número de 0 a 1, como 0,5 ({$campo}).");
        }
    }

    /**
     * A proporção [animais, cabeças] de um decimal de 0 a 1, com duas casas: as escolhas a um toque e, para o resto, 100 animais
     * e o valor × 100 em cabeças, reduzidos pelo máximo divisor comum. A mesma regra da migração 520004.
     *
     * @return array{int, int}
     */
    public static function proporcaoDoDecimal(float $decimal): array
    {
        $centesimos = (int) round($decimal * 100);
        $aUmToque = [100 => [1, 1], 75 => [4, 3], 67 => [3, 2], 50 => [2, 1], 33 => [3, 1], 25 => [4, 1]];
        if (isset($aUmToque[$centesimos])) {
            return $aUmToque[$centesimos];
        }
        [$a, $b] = [100, $centesimos];
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return [intdiv(100, $a), intdiv($centesimos, $a)];
    }

    /** O valor de desmama do sexo nas Configurações (`null`: não informado, ou sexo sem valor). */
    public function valorDeDesmama(?string $sexo): ?float
    {
        $valor = match ($sexo) {
            Animal::SEXO_MACHO => $this->valor_desmama_macho,
            Animal::SEXO_FEMEA => $this->valor_desmama_femea,
            default => null,
        };

        return $valor === null ? null : (float) $valor;
    }

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }
}
