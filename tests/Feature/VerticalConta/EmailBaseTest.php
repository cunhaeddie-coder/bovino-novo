<?php

namespace Tests\Feature\VerticalConta;

use App\Mail\EmailDaConta;
use App\Support\LinkDoSite;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Base de e-mail (DA4). Contrato assumido (a T04 cria):
 *   new EmailDaConta(string $assunto, array $paragrafos, ?string $link = null, ?string $botao = null)
 *     - assunto final = config('bovino.email.prefixo_assunto') . $assunto
 *     - layouts emails.layout (HTML) e emails.layout-texto (texto), o mesmo link nos dois
 *   LinkDoSite::para(string $caminho, string $token): string = FRONTEND_URL . $caminho . '#t=' . $token
 */
class EmailBaseTest extends TestCase
{
    private function email(string $assunto = 'Confirme seu e-mail', ?string $link = 'https://homolog.bovino.agr.br/confirmar-email#t=abc123&x=1'): EmailDaConta
    {
        return new EmailDaConta($assunto, ['Olá, Elisa. Falta só um passo.'], $link, 'Confirmar meu e-mail');
    }

    public function test_assunto_leva_o_prefixo_configurado(): void
    {
        config(['bovino.email.prefixo_assunto' => '[Homologação] ']);

        $this->email('Nova senha')->assertHasSubject('[Homologação] Nova senha');
    }

    public function test_sem_prefixo_o_assunto_fica_como_veio(): void
    {
        config(['bovino.email.prefixo_assunto' => '']);

        $this->email('Nova senha')->assertHasSubject('Nova senha');
    }

    public function test_remetente_e_o_nao_responda_do_bovino(): void
    {
        $this->assertSame('nao-responda@bovino.agr.br', config('mail.from.address'));
        $this->assertSame('Bovino', config('mail.from.name'));
        $this->email()->assertFrom('nao-responda@bovino.agr.br');
    }

    public function test_html_e_texto_trazem_o_mesmo_link_sem_escapar_o_ampersand_no_texto(): void
    {
        $link = 'https://homolog.bovino.agr.br/nova-senha#t=f00ba7&x=1';
        $email = $this->email('Nova senha', $link);

        $email->assertSeeInHtml('Olá, Elisa. Falta só um passo.');
        $email->assertSeeInHtml('Confirmar meu e-mail');
        $email->assertSeeInHtml(e($link), false);
        $email->assertSeeInText($link);
        $email->assertDontSeeInText('&amp;');
    }

    public function test_o_texto_e_o_html_existem_como_views_separadas(): void
    {
        $this->assertTrue(view()->exists('emails.layout'));
        $this->assertTrue(view()->exists('emails.layout-texto'));
    }

    public function test_link_do_site_poe_o_token_no_fragmento(): void
    {
        config(['app.frontend_url' => null]);
        putenv('FRONTEND_URL=https://homolog.bovino.agr.br');
        $_ENV['FRONTEND_URL'] = 'https://homolog.bovino.agr.br';

        $link = LinkDoSite::para('/nova-senha', 'abc999');

        $this->assertMatchesRegularExpression('~^https?://[^/#?]+/nova-senha#t=abc999$~', $link);
        $this->assertStringNotContainsString('?', $link);
    }

    public function test_link_do_site_usa_a_barra_certa_quando_a_url_termina_em_barra(): void
    {
        $this->assertStringNotContainsString('//nova-senha', LinkDoSite::para('/nova-senha', 'zz'));
        $this->assertStringNotContainsString('//nova-senha', LinkDoSite::para('nova-senha', 'zz'));
    }

    public function test_canal_emails_grava_em_arquivo(): void
    {
        $this->assertSame('single', config('logging.channels.emails.driver'));
        $this->assertStringEndsWith('emails.log', str_replace('\\', '/', (string) config('logging.channels.emails.path')));
    }

    public function test_mailer_log_escreve_no_canal_emails_com_o_link(): void
    {
        $arquivo = sys_get_temp_dir().DIRECTORY_SEPARATOR.'emails-prova-'.uniqid().'.log';
        config([
            'logging.channels.emails.path' => $arquivo,
            'mail.mailers.log.channel' => 'emails',
        ]);
        Log::forgetChannel('emails');

        try {
            Mail::mailer('log')->to('fabio@exemplo.com.br')->send($this->email('Prova do log', 'https://homolog.bovino.agr.br/confirmar#t=tok777'));

            $this->assertFileExists($arquivo);
            $this->assertStringContainsString('https://homolog.bovino.agr.br/confirmar#t=tok777', file_get_contents($arquivo));
        } finally {
            @unlink($arquivo);
        }
    }

    public function test_config_do_mailer_log_le_o_canal_do_ambiente(): void
    {
        $this->assertArrayHasKey('channel', config('mail.mailers.log'));
    }
}
