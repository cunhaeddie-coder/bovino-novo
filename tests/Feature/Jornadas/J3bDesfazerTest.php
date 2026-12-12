<?php

namespace Tests\Feature\Jornadas;

use App\Exceptions\FazendaNaoEncontrada;
use App\Mail\ConfirmeEmailNovo;
use App\Mail\Convite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Jornadas\Apoio\Efeitos;
use Tests\Feature\Jornadas\Apoio\MontaElenco;
use Tests\TestCase;

/**
 * J3b (DA18), desfazer, o "fim da etapa 3": do banco vazio, a equipe se monta (os passos 1 a 6c e a Carla dona do passo 12 da
 * J3a, pelas mesmas rotas e sem conferir de novo os efeitos de cada uma) e depois tudo o que se desfaz: o convite cancelado e
 * o reenviado, o gerente tirado que perde o acesso na hora, o movimento dele que a dona desfaz, quem sai da equipe, a última
 * dona que não sai, a fazenda com registros que não se apaga, a vazia que se apaga, e o e-mail pedido e não confirmado. Cada
 * passo da J3b confere TODAS as tabelas, os eventos de domínio, os eventos da conta e os e-mails (`Efeitos`). Valores
 * diferentes em tudo (R3).
 *
 * O elenco é o da J3a: Ana Ribeiro (dona) na "Fazenda Boa Esperança", Bruno Costa (gerente, compra 3 garrotes de R$ 810,00,
 * R$ 880,00 e R$ 950,00, grava a unidade de área, cria o Açude e a Grota e leva os garrotes ao Açude) e Carla Mendes (dona
 * da Fazenda Santa Clara e convidada como dona da Boa Esperança).
 *
 * Frase do "fim da etapa" -> passo e asserção:
 *
 * | Frase | Passo | Asserção |
 * |---|---|---|
 * | "o convite cancelado não abre" | 1 | `convite_cancelado`; o link de Diego recebe "não vale mais" ao consultar e ao aceitar, sem efeito |
 * | (reenviar) o link antigo não vale, o novo vale | 2 | `convite_reenviado`; o antigo recebe a recusa; o novo consulta |
 * | "o gerente tirado perde o acesso na hora" | 3 | papel encerrado (`tirado`, por Ana); `membro_tirado`; a próxima requisição de Bruno, a recusa uniforme (compras, piquetes, movimento, desfazer e Configurações), sem efeito |
 * | (Bruno tirado) o que ele fez continua com o nome dele | 3 | compra, movimento, piquetes e Configurações seguem com "Bruno Costa"; a conta dele continua e o `eu` vem sem fazendas |
 * | (3a, depois do plano) a dona desfaz o movimento da equipe | 3a | `movimento_pastagem_desfeito` com autor Ana; `desfeito_por` Ana; "Desfeito por" Ana e "Bruno Costa" como quem moveu |
 * | (a dona) sair | 4 | Carla sai: `membro_saiu`; o papel dela encerra (`saiu`) |
 * | "a última dona não consegue sair" | 5 | 422 com a frase da última produtora; nada muda |
 * | (apagar com registros) | 6 | 422 com o motivo da equipe; nada muda |
 * | (apagar a vazia) | 7 | `fazenda_apagada`; papel encerrado; titular desligado; some do `eu`; gravar nela, a recusa uniforme; o CPF serve numa fazenda nova |
 * | "Tudo sem ninguém mexer no servidor" | todos | só rotas HTTP |
 * | (e-mail pedido e não confirmado) | 8 | entra só com o antigo |
 */
class J3bDesfazerTest extends TestCase
{
    use MontaElenco;
    use RefreshDatabase;

    private const ANA = 'ana.ribeiro@boaesperanca.test';

    private const BRUNO = 'bruno.costa@boaesperanca.test';

    private const CARLA = 'carla.mendes@santaclara.test';

    private const NAO_VALE = 'Este convite não vale mais. Peça um novo a quem convidou você.';

    private function autorDoEvento(string $tipo): int
    {
        return (int) DB::table('eventos_dominio')->where('tipo', $tipo)->orderByDesc('id')->value('usuario_id');
    }

    private function recusaDeFazenda(TestResponse $resposta): void
    {
        $resposta->assertStatus(422);
        $this->assertSame(['mensagem' => FazendaNaoEncontrada::MENSAGEM, 'codigo' => FazendaNaoEncontrada::CODIGO], $resposta->json());
    }

    private function tokenDoConvite(string $email): string
    {
        return $this->tokenDoEmail(Convite::class, $email);
    }

    public function test_j3b_do_banco_vazio_ate_o_desfazer(): void
    {
        Carbon::setTestNow('2026-12-12 09:00:00');
        $this->prepararSite();
        config(['session.driver' => 'database']);
        Mail::fake();
        $this->assertSame(0, DB::table('usuarios')->count());

        // ---- 0 a equipe montada (J3a, passos 1 a 6c e a Carla dona do passo 12), sem conferir de novo os efeitos --------------------------
        $this->elencoDoProdutor('Ana Ribeiro', self::ANA, 'Fazenda Boa Esperança', 'MS', '11144477735');
        $fazenda = $this->fazendaId;
        $ana = $this->donoId;
        $sessaoAna = $this->sessaoAtual();

        $this->chamar('POST', "/api/fazendas/{$fazenda}/convites", ['nome' => 'Bruno Costa', 'email' => self::BRUNO, 'papel' => 'gerente', 'chave_idempotencia' => 'j3b-convite-bruno'])->assertCreated();
        $this->usarSessao([]);
        $aceite = $this->chamar('POST', '/api/convites/aceitar-criando-conta', [
            'token' => $this->tokenDoConvite(self::BRUNO), 'nome' => 'Bruno Costa', 'genero' => 'masculino', 'senha' => self::SENHA, 'senha_confirmacao' => self::SENHA,
            'termos_versao' => config('bovino.termos.versao'),
        ])->assertCreated();
        $bruno = (int) DB::table('usuarios')->where('email', self::BRUNO)->value('id');
        $sessaoBruno = $this->sessaoDe($aceite);
        $this->usarSessao($sessaoBruno);

        $this->acao('/api/fornecedores', ['nome' => 'Gado Sul', 'chave_idempotencia' => 'j3b-forn'])->assertCreated();
        $grupos = array_map(fn (string $p) => ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'preco_por_cabeca' => $p], ['810.00', '880.00', '950.00']);
        $this->acao('/api/compras', [
            'fornecedor_id' => (int) DB::table('fornecedores')->value('id'), 'data_compra' => '2026-12-12 08:30:00', 'chave_idempotencia' => 'j3b-compra', 'grupos' => $grupos,
        ])->assertCreated();
        $compraId = (int) DB::table('compras')->value('id');
        $this->chamar('PUT', '/api/configuracoes/pastagem', ['fazenda_id' => $fazenda, 'chave_idempotencia' => 'j3b-cfg', 'unidade_area' => 'hectare'])->assertOk();
        foreach (['Açude' => 30, 'Grota' => 21] as $nome => $descanso) {
            $this->acao('/api/piquetes', ['nome' => $nome, 'dias_descanso' => $descanso, 'chave_idempotencia' => "j3b-piquete-{$nome}"])->assertCreated();
        }
        $acude = (int) DB::table('piquetes')->where('nome', 'Açude')->value('id');
        $garrotes = DB::table('animais')->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
        $movimentoId = (int) $this->acao('/api/pastagem/movimentos', [
            'data' => '2026-12-12', 'chave_idempotencia' => 'j3b-mov', 'selecao' => ['tipo' => 'animais', 'animal_ids' => $garrotes], 'destinos' => [['piquete_id' => $acude]],
        ])->assertCreated()->json('movimento.id');

        // A Carla já tem a dela (nascida pelo cadastro) e é convidada como dona da Boa Esperança.
        $this->usarSessao([]);
        $this->elencoDoProdutor('Carla Mendes', self::CARLA, 'Fazenda Santa Clara', 'SP', '52998224725');
        $carla = $this->donoId;
        $sessaoCarla = $this->sessaoAtual();
        $this->fazendaId = $fazenda;
        $this->usarSessao($sessaoAna);
        $this->chamar('POST', "/api/fazendas/{$fazenda}/convites", ['nome' => 'Carla Mendes', 'email' => self::CARLA, 'papel' => 'dono', 'chave_idempotencia' => 'j3b-convite-carla'])->assertCreated();
        $this->usarSessao($sessaoCarla);
        $this->chamar('POST', '/api/convites/aceitar', ['token' => $this->tokenDoConvite(self::CARLA)])->assertOk();
        $this->assertSame(['dono', 'gerente', 'dono'], DB::table('papeis')->where('fazenda_id', $fazenda)->orderBy('id')->pluck('papel')->all());
        $this->usarSessao($sessaoAna);

        // ---- 1 Ana convida Diego e cancela -----------------------------------------------------------------------------------------------
        $diego = (int) Efeitos::de(fn () => $this->chamar('POST', "/api/fazendas/{$fazenda}/convites", [
            'nome' => 'Diego Melo', 'email' => 'diego.melo@boaesperanca.test', 'papel' => 'gerente', 'chave_idempotencia' => 'j3b-convite-diego',
        ])->assertCreated()->json('convite.id'))
            ->exatamente(['convites' => 1], ['convite_enviado'], '1 Ana convida Diego', [], ['Convite > diego.melo@boaesperanca.test'])->retorno;
        $tokenDeDiego = $this->tokenDoConvite('diego.melo@boaesperanca.test');
        Efeitos::de(fn () => $this->chamar('POST', "/api/fazendas/{$fazenda}/convites/{$diego}/cancelar")->assertOk())
            ->exatamente([], ['convite_cancelado'], '1 Ana cancela o convite de Diego', [], []);
        $this->assertSame('cancelado', DB::table('convites')->where('id', $diego)->value('situacao'));
        $this->assertSame($ana, (int) DB::table('convites')->where('id', $diego)->value('cancelado_por_id'));
        $this->usarSessao([]);
        $diegoRecusado = Efeitos::de(fn () => [
            'consultar' => $this->chamar('POST', '/api/convites/consultar', ['token' => $tokenDeDiego]),
            'aceitar' => $this->chamar('POST', '/api/convites/aceitar-criando-conta', [
                'token' => $tokenDeDiego, 'nome' => 'Diego Melo', 'genero' => 'masculino', 'senha' => self::SENHA, 'senha_confirmacao' => self::SENHA,
                'termos_versao' => config('bovino.termos.versao'),
            ]),
        ]);
        $diegoRecusado->nadaNovo('1 o link de Diego cancelado');
        foreach ($diegoRecusado->retorno as $resposta) {
            $resposta->assertStatus(422)->assertJsonPath('mensagem', self::NAO_VALE);
        }
        $this->assertSame(0, DB::table('usuarios')->where('email', 'diego.melo@boaesperanca.test')->count());

        // ---- 2 Ana reenvia o convite de Elisa: o link antigo não vale, o novo vale ----------------------------------------------------------------
        $this->usarSessao($sessaoAna);
        $elisa = (int) $this->chamar('POST', "/api/fazendas/{$fazenda}/convites", [
            'nome' => 'Elisa Prado', 'email' => 'elisa.prado@boaesperanca.test', 'papel' => 'gerente', 'chave_idempotencia' => 'j3b-convite-elisa',
        ])->assertCreated()->json('convite.id');
        $tokenAntigo = $this->tokenDoConvite('elisa.prado@boaesperanca.test');
        Efeitos::de(fn () => $this->chamar('POST', "/api/fazendas/{$fazenda}/convites/{$elisa}/reenviar")->assertOk()->assertJsonPath('email_enviado', true))
            ->exatamente([], ['convite_reenviado'], '2 Ana reenvia o convite de Elisa', [], ['Convite > elisa.prado@boaesperanca.test']);
        $tokenNovo = $this->tokenDoConvite('elisa.prado@boaesperanca.test');
        $this->assertNotSame($tokenAntigo, $tokenNovo);
        $this->usarSessao([]);
        Efeitos::de(fn () => $this->chamar('POST', '/api/convites/consultar', ['token' => $tokenAntigo])->assertStatus(422)->assertJsonPath('mensagem', self::NAO_VALE))
            ->nadaNovo('2 o link antigo de Elisa');
        $this->chamar('POST', '/api/convites/consultar', ['token' => $tokenNovo])->assertOk()->assertJsonPath('email', 'elisa.prado@boaesperanca.test')->assertJsonPath('papel', 'gerente');

        // ---- 3 Ana tira Bruno -----------------------------------------------------------------------------------------------------------------------
        $this->usarSessao($sessaoAna);
        $papelDeBruno = (int) DB::table('papeis')->where('usuario_id', $bruno)->where('fazenda_id', $fazenda)->value('id');
        Efeitos::de(fn () => $this->chamar('POST', "/api/fazendas/{$fazenda}/equipe/{$papelDeBruno}/tirar")->assertOk())
            ->exatamente([], ['membro_tirado'], '3 Ana tira Bruno', [], []);
        $papel = DB::table('papeis')->where('id', $papelDeBruno)->first();
        $this->assertNull($papel->ativo);
        $this->assertSame(['tirado', $ana], [$papel->motivo_encerramento, (int) $papel->encerrado_por_id]);
        $this->assertNotNull($papel->encerrado_em);
        $this->assertSame($ana, $this->autorDoEvento('membro_tirado'));

        // A próxima requisição de Bruno, a recusa uniforme: ler, mover, desfazer o próprio movimento e gravar nas Configurações.
        $this->usarSessao($sessaoBruno);
        $recusas = Efeitos::de(fn () => [
            'compra' => $this->ler("/api/compras/{$compraId}"),
            'piquetes' => $this->ler('/api/piquetes'),
            'movimentos' => $this->ler('/api/pastagem/movimentos'),
            'mover' => $this->acao('/api/pastagem/movimentos', [
                'data' => '2026-12-12', 'chave_idempotencia' => 'j3b-mov-bruno', 'selecao' => ['tipo' => 'animais', 'animal_ids' => [$garrotes[0]]],
                'destinos' => [['piquete_id' => (int) DB::table('piquetes')->where('nome', 'Grota')->value('id')]],
            ]),
            'desfazer' => $this->acao("/api/pastagem/movimentos/{$movimentoId}/desfazer", ['chave_idempotencia' => 'j3b-desfaz-bruno']),
            'configuracoes' => $this->chamar('PUT', '/api/configuracoes/pastagem', ['fazenda_id' => $fazenda, 'chave_idempotencia' => 'j3b-cfg-bruno', 'unidade_area' => 'alqueire_paulista']),
            'historico' => $this->ler('/api/configuracoes/historico'),
            'equipe' => $this->chamar('GET', "/api/fazendas/{$fazenda}/equipe"),
        ]);
        $recusas->nadaNovo('3 as recusas a Bruno tirado');
        foreach ($recusas->retorno as $resposta) {
            $this->recusaDeFazenda($resposta);
        }
        // A conta dele continua; só a fazenda sai da lista.
        $eu = $this->chamar('GET', '/api/auth/eu')->assertOk();
        $this->assertSame(['Bruno Costa', []], [$eu->json('usuario.nome'), $eu->json('fazendas')]);
        $this->assertSame(self::BRUNO, DB::table('usuarios')->where('id', $bruno)->value('email'));

        // O que ele fez continua com o nome dele.
        $this->usarSessao($sessaoAna);
        $this->assertSame('Bruno Costa', $this->ler("/api/compras/{$compraId}")->assertOk()->json('registrado_por'));
        $this->assertSame('Bruno Costa', $this->ler('/api/pastagem/movimentos')->assertOk()->json('movimentos.0.usuario'));
        $this->assertSame(['Bruno Costa'], array_values(array_unique(array_column($this->ler('/api/configuracoes/historico')->assertOk()->json('historico'), 'usuario'))));
        $this->assertContains('Bruno Costa', array_column($this->ler("/api/piquetes/{$acude}")->assertOk()->json('piquete.historico'), 'usuario'));
        $this->assertSame(3, DB::table('animais')->where('piquete_id', $acude)->count());

        // ---- 3a Ana desfaz o movimento que Bruno fez (F6) ------------------------------------------------------------------------------------------------------
        $desfeito = Efeitos::de(fn () => $this->acao("/api/pastagem/movimentos/{$movimentoId}/desfazer", ['chave_idempotencia' => 'j3b-desfaz-ana'])
            ->assertOk()->assertJsonPath('reenvio_detectado', false)->json('movimento'))
            ->exatamente([], ['movimento_pastagem_desfeito'], '3a Ana desfaz o movimento de Bruno', [], [])
            ->retorno;
        $this->assertSame(3, DB::table('animais')->whereNull('piquete_id')->count(), 'os 3 garrotes voltaram a ficar sem piquete');
        $this->assertSame($ana, $this->autorDoEvento('movimento_pastagem_desfeito'));
        $this->assertSame($ana, (int) DB::table('movimentos_pastagem')->where('id', $movimentoId)->value('desfeito_por'));
        $this->assertSame($bruno, (int) DB::table('movimentos_pastagem')->where('id', $movimentoId)->value('usuario_id'));
        $this->assertSame('Ana Ribeiro', $desfeito['desfeito']['usuario']);
        $this->assertSame('Bruno Costa', $desfeito['usuario']);
        $entrada = collect($this->ler("/api/piquetes/{$acude}")->assertOk()->json('piquete.historico'))->firstWhere('tipo', 'entrada');
        $this->assertSame(['Bruno Costa', 'Ana Ribeiro'], [$entrada['movimento']['usuario'], $entrada['movimento']['desfeito']['usuario']]);

        // ---- 4 Carla sai ---------------------------------------------------------------------------------------------------------------------------------------------------
        $this->usarSessao($sessaoCarla);
        Efeitos::de(fn () => $this->chamar('POST', "/api/fazendas/{$fazenda}/sair")->assertOk())
            ->exatamente([], ['membro_saiu'], '4 Carla sai', [], []);
        $this->assertSame($carla, $this->autorDoEvento('membro_saiu'));
        $this->assertSame('saiu', DB::table('papeis')->where('usuario_id', $carla)->where('fazenda_id', $fazenda)->value('motivo_encerramento'));
        $this->assertSame(['Fazenda Santa Clara'], array_column($this->chamar('GET', '/api/auth/eu')->assertOk()->json('fazendas'), 'nome'));

        // ---- 5 Ana, a última dona, tenta sair ----------------------------------------------------------------------------------------------------------------------------------
        $this->usarSessao($sessaoAna);
        $saida = Efeitos::de(fn () => $this->chamar('POST', "/api/fazendas/{$fazenda}/sair")->assertStatus(422));
        $saida->nadaNovo('5 a última dona tenta sair');
        $this->assertStringStartsWith('Você é ', $saida->retorno->json('mensagem'));
        $this->assertSame(1, DB::table('papeis')->where('fazenda_id', $fazenda)->whereNull('encerrado_em')->count());

        // ---- 6 Ana tenta apagar a Boa Esperança, que tem a compra --------------------------------------------------------------------------------------------------------------
        $motivo = $this->chamar('GET', "/api/fazendas/{$fazenda}/equipe")->assertOk()->json('fazenda.motivo_nao_pode_apagar');
        $this->assertNotNull($motivo);
        $apagar = Efeitos::de(fn () => $this->chamar('POST', "/api/fazendas/{$fazenda}/apagar", ['nome_confirmacao' => 'Fazenda Boa Esperança'])->assertStatus(422));
        $apagar->nadaNovo('6 apagar a fazenda com registros');
        $this->assertSame($motivo, $apagar->retorno->json('mensagem'));
        $this->assertNull(DB::table('fazendas')->where('id', $fazenda)->value('apagada_em'));

        // ---- 7 Ana cria a Fazenda Teste Errado com outro CPF e a apaga -----------------------------------------------------------------------------------------------------
        $errada = (int) Efeitos::de(fn () => $this->chamar('POST', '/api/fazendas', [
            'nome' => 'Fazenda Teste Errado', 'estado' => 'GO', 'documento' => '12345678909', 'chave_idempotencia' => 'j3b-errada',
        ])->assertCreated()->json('fazenda.id'))
            ->exatamente(['fazendas' => 1, 'papeis' => 1, 'titulares' => 1], ['fazenda_criada'], '7 Ana cria a fazenda errada', [], [])->retorno;
        $titularErrado = (int) DB::table('fazendas')->where('id', $errada)->value('titular_id');
        Efeitos::de(fn () => $this->chamar('POST', "/api/fazendas/{$errada}/apagar", ['nome_confirmacao' => 'Fazenda Teste Errado'])->assertOk())
            ->exatamente([], ['fazenda_apagada'], '7 Ana apaga a fazenda errada', [], []);
        $apagada = DB::table('fazendas')->where('id', $errada)->first();
        $this->assertNotNull($apagada->apagada_em);
        $this->assertSame([$ana, null], [(int) $apagada->apagada_por_id, $apagada->titular_id], 'a fazenda apagada solta o titular');
        $this->assertSame(['fazenda_apagada'], DB::table('papeis')->where('fazenda_id', $errada)->pluck('motivo_encerramento')->all());
        $this->assertSame(1, DB::table('titulares')->where('id', $titularErrado)->count(), 'o titular fica, sem fazenda');
        $this->assertSame(['Fazenda Boa Esperança'], array_column($this->chamar('GET', '/api/auth/eu')->assertOk()->json('fazendas'), 'nome'));
        $this->fazendaId = $errada;
        Efeitos::de(fn () => $this->recusaDeFazenda($this->acao('/api/fornecedores', ['nome' => 'Fornecedor Fantasma', 'chave_idempotencia' => 'j3b-fantasma'])))
            ->nadaNovo('7 gravar na fazenda apagada');
        // O CPF dela volta a servir numa fazenda nova da própria Ana: o titular sem fazenda é reaproveitado, sem KYC.
        Efeitos::de(fn () => $this->chamar('POST', '/api/fazendas', [
            'nome' => 'Fazenda Segunda Chance', 'estado' => 'MT', 'documento' => '12345678909', 'chave_idempotencia' => 'j3b-segunda',
        ])->assertCreated())
            ->exatamente(['fazendas' => 1, 'papeis' => 1], ['fazenda_criada'], '7 o CPF volta a servir', [], []);
        $this->assertSame($titularErrado, (int) DB::table('fazendas')->where('nome', 'Fazenda Segunda Chance')->value('titular_id'));
        $this->assertSame(['Fazenda Boa Esperança', 'Fazenda Segunda Chance'], array_column($this->chamar('GET', '/api/auth/eu')->assertOk()->json('fazendas'), 'nome'));

        // ---- 8 Ana pede a troca para outro e-mail e não clica: entra só com o antigo -------------------------------------------------------------------------------------------
        Efeitos::de(fn () => $this->chamar('POST', '/api/conta/email', ['email_novo' => 'ana.lima@boaesperanca.test', 'senha_atual' => self::SENHA])->assertOk())
            ->exatamente(['links_da_conta' => 1], [], '8 o pedido de troca de e-mail', ['troca_de_email_pedida'], ['ConfirmeEmailNovo > ana.lima@boaesperanca.test']);
        $this->assertNotSame('', $this->tokenDoEmail(ConfirmeEmailNovo::class, 'ana.lima@boaesperanca.test'));
        $this->usarSessao([]);
        $this->chamar('POST', '/api/auth/login', ['identificador' => 'ana.lima@boaesperanca.test', 'senha' => self::SENHA])->assertStatus(422);
        $this->entrar(self::ANA);
        $this->assertSame(self::ANA, DB::table('usuarios')->where('id', $ana)->value('email'));
    }
}
