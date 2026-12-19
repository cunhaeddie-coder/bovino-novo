<?php

// Rotas da GTA e da separação para venda (etapa 4, pacote 5, LSV12). Incluído dentro do grupo auth:sanctum de routes/api.php.
// As três da GTA de antes (listar, emitir, concluir) vieram do api.php para cá.

use App\Http\Controllers\Api\GtaController;
use App\Http\Controllers\Api\SeparacaoVendaController;
use Illuminate\Support\Facades\Route;

Route::get('/gtas', [GtaController::class, 'index']);
Route::post('/gtas', [GtaController::class, 'store']);
Route::get('/gtas/{gta}', [GtaController::class, 'show'])->whereNumber('gta');
Route::post('/gtas/{gta}/concluir', [GtaController::class, 'concluir'])->whereNumber('gta');
Route::post('/gtas/{gta}/cancelar', [GtaController::class, 'cancelar'])->whereNumber('gta');
Route::post('/gtas/{gta}/desfazer-conclusao', [GtaController::class, 'desfazerConclusao'])->whereNumber('gta');
Route::post('/gtas/{gta}/desfazer-cancelamento', [GtaController::class, 'desfazerCancelamento'])->whereNumber('gta');

Route::get('/separacoes-venda', [SeparacaoVendaController::class, 'index']);
Route::post('/separacoes-venda', [SeparacaoVendaController::class, 'store']);
Route::get('/separacoes-venda/{separacao}', [SeparacaoVendaController::class, 'show'])->whereNumber('separacao');
Route::post('/separacoes-venda/{separacao}/concluir', [SeparacaoVendaController::class, 'concluir'])->whereNumber('separacao');
Route::post('/separacoes-venda/{separacao}/cancelar', [SeparacaoVendaController::class, 'cancelar'])->whereNumber('separacao');
Route::post('/separacoes-venda/{separacao}/desfazer-cancelamento', [SeparacaoVendaController::class, 'desfazerCancelamento'])->whereNumber('separacao');
