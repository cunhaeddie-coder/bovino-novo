<?php

namespace App\Services\Painel;

use App\Models\Animal;
use App\Services\Acesso;
use App\Services\Pastagem\AvisosDaPastagem;
use App\Services\Rebanho\PendenciasDoRebanho;
use App\Support\HojeDaFazenda;
use Illuminate\Support\Facades\DB;

/**
 * DAp2 — o Painel, primeira parte: os avisos de cada módulo, só os que têm algo
 * a mostrar. Só leitura: cada bloco lê o módulo dono e nunca grava. Os textos
 * ficam no site. Isolamento por Fazenda igual a todo Service de domínio (INV-029).
 */
class PainelDaFazenda
{
    public function __construct(private readonly AvisosDaPastagem $pastagem) {}

    /** @return array{avisos: list<array<string, mixed>>} */
    public function de(int $usuarioId, int $fazendaId): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        $avisos = [];
        foreach ([$this->dadosACompletar($fazendaId), $this->contasPendentes($fazendaId), $this->enviosAValidar($fazendaId)] as $aviso) {
            if ($aviso !== null) {
                $avisos[] = $aviso;
            }
        }

        // Depois dos dois acima: os avisos da Pastagem (DAp8), os mesmos da rota do Manejo.
        return ['avisos' => [...$avisos, ...$this->pastagem->de($usuarioId, $fazendaId)]];
    }

    /** Pacote 7 (DE16): os envios do campo que esperam validação. O texto ("lançamentos do campo") fica no site. */
    private function enviosAValidar(int $fazendaId): ?array
    {
        $quantidade = DB::table('envios_campo')->where('fazenda_id', $fazendaId)->where('situacao', 'a_validar')->count();

        return $quantidade > 0 ? ['tipo' => 'envios_a_validar', 'quantidade' => $quantidade] : null;
    }

    /** A mesma conta do filtro `pendente=1` de AnimalController::index. */
    private function dadosACompletar(int $fazendaId): ?array
    {
        $quantidade = Animal::where('fazenda_id', $fazendaId)->where('status', 'ativo')
            ->where(fn ($q) => $q->where('sexo', Animal::SEXO_A_SEXAR)->orWhereNull('categoria')
                ->orWhere(fn ($valor) => PendenciasDoRebanho::valorPendente($valor)))
            ->count();

        return $quantidade > 0 ? ['tipo' => 'dados_a_completar', 'quantidade' => $quantidade] : null;
    }

    /** A mesma consulta da aba "Pendentes": formas de pagamento da fazenda sem pagamento e sem cancelamento (`FormaPagamento::scopePendentes`, LC8). Vencida: vencimento antes de hoje. */
    private function contasPendentes(int $fazendaId): ?array
    {
        $hoje = HojeDaFazenda::de($fazendaId)->data();
        $conta = DB::table('formas_pagamento')
            ->join('obrigacoes_financeiras', 'obrigacoes_financeiras.id', '=', 'formas_pagamento.obrigacao_financeira_id')
            ->where('obrigacoes_financeiras.fazenda_id', $fazendaId)
            ->whereNull('formas_pagamento.pago_em')
            ->whereNull('formas_pagamento.cancelada_em')
            ->selectRaw('COUNT(*) as quantidade')
            ->selectRaw('COALESCE(SUM(CASE WHEN formas_pagamento.vencimento < ? THEN 1 ELSE 0 END), 0) as vencidas', [$hoje])
            ->first();

        $quantidade = (int) $conta->quantidade;

        return $quantidade > 0
            ? ['tipo' => 'contas_pendentes', 'quantidade' => $quantidade, 'vencidas' => (int) $conta->vencidas]
            : null;
    }
}
