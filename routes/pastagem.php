<?php

// Rotas do movimento da pastagem (etapa 2, itens 6 e 7, DAp7). Incluído dentro do grupo auth:sanctum de routes/api.php.

use App\Http\Controllers\Api\MovimentoPastagemController;
use Illuminate\Support\Facades\Route;

Route::get('/pastagem/avisos', [MovimentoPastagemController::class, 'avisos']);
Route::get('/pastagem/movimentos', [MovimentoPastagemController::class, 'index']);
Route::post('/pastagem/movimentos', [MovimentoPastagemController::class, 'store']);
Route::post('/pastagem/movimentos/previa', [MovimentoPastagemController::class, 'previa']);
Route::post('/pastagem/movimentos/{movimento}/desfazer', [MovimentoPastagemController::class, 'desfazer'])->whereNumber('movimento');
