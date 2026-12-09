<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\MinhaContaController;
use App\Http\Controllers\Api\RecuperacaoController;
use Illuminate\Support\Facades\Route;

/*
 * Rotas da conta (DA16). Incluído por routes/api.php FORA do grupo `auth:sanctum`: as rotas sem login ficam aqui
 * e o grupo com login é montado neste arquivo. Os limites têm nome (AppServiceProvider), nunca `throttle:x,y`.
 */

// SCHEMA-CONTRATO-AUTENTICACAO.md §5 — primeira rota HTTP real do projeto.
Route::get('/auth/csrf', [AuthController::class, 'csrf']);
Route::post('/auth/registrar', [AuthController::class, 'registrar'])->middleware(['throttle:criar-conta']);
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:entrar');

// DA7 (item 2): confirmar o e-mail e recuperar a senha. Nenhuma abre sessão.
Route::post('/auth/confirmar-email', [RecuperacaoController::class, 'confirmarEmail'])->middleware('throttle:usar-link');
Route::post('/auth/reenviar-confirmacao', [RecuperacaoController::class, 'reenviarConfirmacao'])->middleware('throttle:reenviar-confirmacao');
Route::post('/auth/esqueci-senha', [RecuperacaoController::class, 'esqueciSenha'])->middleware('throttle:esqueci-senha');
Route::post('/auth/redefinir-senha', [RecuperacaoController::class, 'redefinirSenha'])->middleware('throttle:usar-link');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/auth/eu', [AuthController::class, 'eu']);

    // DA6 (item 2): Minha conta. Todas sobre a própria conta; nenhuma recebe id de pessoa.
    // A "senha atual errada" conta no serviço (DA5b), fora da transação, e não num `throttle`.
    Route::get('/conta', [MinhaContaController::class, 'show']);
    Route::put('/conta/nome', [MinhaContaController::class, 'nome']);
    Route::post('/conta/senha', [MinhaContaController::class, 'senha']);
    Route::post('/conta/email', [MinhaContaController::class, 'email'])->middleware('throttle:trocar-email');
    Route::post('/conta/email/cancelar', [MinhaContaController::class, 'cancelarEmail']);
    Route::post('/conta/confirmacao', [MinhaContaController::class, 'confirmacao']);
    Route::post('/conta/sair-dos-outros-aparelhos', [MinhaContaController::class, 'sairDosOutrosAparelhos']);
});
