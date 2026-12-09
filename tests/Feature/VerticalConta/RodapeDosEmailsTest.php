<?php

namespace Tests\Feature\VerticalConta;

use App\Mail\NovaSenha;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\VerticalConta\Apoio\AjudaDaConta;
use Tests\TestCase;

// O rodapé de todo e-mail da conta segue a DA11 do site, nas duas versões (HTML e texto).
class RodapeDosEmailsTest extends TestCase
{
    use AjudaDaConta, RefreshDatabase;

    private function email(): NovaSenha
    {
        return new NovaSenha($this->pessoa('Ana Prado', 'ana@exemplo.com'), self::SITE.'/nova-senha#t=abc');
    }

    public function test_com_o_suporte_o_rodape_traz_o_endereco(): void
    {
        config(['bovino.email.suporte' => 'suporte@bovino.agr.br']);
        $email = $this->email();

        $email->assertSeeInHtml('Este é um e-mail automático do Bovino. Respostas não são lidas. Dúvidas: suporte@bovino.agr.br.', false);
        $email->assertSeeInText('Este é um e-mail automático do Bovino. Respostas não são lidas. Dúvidas: suporte@bovino.agr.br.');
        $email->assertDontSeeInHtml('Escreva para');
    }

    public function test_sem_o_suporte_sai_so_a_primeira_parte(): void
    {
        config(['bovino.email.suporte' => null]);
        $email = $this->email();

        $email->assertSeeInHtml('Este é um e-mail automático do Bovino. Respostas não são lidas.', false);
        $email->assertDontSeeInHtml('Dúvidas:');
        $email->assertDontSeeInText('Dúvidas:');
    }
}
