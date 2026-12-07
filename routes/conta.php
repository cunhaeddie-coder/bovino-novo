<?php

use App\Http\Controllers\Api\AuthController;
use Illuminate\Support\Facades\Route;

/*
 * Rotas da conta (DA16). Incluído por routes/api.php FORA do grupo `auth:sanctum`: as rotas sem login ficam aqui
 * e o grupo com login é montado neste arquivo. Os limites têm nome (AppServiceProvider), nunca `throttle:x,y`.
 */

// SCHEMA-CONTRATO-AUTENTICACAO.md §5 — primeira rota HTTP real do projeto.
Route::get('/auth/csrf', [AuthController::class, 'csrf']);
Route::post('/auth/registrar', [AuthController::class, 'registrar'])->middleware(['throttle:criar-conta']);
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:entrar');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/auth/eu', [AuthController::class, 'eu']);
});
