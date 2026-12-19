<?php

// Rotas do frete, do lado da fazenda (pacote 6 da etapa 4). Incluído dentro do grupo auth:sanctum de routes/api.php.
// O desfazer da contratação fica em routes/desfazer.php; as rotas do motorista, em routes/motorista.php.

use App\Http\Controllers\Api\OrdemFreteController;
use Illuminate\Support\Facades\Route;

Route::get('/ordens-frete', [OrdemFreteController::class, 'index']);
Route::get('/ordens-frete/{ordemFrete}', [OrdemFreteController::class, 'show'])->whereNumber('ordemFrete');
Route::post('/ordens-frete', [OrdemFreteController::class, 'solicitar']);
Route::post('/ordens-frete/{ordemFrete}/aceitar-proposta', [OrdemFreteController::class, 'aceitarProposta'])->whereNumber('ordemFrete');
Route::post('/ordens-frete/{ordemFrete}/cancelar', [OrdemFreteController::class, 'cancelar'])->whereNumber('ordemFrete');
Route::post('/ordens-frete/{ordemFrete}/concluir', [OrdemFreteController::class, 'concluir'])->whereNumber('ordemFrete');
