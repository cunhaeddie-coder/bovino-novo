<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\AchaTitularEEquipe;
use App\Services\SuspensaoDaVerificacao;
use DomainException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

// DQ13-R: só a equipe Bovino tira a suspensão. Os anúncios retirados não voltam.
#[Signature('verificacoes:reativar {titular : Número do titular, CPF ou CNPJ} {--por= : E-mail da conta da equipe Bovino}')]
#[Description('Reativa a verificação suspensa de um titular (equipe Bovino)')]
class ReativarVerificacao extends Command
{
    use AchaTitularEEquipe;

    public function handle(SuspensaoDaVerificacao $verificacoes): int
    {
        try {
            $titular = $this->titularPedido();
            $verificacoes->reativar($this->contaDaEquipe(), $titular->id);
        } catch (DomainException $erro) {
            $this->error($erro->getMessage());

            return self::FAILURE;
        }

        $this->info("Verificação de {$titular->nome} (titular {$titular->id}) reativada. Os anúncios precisam ser publicados de novo.");

        return self::SUCCESS;
    }
}
