<?php

// Rotas do Arrendamento (pacote 3 da etapa 4, PA11). Incluído dentro do grupo auth:sanctum de routes/api.php.
// O encerrar (E4-A3.07) está aqui; o desfazer do contrato e o do encerramento ficam em routes/desfazer.php.

use App\Http\Controllers\Api\ArrendamentoController;
use App\Http\Controllers\Api\EncerramentoArrendamentoController;
use Illuminate\Support\Facades\Route;

Route::get('/arrendamentos', [ArrendamentoController::class, 'index']);
Route::get('/arrendamentos/previa', [ArrendamentoController::class, 'previa']);
Route::get('/arrendamentos/{arrendamento}', [ArrendamentoController::class, 'show'])->whereNumber('arrendamento');
Route::post('/arrendamentos', [ArrendamentoController::class, 'store']);
Route::post('/arrendamentos/{arrendamento}/encerrar', [EncerramentoArrendamentoController::class, 'encerrar'])->whereNumber('arrendamento');
