<?php

namespace Tests\Feature\VerticalEquipe;

use App\Mail\Convite as EmailDoConvite;
use App\Models\Convite;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Usuario;
use App\Support\Genero;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Jornadas\Apoio\Efeitos;
use Tests\Feature\VerticalConta\Apoio\AjudaDaConta;
use Tests\Feature\VerticalEquipe\Apoio\ApoioDaEquipe;
use Tests\TestCase;

/**
 * DA14 (item 5, T45): convidar, reenviar e cancelar o convite. Só o dono; o link vale 7 dias e o token só existe em claro no
 * e-mail; a mesma chave não convida duas vezes; os limites contam por conta e por fazenda. Valores diferentes entre si (R3).
 */
class ConviteTest extends TestCase
{
    use AjudaDaConta, ApoioDaEquipe, RefreshDatabase;

    private const MUITOS_CONVITES = 'Muitos convites em pouco tempo. Tente de novo mais tarde.';

    private const MUITOS_NO_DIA = 'Esta fazenda já enviou muitos convites hoje. Tente amanhã.';

    private Usuario $ana;

    private Usuario $beto;

    private Fazenda $fazenda;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 12:00:00');
        Mail::fake();
        $this->ana = $this->gente('Ana Ribeiro', 'ana.ribeiro@exemplo.test', Genero::FEMININO);
        $this->beto = $this->gente('Beto Lima', 'beto.lima@exemplo.test', Genero::MASCULINO);
        $this->fazenda = $this->fazendaDaDona($this->ana);
        $this->papelDe($this->beto, $this->fazenda, 'gerente');
    }

    private function corpo(array $troca = []): array
    {
        return $troca + ['nome' => 'Bruno Costa', 'email' => 'bruno.costa@exemplo.test', 'papel' => 'gerente', 'chave_idempotencia' => 'convite-bruno-1'];
    }

    private function convidar(?Fazenda $fazenda = null, array $troca = [])
    {
        return $this->postJson('/api/fazendas/'.($fazenda ?? $this->fazenda)->id.'/convites', $this->corpo($troca));
    }

    private function consultar(string $token)
    {
        return $this->postJson('/api/convites/consultar', ['token' => $token]);
    }

    private function emailEnviado(string $para): EmailDoConvite
    {
        $enviados = Mail::sent(EmailDoConvite::class, fn (EmailDoConvite $mail) => $mail->hasTo($para));
        $this->assertCount(1, $enviados);

        return $enviados->first();
    }

    // --- convidar

    public function test_o_dono_convida_um_gerente_e_nasce_o_convite_o_evento_e_o_email(): void
    {
        $this->como($this->ana);

        $efeitos = Efeitos::de(fn () => $this->convidar());
        $efeitos->exatamente(['convites' => 1], ['convite_enviado'], 'convidar');

        $efeitos->retorno->assertCreated()
            ->assertJsonPath('reenvio_detectado', false)
            ->assertJsonPath('email_enviado', true)
            ->assertJsonPath('convite.email', 'bruno.costa@exemplo.test')
            ->assertJsonPath('convite.papel', 'gerente');

        $convite = Convite::sole();
        $this->assertSame($convite->id, $efeitos->retorno->json('convite.id'));
        $this->assertSame($this->fazenda->id, $convite->fazenda_id);
        $this->assertSame('Bruno Costa', $convite->nome);
        $this->assertSame('bruno.costa@exemplo.test', $convite->email);
        $this->assertSame('gerente', $convite->papel);
        $this->assertSame($this->ana->id, $convite->convidado_por_id);
        $this->assertSame('pendente', $convite->situacao);
        $this->assertSame('convite-bruno-1', $convite->chave_idempotencia);
        $this->assertSame('2026-12-17 12:00:00', $convite->expira_em->format('Y-m-d H:i:s'), 'o link vale 7 dias');

        // O token só existe em claro no e-mail; no banco fica o sha256, e a resposta não o traz.
        $token = $this->tokenDoEmail(EmailDoConvite::class, 'bruno.costa@exemplo.test');
        $this->assertSame(64, strlen($token));
        $this->assertSame(hash('sha256', $token), $convite->token_hash);
        $this->assertStringNotContainsString($token, $efeitos->retorno->getContent());
        $this->assertStringNotContainsString($convite->token_hash, $efeitos->retorno->getContent());
        $this->assertStringContainsString('/convite#t=', $this->emailEnviado('bruno.costa@exemplo.test')->link);

        $evento = EventoDominio::where('tipo', 'convite_enviado')->sole();
        $this->assertSame($this->fazenda->id, $evento->fazenda_id);
        $this->assertSame($this->ana->id, $evento->usuario_id);
    }

    public function test_o_email_do_convite_de_gerente_traz_a_fazenda_quem_convidou_e_o_texto_do_gerente(): void
    {
        $this->como($this->ana);
        $this->convidar()->assertCreated();

        $email = $this->emailEnviado('bruno.costa@exemplo.test');
        $papel = mb_strtolower(Genero::papel('gerente', null));

        $email->assertHasSubject('Ana Ribeiro convidou você para a Fazenda Boa Esperança');
        foreach (['assertSeeInHtml', 'assertSeeInText'] as $confere) {
            $email->$confere("Olá, Bruno. Ana Ribeiro convidou você para a equipe da Fazenda Boa Esperança, no Bovino, como {$papel}.");
            $email->$confere("Como {$papel}, você registra e consulta toda a operação da fazenda.");
            $email->$confere('O convite vale até 17/12/2026 e serve uma vez só. Se você não conhece Ana Ribeiro ou não esperava este convite, ignore este e-mail.');
        }
        $email->assertSeeInHtml('Ver o convite');
    }

    public function test_o_convite_de_produtor_diz_produtor_sem_genero_e_troca_a_frase_do_gerente(): void
    {
        $this->como($this->ana);
        $this->convidar(troca: ['papel' => 'dono', 'email' => 'carla.dias@exemplo.test', 'nome' => 'Carla Dias', 'chave_idempotencia' => 'convite-carla'])->assertCreated();

        $this->assertSame('dono', Convite::sole()->papel);
        $email = $this->emailEnviado('carla.dias@exemplo.test');
        // Quem convida é uma mulher e a convidada também pode ser: o convite é de um e-mail, o papel sai sem gênero.
        $produtor = mb_strtolower(Genero::papel('dono', null));
        $gerente = mb_strtolower(Genero::papel('gerente', null));

        foreach (['assertSeeInHtml', 'assertSeeInText'] as $confere) {
            $email->$confere("Olá, Carla. Ana Ribeiro convidou você para a equipe da Fazenda Boa Esperança, no Bovino, como {$produtor}.");
            $email->$confere("Com o papel de {$produtor}, você também cuida da equipe e dos dados da fazenda.");
        }
        $email->assertDontSeeInHtml("Como {$gerente}, você registra e consulta toda a operação da fazenda.");
        $email->assertDontSeeInText("Como {$gerente}, você registra e consulta toda a operação da fazenda.");
        $email->assertDontSeeInHtml(mb_strtolower(Genero::papel('dono', Genero::FEMININO)));
    }

    public function test_o_vale_ate_do_email_sai_no_horario_da_fazenda(): void
    {
        // 17/12 às 04:00 UTC é 17/12 às 01:00 em Brasília e 16/12 às 23:00 no Acre.
        Carbon::setTestNow('2026-12-10 04:00:00');
        $acre = $this->fazendaDaDona($this->ana, 'Fazenda do Acre', 'AC', '11144477735');

        $this->como($this->ana)->convidar($acre)->assertCreated();

        $this->emailEnviado('bruno.costa@exemplo.test')->assertSeeInText('O convite vale até 16/12/2026');
    }

    public function test_o_gerente_e_quem_e_de_fora_recebem_a_recusa_igual_e_nada_nasce(): void
    {
        $fora = $this->gente('Fabio Souza', 'fabio.souza@exemplo.test');
        $this->fazendaDaDona($fora, 'Fazenda de Fora', 'MT', '11144477735');

        foreach (['o gerente' => $this->beto, 'a pessoa de fora' => $fora] as $quem => $pessoa) {
            $efeitos = Efeitos::de(fn () => $this->como($pessoa)->convidar());
            $efeitos->nadaNovo("convidar por {$quem}");
            $this->assertRecusaUniforme($efeitos->retorno, $quem);
        }
        Mail::assertNothingSent();
    }

    public function test_o_papel_e_o_email_invalidos_recusam_sem_gravar(): void
    {
        $this->como($this->ana);

        foreach ([['papel' => 'vaqueiro'], ['email' => 'isto-nao-e-email'], ['nome' => ''], ['chave_idempotencia' => '']] as $troca) {
            Efeitos::de(fn () => $this->convidar(troca: $troca)->assertStatus(422))->nadaNovo(json_encode($troca));
        }
        Mail::assertNothingSent();
    }

    public function test_cada_campo_invalido_do_convidar_tem_a_sua_frase(): void
    {
        $this->como($this->ana);
        $casos = [
            'nome' => [['nome' => ''], 'Informe um nome de 2 a 80 letras.'],
            'email' => [['email' => 'isto-nao-e-email'], 'Informe um e-mail válido.'],
            'papel' => [['papel' => 'vaqueiro'], 'Escolha o papel.'],
            'chave_idempotencia' => [['chave_idempotencia' => ''], 'Pedido inválido. Recarregue a página e tente de novo.'],
        ];

        foreach ($casos as $campo => [$troca, $frase]) {
            $this->convidar(troca: $troca)->assertStatus(422)->assertJsonPath("errors.{$campo}.0", $frase);
        }
    }

    public function test_convite_pendente_repetido_recusa_mesmo_com_outra_chave_e_outro_papel(): void
    {
        $this->como($this->ana);
        $this->convidar()->assertCreated();

        foreach ([['chave_idempotencia' => 'convite-bruno-2'], ['chave_idempotencia' => 'convite-bruno-3', 'papel' => 'dono', 'email' => 'BRUNO.Costa@exemplo.test ']] as $troca) {
            $efeitos = Efeitos::de(fn () => $this->convidar(troca: $troca));
            $efeitos->nadaNovo('convite pendente repetido');
            $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', 'Já existe um convite pendente para este e-mail.');
        }
        Mail::assertSent(EmailDoConvite::class, 1);
    }

    public function test_quem_ja_esta_na_equipe_recusa_e_quem_foi_tirado_pode_ser_convidado_de_novo(): void
    {
        $this->como($this->ana);

        foreach (['beto.lima@exemplo.test', 'ana.ribeiro@exemplo.test'] as $i => $email) {
            $efeitos = Efeitos::de(fn () => $this->convidar(troca: ['email' => $email, 'chave_idempotencia' => "ja-na-equipe-{$i}"]));
            $efeitos->nadaNovo("já faz parte: {$email}");
            $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', 'Esta pessoa já faz parte da equipe.');
        }

        // Quem saiu ou foi tirado já não faz parte: um produtor convida de novo (PR6).
        $this->encerrar($this->beto->papeis()->sole());
        $this->convidar(troca: ['email' => 'beto.lima@exemplo.test', 'chave_idempotencia' => 'volta-do-beto'])->assertCreated();
        $this->assertSame(1, Convite::where('email', 'beto.lima@exemplo.test')->count());
    }

    public function test_a_mesma_chave_duas_vezes_devolve_o_mesmo_convite_sem_novo_email(): void
    {
        $this->como($this->ana);
        $primeira = $this->convidar()->assertCreated();

        $efeitos = Efeitos::de(fn () => $this->convidar());
        $efeitos->nadaNovo('mesma chave');
        $efeitos->retorno->assertOk()->assertJsonPath('reenvio_detectado', true)->assertJsonPath('convite.id', $primeira->json('convite.id'));

        $this->assertSame(1, Convite::count());
        Mail::assertSent(EmailDoConvite::class, 1);
    }

    // --- reenviar e cancelar

    public function test_reenviar_mata_o_link_antigo_e_vale_mais_7_dias(): void
    {
        $this->como($this->ana)->convidar()->assertCreated();
        $antigo = $this->tokenDoEmail(EmailDoConvite::class, 'bruno.costa@exemplo.test');
        $convite = Convite::sole();
        $this->consultar($antigo)->assertOk();

        Carbon::setTestNow('2026-12-13 09:30:00');
        $efeitos = Efeitos::de(fn () => $this->postJson("/api/fazendas/{$this->fazenda->id}/convites/{$convite->id}/reenviar"));
        $efeitos->exatamente([], ['convite_reenviado'], 'reenviar');
        $efeitos->retorno->assertOk()->assertJsonPath('email_enviado', true);

        $convite->refresh();
        $this->assertSame('pendente', $convite->situacao);
        $this->assertSame('2026-12-20 09:30:00', $convite->expira_em->format('Y-m-d H:i:s'), 'mais 7 dias a partir do reenvio');
        $this->assertSame('2026-12-13 09:30:00', $convite->reenviado_em->format('Y-m-d H:i:s'));
        Mail::assertSent(EmailDoConvite::class, 2);

        $this->consultar($antigo)->assertStatus(422)->assertJsonPath('mensagem', self::MENSAGEM_DO_CONVITE_INVALIDO);
        $novo = $this->ultimoTokenPara('bruno.costa@exemplo.test');
        $this->assertNotSame($antigo, $novo);
        $this->assertSame(hash('sha256', $novo), $convite->token_hash);
        $this->consultar($novo)->assertOk();
    }

    /** O token do último e-mail de convite enviado ao endereço (depois de um reenvio há mais de um). */
    private function ultimoTokenPara(string $email): string
    {
        $enviados = Mail::sent(EmailDoConvite::class, fn (EmailDoConvite $mail) => $mail->hasTo($email));
        $link = (string) $enviados->last()->link;

        return substr($link, strpos($link, '#t=') + 3);
    }

    public function test_cancelar_fecha_o_convite_e_o_link_nao_abre(): void
    {
        $this->como($this->ana)->convidar()->assertCreated();
        $token = $this->tokenDoEmail(EmailDoConvite::class, 'bruno.costa@exemplo.test');
        $convite = Convite::sole();

        $efeitos = Efeitos::de(fn () => $this->postJson("/api/fazendas/{$this->fazenda->id}/convites/{$convite->id}/cancelar"));
        $efeitos->exatamente([], ['convite_cancelado'], 'cancelar');
        $efeitos->retorno->assertOk();

        $convite->refresh();
        $this->assertSame('cancelado', $convite->situacao);
        $this->assertSame($this->ana->id, $convite->cancelado_por_id);
        $this->assertSame('2026-12-10 12:00:00', $convite->cancelado_em->format('Y-m-d H:i:s'));
        $this->consultar($token)->assertStatus(422)->assertJsonPath('mensagem', self::MENSAGEM_DO_CONVITE_INVALIDO);

        // Cancelado, o e-mail pode ser convidado de novo.
        $this->convidar(troca: ['chave_idempotencia' => 'convite-bruno-depois'])->assertCreated();
    }

    public function test_so_o_dono_reenvia_e_cancela(): void
    {
        $this->como($this->ana)->convidar()->assertCreated();
        $convite = Convite::sole();
        $antes = $convite->only('token_hash', 'expira_em', 'situacao');

        foreach (['reenviar', 'cancelar'] as $acao) {
            $efeitos = Efeitos::de(fn () => $this->como($this->beto)->postJson("/api/fazendas/{$this->fazenda->id}/convites/{$convite->id}/{$acao}"));
            $efeitos->nadaNovo("{$acao} pelo gerente");
            $this->assertRecusaUniforme($efeitos->retorno, "{$acao} pelo gerente");
        }
        $this->assertEquals($antes, $convite->fresh()->only('token_hash', 'expira_em', 'situacao'));
        Mail::assertSent(EmailDoConvite::class, 1);
    }

    public function test_o_cancelar_grava_o_convite_cancelado_com_o_motivo_da_mao(): void
    {
        $this->como($this->ana)->convidar()->assertCreated();
        $convite = Convite::sole();

        $this->postJson("/api/fazendas/{$this->fazenda->id}/convites/{$convite->id}/cancelar")->assertOk();

        $evento = EventoDominio::where('tipo', 'convite_cancelado')->sole();
        $this->assertSame(['tipo' => 'convite_cancelado', 'convite_id' => $convite->id, 'motivo' => 'cancelado_a_mao'], $evento->payload);
    }

    public function test_reenviar_e_cancelar_o_convite_aceito_ou_cancelado_recusam_com_a_frase_da_situacao(): void
    {
        $aceito = $this->conviteGravado($this->fazenda, $this->ana, 'carla.dias@exemplo.test', $this->tokenNovo(), ['situacao' => 'aceito', 'aceito_por_id' => $this->beto->id, 'aceito_em' => '2026-12-02 09:00:00']);
        $cancelado = $this->conviteGravado($this->fazenda, $this->ana, 'diego.melo@exemplo.test', $this->tokenNovo(), ['situacao' => 'cancelado', 'cancelado_por_id' => $this->ana->id, 'cancelado_em' => '2026-12-03 09:00:00']);
        $this->como($this->ana);

        foreach ([[$aceito, 'Este convite já foi aceito.'], [$cancelado, 'Este convite já foi cancelado.']] as [$convite, $frase]) {
            foreach (['reenviar', 'cancelar'] as $acao) {
                $efeitos = Efeitos::de(fn () => $this->postJson("/api/fazendas/{$this->fazenda->id}/convites/{$convite->id}/{$acao}"));
                $efeitos->nadaNovo("{$acao} o convite {$convite->situacao}");
                $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', $frase);
            }
        }
        Mail::assertNothingSent();
    }

    public function test_o_convite_vencido_continua_pendente_recusa_convidar_e_o_reenviar_renova_os_7_dias(): void
    {
        $this->como($this->ana)->convidar()->assertCreated();
        $antigo = $this->tokenDoEmail(EmailDoConvite::class, 'bruno.costa@exemplo.test');
        $convite = Convite::sole();

        // 8 dias depois o convite venceu, mas segue pendente (DA2): a equipe o lista com `vencido: true`.
        Carbon::setTestNow('2026-12-18 12:00:00');
        $this->assertSame('pendente', $convite->fresh()->situacao);
        $listado = collect($this->getJson("/api/fazendas/{$this->fazenda->id}/equipe")->assertOk()->json('convites'))->sole();
        $this->assertSame([$convite->id, true], [$listado['id'], $listado['vencido']]);
        $this->consultar($antigo)->assertStatus(422)->assertJsonPath('mensagem', self::MENSAGEM_DO_CONVITE_INVALIDO);

        // Convidar o mesmo e-mail recusa: o caminho é reenviar ou cancelar.
        $efeitos = Efeitos::de(fn () => $this->convidar(troca: ['chave_idempotencia' => 'convite-bruno-2']));
        $efeitos->nadaNovo('convidar o e-mail do convite vencido');
        $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', 'Já existe um convite pendente para este e-mail.');

        $reenvio = $this->postJson("/api/fazendas/{$this->fazenda->id}/convites/{$convite->id}/reenviar")->assertOk();
        $reenvio->assertJsonPath('convite.vencido', false);
        $this->assertSame('2026-12-25 12:00:00', $convite->fresh()->expira_em->format('Y-m-d H:i:s'));
        $this->consultar($antigo)->assertStatus(422);
        $this->consultar($this->ultimoTokenPara('bruno.costa@exemplo.test'))->assertOk();

        // Um segundo convite vencido se fecha pelo cancelar.
        $outro = $this->conviteGravado($this->fazenda, $this->ana, 'carla.dias@exemplo.test', $this->tokenNovo(), ['expira_em' => '2026-12-12 12:00:00']);
        $this->postJson("/api/fazendas/{$this->fazenda->id}/convites/{$outro->id}/cancelar")->assertOk();
        $this->assertSame('cancelado', $outro->fresh()->situacao);
    }

    // --- os limites (DA5: 20 por dia por fazenda, 10 por hora por conta)

    public function test_o_limite_por_conta_e_de_10_convites_por_hora(): void
    {
        $this->como($this->ana);
        foreach (range(1, 10) as $n) {
            $this->convidar(troca: ['email' => "convidado{$n}@exemplo.test", 'chave_idempotencia' => "lote-{$n}"])->assertCreated();
        }

        $efeitos = Efeitos::de(fn () => $this->convidar(troca: ['email' => 'convidado11@exemplo.test', 'chave_idempotencia' => 'lote-11']));
        $efeitos->nadaNovo('o 11º convite na hora');
        $efeitos->retorno->assertStatus(429)->assertHeader('Retry-After')->assertJsonPath('mensagem', self::MUITOS_CONVITES);
        $this->assertSame(10, Convite::count());

        // Uma hora depois a conta convida de novo.
        Carbon::setTestNow('2026-12-10 13:01:00');
        $this->convidar(troca: ['email' => 'convidado11@exemplo.test', 'chave_idempotencia' => 'lote-11'])->assertCreated();
    }

    public function test_o_reenvio_conta_no_mesmo_limite_da_conta(): void
    {
        $this->como($this->ana);
        foreach (range(1, 9) as $n) {
            $this->convidar(troca: ['email' => "pessoa{$n}@exemplo.test", 'chave_idempotencia' => "reenvio-{$n}"])->assertCreated();
        }
        $convite = Convite::first();
        $this->postJson("/api/fazendas/{$this->fazenda->id}/convites/{$convite->id}/reenviar")->assertOk();

        $this->postJson("/api/fazendas/{$this->fazenda->id}/convites/{$convite->id}/reenviar")->assertStatus(429)->assertJsonPath('mensagem', self::MUITOS_CONVITES);
        $this->convidar(troca: ['email' => 'pessoa10@exemplo.test', 'chave_idempotencia' => 'reenvio-10'])->assertStatus(429)->assertJsonPath('mensagem', self::MUITOS_CONVITES);
    }

    public function test_o_limite_por_fazenda_e_de_20_convites_por_dia(): void
    {
        // Duas donas dividem os 20 do dia da fazenda (10 por hora cada uma).
        $carla = $this->gente('Carla Dias', 'carla.dias@exemplo.test', Genero::FEMININO);
        $this->papelDe($carla, $this->fazenda, 'dono');

        foreach (range(1, 10) as $n) {
            $this->como($this->ana)->convidar(troca: ['email' => "ana{$n}@exemplo.test", 'chave_idempotencia' => "ana-{$n}"])->assertCreated();
            $this->como($carla)->convidar(troca: ['email' => "carla{$n}@exemplo.test", 'chave_idempotencia' => "carla-{$n}"])->assertCreated();
        }
        $this->assertSame(20, Convite::count());

        // Duas horas depois o limite da hora de cada conta voltou, mas o do dia da fazenda não.
        Carbon::setTestNow('2026-12-10 14:05:00');
        $efeitos = Efeitos::de(fn () => $this->como($this->ana)->convidar(troca: ['email' => 'vigesimo.primeiro@exemplo.test', 'chave_idempotencia' => 'vinte-e-um']));
        $efeitos->nadaNovo('o 21º convite do dia');
        $efeitos->retorno->assertStatus(429)->assertJsonPath('mensagem', self::MUITOS_NO_DIA);

        // No dia seguinte a fazenda convida de novo.
        Carbon::setTestNow('2026-12-11 12:30:00');
        $this->como($this->ana)->convidar(troca: ['email' => 'vigesimo.primeiro@exemplo.test', 'chave_idempotencia' => 'vinte-e-um'])->assertCreated();
    }

    public function test_o_limite_por_fazenda_conta_pelo_numero_da_fazenda_e_nao_pelo_texto_do_caminho(): void
    {
        $this->como($this->ana);
        foreach (range(1, 10) as $n) {
            $this->convidar(troca: ['email' => "manha{$n}@exemplo.test", 'chave_idempotencia' => "manha-{$n}"])->assertCreated();
        }
        Carbon::setTestNow('2026-12-10 13:05:00');
        foreach (range(1, 10) as $n) {
            $this->convidar(troca: ['email' => "tarde{$n}@exemplo.test", 'chave_idempotencia' => "tarde-{$n}"])->assertCreated();
        }
        $this->assertSame(20, Convite::count());

        // Às 14:10 o limite da hora da conta voltou; o do dia da fazenda não, mesmo com um zero à esquerda no caminho.
        Carbon::setTestNow('2026-12-10 14:10:00');
        $efeitos = Efeitos::de(fn () => $this->postJson("/api/fazendas/0{$this->fazenda->id}/convites", $this->corpo(['email' => 'vigesimo.primeiro@exemplo.test', 'chave_idempotencia' => 'vinte-e-um'])));
        $efeitos->nadaNovo('o 21º convite do dia, pelo caminho com zero à esquerda');
        $efeitos->retorno->assertStatus(429)->assertJsonPath('mensagem', self::MUITOS_NO_DIA);
        $this->assertSame(20, Convite::count());
    }

    /** AL8 e INV-029: o convite não conta se o e-mail é de dono de outra fazenda; a resposta é a de qualquer e-mail (a regra fica no aceite). */
    public function test_convidar_o_email_de_uma_conta_dona_de_fazenda_responde_como_qualquer_outro(): void
    {
        $dono = $this->gente('Bruno Costa', 'bruno.costa@exemplo.test');
        $this->fazendaDaDona($dono, 'Fazenda do Bruno', 'MS', '11144477735');
        $this->gente('Diego Melo', 'diego.melo@exemplo.test');
        $this->como($this->ana);

        $deDono = $this->convidar()->assertCreated();
        $comum = $this->convidar(null, ['email' => 'diego.melo@exemplo.test', 'chave_idempotencia' => 'c2'])->assertCreated();

        $this->assertSame(2, Convite::count());
        $this->assertSame(
            array_keys($comum->json()),
            array_keys($deDono->json()),
        );
        $this->assertSame(
            collect($comum->json('convite'))->except(['id', 'email', 'nome', 'expira_em'])->all(),
            collect($deDono->json('convite'))->except(['id', 'email', 'nome', 'expira_em'])->all(),
        );
    }
}
