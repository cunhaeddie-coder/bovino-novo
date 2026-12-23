<?php

use App\Http\Controllers\Api\AvisoController;
use Illuminate\Support\Facades\Route;

/*
 * O sino (etapa 5, pacote 3). Incluído por routes/api.php dentro do grupo `auth:sanctum`. Os avisos são da pessoa, não da
 * fazenda: nenhuma rota recebe `fazenda_id` nem id de pessoa.
 */
Route::get('/avisos', [AvisoController::class, 'index']);
Route::post('/avisos/marcar-vistos', [AvisoController::class, 'marcarTodos']);
Route::post('/avisos/{aviso}/visto', [AvisoController::class, 'visto'])->whereNumber('aviso');
