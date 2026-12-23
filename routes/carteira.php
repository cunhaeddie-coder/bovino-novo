<?php

use App\Http\Controllers\Api\CarteiraController;
use Illuminate\Support\Facades\Route;

/*
 * A Carteira (etapa 5, pacote 4; CA1, CA2, DQ12). Incluído por routes/api.php dentro do grupo `auth:sanctum`. Só o dono do
 * titular passa; o gerente e a pessoa de fora recebem a recusa uniforme. O desfazer mora em routes/desfazer.php.
 */
Route::get('/carteira', [CarteiraController::class, 'show']);
Route::post('/carteira/contas', [CarteiraController::class, 'criarConta']);
Route::get('/carteira/contas/{conta}', [CarteiraController::class, 'conta'])->whereNumber('conta');
Route::put('/carteira/contas/{conta}', [CarteiraController::class, 'renomear'])->whereNumber('conta');
Route::post('/carteira/contas/{conta}/saldo-de-abertura', [CarteiraController::class, 'informarSaldo'])->whereNumber('conta');
Route::post('/carteira/lancamentos', [CarteiraController::class, 'lancar']);
