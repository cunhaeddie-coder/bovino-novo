<?php

// Rotas do animal (nome, marca de reprodução, ficha) e da reprodução (acertos da etapa 2, item 5).
// Incluído dentro do grupo auth:sanctum de routes/api.php.

use App\Http\Controllers\Api\AnimalController;
use App\Http\Controllers\Api\Rebanho\CorrecaoCadastroController;
use App\Http\Controllers\Api\Rebanho\TransferenciaController;
use App\Http\Controllers\Api\Rebanho\TrocaController;
use Illuminate\Support\Facades\Route;

Route::post('/animais/{animal}/nome', [AnimalController::class, 'nomear'])->whereNumber('animal');
Route::post('/animais/{animal}/funcao-reprodutiva', [AnimalController::class, 'funcaoReprodutiva'])->whereNumber('animal');
Route::get('/animais/{animal}', [AnimalController::class, 'show'])->whereNumber('animal');
Route::post('/transferencias', [TransferenciaController::class, 'store']);
Route::post('/transferencias/{transferencia}/desfazer', [TransferenciaController::class, 'desfazer'])->whereNumber('transferencia');
Route::post('/animais/{animal}/corrigir-cadastro', [CorrecaoCadastroController::class, 'corrigir'])->whereNumber('animal');
Route::get('/trocas', [TrocaController::class, 'index']);
Route::post('/trocas', [TrocaController::class, 'store']);
Route::post('/trocas/{troca}/desfazer', [TrocaController::class, 'desfazer'])->whereNumber('troca');
