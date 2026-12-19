<?php

// Rotas da tela de campo (etapa 4, pacote 7, DE16): o que o vaqueiro, o gerente e o dono fazem no curral. Incluído dentro do grupo
// auth:sanctum de routes/api.php. Acesso `campo`: dono, gerente ou vaqueiro (`Acesso::garantirCampo`).

use App\Http\Controllers\Api\Campo\EnviosDoCampoController;
use App\Http\Controllers\Api\Campo\LeiturasDoCampoController;
use Illuminate\Support\Facades\Route;

Route::get('/campo/animais', [LeiturasDoCampoController::class, 'animais']);
Route::get('/campo/envios', [LeiturasDoCampoController::class, 'meusEnvios']);
Route::post('/campo/envios', [EnviosDoCampoController::class, 'store'])->middleware('throttle:envios-campo');
Route::get('/campo/envios/{envio}/fotos/{ordem}', [EnviosDoCampoController::class, 'foto'])->whereNumber(['envio', 'ordem']);
