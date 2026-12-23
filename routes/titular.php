<?php

use App\Http\Controllers\Api\TitularController;
use App\Http\Controllers\Api\VerificacaoController;
use Illuminate\Support\Facades\Route;

/*
 * O titular (etapa 5, pacote 3). Incluído por routes/api.php dentro do grupo `auth:sanctum`. Só o dono de alguma fazenda do
 * titular passa (`Acesso::garantirDonoDoTitular`).
 */
Route::get('/titulares/{titular}', [TitularController::class, 'show'])->whereNumber('titular');
Route::post('/titulares/{titular}/corrigir-documento', [TitularController::class, 'corrigir'])->whereNumber('titular');
Route::post('/titulares/{titular}/verificacao', [VerificacaoController::class, 'store'])->whereNumber('titular');
