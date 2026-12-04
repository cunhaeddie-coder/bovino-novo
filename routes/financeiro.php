<?php

// Rotas de pagos e recebidos (acertos da etapa 2, item 5).
// Incluído dentro do grupo auth:sanctum de routes/api.php.

use App\Http\Controllers\Api\PagosERecebidosController;
use Illuminate\Support\Facades\Route;

Route::get('/pagos-e-recebidos', [PagosERecebidosController::class, 'index']);
