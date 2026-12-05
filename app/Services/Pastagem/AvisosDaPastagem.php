<?php

namespace App\Services\Pastagem;

use App\Models\Animal;
use App\Models\Piquete;
use App\Models\Usuario;
use DomainException;

/**
 * Os avisos da Pastagem (DAp8, contrato fechado em 04/12/2026). Só leitura:
 * usa a leitura em lote dos piquetes (situação e ocupação da DAp6) e não
 * refaz conta. Ordem: pelo tipo (hora_de_tirar, acima_da_capacidade,
 * disponivel, sem_piquete) e, dentro do tipo, pelo nome do piquete.
 */
class AvisosDaPastagem
{
    /** @return list<array<string, mixed>> */
    public function de(int $usuarioId, int $fazendaId): array
    {
        if (! Usuario::findOrFail($usuarioId)->temRelacaoComFazenda($fazendaId)) {
            throw new DomainException("Operação recusada: usuário sem relação com a Fazenda {$fazendaId}.");
        }

        $piquetes = Piquete::where('fazenda_id', $fazendaId)->whereNull('arquivado_em')->orderBy('nome')->orderBy('id')->get();
        $itens = LeituraDoPiquete::itens($fazendaId, $piquetes);

        $horaDeTirar = $acima = $disponivel = [];
        foreach ($itens as $item) {
            $situacao = $item['situacao'];
            $ocupacao = $item['ocupacao'];

            if ($situacao['codigo'] === 'em_uso' && $item['dias_uso'] !== null && $situacao['dias'] > $item['dias_uso']) {
                $horaDeTirar[] = [
                    'tipo' => 'hora_de_tirar', 'piquete_id' => $item['id'], 'nome' => $item['nome'],
                    'dias_em_uso' => $situacao['dias'], 'dias_uso' => $item['dias_uso'], 'por_lote' => $ocupacao['por_lote'],
                ];
            }
            if ($ocupacao['acima']) {
                $acima[] = [
                    'tipo' => 'acima_da_capacidade', 'piquete_id' => $item['id'], 'nome' => $item['nome'],
                    'cabecas_adultas' => $ocupacao['cabecas_adultas'], 'capacidade_hoje' => $ocupacao['capacidade_hoje'],
                ];
            }
            // Disponível depois de usado: a leitura dá `desde` (o dia em que esvaziou) só para quem já recebeu gado.
            if ($situacao['codigo'] === 'disponivel' && $situacao['desde'] !== null && $situacao['prazo'] !== null) {
                $disponivel[] = [
                    'tipo' => 'disponivel', 'piquete_id' => $item['id'], 'nome' => $item['nome'],
                    'dias_vazio' => $situacao['dias'], 'dias_descanso' => $situacao['prazo'],
                ];
            }
        }

        $avisos = [...$horaDeTirar, ...$acima, ...$disponivel];

        if ($piquetes->isNotEmpty()) {
            $soltos = Animal::where('fazenda_id', $fazendaId)->where('status', 'ativo')->whereNull('piquete_id')->count();
            if ($soltos > 0) {
                $avisos[] = ['tipo' => 'sem_piquete', 'quantidade' => $soltos];
            }
        }

        return $avisos;
    }
}
