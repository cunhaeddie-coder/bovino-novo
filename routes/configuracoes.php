<?php

// Rotas das Configurações da fazenda (etapa 2, itens 6 e 7, DAp4). Incluído dentro do grupo auth:sanctum de routes/api.php.

use App\Http\Controllers\Api\ConfiguracaoController;
use Illuminate\Support\Facades\Route;

Route::get('/configuracoes', [ConfiguracaoController::class, 'index']);
Route::get('/configuracoes/historico', [ConfiguracaoController::class, 'historico']);
Route::put('/configuracoes/pastagem', [ConfiguracaoController::class, 'gravarPastagem']);
Route::put('/configuracoes/desmama', [ConfiguracaoController::class, 'gravarDesmama']);
Route::put('/configuracoes/tamanho', [ConfiguracaoController::class, 'gravarTamanho']);
Route::put('/configuracoes/valor-da-propriedade', [ConfiguracaoController::class, 'gravarValorDaPropriedade']);
Route::put('/configuracoes/idades', [ConfiguracaoController::class, 'gravarIdades']);
Route::put('/configuracoes/inseminacao', [ConfiguracaoController::class, 'gravarInseminacao']);
Route::post('/configuracoes/tipos-pastagem', [ConfiguracaoController::class, 'criarTipo']);
Route::put('/configuracoes/tipos-pastagem/{tipo}', [ConfiguracaoController::class, 'renomearTipo'])->whereNumber('tipo');
Route::post('/configuracoes/tipos-pastagem/{tipo}/arquivar', [ConfiguracaoController::class, 'arquivarTipo'])->whereNumber('tipo');
Route::post('/configuracoes/tipos-pastagem/{tipo}/reativar', [ConfiguracaoController::class, 'reativarTipo'])->whereNumber('tipo');
