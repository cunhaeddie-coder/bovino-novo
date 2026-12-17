<?php

namespace App\Console\Commands;

use App\Services\ArrendamentoService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

// PA13: os contratos de arrendamento lançados antes do pacote 3 (valor_parcela nulo) ficaram sem as parcelas que faltam,
// porque o botão de gerar acabou. Sem --aplicar só lista; com ele completa, uma vez (rodar de novo não muda nada).
#[Signature('arrendamentos:completar-parcelas {--aplicar : Grava as parcelas que faltam (sem isso, só lista)}')]
#[Description('Completa as parcelas que faltam nos contratos de arrendamento antigos, com a divisão antiga e o vencimento sem estouro (sem --aplicar, só lista)')]
class CompletarParcelasArrendamento extends Command
{
    public function handle(ArrendamentoService $arrendamentos): int
    {
        $aplicar = (bool) $this->option('aplicar');
        $contratos = $arrendamentos->completarParcelas($aplicar);

        if ($contratos === []) {
            $this->info('Nenhum contrato de arrendamento com parcelas faltando.');

            return self::SUCCESS;
        }

        $total = 0;
        foreach ($contratos as $c) {
            $numeros = array_column($c['faltam'], 'numero_parcela');
            $total += count($numeros);
            $quem = $c['registrado_por'] === null ? 'sem usuário no evento' : "registrado pelo usuário {$c['registrado_por']}";
            $this->line("Contrato {$c['arrendamento_id']} (fazenda {$c['fazenda_id']}, {$quem}): tinha {$c['tinha']}, ".($aplicar ? 'criada(s)' : 'faltam').' as parcelas '.implode(', ', $numeros).'.');
            if ($c['encerrado_em'] !== null) {
                $this->line("    encerrado em {$c['encerrado_em']}: só as que vencem até esse dia");
            }
            foreach ($c['faltam'] as $f) {
                $this->line(sprintf('    parcela %d: R$ %s, vence em %s', $f['numero_parcela'], number_format($f['valor'], 2, ',', '.'), $f['vencimento']));
            }
        }

        if ($aplicar) {
            $this->info("{$total} parcela(s) criada(s) em ".count($contratos).' contrato(s).');
        } else {
            $this->warn("{$total} parcela(s) faltando em ".count($contratos).' contrato(s). Nada foi gravado; rode com --aplicar para completar.');
        }

        return self::SUCCESS;
    }
}
