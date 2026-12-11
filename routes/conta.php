<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CadastroController;
use App\Http\Controllers\Api\ConviteController;
use App\Http\Controllers\Api\MinhaContaController;
use App\Http\Controllers\Api\RecuperacaoController;
use App\Http\Controllers\Api\TermosController;
use Illuminate\Support\Facades\Route;

/*
 * Rotas da conta (DA16). Incluído por routes/api.php FORA do grupo `auth:sanctum`: as rotas sem login ficam aqui
 * e o grupo com login é montado neste arquivo. Os limites têm nome (AppServiceProvider), nunca `throttle:x,y`.
 */

// SCHEMA-CONTRATO-AUTENTICACAO.md §5 — primeira rota HTTP real do projeto.
Route::get('/auth/csrf', [AuthController::class, 'csrf']);
// DA5c: o limite `criar-conta` é chamado de dentro do controller, depois dos campos (sem `throttle` aqui).
// DA9: o cadastro não abre sessão (a conta nova não entra sozinha); como as outras rotas sem login, mantém a sessão anônima e o CSRF.
Route::post('/auth/registrar', [CadastroController::class, 'registrar']);
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:entrar');

// DA8 (item 3): o texto dos termos se lê sem login (a tela de cadastro o mostra antes de existir conta).
Route::get('/termos', [TermosController::class, 'show']);

// DA7 (item 2): confirmar o e-mail e recuperar a senha. Nenhuma abre sessão.
Route::post('/auth/confirmar-email', [RecuperacaoController::class, 'confirmarEmail'])->middleware('throttle:usar-link');
Route::post('/auth/reenviar-confirmacao', [RecuperacaoController::class, 'reenviarConfirmacao'])->middleware('throttle:reenviar-confirmacao');
Route::post('/auth/esqueci-senha', [RecuperacaoController::class, 'esqueciSenha'])->middleware('throttle:esqueci-senha');
Route::post('/auth/redefinir-senha', [RecuperacaoController::class, 'redefinirSenha'])->middleware('throttle:usar-link');

// DA14 (item 5): o convite sem login. O `aceitar-criando-conta` só vale do endereço do site, como o login, e conta também no
// `criar-conta` (no controller, só com os campos completos, DA5c).
Route::post('/convites/consultar', [ConviteController::class, 'consultar'])->middleware('throttle:usar-link');
Route::post('/convites/aceitar-criando-conta', [ConviteController::class, 'aceitarCriandoConta'])->middleware('throttle:usar-link');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/auth/eu', [AuthController::class, 'eu']);

    // DA14 (item 5): aceitar o convite com a conta logada (o e-mail da conta é o do convite).
    Route::post('/convites/aceitar', [ConviteController::class, 'aceitar'])->middleware('throttle:usar-link');

    // DA8 (item 3): aceitar a versão dos termos. Livre do porteiro dos termos, como todo este grupo.
    Route::post('/termos/aceitar', [TermosController::class, 'aceitar']);

    // DA6 (item 2): Minha conta. Todas sobre a própria conta; nenhuma recebe id de pessoa.
    // A "senha atual errada" conta no serviço (DA5b), fora da transação, e não num `throttle`.
    Route::get('/conta', [MinhaContaController::class, 'show']);
    Route::put('/conta/nome', [MinhaContaController::class, 'nome']);
    // DA8c: o gênero da própria conta (o papel e as frases do site seguem ele).
    Route::put('/conta/genero', [MinhaContaController::class, 'genero']);
    Route::post('/conta/senha', [MinhaContaController::class, 'senha']);
    Route::post('/conta/email', [MinhaContaController::class, 'email'])->middleware('throttle:trocar-email');
    Route::post('/conta/email/cancelar', [MinhaContaController::class, 'cancelarEmail']);
    Route::post('/conta/confirmacao', [MinhaContaController::class, 'confirmacao']);
    // DA6 (item 3): pedido de exclusão dos dados; nada se apaga, a agência responde pelo e-mail.
    Route::post('/conta/pedido-exclusao', [MinhaContaController::class, 'pedidoExclusao']);
    Route::post('/conta/sair-dos-outros-aparelhos', [MinhaContaController::class, 'sairDosOutrosAparelhos']);
});
