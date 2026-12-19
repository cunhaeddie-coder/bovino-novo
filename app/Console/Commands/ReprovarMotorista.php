<?php

namespace App\Console\Commands;

use App\Models\Motorista;
use App\Models\Usuario;
use App\Services\MotoristaService;
use DomainException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

// Socorro da agência (DE15, FM6 = A), até o painel da equipe (etapa 6): reprova o cadastro com o motivo. Os lances pendentes do
// motorista ficam recusados, e ele recebe o motivo por e-mail para corrigir o cadastro e mandar de novo.
#[Signature('motoristas:reprovar {email : E-mail da conta do motorista} {motivo : O que o motorista precisa corrigir (até 200 letras)}')]
#[Description('Reprova o cadastro de motorista da conta, com o motivo, e avisa o motorista por e-mail (socorro da agência)')]
class ReprovarMotorista extends Command
{
    public function handle(MotoristaService $motoristas): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        $conta = str_contains($email, '@') ? Usuario::where('email', $email)->first() : null;
        $motorista = $conta === null ? null : Motorista::where('usuario_id', $conta->id)->first();

        if ($motorista === null) {
            $this->error("Nenhum cadastro de motorista para o e-mail {$email}.");

            return self::FAILURE;
        }

        try {
            $motoristas->reprovar($motorista->id, (string) $this->argument('motivo'));
        } catch (DomainException $erro) {
            $this->error($erro->getMessage());

            return self::FAILURE;
        }

        $this->info("Cadastro de motorista de {$conta->nome} reprovado.");

        return self::SUCCESS;
    }
}
