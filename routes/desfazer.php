<?php

// Rotas dos desfazeres da etapa 4 (DE3). Incluído dentro do grupo auth:sanctum de routes/api.php.

use App\Http\Controllers\Api\Desfazer\DesfazerCompraController;
use Illuminate\Support\Facades\Route;

Route::post('/compras/{compra}/desfazer', [DesfazerCompraController::class, 'desfazer'])->whereNumber('compra');
