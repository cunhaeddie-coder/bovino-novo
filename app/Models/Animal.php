<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class Animal extends Model
{
    public const SEXO_MACHO = 'macho';

    public const SEXO_FEMEA = 'femea';

    public const SEXO_A_SEXAR = 'a_sexar';

    public const SEXOS = [self::SEXO_MACHO, self::SEXO_FEMEA, self::SEXO_A_SEXAR];

    protected $table = 'animais';

    protected $fillable = ['fazenda_id', 'lote_id', 'custo_aquisicao', 'status', 'categoria', 'finalidade', 'data_saida', 'tipo_origem', 'mae_id', 'peso_nascimento', 'raca', 'sexo'];

    protected $casts = [
        'data_saida' => 'date',
        'custo_aquisicao' => 'decimal:2',
        'peso_nascimento' => 'decimal:2',
    ];

    // SCHEMA-CONTRATO-COMPRA.md §5 — pelo menos um entre lote_id e
    // custo_aquisicao (DA11, passo 0): os dois juntos são aceitos, porque a
    // migração do item 4 grava custo no animal de lote; nunca os dois nulos.
    // Guard de aplicação (não DB CHECK — SQLite não aceita CHECK via ALTER
    // TABLE em coluna existente, e um guard que só existisse em MySQL
    // reproduziria exatamente o ponto cego que o Princípio 4b existe pra
    // evitar). Risco residual do mesmo tipo de INV-026: DB::table('animais')
    // ->insert()/->update() cru ainda contorna isto.
    //
    // SCHEMA-CONTRATO-TRANSFERENCIA-FAZENDA.md §3 / INV-052 — diferente de
    // 'vendido'/'morto' (sem guard de model, reabertos de propósito por
    // VendaService::corrigir()), 'transferido' não tem nenhum mecanismo de
    // correção nesta rodada — por isso o guard de terminalidade aqui é real,
    // mesmo idioma já usado em Gta/SeparacaoVenda/Negociacao/OrdemFrete,
    // aplicado a Animal pela primeira vez.
    protected static function booted(): void
    {
        $regra = function (self $animal) {
            if ($animal->lote_id === null && $animal->custo_aquisicao === null) {
                throw new LogicException(
                    'Animal precisa ter pelo menos um entre lote_id e custo_aquisicao — nunca nenhum dos dois.'
                );
            }
        };

        static::creating($regra);
        static::updating($regra);

        // Sexo: só macho, femea ou a_sexar (anulável no banco não existe: o
        // padrão do banco é a_sexar; a guarda recusa qualquer outro valor).
        $guardaSexo = function (self $animal) {
            // Campo omitido vale (o banco aplica a_sexar); campo presente com
            // null, '' ou valor fora dos três é recusado.
            if (! array_key_exists('sexo', $animal->getAttributes())) {
                return;
            }
            if (! in_array($animal->getAttribute('sexo'), self::SEXOS, true)) {
                throw new LogicException('Sexo do animal deve ser macho, femea ou a_sexar.');
            }
        };

        static::creating($guardaSexo);
        static::updating($guardaSexo);

        static::updating(function (self $animal) {
            if ($animal->getOriginal('status') === 'transferido') {
                throw new LogicException(
                    "Animal com status original 'transferido' é terminal — nenhuma alteração é permitida."
                );
            }
        });
    }

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    public function lote(): BelongsTo
    {
        return $this->belongsTo(Lote::class);
    }

    public function mae(): BelongsTo
    {
        return $this->belongsTo(Animal::class, 'mae_id');
    }

    public function itensDeCompra(): HasMany
    {
        return $this->hasMany(CompraItem::class);
    }
}
