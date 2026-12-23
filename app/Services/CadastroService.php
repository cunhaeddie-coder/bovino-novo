<?php

namespace App\Services;

use App\Mail\ConfirmeSeuEmail;
use App\Mail\JaTemConta;
use App\Models\Usuario;
use App\Support\CaminhoDoCadastro;
use App\Support\LinkDoSite;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Cadastro (DA9, item 3). A resposta é a mesma com ou sem conta (P1): e-mail novo cria a conta sem confirmação, grava o
 * aceite dos termos e os eventos `conta_criada` e `termos_aceitos` e manda o link; e-mail que já tem conta não cria
 * nada e recebe `JaTemConta`. Não abre sessão. A UNIQUE do e-mail segura dois cadastros ao mesmo tempo: o segundo
 * segue o caminho de "já tem conta". Os campos já chegam validados (o controller) e o e-mail em minúsculas.
 * O gênero (DA8c) só vale para a conta nova; no caminho "já tem conta", o mandado é ignorado.
 */
class CadastroService
{
    public function __construct(
        private readonly HistoricoDaConta $historico,
        private readonly LinkDaContaService $links,
        private readonly TermosService $termos,
    ) {}

    public function cadastrar(string $nome, string $genero, string $email, string $senha, ?string $caminho = null): void
    {
        // Todo o trabalho sai depois da resposta (como o "Esqueci minha senha"): o tempo de resposta não diz se o e-mail tem conta (P1).
        defer(function () use ($nome, $genero, $email, $senha, $caminho) {
            try {
                $this->processar($nome, $genero, $email, $senha, $caminho);
            } catch (Throwable $erro) {
                Log::warning('Falha no cadastro: '.$erro->getMessage());
            }
        });
    }

    private function processar(string $nome, string $genero, string $email, string $senha, ?string $caminho): void
    {
        $hash = Hash::make($senha);

        $conta = Usuario::where('email', $email)->first();
        $token = null;

        if ($conta === null) {
            try {
                [$conta, $token] = DB::transaction(function () use ($nome, $genero, $email, $hash) {
                    $nova = Usuario::create(['nome' => trim($nome), 'genero' => $genero, 'email' => $email, 'senha' => $hash, 'eh_administrador' => false]);
                    $this->historico->registrar($nova, $nova, 'conta_criada');
                    $this->termos->gravarAceite($nova);

                    return [$nova, $this->links->emitir($nova, 'confirmar_email', $email)];
                });
            } catch (QueryException $erro) {
                if ($erro->getCode() !== '23000') {
                    throw $erro;
                }
                $conta = Usuario::where('email', $email)->firstOrFail();
                $token = null;
            }
        }

        // O e-mail sai depois do commit, fora da transação; se falhar, a resposta continua a mesma.
        try {
            Mail::to($email)->send($token !== null
                ? new ConfirmeSeuEmail($conta, LinkDoSite::para(CaminhoDoCadastro::doLinkDeConfirmacao($caminho), $token))
                : new JaTemConta($conta));
        } catch (Throwable $erro) {
            Log::warning('Falha ao enviar o e-mail do cadastro: '.$erro->getMessage());
        }
    }
}
