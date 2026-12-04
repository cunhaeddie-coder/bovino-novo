<?php

// Rotas dos piquetes (etapa 2, itens 6 e 7, DAp5 e DAp6). Incluído dentro do grupo auth:sanctum de routes/api.php.

use App\Http\Controllers\Api\PiqueteController;
use Illuminate\Support\Facades\Route;

Route::get('/piquetes', [PiqueteController::class, 'index']);
Route::post('/piquetes', [PiqueteController::class, 'store']);
Route::get('/piquetes/{piquete}', [PiqueteController::class, 'show'])->whereNumber('piquete');
Route::put('/piquetes/{piquete}', [PiqueteController::class, 'update'])->whereNumber('piquete');
Route::post('/piquetes/{piquete}/arquivar', [PiqueteController::class, 'arquivar'])->whereNumber('piquete');
Route::post('/piquetes/{piquete}/reativar', [PiqueteController::class, 'reativar'])->whereNumber('piquete');
Route::post('/piquetes/{piquete}/excluir', [PiqueteController::class, 'excluir'])->whereNumber('piquete');
Route::post('/piquetes/{piquete}/situacao', [PiqueteController::class, 'situacao'])->whereNumber('piquete');
