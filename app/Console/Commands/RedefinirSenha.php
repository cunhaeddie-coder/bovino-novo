<?php

namespace App\Console\Commands;

use App\Mail\SenhaAlterada;
use App\Models\Usuario;
use App\Services\EncerraAcessos;
use App\Services\HistoricoDaConta;
use App\Services\TravaDeEntrada;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

// Socorro da agência (DA7), até o painel da equipe (etapa 6): a pessoa que perdeu a senha e não tem como usar
// o "Esqueci minha senha". A senha provisória aparece UMA vez, no terminal; nunca vai ao histórico nem ao registro.
#[Signature('conta:redefinir-senha {email : E-mail da conta}')]
#[Description('Cria uma senha provisória para a conta, encerra todas as sessões e avisa a pessoa por e-mail (socorro da agência)')]
class RedefinirSenha extends Command
{
    public function handle(EncerraAcessos $acessos, HistoricoDaConta $historico, TravaDeEntrada $trava): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        $conta = str_contains($email, '@') ? Usuario::where('email', $email)->first() : null;

        if ($conta === null) {
            $this->error("Nenhuma conta com o e-mail {$email}.");

            return self::FAILURE;
        }

        $senha = Str::password(16, true, true, false, false);

        DB::transaction(function () use ($conta, $senha, $acessos, $historico) {
            $conta->forceFill(['senha' => Hash::make($senha)])->save();
            $acessos->dessaConta($conta);
            $historico->registrar($conta, null, 'senha_redefinida_pela_agencia');
        });
        $trava->limpar((string) $conta->email);

        try {
            Mail::to($conta->email)->send(new SenhaAlterada($conta, now(), pelaAgencia: true));
        } catch (Throwable $erro) {
            Log::warning('Falha ao enviar o e-mail SenhaAlterada: '.$erro->getMessage());
            $this->warn('A senha foi trocada, mas o aviso por e-mail não saiu.');
        }

        $this->info("Senha de {$conta->nome} redefinida; todas as sessões e chaves foram encerradas.");
        $this->line("Senha provisória: {$senha}");
        $this->warn('Esta senha não aparece de novo. Entregue à pessoa e peça para trocá-la na Minha conta.');

        return self::SUCCESS;
    }
}
