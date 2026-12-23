<?php

use App\Http\Controllers\Api\ConfiguracaoFiscalController;
use Illuminate\Support\Facades\Route;

/*
 * A taxa da venda (etapa 5, pacote 4; IM1, DQ10). Incluído por routes/api.php dentro do grupo `auth:sanctum`.
 * Ler: o dono e o gerente. Gravar: só o dono.
 */
Route::get('/fiscal/taxa-da-venda', [ConfiguracaoFiscalController::class, 'show']);
Route::post('/fiscal/taxa-da-venda', [ConfiguracaoFiscalController::class, 'store']);
