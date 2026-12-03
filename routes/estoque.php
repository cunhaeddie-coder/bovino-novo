<?php

// Rotas do estoque de insumo, das compras de insumo e do desfazer (acertos da etapa 2, item 5).
// Incluído dentro do grupo auth:sanctum de routes/api.php.

use App\Http\Controllers\Api\CompraInsumoController;
use App\Http\Controllers\Api\InsumoController;
use Illuminate\Support\Facades\Route;

Route::get('/insumos/{insumo}', [InsumoController::class, 'show'])->whereNumber('insumo');
Route::post('/insumos/{insumo}/unidade', [InsumoController::class, 'informarUnidade'])->whereNumber('insumo');
Route::post('/compras-insumo/{compra}/desfazer', [CompraInsumoController::class, 'desfazer'])->whereNumber('compra');
