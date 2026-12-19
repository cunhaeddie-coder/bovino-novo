<?php

namespace App\Console\Commands;

use App\Models\Motorista;
use App\Models\Usuario;
use App\Services\MotoristaService;
use DomainException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

// Socorro da agência (DE15), até o painel da equipe (etapa 6): aprova o cadastro de motorista. O histórico da conta diz "pela equipe
// Bovino", e o motorista recebe o e-mail "Seu cadastro de motorista foi aprovado".
#[Signature('motoristas:aprovar {email : E-mail da conta do motorista}')]
#[Description('Aprova o cadastro de motorista da conta e avisa o motorista por e-mail (socorro da agência)')]
class AprovarMotorista extends Command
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
            $motoristas->aprovar($motorista->id);
        } catch (DomainException $erro) {
            $this->error($erro->getMessage());

            return self::FAILURE;
        }

        $this->info("Cadastro de motorista de {$conta->nome} aprovado.");

        return self::SUCCESS;
    }
}
