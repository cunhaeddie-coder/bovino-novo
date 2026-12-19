<?php

namespace Tests\Feature\VerticalEquipe;

use App\Mail\Convite as EmailDoConvite;
use App\Support\Genero;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\VerticalEquipe\Apoio\ApoioDaEquipe;
use Tests\TestCase;

/** T49: o Mailable `Convite` com o texto da DA11 do plano do site, o papel sem gênero e a frase do produtor (PR4). */
class EmailDoConviteTest extends TestCase
{
    use ApoioDaEquipe, RefreshDatabase;

    private function email(string $papel, string $estado = 'GO', string $nome = 'Bruno Costa'): EmailDoConvite
    {
        $ana = $this->gente('Ana Ribeiro', 'ana.ribeiro@exemplo.test', Genero::FEMININO);
        $fazenda = $this->fazendaDaDona($ana, 'Fazenda Boa Esperança', $estado);
        $convite = $this->conviteGravado($fazenda, $ana, 'bruno.costa@exemplo.test', 'token-do-convite', ['nome' => $nome, 'papel' => $papel]);

        return new EmailDoConvite($convite, $fazenda, $ana, 'token-do-convite');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 12:00:00');
        config(['bovino.email.prefixo_assunto' => '']);
    }

    public function test_o_convite_de_gerente_tem_o_texto_da_da11(): void
    {
        $email = $this->email('gerente');
        $papel = mb_strtolower(Genero::papel('gerente', null));

        $email->assertHasSubject('Ana Ribeiro convidou você para a Fazenda Boa Esperança');
        foreach (['assertSeeInHtml', 'assertSeeInText'] as $confere) {
            $email->$confere("Olá, Bruno. Ana Ribeiro convidou você para a equipe da Fazenda Boa Esperança, no Bovino, como {$papel}. Como {$papel}, você registra e consulta toda a operação da fazenda.");
            $email->$confere('O convite vale até 17/12/2026 e serve uma vez só. Se você não conhece Ana Ribeiro ou não esperava este convite, ignore este e-mail.');
        }
        $email->assertSeeInHtml('Ver o convite');
        $email->assertSeeInHtml(e('/convite#t=token-do-convite'), false);
        $email->assertSeeInText('/convite#t=token-do-convite');
        $email->assertDontSeeInText('&amp;');
    }

    public function test_o_convite_de_produtor_diz_como_produtor_e_troca_a_frase_do_gerente(): void
    {
        $email = $this->email('dono', nome: 'Carla Dias');
        $produtor = mb_strtolower(Genero::papel('dono', null));
        $gerente = mb_strtolower(Genero::papel('gerente', null));

        foreach (['assertSeeInHtml', 'assertSeeInText'] as $confere) {
            $email->$confere("Olá, Carla. Ana Ribeiro convidou você para a equipe da Fazenda Boa Esperança, no Bovino, como {$produtor}. Com o papel de {$produtor}, você também cuida da equipe e dos dados da fazenda.");
        }
        $email->assertDontSeeInText("Como {$gerente}, você registra e consulta toda a operação da fazenda.");
        $email->assertDontSeeInText(mb_strtolower(Genero::papel('dono', Genero::FEMININO)));
    }

    public function test_o_assunto_leva_o_prefixo_da_homologacao(): void
    {
        config(['bovino.email.prefixo_assunto' => '[Homologação] ']);

        $this->email('gerente')->assertHasSubject('[Homologação] Ana Ribeiro convidou você para a Fazenda Boa Esperança');
    }

    public function test_o_vale_ate_sai_no_horario_da_fazenda(): void
    {
        // 17/12 às 04:00 UTC é 17/12 em Brasília e ainda 16/12 às 23:00 no Acre.
        Carbon::setTestNow('2026-12-10 04:00:00');

        $this->email('gerente', 'AC')->assertSeeInText('O convite vale até 16/12/2026');
    }

    /** FEQ1: o convite de vaqueiro traz a frase do vaqueiro no lugar da do gerente. */
    public function test_o_convite_de_vaqueiro_traz_a_frase_da_feq1(): void
    {
        $email = $this->email('vaqueiro', nome: 'José Pereira');

        foreach (['assertSeeInHtml', 'assertSeeInText'] as $confere) {
            $email->$confere('Olá, José. Ana Ribeiro convidou você para a equipe da Fazenda Boa Esperança, no Bovino, como vaqueiro.');
            $email->$confere('Como vaqueiro, você pesa no curral e conta o que viu no campo, mesmo sem sinal. O produtor ou o gerente confere o que você manda antes de entrar.');
        }
        $email->assertDontSeeInText('você registra e consulta toda a operação da fazenda');
        $email->assertDontSeeInText('também cuida da equipe');
    }
}
