<?php

namespace Tests\Feature\Jornadas;

use App\Exceptions\FazendaNaoEncontrada;
use App\Mail\ConfirmeEmailNovo;
use App\Mail\ConfirmeSeuEmail;
use App\Mail\Convite;
use App\Mail\EmailTrocado;
use App\Mail\NovaSenha;
use App\Mail\SenhaAlterada;
use App\Services\ContaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Jornadas\Apoio\Efeitos;
use Tests\Feature\Jornadas\Apoio\MontaElenco;
use Tests\TestCase;

/**
 * J3a (DA18), do zero à equipe, o "fim da etapa 3": do banco vazio, uma conta se cadastra, confirma o e-mail, cria a
 * fazenda com o CPF e convida um gerente; o gerente cria a senha pelo link e trabalha na fazenda com o nome dele; a dona
 * troca nome, e-mail e senha pela Minha conta, recupera a senha e divide a fazenda com outra dona que já tinha a dela.
 * Só caminhos de uso: tudo é rota HTTP com a sessão em cookie (driver `database`, como na homologação, para provar os outros
 * aparelhos); os e-mails vêm do `Mail::fake()`. Cada passo confere TODAS as tabelas, os eventos de domínio, os eventos da
 * conta e os e-mails enviados (`Efeitos`). Nomes, e-mails, documentos e valores diferentes em tudo (R3).
 *
 * O elenco: Ana Ribeiro (dona, feminino), "Fazenda Boa Esperança" (MS, CPF 111.444.777-35); Bruno Costa (gerente,
 * masculino); Carla Mendes, que já tem a "Fazenda Santa Clara" (SP, CPF 529.982.247-25). Bruno compra 3 garrotes de
 * R$ 810,00, R$ 880,00 e R$ 950,00 (total R$ 2.640,00) do fornecedor "Gado Sul".
 *
 * Frase do "fim da etapa" -> passo e asserção:
 *
 * | Frase | Passo | Asserção |
 * |---|---|---|
 * | "uma conta com um e-mail novo se cadastra" | 1 | +1 usuário, +1 aceite dos termos, +1 link; `conta_criada` e `termos_aceitos`; `ConfirmeSeuEmail` à Ana |
 * | "confirma o e-mail" | 2 | `email_confirmado`; nada mais; o `eu` mostra o gênero feminino |
 * | "aceita os termos" | 1 | o aceite da versão atual nasce no cadastro; o `eu` não traz termos pendentes |
 * | "cria a fazenda com o CPF" | 3 | +1 fazenda, +1 titular, +1 papel de dono; `fazenda_criada` com autor Ana |
 * | "convida um gerente" | 4 | +1 convite; `convite_enviado`; `Convite` ao Bruno |
 * | "O gerente cria a senha pelo link" | 5 | +1 usuário confirmado com `masculino`, +1 aceite, +1 papel de gerente concedido por Ana; `membro_entrou`; a sessão abre |
 * | "registra uma compra com o nome dele" | 6 | o evento `compra_concluida` tem autor Bruno e o detalhe diz `registrado_por: Bruno Costa` |
 * | (6a a 6c, depois do plano) o gerente na Configurações e na Pastagem | 6a, 6b, 6c | autor Bruno na linha do histórico, no evento e na leitura |
 * | "não vê a equipe nem o titular" | 7 | a equipe, editar a fazenda, convidar e a Carteira do titular recusam com a frase uniforme, sem efeito |
 * | "troca nome" | 8 | `nome_trocado`; o `eu` traz o nome novo |
 * | "troca e-mail" | 9 | antes do link só o antigo entra; com o link `email_trocado`, `EmailTrocado` ao antigo, só o novo entra |
 * | "troca senha" | 10 | a outra sessão cai (401), a atual continua; `senha_trocada`; `SenhaAlterada` |
 * | "recupera a senha pelo e-mail" | 11 | `NovaSenha`; `senha_redefinida`; todas as sessões caem; entra com a senha nova |
 * | "alterna entre duas fazendas" | 12 | Carla é convidada como dona, aceita logada e o `eu` lista as duas; um fornecedor em cada fazenda, com autor Carla |
 * | "Tudo sem ninguém mexer no servidor" | todos | só rotas HTTP; nenhum registro foi gravado direto no banco |
 */
class J3aDoZeroAEquipeTest extends TestCase
{
    use MontaElenco;
    use RefreshDatabase;

    private const ANA = 'ana.ribeiro@boaesperanca.test';

    private const ANA_NOVO = 'ana.lima@boaesperanca.test';

    private const BRUNO = 'bruno.costa@boaesperanca.test';

    private const CARLA = 'carla.mendes@santaclara.test';

    private function autorDoEvento(string $tipo): int
    {
        return (int) DB::table('eventos_dominio')->where('tipo', $tipo)->orderByDesc('id')->value('usuario_id');
    }

    /** @param  array<string,mixed>  $resposta */
    private function recusaDeFazenda($resposta): void
    {
        $resposta->assertStatus(422);
        $this->assertSame(['mensagem' => FazendaNaoEncontrada::MENSAGEM, 'codigo' => FazendaNaoEncontrada::CODIGO], $resposta->json());
    }

    public function test_j3a_do_banco_vazio_ate_a_equipe(): void
    {
        Carbon::setTestNow('2026-12-12 09:00:00');
        $this->prepararSite();
        config(['session.driver' => 'database']);
        Mail::fake();

        // ---- 0 o banco está vazio -----------------------------------------------------------------------------
        foreach (['usuarios', 'fazendas', 'titulares', 'papeis', 'convites', 'aceites_termos', 'links_da_conta', 'eventos_dominio', 'eventos_conta', 'compras', 'piquetes'] as $tabela) {
            $this->assertSame(0, DB::table($tabela)->count(), "{$tabela} deve começar vazia");
        }

        // ---- 1 Ana se cadastra, com o gênero feminino ---------------------------------------------------------
        Efeitos::de(fn () => $this->chamar('POST', '/api/auth/registrar', [
            'nome' => 'Ana Ribeiro', 'genero' => 'feminino', 'email' => self::ANA, 'senha' => self::SENHA, 'senha_confirmacao' => self::SENHA,
            'termos_versao' => config('bovino.termos.versao'),
        ])->assertStatus(202))
            ->exatamente(['aceites_termos' => 1, 'links_da_conta' => 1, 'usuarios' => 1], [], '1 o cadastro de Ana', ['conta_criada', 'termos_aceitos'], ['ConfirmeSeuEmail > '.self::ANA]);
        $ana = DB::table('usuarios')->where('email', self::ANA)->first();
        $this->assertSame(['feminino', null], [$ana->genero, $ana->email_confirmado_em]);
        $this->assertSame(config('bovino.termos.versao'), DB::table('aceites_termos')->where('usuario_id', $ana->id)->value('versao'));

        // ---- 2 Ana confirma pelo link ---------------------------------------------------------------------------
        $token = $this->tokenDoEmail(ConfirmeSeuEmail::class, self::ANA);
        Efeitos::de(fn () => $this->chamar('POST', '/api/auth/confirmar-email', ['token' => $token])->assertOk())
            ->exatamente([], [], '2 Ana confirma o e-mail', ['email_confirmado'], []);
        $this->assertNotNull(DB::table('usuarios')->where('id', $ana->id)->value('email_confirmado_em'));

        // ---- 3 Ana entra e cria a Fazenda Boa Esperança com o CPF ------------------------------------------------
        Efeitos::de(fn () => $this->entrar(self::ANA))->nadaNovo('3 o login de Ana');
        $eu = $this->chamar('GET', '/api/auth/eu')->assertOk();
        $this->assertSame('feminino', $eu->json('usuario.genero'));
        $this->assertSame([], $eu->json('fazendas'));
        $this->assertFalse($eu->json('termos_pendentes'), 'o aceite do cadastro vale: o porteiro não pede de novo');

        Efeitos::de(fn () => $this->chamar('POST', '/api/fazendas', [
            'nome' => 'Fazenda Boa Esperança', 'estado' => 'MS', 'documento' => '11144477735', 'chave_idempotencia' => 'j3a-fazenda',
        ])->assertCreated()->json('fazenda.id'))
            ->exatamente(['fazendas' => 1, 'papeis' => 1, 'titulares' => 1], ['fazenda_criada'], '3 Ana cria a fazenda');
        $this->fazendaId = (int) DB::table('fazendas')->value('id');
        $fazenda = $this->fazendaId;
        $this->assertSame($ana->id, $this->autorDoEvento('fazenda_criada'));
        $papel = DB::table('papeis')->sole();
        $this->assertSame([$ana->id, $fazenda, 'dono'], [$papel->usuario_id, $papel->fazenda_id, $papel->papel]);
        $this->assertSame('11144477735', DB::table('titulares')->value('documento'));
        $sessaoAna = $this->sessaoAtual();

        // ---- 4 Ana convida Bruno Costa como gerente -----------------------------------------------------------------
        Efeitos::de(fn () => $this->chamar('POST', "/api/fazendas/{$fazenda}/convites", [
            'nome' => 'Bruno Costa', 'email' => self::BRUNO, 'papel' => 'gerente', 'chave_idempotencia' => 'j3a-convite-bruno',
        ])->assertCreated()->assertJsonPath('email_enviado', true))
            ->exatamente(['convites' => 1], ['convite_enviado'], '4 Ana convida Bruno', [], ['Convite > '.self::BRUNO]);
        $this->assertSame($ana->id, $this->autorDoEvento('convite_enviado'));

        // ---- 5 Bruno aceita criando a senha e escolhe o gênero masculino (PR7) ------------------------------------------
        $this->usarSessao([]);
        $tokenDeBruno = $this->tokenDoEmail(Convite::class, self::BRUNO);
        $this->chamar('POST', '/api/convites/consultar', ['token' => $tokenDeBruno])->assertOk()
            ->assertJsonPath('papel', 'gerente')->assertJsonPath('conta_existe', false)->assertJsonPath('convidado_por.nome', 'Ana Ribeiro');
        $aceite = Efeitos::de(fn () => $this->chamar('POST', '/api/convites/aceitar-criando-conta', [
            'token' => $tokenDeBruno, 'nome' => 'Bruno Costa', 'genero' => 'masculino', 'senha' => self::SENHA, 'senha_confirmacao' => self::SENHA,
            'termos_versao' => config('bovino.termos.versao'),
        ])->assertCreated())
            ->exatamente(['aceites_termos' => 1, 'papeis' => 1, 'usuarios' => 1], ['membro_entrou'], '5 Bruno aceita o convite', ['conta_criada', 'termos_aceitos', 'email_confirmado'], []);
        $bruno = DB::table('usuarios')->where('email', self::BRUNO)->first();
        $this->assertSame(['masculino', true], [$bruno->genero, $bruno->email_confirmado_em !== null]);
        $papelDeBruno = DB::table('papeis')->where('usuario_id', $bruno->id)->sole();
        $this->assertSame([$fazenda, 'gerente', $ana->id], [$papelDeBruno->fazenda_id, $papelDeBruno->papel, $papelDeBruno->concedido_por_id]);
        $this->assertNotNull($papelDeBruno->convite_id);
        $this->assertSame('aceito', DB::table('convites')->where('id', $papelDeBruno->convite_id)->value('situacao'));
        $this->assertSame($bruno->id, $this->autorDoEvento('membro_entrou'));
        $this->usarSessao($this->sessaoDe($aceite->retorno));
        $eu = $this->chamar('GET', '/api/auth/eu')->assertOk();
        $this->assertSame(['Bruno Costa', 'masculino'], [$eu->json('usuario.nome'), $eu->json('usuario.genero')]);
        $this->assertSame([['id' => $fazenda, 'nome' => 'Fazenda Boa Esperança', 'estado' => 'MS', 'papel' => 'gerente']], array_map(
            fn ($f) => array_intersect_key($f, array_flip(['id', 'nome', 'estado', 'papel'])), $eu->json('fazendas')
        ));
        $sessaoBruno = $this->sessaoAtual();

        // ---- 6 Bruno cadastra um fornecedor e registra a compra de 3 garrotes a R$ 2.640,00 -------------------------------
        Efeitos::de(fn () => $this->acao('/api/fornecedores', ['nome' => 'Gado Sul', 'chave_idempotencia' => 'j3a-forn'])->assertCreated())
            ->exatamente(['fornecedores' => 1], ['fornecedor_cadastrado'], '6 o fornecedor de Bruno', [], []);
        $this->assertSame($bruno->id, $this->autorDoEvento('fornecedor_cadastrado'));
        $fornecedor = (int) DB::table('fornecedores')->value('id');
        $grupos = array_map(fn (string $p) => ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'preco_por_cabeca' => $p], ['810.00', '880.00', '950.00']);
        $compra = Efeitos::de(fn () => $this->acao('/api/compras', [
            'fornecedor_id' => $fornecedor, 'data_compra' => '2026-12-12 08:30:00', 'chave_idempotencia' => 'j3a-compra', 'grupos' => $grupos,
        ])->assertCreated()->assertJsonPath('compra.valor_total', '2640.00'))
            ->exatamente(['animais' => 3, 'compra_itens' => 3, 'compras' => 1, 'formas_pagamento' => 1, 'obrigacoes_financeiras' => 1], ['forma_pagamento_liquidada', 'compra_concluida'], '6 a compra de Bruno', [], []);
        $this->assertSame($bruno->id, $this->autorDoEvento('compra_concluida'));
        $compraId = (int) DB::table('compras')->value('id');
        $detalhe = $this->ler("/api/compras/{$compraId}")->assertOk();
        $this->assertSame('Bruno Costa', $detalhe->json('registrado_por'));
        $garrotes = DB::table('animais')->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
        $this->assertSame(['810.00', '880.00', '950.00'], DB::table('animais')->orderBy('id')->pluck('custo_aquisicao')->map(fn ($v) => number_format((float) $v, 2, '.', ''))->all());

        // ---- 6a Bruno, gerente, grava a unidade de área nas Configurações (CFG1) ------------------------------------------
        Efeitos::de(fn () => $this->chamar('PUT', '/api/configuracoes/pastagem', [
            'fazenda_id' => $fazenda, 'chave_idempotencia' => 'j3a-cfg-unidade', 'unidade_area' => 'hectare',
        ])->assertOk()->assertJsonPath('reenvio_detectado', false))
            ->exatamente(['configuracao_fazenda_historico' => 1, 'configuracoes_fazenda' => 1], ['configuracao_fazenda_alterada'], '6a a unidade de área', [], []);
        $this->assertSame($bruno->id, $this->autorDoEvento('configuracao_fazenda_alterada'));
        $this->assertSame($bruno->id, (int) DB::table('configuracao_fazenda_historico')->value('usuario_id'));
        $historico = $this->ler('/api/configuracoes/historico')->assertOk()->json('historico');
        $this->assertCount(1, $historico);
        $this->assertSame('Bruno Costa', $historico[0]['usuario']);

        // ---- 6b Bruno cria dois piquetes, Açude e Grota ----------------------------------------------------------------------
        foreach (['Açude', 'Grota'] as $nome) {
            Efeitos::de(fn () => $this->acao('/api/piquetes', ['nome' => $nome, 'dias_descanso' => $nome === 'Açude' ? 30 : 21, 'chave_idempotencia' => "j3a-piquete-{$nome}"])->assertCreated())
                ->exatamente(['piquete_historico' => 1, 'piquetes' => 1], ['piquete_cadastrado'], "6b o piquete {$nome}", [], []);
            $this->assertSame($bruno->id, $this->autorDoEvento('piquete_cadastrado'));
        }
        $acude = (int) DB::table('piquetes')->where('nome', 'Açude')->value('id');
        $grota = (int) DB::table('piquetes')->where('nome', 'Grota')->value('id');
        $this->assertSame([$bruno->id, $bruno->id], DB::table('piquete_historico')->orderBy('id')->pluck('usuario_id')->map(fn ($i) => (int) $i)->all());
        $lido = $this->ler("/api/piquetes/{$acude}")->assertOk()->json('piquete.historico');
        $this->assertSame(['Bruno Costa'], array_column($lido, 'usuario'));

        // ---- 6c Bruno leva os 3 garrotes ao Açude --------------------------------------------------------------------------------
        $movimento = Efeitos::de(fn () => $this->acao('/api/pastagem/movimentos', [
            'data' => '2026-12-12', 'chave_idempotencia' => 'j3a-mov', 'selecao' => ['tipo' => 'animais', 'animal_ids' => $garrotes], 'destinos' => [['piquete_id' => $acude]],
        ])->assertCreated()->json('movimento'))
            ->exatamente(['movimento_pastagem_animais' => 3, 'movimento_pastagem_destinos' => 1, 'movimentos_pastagem' => 1], ['animais_movidos'], '6c o movimento de Bruno', [], [])
            ->retorno;
        $this->assertSame($bruno->id, $this->autorDoEvento('animais_movidos'));
        $this->assertSame($bruno->id, (int) DB::table('movimentos_pastagem')->value('usuario_id'));
        $this->assertSame('Bruno Costa', $movimento['usuario']);
        $this->assertSame('Bruno Costa', $this->ler('/api/pastagem/movimentos')->assertOk()->json('movimentos.0.usuario'));
        $doPiquete = $this->ler("/api/piquetes/{$acude}")->assertOk()->json('piquete.historico');
        $this->assertContains('Bruno Costa', array_column($doPiquete, 'usuario'));
        $this->assertSame(3, DB::table('animais')->where('piquete_id', $acude)->count());
        $this->assertSame($grota, (int) DB::table('piquetes')->where('nome', 'Grota')->value('id'));

        // ---- 7 Bruno não vê a equipe nem o titular: a recusa uniforme, sem efeito ---------------------------------------------------
        $recusas = Efeitos::de(fn () => [
            'equipe' => $this->chamar('GET', "/api/fazendas/{$fazenda}/equipe"),
            'editar' => $this->chamar('PUT', "/api/fazendas/{$fazenda}", ['nome' => 'Fazenda do Bruno', 'estado' => 'GO']),
            'convidar' => $this->chamar('POST', "/api/fazendas/{$fazenda}/convites", ['nome' => 'Diego Melo', 'email' => 'diego.melo@boaesperanca.test', 'papel' => 'gerente', 'chave_idempotencia' => 'j3a-convite-diego']),
        ]);
        $recusas->nadaNovo('7 as recusas a Bruno');
        foreach ($recusas->retorno as $resposta) {
            $this->recusaDeFazenda($resposta);
        }
        // A Carteira do titular não tem rota HTTP ainda: a regra (o dono do titular) é a do serviço, e a conta externa não nasce.
        $titular = (int) DB::table('titulares')->value('id');
        Efeitos::de(function () use ($bruno, $titular) {
            try {
                app(ContaService::class)->criarExterna($bruno->id, $titular, 'Conta do Bruno', 'j3a-carteira');
                $this->fail('a Carteira do titular não pode abrir para o gerente');
            } catch (FazendaNaoEncontrada) {
                // a recusa uniforme, sem número de fazenda
            }
        })->nadaNovo('7 a Carteira do titular recusa Bruno');
        $this->assertSame('Fazenda Boa Esperança', DB::table('fazendas')->value('nome'));

        // ---- 8 Ana troca o nome para Ana Ribeiro Lima ---------------------------------------------------------------------------------
        $this->usarSessao($sessaoAna);
        Efeitos::de(fn () => $this->chamar('PUT', '/api/conta/nome', ['nome' => 'Ana Ribeiro Lima'])->assertOk()->assertJsonPath('usuario.nome', 'Ana Ribeiro Lima'))
            ->exatamente([], [], '8 Ana troca o nome', ['nome_trocado'], []);
        $this->assertSame('Ana Ribeiro Lima', $this->chamar('GET', '/api/auth/eu')->json('usuario.nome'));
        $this->assertSame('Ana Ribeiro Lima', $this->chamar('GET', "/api/fazendas/{$fazenda}/equipe")->assertOk()->json('pessoas.0.nome'));

        // ---- 9 Ana pede a troca de e-mail ------------------------------------------------------------------------------------------------
        Efeitos::de(fn () => $this->chamar('POST', '/api/conta/email', ['email_novo' => self::ANA_NOVO, 'senha_atual' => self::SENHA])->assertOk()->assertJsonPath('email_enviado', true))
            ->exatamente(['links_da_conta' => 1], [], '9 o pedido de troca de e-mail', ['troca_de_email_pedida'], ['ConfirmeEmailNovo > '.self::ANA_NOVO]);
        $this->assertSame(self::ANA, DB::table('usuarios')->where('id', $ana->id)->value('email'), 'antes do link, o e-mail é o antigo');
        $this->usarSessao([]);
        $this->chamar('POST', '/api/auth/login', ['identificador' => self::ANA_NOVO, 'senha' => self::SENHA])->assertStatus(422)->assertJsonPath('mensagem', 'Credenciais inválidas.');
        $this->entrar(self::ANA);
        $sessaoAna = $this->sessaoAtual();
        $tokenDoEmail = $this->tokenDoEmail(ConfirmeEmailNovo::class, self::ANA_NOVO);
        $this->usarSessao([]);
        Efeitos::de(fn () => $this->chamar('POST', '/api/auth/confirmar-email', ['token' => $tokenDoEmail])->assertOk())
            ->exatamente([], [], '9 Ana confirma o e-mail novo', ['email_trocado'], ['EmailTrocado > '.self::ANA]);
        $this->assertSame(self::ANA_NOVO, DB::table('usuarios')->where('id', $ana->id)->value('email'));
        $this->chamar('POST', '/api/auth/login', ['identificador' => self::ANA, 'senha' => self::SENHA])->assertStatus(422);
        $this->entrar(self::ANA_NOVO);

        // ---- 10 Ana, com duas sessões, troca a senha ---------------------------------------------------------------------------------------
        $aparelhoA = $this->sessaoAtual();
        $this->entrar(self::ANA_NOVO);
        $aparelhoB = $this->sessaoAtual();
        $this->assertNotSame($aparelhoA, $aparelhoB);
        $this->assertSame(2, DB::table('sessions')->where('user_id', $ana->id)->whereIn('id', array_merge(array_values($aparelhoA), array_values($aparelhoB)))->count(), 'os dois aparelhos de Ana estão em banco');
        $senhaNova = 'Capim-Santo-47';
        Efeitos::de(fn () => $this->chamar('POST', '/api/conta/senha', [
            'senha_atual' => self::SENHA, 'senha_nova' => $senhaNova, 'senha_nova_confirmacao' => $senhaNova,
        ])->assertOk())
            ->exatamente([], [], '10 Ana troca a senha', ['senha_trocada'], ['SenhaAlterada > '.self::ANA_NOVO]);
        $this->usarSessao($aparelhoA);
        $this->chamar('GET', '/api/auth/eu')->assertStatus(401);
        $this->usarSessao($aparelhoB);
        $this->chamar('GET', '/api/auth/eu')->assertOk()->assertJsonPath('usuario.nome', 'Ana Ribeiro Lima');

        // ---- 11 Ana usa "Esqueci minha senha" e cria a senha nova ----------------------------------------------------------------------------------
        $this->usarSessao([]);
        Efeitos::de(fn () => $this->chamar('POST', '/api/auth/esqueci-senha', ['email' => self::ANA_NOVO])->assertStatus(202))
            ->exatamente(['links_da_conta' => 1], [], '11 o pedido de nova senha', [], ['NovaSenha > '.self::ANA_NOVO]);
        $tokenDaSenha = $this->tokenDoEmail(NovaSenha::class, self::ANA_NOVO);
        $senhaDoLink = 'Pedra-Azul-58';
        Efeitos::de(fn () => $this->chamar('POST', '/api/auth/redefinir-senha', [
            'token' => $tokenDaSenha, 'senha_nova' => $senhaDoLink, 'senha_nova_confirmacao' => $senhaDoLink,
        ])->assertOk())
            ->exatamente([], [], '11 Ana cria a senha nova', ['senha_redefinida'], ['SenhaAlterada > '.self::ANA_NOVO]);
        foreach ([$aparelhoA, $aparelhoB] as $aparelho) {
            $this->usarSessao($aparelho);
            $this->chamar('GET', '/api/auth/eu')->assertStatus(401);
        }
        $this->usarSessao([]);
        $this->chamar('POST', '/api/auth/login', ['identificador' => self::ANA_NOVO, 'senha' => $senhaNova])->assertStatus(422);
        $this->entrar(self::ANA_NOVO, $senhaDoLink);
        $sessaoAna = $this->sessaoAtual();
        $this->assertSame('Bruno Costa', $this->ler('/api/pastagem/movimentos')->assertOk()->json('movimentos.0.usuario'), 'o histórico de Bruno continua com o nome dele');

        // ---- 12 Carla, que já tem a Fazenda Santa Clara, é convidada como dona da Boa Esperança e aceita logada ----------------------------------
        $this->fazendaId = 0;
        $this->elencoDoProdutor('Carla Mendes', self::CARLA, 'Fazenda Santa Clara', 'SP', '52998224725');
        $santaClara = $this->fazendaId;
        $carla = (int) $this->donoId;
        $sessaoCarla = $this->sessaoAtual();
        $this->assertNotSame($fazenda, $santaClara);
        $this->usarSessao($sessaoAna);
        $this->fazendaId = $fazenda;
        Efeitos::de(fn () => $this->chamar('POST', "/api/fazendas/{$fazenda}/convites", [
            'nome' => 'Carla Mendes', 'email' => self::CARLA, 'papel' => 'dono', 'chave_idempotencia' => 'j3a-convite-carla',
        ])->assertCreated())
            ->exatamente(['convites' => 1], ['convite_enviado'], '12 Ana convida Carla como dona', [], ['Convite > '.self::CARLA]);
        $tokenDeCarla = $this->tokenDoEmail(Convite::class, self::CARLA);
        $this->usarSessao($sessaoCarla);
        $this->chamar('POST', '/api/convites/consultar', ['token' => $tokenDeCarla])->assertOk()->assertJsonPath('conta_existe', true)->assertJsonPath('papel', 'dono');
        Efeitos::de(fn () => $this->chamar('POST', '/api/convites/aceitar', ['token' => $tokenDeCarla])->assertOk()->assertJsonPath('fazenda.papel', 'dono'))
            ->exatamente(['papeis' => 1], ['membro_entrou'], '12 Carla aceita logada', [], []);
        $this->assertSame($carla, $this->autorDoEvento('membro_entrou'));
        $fazendasDeCarla = $this->chamar('GET', '/api/auth/eu')->assertOk()->json('fazendas');
        $this->assertEqualsCanonicalizing(
            [['Fazenda Boa Esperança', 'dono'], ['Fazenda Santa Clara', 'dono']],
            array_map(fn ($f) => [$f['nome'], $f['papel']], $fazendasDeCarla),
        );
        $dela = [$fazenda => 'Fornecedor Pantanal', $santaClara => 'Fornecedor Cerrado'];
        foreach ($dela as $id => $nome) {
            $this->fazendaId = $id;
            Efeitos::de(fn () => $this->acao('/api/fornecedores', ['nome' => $nome, 'chave_idempotencia' => "j3a-forn-carla-{$id}"])->assertCreated())
                ->exatamente(['fornecedores' => 1], ['fornecedor_cadastrado'], "12 o fornecedor de Carla na fazenda {$id}", [], []);
            $evento = DB::table('eventos_dominio')->where('tipo', 'fornecedor_cadastrado')->orderByDesc('id')->first();
            $this->assertSame([$carla, $id], [(int) $evento->usuario_id, (int) $evento->fazenda_id]);
            $this->assertContains($nome, array_column($this->ler('/api/fornecedores')->assertOk()->json('fornecedores'), 'nome'), 'o fornecedor aparece na fazenda certa');
        }

        // Bruno segue como gerente, sem a equipe: a sessão dele continua a valer.
        $this->usarSessao($sessaoBruno);
        $this->recusaDeFazenda($this->chamar('GET', "/api/fazendas/{$fazenda}/equipe"));
        $this->assertSame(['dono', 'gerente', 'dono'], DB::table('papeis')->where('fazenda_id', $fazenda)->whereNull('encerrado_em')->orderBy('id')->pluck('papel')->all());
    }
}
