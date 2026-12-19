<?php

// Rotas da validação do que vem do campo (etapa 4, pacote 7, DE16). Incluído dentro do grupo auth:sanctum de routes/api.php.
// Acesso `operar`: só o dono e o gerente. O "Lançar como…" não tem rota aqui: é o `envio_id` das rotas do próprio fato.

use App\Http\Controllers\Api\Campo\ValidacaoController;
use Illuminate\Support\Facades\Route;

Route::get('/validar', [ValidacaoController::class, 'index']);
Route::get('/validar/{envio}', [ValidacaoController::class, 'show'])->whereNumber('envio');
Route::post('/validar/{envio}/validar', [ValidacaoController::class, 'validar'])->whereNumber('envio');
Route::post('/validar/{envio}/relato', [ValidacaoController::class, 'relato'])->whereNumber('envio');
Route::post('/validar/{envio}/juntar', [ValidacaoController::class, 'juntar'])->whereNumber('envio');
Route::post('/validar/{envio}/descartar', [ValidacaoController::class, 'descartar'])->whereNumber('envio');
Route::post('/validar/{envio}/voltar', [ValidacaoController::class, 'voltar'])->whereNumber('envio');
