<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * O registro de todo desfazer da etapa 4 (DE3): uma linha por desfazer, na tabela `desfazeres`.
 * O "uma vez" é o `UNIQUE(tipo, registro_id, ocorrencia)` do banco (ocorrencia 1, ou o número do
 * pagamento desfeito) e o reenvio é o `UNIQUE(fazenda_id, chave_idempotencia)`. A linha é um fato:
 * nasce e não muda nem se apaga. A guarda confere o `tipo` na lista e o registro na mesma fazenda.
 */
class Desfazer extends Model
{
    public const UPDATED_AT = null;

    /** Cada pacote seguinte acrescenta os seus. @var list<string> */
    public const TIPOS = ['compra', 'pagamento', 'venda', 'evento_saude', 'consumo_insumo', 'nascimento', 'desmama', 'morte', 'reclassificacao_categoria', 'reclassificacao_finalidade', 'transferencia', 'troca', 'marcacao_cio', 'confirmacao_prenhez', 'protocolo_reprodutivo', 'producao_leiteira', 'arrendamento', 'arrendamento_encerramento', 'sessao_pesagem', 'lote_operacao', 'conversao_insumo', 'gta_conclusao', 'gta_cancelamento', 'separacao_cancelamento', 'frete_contratacao', 'idade_informada', 'lancamento_carteira'];

    protected $table = 'desfazeres';

    protected $fillable = ['fazenda_id', 'tipo', 'registro_id', 'ocorrencia', 'usuario_id', 'motivo', 'detalhe', 'chave_idempotencia'];

    protected $casts = [
        'detalhe' => 'array',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $desfazer) {
            if (! in_array($desfazer->tipo, self::TIPOS, true)) {
                throw new LogicException('Desfazer.tipo precisa estar na lista de tipos (recebido: '.($desfazer->tipo ?? 'nulo').').');
            }
            if (self::fazendaDoRegistro($desfazer->tipo, (int) $desfazer->registro_id, (int) $desfazer->fazenda_id) !== (int) $desfazer->fazenda_id) {
                throw new LogicException('O registro desfeito precisa existir e ser da mesma fazenda do desfazer.');
            }
        });
        static::updating(function () {
            throw new LogicException('Desfazer é um fato: não se altera depois de criado.');
        });
        static::deleting(function () {
            throw new LogicException('Desfazer é um fato: não se apaga.');
        });
    }

    /**
     * A fazenda dona do registro de cada tipo; nulo se o registro não existe. O lançamento da Carteira é do titular, não de uma
     * fazenda: vale a do desfazer, se ela é do titular da conta.
     */
    private static function fazendaDoRegistro(string $tipo, int $registroId, int $fazendaDoDesfazer): ?int
    {
        $fazenda = match ($tipo) {
            'compra' => DB::table('compras')->where('id', $registroId)->value('fazenda_id'),
            'pagamento' => DB::table('formas_pagamento')
                ->join('obrigacoes_financeiras', 'obrigacoes_financeiras.id', '=', 'formas_pagamento.obrigacao_financeira_id')
                ->where('formas_pagamento.id', $registroId)->value('obrigacoes_financeiras.fazenda_id'),
            'venda' => DB::table('vendas')->where('id', $registroId)->value('fazenda_id'),
            'evento_saude' => DB::table('eventos_saude')->where('id', $registroId)->value('fazenda_id'),
            'consumo_insumo' => DB::table('consumos_insumo')->where('id', $registroId)->value('fazenda_id'),
            'nascimento' => DB::table('nascimentos')->where('id', $registroId)->value('fazenda_id'),
            'desmama' => DB::table('desmamas')->where('id', $registroId)->value('fazenda_id'),
            'morte' => DB::table('mortes')->where('id', $registroId)->value('fazenda_id'),
            'reclassificacao_categoria' => DB::table('reclassificacoes_categoria')->where('id', $registroId)->value('fazenda_id'),
            'reclassificacao_finalidade' => DB::table('reclassificacoes_finalidade')->where('id', $registroId)->value('fazenda_id'),
            'transferencia' => DB::table('transferencias_fazenda')->where('id', $registroId)->value('fazenda_origem_id'),
            'troca' => DB::table('trocas_animais')->where('id', $registroId)->value('fazenda_id'),
            'marcacao_cio' => DB::table('marcacoes_cio')->where('id', $registroId)->value('fazenda_id'),
            'confirmacao_prenhez' => DB::table('confirmacoes_prenhez')->where('id', $registroId)->value('fazenda_id'),
            'protocolo_reprodutivo' => DB::table('protocolos_reprodutivos')->where('id', $registroId)->value('fazenda_id'),
            'producao_leiteira' => DB::table('producoes_leiteiras')->where('id', $registroId)->value('fazenda_id'),
            'arrendamento' => DB::table('arrendamentos')->where('id', $registroId)->value('fazenda_id'),
            'arrendamento_encerramento' => DB::table('encerramentos_arrendamento')->where('id', $registroId)->value('fazenda_id'),
            'sessao_pesagem' => DB::table('sessoes_pesagem')->where('id', $registroId)->value('fazenda_id'),
            'lote_operacao' => DB::table('lote_operacoes')->where('id', $registroId)->value('fazenda_id'),
            'conversao_insumo' => DB::table('conversoes_insumo')->where('id', $registroId)->value('fazenda_id'),
            'gta_conclusao', 'gta_cancelamento' => DB::table('gtas')->where('id', $registroId)->value('fazenda_id'),
            'separacao_cancelamento' => DB::table('separacoes_venda')->where('id', $registroId)->value('fazenda_id'),
            'frete_contratacao' => DB::table('ordens_frete')->where('id', $registroId)->value('fazenda_id'),
            'idade_informada' => DB::table('informacoes_de_idade')->where('id', $registroId)->value('fazenda_id'),
            'lancamento_carteira' => DB::table('lancamentos')->join('contas', 'contas.id', '=', 'lancamentos.conta_id')
                ->join('fazendas', 'fazendas.titular_id', '=', 'contas.titular_id')
                ->where('lancamentos.id', $registroId)->where('fazendas.id', $fazendaDoDesfazer)->value('fazendas.id'),
        };

        return $fazenda === null ? null : (int) $fazenda;
    }

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    // A compra desfeita (`tipo` compra): o leitor da origem da conta que volta (E4-A1.12).
    public function compra(): BelongsTo
    {
        return $this->belongsTo(Compra::class, 'registro_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class);
    }
}
