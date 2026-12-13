<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use LogicException;

class Animal extends Model
{
    public const SEXO_MACHO = 'macho';

    public const SEXO_FEMEA = 'femea';

    public const SEXO_A_SEXAR = 'a_sexar';

    public const SEXOS = [self::SEXO_MACHO, self::SEXO_FEMEA, self::SEXO_A_SEXAR];

    public const FUNCAO_RUFIAO = 'rufiao';

    public const FUNCAO_TOURO = 'touro';

    public const FUNCOES_REPRODUTIVAS = [self::FUNCAO_RUFIAO, self::FUNCAO_TOURO];

    protected $table = 'animais';

    protected $fillable = ['fazenda_id', 'lote_id', 'custo_aquisicao', 'status', 'categoria', 'finalidade', 'data_saida', 'tipo_origem', 'mae_id', 'peso_nascimento', 'raca', 'sexo', 'nome', 'funcao_reprodutiva', 'piquete_id', 'data_entrada', 'identificacao', 'custo_e_estimativa'];

    protected $casts = [
        'data_saida' => 'date',
        'data_entrada' => 'date',
        'custo_aquisicao' => 'decimal:2',
        'peso_nascimento' => 'decimal:2',
        'custo_e_estimativa' => 'boolean',
    ];

    // E4 (DA10): todo animal tem custo_aquisicao, em lote ou não (zero vale:
    // Nascimento); o lote é livre. Formar lote não muda o custo. Guard de
    // aplicação, não DB CHECK (SQLite não aceita CHECK via ALTER TABLE).
    // Risco residual do mesmo tipo de INV-026: DB::table('animais')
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
            if ($animal->custo_aquisicao === null) {
                throw new LogicException('Animal precisa ter custo_aquisicao (zero vale), esteja em lote ou não.');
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

        // Marca de reprodução (DAc5, P3): nula, rufiao ou touro; só macho.
        // rufiao: categoria jovem (futuro rufião), adulto ou reprodutor.
        // touro: só jovem (futuro touro); no adulto, touro é a categoria
        // reprodutor.
        $guardaFuncao = function (self $animal) {
            $funcao = $animal->getAttribute('funcao_reprodutiva');
            if ($funcao === null) {
                return;
            }
            if (! in_array($funcao, self::FUNCOES_REPRODUTIVAS, true)) {
                throw new LogicException('Marca de reprodução deve ser rufiao ou touro.');
            }
            if ($animal->getAttribute('sexo') !== self::SEXO_MACHO) {
                throw new LogicException('A marca de reprodução é só de macho.');
            }
            $categoria = $animal->getAttribute('categoria');
            $permitidas = $funcao === self::FUNCAO_RUFIAO ? ['jovem', 'adulto', 'reprodutor'] : ['jovem'];
            if (! in_array($categoria, $permitidas, true)) {
                throw new LogicException("A marca {$funcao} não vale para a categoria ".($categoria ?? 'sem categoria').'.');
            }
        };

        static::creating($guardaFuncao);
        static::updating($guardaFuncao);

        // Lugar atual (DAp3): o piquete é da mesma fazenda do animal.
        $guardaPiquete = function (self $animal) {
            $piqueteId = $animal->getAttribute('piquete_id');
            if ($piqueteId === null) {
                return;
            }
            if ($animal->exists && ! $animal->isDirty(['piquete_id', 'fazenda_id'])) {
                return;
            }
            $fazendaDoPiquete = DB::table('piquetes')->where('id', $piqueteId)->value('fazenda_id');
            if ($fazendaDoPiquete !== null && (int) $fazendaDoPiquete !== (int) $animal->getAttribute('fazenda_id')) {
                throw new LogicException('O piquete do animal precisa ser da mesma fazenda dele.');
            }
        };

        static::creating($guardaPiquete);
        static::updating($guardaPiquete);

        static::updating(function (self $animal) {
            if ($animal->getOriginal('status') === 'transferido' && ! self::reabertoPeloDesfazerDaTransferencia($animal)) {
                throw new LogicException(
                    "Animal com status original 'transferido' é terminal — nenhuma alteração é permitida."
                );
            }
        });

        // E4-A2.09 (RB7, DE4): `trocado` é terminal como o `transferido`, com a mesma exceção única: o desfazer da troca.
        static::updating(function (self $animal) {
            if ($animal->getOriginal('status') === 'trocado' && ! self::reabertoPeloDesfazerDaTroca($animal)) {
                throw new LogicException(
                    "Animal com status original 'trocado' é terminal — só o desfazer da troca o reabre."
                );
            }
        });

        // E4 (DE4): `desfeito` é o animal cuja entrada foi desfeita (compra, nascimento, troca,
        // transferência, recebimento). Terminal como o `transferido`: ninguém o traz de volta (o
        // desfazer não se desfaz) nem o altera. A passagem de `ativo` para `desfeito` é permitida.
        static::updating(function (self $animal) {
            if ($animal->getOriginal('status') === 'desfeito') {
                throw new LogicException(
                    "Animal com status original 'desfeito' é terminal — nenhuma alteração é permitida."
                );
            }
        });
    }

    /**
     * INV-052 (E4-A2.08): a única exceção à terminalidade do `transferido`. O animal volta a `ativo` (com `data_saida` e `lote_id`
     * de antes) só quando a ÚLTIMA transferência dele, como origem, já tem a linha em `desfazeres`: o desfazer grava a linha antes de
     * reabrir os animais. A transferência seguinte (depois de um desfazer) é a última, e sem desfazer a linha não reabre.
     */
    private static function reabertoPeloDesfazerDaTransferencia(self $animal): bool
    {
        if ($animal->getAttribute('status') !== 'ativo' || array_diff(array_keys($animal->getDirty()), ['status', 'data_saida', 'lote_id', 'updated_at']) !== []) {
            return false;
        }

        $ultima = DB::table('transferencia_animal')->where('animal_origem_id', $animal->getKey())->orderByDesc('id')->value('transferencia_id');

        return $ultima !== null
            && DB::table('desfazeres')->where('tipo', 'transferencia')->where('registro_id', $ultima)->exists();
    }

    /**
     * A única exceção à terminalidade do `trocado` (E4-A2.09): o animal volta a `ativo` (sem `data_saida`) só quando a ÚLTIMA troca
     * em que ele saiu já tem a linha em `desfazeres`: o desfazer grava a linha antes de reabrir os animais. A troca seguinte (depois
     * de um desfazer) é a última, e sem desfazer a linha não reabre.
     */
    private static function reabertoPeloDesfazerDaTroca(self $animal): bool
    {
        if ($animal->getAttribute('status') !== 'ativo' || array_diff(array_keys($animal->getDirty()), ['status', 'data_saida', 'updated_at']) !== []) {
            return false;
        }

        $id = (int) $animal->getKey();
        foreach (DB::table('trocas_animais')->where('fazenda_id', $animal->getOriginal('fazenda_id'))->orderByDesc('id')->cursor() as $troca) {
            $saem = array_map(fn ($linha) => (int) ($linha['animal_id'] ?? 0), json_decode((string) $troca->saem, true) ?: []);
            if (in_array($id, $saem, true)) {
                return DB::table('desfazeres')->where('tipo', 'troca')->where('registro_id', $troca->id)->exists();
            }
        }

        return false;
    }

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    public function lote(): BelongsTo
    {
        return $this->belongsTo(Lote::class);
    }

    public function piquete(): BelongsTo
    {
        return $this->belongsTo(Piquete::class);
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
