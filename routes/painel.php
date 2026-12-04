<?php

// Rota do Painel (etapa 2, itens 6 e 7). Incluído dentro do grupo auth:sanctum de routes/api.php.

use App\Http\Controllers\Api\PainelController;
use Illuminate\Support\Facades\Route;

Route::get('/painel', [PainelController::class, 'index']);
