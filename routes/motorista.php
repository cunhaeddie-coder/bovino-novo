<?php

// Rotas do motorista (DE15, pacote 6 da etapa 4). Incluído dentro do grupo auth:sanctum de routes/api.php (com os termos e a chave de
// reenvio, como as da fazenda). O cadastro e a situação pedem só o login; o resto pede o motorista aprovado (`motorista.aprovado`).
// Sem fazenda no pedido: quem confere é o `MotoristaAprovado` e o `MotoristaSemDadoDaFazendaTest`.

use App\Http\Controllers\Api\LancesDoMotoristaController;
use App\Http\Controllers\Api\MotoristaController;
use Illuminate\Support\Facades\Route;

Route::get('/motorista', [MotoristaController::class, 'show']);
Route::post('/motorista/cadastro', [MotoristaController::class, 'cadastrar'])->middleware('throttle:cadastro-motorista');

Route::middleware('motorista.aprovado')->group(function () {
    Route::get('/motorista/fretes-abertos', [LancesDoMotoristaController::class, 'fretesAbertos']);
    Route::post('/motorista/fretes-abertos/{ordemFrete}/lances', [LancesDoMotoristaController::class, 'darLance'])->whereNumber('ordemFrete')->middleware('throttle:lance-frete');
    Route::get('/motorista/lances', [LancesDoMotoristaController::class, 'lances']);
    Route::post('/motorista/lances/{proposta}/retirar', [LancesDoMotoristaController::class, 'retirar'])->whereNumber('proposta');
    Route::get('/motorista/fretes/{ordemFrete}', [LancesDoMotoristaController::class, 'frete'])->whereNumber('ordemFrete');
});
