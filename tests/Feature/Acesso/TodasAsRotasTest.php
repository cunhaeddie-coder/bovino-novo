<?php

namespace Tests\Feature\Acesso;

use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\IntelligenciaMercadoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Pennant\Feature;
use Tests\Feature\Jornadas\Apoio\Efeitos;
use Tests\Feature\Jornadas\Apoio\MontaElenco;
use Tests\TestCase;

/**
 * O teste que percorre todas as rotas com login (DOP3, forma da DA12). Para cada rota com `auth:sanctum`:
 *  - a pessoa de outra fazenda chama a rota com a fazenda da dona e recebe a recusa igual da DA12, o corpo exato
 *    `{"mensagem":"Fazenda não encontrada.","codigo":"fazenda_nao_encontrada"}` (lido do JSON), sem número, sem nenhum efeito no banco
 *    (`Efeitos::de`);
 *  - se a rota recebe um registro da dona (no caminho, pelo 'tipo', ou no corpo, com 'registro_no_corpo' => true),
 *    a pessoa de fora chama de novo com o mesmo pedido (com os registros da dona), mas com a fazenda dela, e recebe a
 *    recusa igual ou o "não encontrado" do próprio registro (INV-029), sem as frases de acesso de antes, também sem efeito;
 *  - cada linha diz o 'acesso': 'operar' (dono e gerente), 'campo' (dono, gerente e vaqueiro; a tela de campo, LVQ3) ou 'dono'. Na linha 'operar' quem passa é o gerente da fazenda da
 *    dona; na linha 'campo' o gerente também passa; na linha 'dono' o gerente chama primeiro e recebe a recusa igual, sem efeito, e depois a dona passa (2xx).
 *    O vaqueiro (LVQ3) recebe a recusa igual, sem efeito, em toda linha 'operar' e 'dono', e passa em toda 'campo'.
 *    Passar com o mesmo pedido prova que a recusa de cima foi de acesso, não de validação.
 * A recusa igual do id de registro do corpo (a dona manda o id de outra fazenda e o que não existe) é do `RegistroNoCorpoTest`; aqui,
 * a guarda de que toda chave `*_id` do pedido está declarada em `ids_no_corpo` (ou em `PUBLICOS_NO_CORPO`).
 * Uma recusa de validação não conta: esconderia a falta da conferência.
 *
 * Uma linha com `'fazenda' => 'caminho'` tem o `{fazenda}` no caminho e nenhum `fazenda_id` no pedido: o teste põe no `{fazenda}` a fazenda de cada
 * passo, e os outros `{x}` seguem pelo `tipo`. `'fazenda_do_registro' => '<tipo>'` troca a fazenda da dona por uma nova, feita por esse tipo, nas
 * linhas que mudam a própria fazenda (editar, apagar e sair; `Rotas/Equipe.php`).
 *
 * Rota nova sem linha faz o teste falhar (`test_toda_rota_com_login_tem_linha_ou_motivo`), e linha de 'corpo' sem 'tipo'
 * que não diga 'registro_no_corpo' (true ou false) também, e a linha sem o 'acesso' (operar ou dono). As linhas ficam em
 * `Rotas/*.php`, um arquivo por grupo (formato em `Rotas/Leituras.php`). Linha `pendente` (só o código do achado
 * de vazamento) é pulada; a descrição fica no arquivo privado da pasta `bovino`, nunca no teste.
 */
class TodasAsRotasTest extends TestCase
{
    use MontaElenco, RefreshDatabase;

    /** A lista única dos arquivos de rotas: o `RegistroInexistenteTest` e o `RegistroNoCorpoTest` a usam. Arquivo novo entra aqui, e nos três de uma vez. */
    public const ARQUIVOS = ['Leituras', 'Dinheiro', 'Rebanho', 'Campo', 'Negocios', 'Equipe', 'TelaDeCampo'];

    /** Com login, mas sem fazenda no pedido: cada uma com o motivo de ficar fora da tabela de acesso. */
    private const FORA_DA_TABELA = [
        'GET api/auth/eu' => 'conta: devolve só a própria sessão',
        'POST api/auth/logout' => 'conta: encerra só a própria sessão',
        'GET api/conta' => 'conta: lê só a própria conta; um `usuario_id` no corpo é ignorado (MinhaContaTest)',
        'PUT api/conta/nome' => 'conta: troca só o próprio nome; um `usuario_id` no corpo é ignorado (MinhaContaTest)',
        'PUT api/conta/genero' => 'conta: troca só o próprio gênero; um `usuario_id` no corpo é ignorado (GeneroTest)',
        'POST api/conta/senha' => 'conta: troca só a própria senha, pedindo a atual; um `usuario_id` no corpo é ignorado (MinhaContaTest)',
        'POST api/conta/email' => 'conta: pede a troca do próprio e-mail, pedindo a senha atual (TrocaDeEmailTest)',
        'POST api/conta/email/cancelar' => 'conta: cancela só a própria troca de e-mail pendente (TrocaDeEmailTest)',
        'POST api/conta/confirmacao' => 'conta: manda o link de confirmação ao próprio e-mail (ConfirmarEmailTest)',
        'POST api/conta/sair-dos-outros-aparelhos' => 'conta: encerra só as outras sessões e chaves da própria conta (MinhaContaSessoesTest)',
        'POST api/termos/aceitar' => 'conta: grava o aceite dos termos da própria conta; a versão é a atual ou recusa (TermosTest). O teste chama com o token, sem a origem do site, e o porteiro não o alcança',
        'POST api/conta/pedido-exclusao' => 'conta: grava o pedido de exclusão da própria conta; um `usuario_id` no corpo é ignorado (PedidoExclusaoTest)',
        'POST api/fazendas' => 'cria a fazenda de quem pede: não recebe fazenda; o documento de outra conta é recusado no `TitularNoCadastroTest` (DA10)',
        'POST api/convites/aceitar' => 'o token do convite, só para o e-mail da própria conta (`AceitarConviteTest`)',
        'GET api/avisos' => 'sino: sem fazenda no pedido; lê só os avisos da própria conta (AvisosNoAppTest)',
        'POST api/avisos/marcar-vistos' => 'sino: marca só os avisos da própria conta (AvisosNoAppTest)',
        'POST api/avisos/{aviso}/visto' => 'sino: marca só o aviso da própria conta, e o de outra recebe o mesmo 404 do que não existe (AvisosNoAppTest)',
        'GET api/animais/racas' => 'catálogo de raças, igual para todos: não tem dado de fazenda',
        // DE15: as rotas do motorista (conta sem fazenda). Quem confere é o `MotoristaAprovado` e o `RotasDoMotoristaTest`; a leitura
        // dos dados da fazenda é do `MotoristaSemDadoDaFazendaTest`.
        'GET api/motorista' => 'motorista: sem fazenda no pedido; lê só o próprio cadastro (RotasDoMotoristaTest)',
        'POST api/motorista/cadastro' => 'motorista: sem fazenda no pedido; cadastra só a própria conta, que não tem papel de fazenda (CadastroDoMotoristaTest)',
        'GET api/motorista/fretes-abertos' => 'motorista: sem fazenda no pedido; só o `MotoristaAprovado` passa, e a resposta não traz dado da fazenda (MotoristaSemDadoDaFazendaTest)',
        'POST api/motorista/fretes-abertos/{ordemFrete}/lances' => 'motorista: sem fazenda no pedido; só o `MotoristaAprovado` passa, e o pedido que não existe e o que fechou recebem a mesma recusa (RotasDoMotoristaTest)',
        'GET api/motorista/lances' => 'motorista: sem fazenda no pedido; lê só os lances da própria conta (RotasDoMotoristaTest)',
        'POST api/motorista/lances/{proposta}/retirar' => 'motorista: sem fazenda no pedido; retira só o lance da própria conta (LancesDoMotoristaTest)',
        'GET api/motorista/fretes/{ordemFrete}' => 'motorista: sem fazenda no pedido; só o frete em que ele foi contratado, e o de outro motorista recebe a mesma recusa (MotoristaSemDadoDaFazendaTest)',
    ];

    /** Sem login: cada uma com o motivo. Rota pública nova também precisa entrar aqui (e ser lida por alguém). */
    private const PUBLICAS = [
        'GET /' => 'página inicial da API',
        'GET up' => 'verificação de saúde do servidor',
        'GET sanctum/csrf-cookie' => 'abre o cookie de sessão antes do login',
        'GET api/auth/csrf' => 'abre o cookie de sessão antes do login',
        'POST api/auth/registrar' => 'cria a conta: ainda não há quem entrar',
        'POST api/auth/login' => 'entrada na conta',
        'GET api/termos' => 'o texto dos termos e da política: a tela de cadastro o mostra antes de existir conta (DA8); não tem dado de ninguém',
        'POST api/auth/confirmar-email' => 'confirma o e-mail pelo link do e-mail (DA7): quem tem o link ainda não tem sessão; não abre sessão',
        'POST api/auth/reenviar-confirmacao' => 'pede de novo o link de confirmação sem login (DA7): a resposta é a mesma com ou sem conta',
        'POST api/auth/esqueci-senha' => 'pede o link de senha nova sem login (DA7): a resposta é a mesma com ou sem conta',
        'POST api/auth/redefinir-senha' => 'cria a senha nova pelo link de uma hora (DA7): quem perdeu a senha não tem sessão; não abre sessão',
        'POST api/convites/consultar' => 'consulta o convite pelo token do e-mail (DA14): quem recebeu o link não tem conta nem sessão; o convite que não vale responde sempre igual (`AceitarConviteTest`)',
        'POST api/convites/aceitar-criando-conta' => 'cria a conta do e-mail do convite pelo token (DA14): quem recebeu o link não tem conta; só do endereço do site, e abre a sessão (`AceitarConviteTest`)',
        'GET storage/{path}' => 'arquivos públicos do disco local',
        'PUT storage/{path}' => 'envio assinado para o disco local',
    ];

    // DA12: a recusa de acesso é uma só, com o `codigo` e sem número, para a fazenda que não existe, a de outra pessoa, a apagada,
    // a de quem foi tirado e o gerente numa ação de dono.
    private const RECUSA_IGUAL = ['mensagem' => 'Fazenda não encontrada.', 'codigo' => 'fazenda_nao_encontrada'];

    // As frases de acesso de antes da DA12: nenhuma recusa pode voltar a dizê-las.
    private const FRASES_DE_ANTES = '/Operação recusada: .*sem relação|sem relação com a Fazenda do usuário/u';

    // Passo 2: o registro da dona com a fazenda de quem pede continua com a recusa do próprio registro (DA12, INV-029). Duas recusas de
    // posse (lote e anúncio) ficam com outra redação, que não muda: a mesma frase serve ao animal da própria fazenda que já saiu do
    // rebanho, e não diz se o animal existe.
    private const NAO_ENCONTRADO = '/não encontrad[oa]|não pertence|animais não são ativos desta fazenda|aceita animais ativos da própria Fazenda|animais pedidos não estão no rebanho desta Fazenda/u';

    /**
     * Chaves `*_id` do pedido que ficam fora de `ids_no_corpo`, cada uma com o motivo (DA23). A guarda do `conferir` falha
     * para toda chave `*_id` ou `*_ids` do pedido base que não esteja nem declarada na linha nem aqui.
     */
    private const PUBLICOS_NO_CORPO = [
        'anuncio_id' => 'o anúncio é vitrine pública: qualquer fazenda com KYC o vê',
        'fazenda_compradora_id' => 'é a fazenda do pedido: passa pelo `Acesso` como o `fazenda_id`',
    ];

    /** O lugar do `{fazenda}` no caminho das linhas de 'caminho' até o passo dizer qual fazenda vai. */
    public const MARCA_DA_FAZENDA = '@@fazenda@@';

    private const EMAIL_DONA = 'dona@elenco-rotas.test';

    private const EMAIL_FORASTEIRO = 'forasteiro@elenco-rotas.test';

    private const EMAIL_GERENTE = 'gerente@elenco-rotas.test';

    private const EMAIL_VAQUEIRO = 'vaqueiro@elenco-rotas.test';

    /** @var array<string,string> o token de cada pessoa: o login do site fecha a sessão anterior e tem limite de tentativas */
    private array $tokens = [];

    private string $quem = self::EMAIL_DONA;

    /** Quantas linhas o gerente passou e quantas ele foi recusado (o sinal positivo do teste). */
    private int $gerentePassou = 0;

    private int $gerenteRecusado = 0;

    /** Quantas linhas o vaqueiro passou (as de campo) e quantas ele foi recusado (as de operar e de dono). */
    private int $vaqueiroPassou = 0;

    private int $vaqueiroRecusado = 0;

    /** @return array{linhas: list<array<string,mixed>>, registros: array<string,\Closure>, a_preencher: list<string>} */
    private function arquivosDeLinhas(): array
    {
        $linhas = [];
        $registros = [];
        $aPreencher = [];
        foreach (self::ARQUIVOS as $arquivo) {
            $grupo = require __DIR__."/Rotas/{$arquivo}.php";
            foreach ($grupo['registros'] as $tipo => $construtor) {
                $this->assertArrayNotHasKey($tipo, $registros, "tipo de registro '{$tipo}' declarado em dois arquivos de grupo");
                $registros[$tipo] = $construtor;
            }
            foreach ($grupo['a_preencher'] ?? [] as $rota) {
                $aPreencher[] = $rota;
            }
            foreach ($grupo['linhas'] as $linha) {
                $linhas[] = $linha + ['arquivo' => $arquivo];
            }
        }

        return ['linhas' => $linhas, 'registros' => $registros, 'a_preencher' => $aPreencher];
    }

    /** @return array{com_login: list<string>, publicas: list<string>} "METODO caminho", sem o HEAD */
    private function rotasDoSistema(): array
    {
        $comLogin = [];
        $publicas = [];
        foreach (Route::getRoutes() as $rota) {
            $guardada = in_array('auth:sanctum', $rota->gatherMiddleware(), true);
            foreach (array_diff($rota->methods(), ['HEAD']) as $metodo) {
                $chave = $metodo.' '.$rota->uri();
                if ($guardada) {
                    $comLogin[] = $chave;
                } else {
                    $publicas[] = $chave;
                }
            }
        }
        sort($comLogin);
        sort($publicas);

        return ['com_login' => $comLogin, 'publicas' => $publicas];
    }

    public function test_toda_rota_com_login_tem_linha_ou_motivo(): void
    {
        $rotas = $this->rotasDoSistema();
        $dados = $this->arquivosDeLinhas();
        $linhas = array_map(fn (array $l) => $l['metodo'].' '.$l['caminho'], $dados['linhas']);
        $aPreencher = $dados['a_preencher'];

        // Provisório até a OR-B2b a OR-B2e: rota que grava e ainda não tem linha fica em 'a_preencher' do grupo.
        $this->assertSame([], array_values(array_intersect($aPreencher, $linhas)), "rota com linha ainda listada em 'a_preencher': tire da lista");
        $this->assertSame(count($aPreencher), count(array_unique($aPreencher)), "rota repetida em 'a_preencher'");

        $this->assertSame(count($linhas), count(array_unique($linhas)), 'a mesma rota tem duas linhas');

        $semDeclarar = array_values(array_map(
            fn (array $l) => $l['metodo'].' '.$l['caminho'],
            array_filter($dados['linhas'], fn (array $l) => $l['fazenda'] === 'corpo' && ($l['tipo'] ?? null) === null && ! is_bool($l['registro_no_corpo'] ?? null)),
        ));
        $this->assertSame([], $semDeclarar, "linha de 'corpo' sem 'tipo' precisa dizer 'registro_no_corpo' => true (o pedido leva registro da dona) ou false");

        $semIds = array_values(array_map(
            fn (array $l) => $l['metodo'].' '.$l['caminho'],
            array_filter($dados['linhas'], fn (array $l) => ($l['registro_no_corpo'] ?? false) === true && ! is_array($l['ids_no_corpo'] ?? null)),
        ));
        $this->assertSame([], $semIds, "linha com 'registro_no_corpo' => true sem 'ids_no_corpo': diga o caminho e o tipo de cada id do corpo (DA23)");

        $semAcesso = array_values(array_map(
            fn (array $l) => $l['metodo'].' '.$l['caminho'],
            array_filter($dados['linhas'], fn (array $l) => ! in_array($l['acesso'] ?? null, ['operar', 'campo', 'dono'], true)),
        ));
        $this->assertSame([], $semAcesso, "linha sem o 'acesso' ('operar', 'campo' ou 'dono'): diga quem passa na rota (DA12)");

        $semLinha = array_values(array_diff($rotas['com_login'], $linhas, $aPreencher, array_keys(self::FORA_DA_TABELA)));
        $this->assertSame([], $semLinha, 'rota nova com login sem linha no teste de acesso (Rotas/*.php) nem motivo para ficar fora');

        $linhaSemRota = array_values(array_diff([...$linhas, ...$aPreencher], $rotas['com_login']));
        $this->assertSame([], $linhaSemRota, 'linha de rota que não existe mais');

        $foraSemRota = array_values(array_diff(array_keys(self::FORA_DA_TABELA), $rotas['com_login']));
        $this->assertSame([], $foraSemRota, 'rota listada como fora da tabela que não existe mais ou perdeu o login');

        $publicasNovas = array_values(array_diff($rotas['publicas'], array_keys(self::PUBLICAS)));
        $this->assertSame([], $publicasNovas, 'rota pública nova sem motivo na lista de públicas');
        $this->assertSame([], array_values(array_diff(array_keys(self::PUBLICAS), $rotas['publicas'])), 'rota pública listada que não existe mais');
    }

    public function test_a_pessoa_de_outra_fazenda_e_recusada_em_toda_rota_e_o_gerente_passa_nas_de_operar(): void
    {
        $dados = $this->arquivosDeLinhas();
        $cenario = $this->montarCenario($dados['registros']);

        $conferidas = 0;
        $pendentes = [];
        foreach ($dados['linhas'] as $linha) {
            if ($linha['pendente'] !== null) {
                $pendentes[] = $linha['pendente'];

                continue;
            }
            $this->conferir($cenario, $linha);
            $conferidas++;
        }

        // Sinal positivo: a tabela cobre cada rota com login (ou ela tem motivo para ficar fora), e o laço rodou de verdade.
        $this->assertGreaterThan(0, $conferidas, 'nenhuma rota conferida');
        $this->assertSame(
            count($this->rotasDoSistema()['com_login']),
            $conferidas + count($pendentes) + count($dados['a_preencher']) + count(self::FORA_DA_TABELA),
            'conferidas + pendentes + a preencher + fora da tabela devem somar as rotas com login',
        );
        // Sinal positivo do gerente: cada linha conferida ou passou com ele (operar) ou o recusou (dono); as duas têm de existir.
        $this->assertGreaterThan(0, $this->gerentePassou, 'o gerente não passou em nenhuma linha de operar');
        $this->assertGreaterThan(0, $this->gerenteRecusado, 'o gerente não foi recusado em nenhuma linha de dono');
        // O vaqueiro (LVQ3): recusado em toda linha de operar e de dono, e passa em toda de campo.
        $this->assertGreaterThan(0, $this->vaqueiroRecusado, 'o vaqueiro não foi recusado em nenhuma linha');
        $this->assertSame($conferidas, $this->vaqueiroPassou + $this->vaqueiroRecusado, 'as linhas em que o vaqueiro passou e as em que foi recusado devem somar as conferidas');
        $this->assertSame($conferidas, $this->gerentePassou + $this->gerenteRecusado, 'as linhas em que o gerente passou e as em que foi recusado devem somar as conferidas');
        $this->assertSame(
            count(array_filter($dados['linhas'], fn (array $l) => $l['pendente'] === null && $l['acesso'] === 'dono')),
            $this->gerenteRecusado,
            'o gerente é recusado em toda linha de dono',
        );
    }

    /** @param array<string,\Closure> $construtores */
    private function montarCenario(array $construtores): Cenario
    {
        $this->elencoDoProdutor('Pessoa de Fora', self::EMAIL_FORASTEIRO, 'Fazenda de Fora', 'GO', '39053344705');
        [$forasteiro, $fazendaDeFora] = [$this->donoId, $this->fazendaId];
        $this->tokens[self::EMAIL_FORASTEIRO] = Usuario::findOrFail($this->donoId)->createToken('elenco')->plainTextToken;
        $this->elencoDoProdutor('Gerente da Dona', self::EMAIL_GERENTE, 'Fazenda do Gerente', 'SP', '11144477735');
        $gerente = $this->donoId;
        $this->tokens[self::EMAIL_GERENTE] = Usuario::findOrFail($gerente)->createToken('elenco')->plainTextToken;
        $this->elencoDoProdutor('Vaqueiro da Dona', self::EMAIL_VAQUEIRO, 'Fazenda do Vaqueiro', 'MG', '12345678909');
        $vaqueiro = $this->donoId;
        $this->tokens[self::EMAIL_VAQUEIRO] = Usuario::findOrFail($vaqueiro)->createToken('elenco')->plainTextToken;
        $this->elencoDoProdutor('Dona do Elenco', self::EMAIL_DONA, 'Fazenda da Dona', 'MT', '52998224725');
        $this->tokens[self::EMAIL_DONA] = Usuario::findOrFail($this->donoId)->createToken('elenco')->plainTextToken;
        // O gerente da fazenda da dona, com o papel criado direto (como no `AcessoTest`).
        Papel::create(['usuario_id' => $gerente, 'fazenda_id' => $this->fazendaId, 'papel' => 'gerente']);
        // O vaqueiro da fazenda da dona (LVQ1): passa só nas linhas de campo.
        Papel::create(['usuario_id' => $vaqueiro, 'fazenda_id' => $this->fazendaId, 'papel' => 'vaqueiro']);

        // A dona tem o plano que libera Inteligência de Mercado: sem ele a própria dona seria recusada (recusa de plano, não de acesso).
        Feature::for(Fazenda::findOrFail($this->fazendaId))->activate(IntelligenciaMercadoService::FEATURE);

        // O MontaElenco deixa o cookie da sessão e a origem do site nos pedidos seguintes; daqui em diante cada pedido vai só com o token da pessoa.
        $this->defaultCookies = [];
        $this->defaultHeaders = [];
        $this->cookies = [];

        return new Cenario($this->donoId, $this->fazendaId, $forasteiro, $fazendaDeFora, $gerente, $construtores);
    }

    /** @param array<string,mixed> $linha */
    private function conferir(Cenario $c, array $linha): void
    {
        $nome = $linha['metodo'].' '.$linha['caminho'].' ('.$linha['arquivo'].')';
        $tipos = (array) ($linha['tipo'] ?? []);
        $ids = array_map(fn (string $tipo) => $c->registro($tipo), $tipos);
        $uri = '/'.$this->preencher(str_replace('{fazenda}', self::MARCA_DA_FAZENDA, $linha['caminho']), $ids);
        $pedido = ($linha['pedido'])($c);
        $this->conferirIdsDeclarados($nome, $linha, $pedido);
        // A fazenda da linha: a da dona, ou a nova que o tipo de `fazenda_do_registro` cria (editar, apagar e sair).
        $fazendaDaLinha = isset($linha['fazenda_do_registro']) ? $c->registro($linha['fazenda_do_registro']) : $c->fazendaDaDona;

        // 1) outra fazenda, com a fazenda da dona: a recusa igual, sem número
        $this->quem = self::EMAIL_FORASTEIRO;
        $efeitos = Efeitos::de(fn () => $this->enviar($linha, $uri, $pedido, $fazendaDaLinha));
        $this->assertRecusaIgual($efeitos->retorno, "{$nome}: a pessoa de outra fazenda, com a fazenda da dona");
        $efeitos->nadaNovo("{$nome}: recusa de acesso");

        // 2) outra fazenda, com a fazenda dela e o registro da dona (no caminho, ou no corpo do pedido)
        if ($ids !== [] || ($linha['registro_no_corpo'] ?? false) === true) {
            $efeitos = Efeitos::de(fn () => $this->enviar($linha, $uri, $pedido, $c->fazendaDoForasteiro));
            $this->assertRecusa($efeitos->retorno, self::NAO_ENCONTRADO, "{$nome}: registro da dona, com a fazenda de quem pede");
            $efeitos->nadaNovo("{$nome}: registro de outra fazenda");
        }

        if ($linha['acesso'] === 'dono') {
            // O gerente da fazenda da dona, numa ação de dono, recebe a mesma recusa e nada muda (DA12); depois a dona passa.
            $this->quem = self::EMAIL_GERENTE;
            $efeitos = Efeitos::de(fn () => $this->enviar($linha, $uri, $pedido, $fazendaDaLinha));
            $this->assertRecusaIgual($efeitos->retorno, "{$nome}: o gerente numa ação de dono");
            $efeitos->nadaNovo("{$nome}: o gerente numa ação de dono");
            $this->gerenteRecusado++;

            $this->quem = self::EMAIL_DONA;
        } else {
            // Numa rota de operar ou de campo quem passa é o gerente, não a dona (F6): rota que não passa com ele é achado.
            $this->quem = self::EMAIL_GERENTE;
            $this->gerentePassou++;
        }

        // 2c) o vaqueiro (LVQ3): recusa igual em toda linha de operar e de dono, sem efeito; passa nas de campo.
        $quemPassa = $this->quem;
        $this->quem = self::EMAIL_VAQUEIRO;
        if ($linha['acesso'] === 'campo') {
            // O vaqueiro manda o pedido dele, montado de novo: o envio do campo tem a chave do aparelho, e a chave de um envio de outra
            // pessoa recusa (LVQ5; revisão do PR #140). Com a mesma chave, o gerente do passo 3 seria recusado por isso, não por acesso.
            $resposta = $this->enviar($linha, $uri, ($linha['pedido'])($c), $fazendaDaLinha);
            $this->assertTrue($resposta->isSuccessful(), "{$nome}: o vaqueiro deveria passar na linha de campo, veio {$resposta->getStatusCode()}: ".$resposta->getContent());
            $this->vaqueiroPassou++;
        } else {
            $efeitos = Efeitos::de(fn () => $this->enviar($linha, $uri, $pedido, $fazendaDaLinha));
            $this->assertRecusaIgual($efeitos->retorno, "{$nome}: o vaqueiro numa ação de {$linha['acesso']}");
            $efeitos->nadaNovo("{$nome}: o vaqueiro numa ação de {$linha['acesso']}");
            $this->vaqueiroRecusado++;
        }
        $this->quem = $quemPassa;

        // 3) quem pode, com o mesmo pedido, passa: prova que as recusas de cima foram de acesso, não de validação.
        $resposta = $this->enviar($linha, $uri, $pedido, $fazendaDaLinha);
        $this->assertTrue($resposta->isSuccessful(), "{$nome}: ".($linha['acesso'] === 'dono' ? 'a dona' : 'o gerente')." deveria passar com o mesmo pedido, veio {$resposta->getStatusCode()}: ".$resposta->getContent());
    }

    /**
     * A guarda da DA23: toda chave `*_id` ou `*_ids` do pedido base (menos o `fazenda_id`) está em `ids_no_corpo` da linha ou em
     * `PUBLICOS_NO_CORPO`. O índice de uma lista não conta (`animal_ids.1` fica coberto por `animal_ids.0`).
     *
     * @param  array<string,mixed>  $linha
     * @param  array<string,mixed>  $pedido
     */
    private function conferirIdsDeclarados(string $nome, array $linha, array $pedido): void
    {
        $semIndice = fn (string $caminho): string => preg_replace('/(\.\d+)+$/', '', $caminho);
        $declarados = array_map($semIndice, array_keys($linha['ids_no_corpo'] ?? []));
        foreach (array_keys(Arr::dot($pedido)) as $caminho) {
            $chave = $semIndice((string) $caminho);
            $folha = Str::afterLast($chave, '.');
            if ($chave === 'fazenda_id' || ! preg_match('/_ids?$/', $folha)) {
                continue;
            }
            $this->assertTrue(
                in_array($chave, $declarados, true) || array_key_exists($folha, self::PUBLICOS_NO_CORPO),
                "{$nome}: a chave '{$chave}' do pedido é um id de registro e não está em 'ids_no_corpo' (nem em PUBLICOS_NO_CORPO, com o motivo)",
            );
        }
    }

    /** @param list<int> $ids */
    private function preencher(string $caminho, array $ids): string
    {
        foreach ($ids as $id) {
            $caminho = preg_replace('/\{[^}]+\}/', (string) $id, $caminho, 1);
        }
        $this->assertStringNotContainsString('{', $caminho, "{$caminho}: faltou o tipo de um registro na linha");

        return $caminho;
    }

    /** @param array<string,mixed> $linha @param array<string,mixed> $pedido */
    private function enviar(array $linha, string $uri, array $pedido, int $fazendaId): TestResponse
    {
        $caminho = $linha['fazenda'] === 'caminho';
        $uri = str_replace(self::MARCA_DA_FAZENDA, (string) $fazendaId, $uri);
        $dados = $caminho ? $pedido : ['fazenda_id' => $fazendaId] + $pedido;
        app('session.store')->flush();
        app('auth')->forgetGuards();
        $this->withToken($this->tokens[$this->quem]);
        if ($linha['fazenda'] === 'query' || ($caminho && $linha['metodo'] === 'GET')) {
            return $this->json($linha['metodo'], $dados === [] ? $uri : $uri.'?'.http_build_query($dados));
        }

        return $this->json($linha['metodo'], $uri, $dados);
    }

    private function assertRecusaIgual(TestResponse $resposta, string $passo): void
    {
        $this->assertSame(422, $resposta->getStatusCode(), "{$passo}: esperava a recusa 422, veio {$resposta->getStatusCode()}");
        $this->assertSame(self::RECUSA_IGUAL, $resposta->json(), "{$passo}: o corpo da recusa tem de ser o igual da DA12, com o codigo");
    }

    private function assertRecusa(TestResponse $resposta, string $padrao, string $passo): void
    {
        $this->assertSame(422, $resposta->getStatusCode(), "{$passo}: esperava a recusa 422, veio {$resposta->getStatusCode()}");
        $mensagem = (string) $resposta->json('mensagem');
        $this->assertMatchesRegularExpression($padrao, $mensagem, "{$passo}: a frase da recusa não é a de um registro que não é da fazenda");
        $this->assertDoesNotMatchRegularExpression(self::FRASES_DE_ANTES, $mensagem, "{$passo}: voltou a frase de acesso de antes da DA12");
    }
}
