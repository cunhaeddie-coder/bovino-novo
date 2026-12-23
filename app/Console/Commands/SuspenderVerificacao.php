<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\AchaTitularEEquipe;
use App\Services\SuspensaoDaVerificacao;
use App\Support\MotivoDaSuspensao;
use DomainException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

// DQ13-R: a equipe Bovino suspende pelo comando, até o painel da equipe (etapa 6). Os anúncios das fazendas do titular saem do ar,
// as propostas abertas são canceladas, e quem enviou a verificação recebe o e-mail.
#[Signature('verificacoes:suspender {titular : Número do titular, CPF ou CNPJ} {motivo : uso_do_documento, embargo_ibama ou informacao_falsa} {--por= : E-mail da conta da equipe Bovino}')]
#[Description('Suspende a verificação de um titular (equipe Bovino)')]
class SuspenderVerificacao extends Command
{
    use AchaTitularEEquipe;

    public function handle(SuspensaoDaVerificacao $verificacoes): int
    {
        $motivo = trim((string) $this->argument('motivo'));
        if (! MotivoDaSuspensao::valido($motivo)) {
            $this->error("Motivo inválido: {$motivo}. Use um destes:");
            foreach (MotivoDaSuspensao::TEXTOS as $codigo => $texto) {
                $this->line("  {$codigo} ({$texto})");
            }

            return self::FAILURE;
        }

        try {
            $titular = $this->titularPedido();
            $verificacoes->suspender($this->contaDaEquipe(), $titular->id, $motivo);
        } catch (DomainException $erro) {
            $this->error($erro->getMessage());

            return self::FAILURE;
        }

        $this->info("Verificação de {$titular->nome} (titular {$titular->id}) suspensa: ".MotivoDaSuspensao::texto($motivo).'.');

        return self::SUCCESS;
    }
}
