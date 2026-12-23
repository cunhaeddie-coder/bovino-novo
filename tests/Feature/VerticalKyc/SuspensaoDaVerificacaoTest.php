<?php

namespace Tests\Feature\VerticalKyc;

use App\Mail\VerificacaoSuspensa;
use App\Models\Anuncio;
use App\Models\Compra;
use App\Models\EventoDominio;
use App\Models\Kyc;
use App\Models\Negociacao;
use App\Models\Notificacao;
use App\Models\Papel;
use App\Models\SuspensaoDeVerificacao;
use App\Models\Titular;
use App\Models\Usuario;
use App\Models\Venda;
use App\Services\KycService;
use App\Services\NegociacaoService;
use App\Services\OutboxService;
use App\Services\SuspensaoDaVerificacao;
use App\Services\Travas;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\Feature\Jornadas\Apoio\Efeitos;
use Tests\Feature\VerticalKyc\Concerns\PreparaSuspensao;
use Tests\Feature\VerticalMovimentoPastagem\Concerns\TravasQueAnotam;
use Tests\TestCase;

/** E5-A3.13 (SV1, VP1, SQ1 a SQ3; DQ13-R): a suspensão e a reativação da verificação. */
class SuspensaoDaVerificacaoTest extends TestCase
{
    use PreparaSuspensao;
    use RefreshDatabase;

    private const EMAIL = 'A verificação de Ribeiro Agropecuária Ltda. foi suspensa pela equipe Bovino. Motivo: embargo do IBAMA. Os anúncios das fazendas deste titular saíram do ar. Para resolver, fale com o suporte.';

    private int $carlosFazenda;

    private int $carlos;

    private int $brunoFazenda;

    private int $bruno;

    private int $vizinhaFazenda;

    private int $vizinho;

    /** @var array<string, Anuncio> */
    private array $anuncios = [];

    /** @var array<string, Negociacao> */
    private array $negocios = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 09:00:00');
        $this->prepararRibeiro();
        [$this->carlosFazenda, $this->carlos] = $this->vizinha('Sítio do Carlos', '12345678909', 'carlos@c.com');
        [$this->brunoFazenda, $this->bruno] = $this->vizinha('Sítio do Bruno', '11144477735', 'bruno@b.com');
        [$this->vizinhaFazenda, $this->vizinho] = $this->vizinha('Fazenda Vizinha', '52998224725', 'vera@v.com');

        $this->anuncios = [
            'cachoeira' => $this->anunciar($this->cachoeira, $this->ana, 62500),
            'barreiro' => $this->anunciar($this->barreiro, $this->ana, 45000),
            'vendido' => $this->anunciar($this->cachoeira, $this->ana, 30400),
            'vizinha' => $this->anunciar($this->vizinhaFazenda, $this->vizinho, 27900),
            'comprado' => $this->anunciar($this->vizinhaFazenda, $this->vizinho, 33900),
        ];
        $this->negocios = [
            'carlos' => $this->proporEm($this->anuncios['cachoeira'], $this->carlosFazenda, $this->carlos, 58000),
            'bruno' => $this->proporEm($this->anuncios['barreiro'], $this->brunoFazenda, $this->bruno, 55300),
            'recusada' => $this->proporEm($this->anuncios['cachoeira'], $this->brunoFazenda, $this->bruno, 51200),
            'vendida' => $this->proporEm($this->anuncios['vendido'], $this->carlosFazenda, $this->carlos, 30400),
            'fica' => $this->proporEm($this->anuncios['vizinha'], $this->brunoFazenda, $this->bruno, 27900),
            'feita' => $this->proporEm($this->anuncios['vizinha'], $this->cachoeira, $this->ana, 26100),
            'comprada' => $this->proporEm($this->anuncios['comprado'], $this->cachoeira, $this->ana, 33900),
        ];
        $servico = app(NegociacaoService::class);
        $servico->aceitar($this->ana, $this->negocios['carlos']->id);
        $servico->confirmarComprador($this->carlos, $this->negocios['carlos']->id);
        $servico->recusar($this->ana, $this->negocios['recusada']->id);
        $this->fechar($this->negocios['vendida'], $this->ana, $this->carlos);
        $this->fechar($this->negocios['comprada'], $this->vizinho, $this->ana);
        app(OutboxService::class)->processarPendentes(500);
        Mail::fake();
        $this->travelTo('2026-12-28 15:30:00');
    }

    private function suspender(string $motivo = 'embargo_ibama'): SuspensaoDeVerificacao
    {
        return app(SuspensaoDaVerificacao::class)->suspender($this->admin, $this->ribeiro->id, $motivo);
    }

    private function reativar(): SuspensaoDeVerificacao
    {
        return app(SuspensaoDaVerificacao::class)->reativar($this->admin, $this->ribeiro->id);
    }

    /** @return array<int, mixed> */
    private function negocio(string $nome): array
    {
        $n = $this->negocios[$nome]->fresh();

        return [$n->status, $n->motivo_cancelamento, $n->cancelada_por_fazenda_id, $n->venda_id !== null, $n->compra_id !== null];
    }

    private function anuncio(string $nome): array
    {
        $a = $this->anuncios[$nome]->fresh();

        return [$a->status, $a->encerrado_em?->format('Y-m-d H:i')];
    }

    /** @return array<int, string> as mensagens dos avisos da verificação da pessoa */
    private function avisos(int $usuario): array
    {
        app(OutboxService::class)->processarPendentes(500);

        return Notificacao::where('usuario_id', $usuario)->where('tipo', 'like', 'verificacao_%')->orderBy('id')->pluck('mensagem')->all();
    }

    private function frase(callable $acao): string
    {
        try {
            $acao();
        } catch (DomainException $e) {
            return $e->getMessage();
        }
        $this->fail('a ação devia ser recusada');
    }

    public function test_a_suspensao_tira_do_ar_cancela_e_avisa_de_uma_vez(): void
    {
        $vendas = [Venda::count(), Compra::count()];

        $this->suspender();

        $this->assertSame('suspenso', Kyc::where('titular_id', $this->ribeiro->id)->value('status'));
        $linha = SuspensaoDeVerificacao::sole();
        $this->assertSame(['embargo_ibama', $this->admin, null], [$linha->motivo, $linha->suspensa_por_usuario_id, $linha->reativada_em]);

        $this->assertSame(['retirado', '2026-12-28 15:30'], $this->anuncio('cachoeira'));
        $this->assertSame(['retirado', '2026-12-28 15:30'], $this->anuncio('barreiro'));
        $retirados = EventoDominio::where('tipo', 'anuncio_retirado')->orderBy('id')->get();
        $this->assertSame([$this->cachoeira, $this->barreiro], $retirados->pluck('fazenda_id')->all());
        $this->assertSame('embargo_ibama', $retirados[0]->payload['motivo']);
        $vitrine = $this->withHeader('Authorization', 'Bearer '.$this->token($this->carlos))->getJson('/api/anuncios')->assertOk();
        $this->assertSame([$this->anuncios['vizinha']->id], array_column($vitrine->json('anuncios'), 'id'));

        $this->assertSame(['cancelada', 'anúncio tirado do ar', null, false, false], $this->negocio('carlos'));
        $this->assertSame(['cancelada', 'anúncio tirado do ar', null, false, false], $this->negocio('bruno'));
        $this->assertSame(['cancelada', null, null, false, false], $this->negocio('feita'));
        $this->assertSame(['recusada', null, null, false, false], $this->negocio('recusada'));
        $this->assertSame(['proposta', null, null, false, false], $this->negocio('fica'));
        $this->assertSame(['concluida', null, null, true, true], $this->negocio('vendida'));
        $this->assertSame(['concluida', null, null, true, true], $this->negocio('comprada'));
        $this->assertSame('vendido', $this->anuncios['vendido']->fresh()->status);
        $this->assertSame('ativo', $this->anuncios['vizinha']->fresh()->status);
        $this->assertSame($vendas, [Venda::count(), Compra::count()]);

        Mail::assertSentCount(1);
        Mail::assertSent(VerificacaoSuspensa::class, function (VerificacaoSuspensa $mail) {
            return $mail->hasTo('ana@ribeiro.com')
                && $mail->envelope()->subject === 'Sua verificação foi suspensa'
                && $mail->paragrafos === [self::EMAIL]
                && $mail->botao === 'Ver o titular'
                && str_ends_with((string) $mail->link, '/titular?titular='.$this->ribeiro->id);
        });

        $aviso = 'Sua verificação foi suspensa: embargo do IBAMA.';
        $this->assertSame([$aviso], $this->avisos($this->ana));
        $this->assertSame([$aviso], $this->avisos($this->paulo));
        $this->assertSame([], $this->avisos($this->joao));
        $this->assertSame([[null, '/titular?titular='.$this->ribeiro->id]], Notificacao::where('usuario_id', $this->ana)->where('tipo', 'verificacao_suspensa')->get()->map(fn ($n) => [$n->fazenda_id, $n->link])->all());

        EventoDominio::query()->update(['status_consequencia' => 'pendente']);
        app(OutboxService::class)->processarPendentes(500);
        $this->assertSame(2, Notificacao::where('tipo', 'verificacao_suspensa')->count());
        Mail::assertSentCount(1);
    }

    private function token(int $usuario): string
    {
        app('auth')->forgetGuards();

        return Usuario::findOrFail($usuario)->createToken('teste')->plainTextToken;
    }

    public function test_quem_vende_nao_le_o_motivo_nem_a_suspensao_na_proposta_que_a_suspensa_fez(): void
    {
        $this->suspender();

        $resposta = $this->withHeader('Authorization', 'Bearer '.$this->token($this->vizinho))
            ->getJson('/api/negociacoes?fazenda_id='.$this->vizinhaFazenda)->assertOk();

        $feita = collect($resposta->json('negociacoes'))->firstWhere('id', $this->negocios['feita']->id);
        $this->assertSame(['cancelada', null, null], [$feita['status'], $feita['motivo_cancelamento'], $feita['cancelada_por_fazenda_id']]);
        foreach (['suspens', 'verifica', 'IBAMA', 'embargo'] as $palavra) {
            $this->assertStringNotContainsStringIgnoringCase($palavra, $resposta->getContent());
        }
    }

    public function test_a_negociacao_cancelada_nao_se_aceita_nem_se_confirma_e_a_leitura_diz_suspensa(): void
    {
        $this->suspender();
        $servico = app(NegociacaoService::class);

        $this->assertStringContainsString('(atual: cancelada)', $this->frase(fn () => $servico->aceitar($this->ana, $this->negocios['bruno']->id)));
        $this->assertStringContainsString('(atual: cancelada)', $this->frase(fn () => $servico->confirmarVendedor($this->ana, $this->negocios['carlos']->id)));

        $this->withHeader('Authorization', 'Bearer '.$this->token($this->ana))->getJson('/api/titulares/'.$this->ribeiro->id)->assertOk()
            ->assertJsonPath('verificacao.situacao', 'suspensa')
            ->assertJsonPath('verificacao.suspensa_em', '2026-12-28T15:30:00+00:00')
            ->assertJsonPath('verificacao.motivo', 'embargo do IBAMA');
    }

    public function test_reativar_devolve_so_a_verificacao_e_suspender_de_novo_guarda_a_primeira(): void
    {
        $primeira = $this->suspender();
        app(OutboxService::class)->processarPendentes(500);
        $this->travelTo('2026-12-29 10:00:00');

        $this->reativar();

        $this->assertSame('aprovado', Kyc::where('titular_id', $this->ribeiro->id)->value('status'));
        $this->assertSame(['2026-12-29 10:00', $this->admin], [$primeira->fresh()->reativada_em->format('Y-m-d H:i'), $primeira->fresh()->reativada_por_usuario_id]);
        $this->assertSame(2, EventoDominio::where('tipo', 'verificacao_reativada')->count());
        $volta = 'Sua verificação voltou a valer. Os anúncios precisam ser publicados de novo.';
        $suspensa = 'Sua verificação foi suspensa: embargo do IBAMA.';
        $this->assertSame([$suspensa, $volta], $this->avisos($this->ana));
        $this->assertSame([$suspensa, $volta], $this->avisos($this->paulo));
        $this->assertSame([], $this->avisos($this->joao));
        Mail::assertSentCount(1);
        $this->assertSame('retirado', $this->anuncios['cachoeira']->fresh()->status);
        $this->assertSame('retirado', $this->anuncios['barreiro']->fresh()->status);
        $this->assertSame('cancelada', $this->negocios['carlos']->fresh()->status);
        $this->assertSame('ativo', $this->anunciar($this->cachoeira, $this->ana, 61000)->status);

        $this->travelTo('2026-12-30 11:00:00');
        $segunda = $this->suspender('uso_do_documento');

        $this->assertSame(2, SuspensaoDeVerificacao::count());
        $this->assertNotSame($primeira->id, $segunda->id);
        $this->assertSame('embargo_ibama', $primeira->fresh()->motivo);
        $this->assertCount(3, $this->avisos($this->ana));
    }

    public function test_cada_motivo_da_a_sua_frase(): void
    {
        $textos = [
            'uso_do_documento' => 'denúncia de uso do documento por outra pessoa',
            'embargo_ibama' => 'embargo do IBAMA',
            'informacao_falsa' => 'informação falsa na declaração',
        ];
        foreach ($textos as $motivo => $texto) {
            Mail::fake();
            $this->suspender($motivo);
            Mail::assertSent(VerificacaoSuspensa::class, fn (VerificacaoSuspensa $m) => str_contains($m->paragrafos[0], "Motivo: {$texto}. Os anúncios"));
            $avisos = $this->avisos($this->paulo);
            $this->assertSame("Sua verificação foi suspensa: {$texto}.", end($avisos));
            $this->reativar();
        }
    }

    public function test_recusas_nao_gravam(): void
    {
        $semEnvio = Titular::create(['documento' => '39053344705', 'tipo_documento' => 'cpf']);
        $servico = app(SuspensaoDaVerificacao::class);
        $recusa = function (string $frase, callable $acao) {
            $efeitos = Efeitos::de(fn () => $this->frase($acao));
            $this->assertSame($frase, $efeitos->retorno);
            $efeitos->nadaNovo($frase);
        };

        $recusa('Só se suspende uma verificação aprovada.', fn () => $servico->suspender($this->admin, $semEnvio->id, 'embargo_ibama'));
        $recusa('Só se reativa uma verificação suspensa.', fn () => $this->reativar());
        $recusa('Só uma conta da equipe Bovino suspende ou reativa uma verificação.', fn () => $servico->suspender($this->ana, $this->ribeiro->id, 'embargo_ibama'));
        $recusa('Motivo inválido. Use um destes: uso_do_documento, embargo_ibama, informacao_falsa.', fn () => $this->suspender('outro'));
        $this->suspender();
        $recusa('Só se suspende uma verificação aprovada.', fn () => $this->suspender('informacao_falsa'));
        $recusa('Só uma conta da equipe Bovino suspende ou reativa uma verificação.', fn () => $servico->reativar($this->ana, $this->ribeiro->id));
    }

    public function test_a_falha_no_meio_desfaz_tudo_e_nao_manda_email(): void
    {
        $alvo = $this->negocios['feita']->id;
        Negociacao::updating(function (Negociacao $n) use ($alvo) {
            if ($n->id === $alvo) {
                throw new RuntimeException('não grava');
            }
        });

        $efeitos = Efeitos::de(function () {
            try {
                $this->suspender();
            } catch (RuntimeException $e) {
                return $e->getMessage();
            }

            return 'gravou';
        });

        $this->assertSame('não grava', $efeitos->retorno);
        $efeitos->nadaNovo('a falha no meio');
        $this->assertSame('aprovado', Kyc::where('titular_id', $this->ribeiro->id)->value('status'));
        $this->assertSame('ativo', $this->anuncios['cachoeira']->fresh()->status);
        $this->assertSame('aceita', $this->negocios['carlos']->fresh()->status);
        $this->assertSame('proposta', $this->negocios['bruno']->fresh()->status);
        Mail::assertNothingOutgoing();
    }

    public function test_o_email_que_falha_nao_desfaz_a_suspensao(): void
    {
        Mail::shouldReceive('to')->andThrow(new RuntimeException('fora do ar'));

        $this->suspender();

        $this->assertSame('suspenso', Kyc::where('titular_id', $this->ribeiro->id)->value('status'));
        $this->assertSame('retirado', $this->anuncios['cachoeira']->fresh()->status);
    }

    /** SQ3 = A: quem enviou e já saiu não recebe; os donos de hoje, um por pessoa. */
    public function test_quem_enviou_e_saiu_nao_recebe_e_os_donos_de_hoje_recebem(): void
    {
        $bia = $this->pessoa('Bruno Alves', 'bruno.alves@x.com');
        $carla = $this->pessoa('Carla Alves', 'carla@x.com');
        $davi = $this->pessoa('Davi Alves', 'davi@x.com');
        $titular = Titular::create(['documento' => '39053344705', 'tipo_documento' => 'cpf']);
        $sede = $this->fazendaDe('Fazenda Sede', $titular->id, [$bia => 'dono', $carla => 'dono', $davi => 'dono']);
        $retiro = $this->fazendaDe('Fazenda Retiro', $titular->id, [$carla => 'dono']);
        app(KycService::class)->enviar($bia, $titular->id, 'Alves Pecuária', true, true, 'envio-alves');
        Papel::where('usuario_id', $bia)->where('fazenda_id', $sede)->update(['ativo' => null]);

        app(SuspensaoDaVerificacao::class)->suspender($this->admin, $titular->id, 'informacao_falsa');

        Mail::assertSentCount(2);
        Mail::assertSent(VerificacaoSuspensa::class, fn (VerificacaoSuspensa $m) => $m->hasTo('carla@x.com'));
        Mail::assertSent(VerificacaoSuspensa::class, fn (VerificacaoSuspensa $m) => $m->hasTo('davi@x.com'));

        app(SuspensaoDaVerificacao::class)->reativar($this->admin, $titular->id);
        Papel::create(['usuario_id' => $bia, 'fazenda_id' => $retiro, 'papel' => 'dono']);
        Mail::fake();

        app(SuspensaoDaVerificacao::class)->suspender($this->admin, $titular->id, 'informacao_falsa');

        Mail::assertSentCount(1);
        Mail::assertSent(VerificacaoSuspensa::class, fn (VerificacaoSuspensa $m) => $m->hasTo('bruno.alves@x.com'));
    }

    public function test_a_ordem_das_travas_e_nenhuma_depois_do_primeiro_evento(): void
    {
        $espia = new TravasQueAnotam;
        $this->app->instance(Travas::class, $espia);
        DB::listen(function ($consulta) use ($espia) {
            if (! $espia->dentro) {
                $espia->lista[] = strtolower($consulta->sql);
            }
        });

        $this->suspender();

        $ids = fn (array $nomes) => collect($nomes)->map(fn ($n) => $this->anuncios[$n]->id)->sort()->values()->all();
        $this->assertSame(
            ['contaCompartilhada', 'titular', 'anuncios', 'negociacoesAbertasDoAnuncio', 'negociacoesAbertasDoAnuncio', 'negociacao', 'fazendas'],
            array_column($espia->chamadas, 0),
        );
        $this->assertSame([$this->admin], $espia->chamadas[0][1]);
        $this->assertSame([$this->ribeiro->id, false], $espia->chamadas[1][1]);
        $pedidos = $espia->chamadas[2][1][0];
        sort($pedidos);
        $this->assertSame($ids(['cachoeira', 'barreiro', 'vizinha']), $pedidos);
        $this->assertSame([$this->negocios['feita']->id], $espia->chamadas[5][1]);
        $fazendas = [$this->cachoeira, $this->barreiro, $this->carlosFazenda, $this->brunoFazenda];
        sort($fazendas);
        $this->assertSame($fazendas, $espia->chamadas[6][1][0]);

        // Entre a conta e o titular, nenhuma leitura; depois do primeiro evento, nenhuma trava.
        $conta = array_search('trava:contaCompartilhada', $espia->lista, true);
        $this->assertSame(['trava:contaCompartilhada', 'fim', 'trava:titular', 'fim'], array_slice($espia->lista, $conta, 4));
        $primeiroEvento = array_key_first(array_filter($espia->lista, fn ($l) => str_starts_with($l, 'insert into "eventos_dominio"')));
        $this->assertNotNull($primeiroEvento);
        $this->assertSame([], array_values(array_filter(array_slice($espia->lista, $primeiroEvento), fn ($l) => str_starts_with($l, 'trava:'))));
    }
}
