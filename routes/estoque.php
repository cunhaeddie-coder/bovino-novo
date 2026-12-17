<?php

// Rotas do estoque de insumo, das compras de insumo e do desfazer (acertos da etapa 2, item 5).
// Incluído dentro do grupo auth:sanctum de routes/api.php.

use App\Http\Controllers\Api\CompraInsumoController;
use App\Http\Controllers\Api\ConversaoInsumoController;
use App\Http\Controllers\Api\InsumoController;
use App\Http\Controllers\Api\UsoDeInsumoController;
use Illuminate\Support\Facades\Route;

Route::get('/insumos/{insumo}', [InsumoController::class, 'show'])->whereNumber('insumo');
Route::post('/insumos/{insumo}/unidade', [InsumoController::class, 'informarUnidade'])->whereNumber('insumo');
Route::post('/compras-insumo/{compra}/desfazer', [CompraInsumoController::class, 'desfazer'])->whereNumber('compra');

// Etapa 4, pacote 4 (LP21, LP25, LP28, LP29, LP39): o Editar, o usar do estoque, a conversão de unidade e os dois desfazeres.
Route::patch('/insumos/{insumo}', [InsumoController::class, 'editar'])->whereNumber('insumo');
Route::post('/insumos/{insumo}/usos', [UsoDeInsumoController::class, 'store'])->whereNumber('insumo');
Route::post('/insumos/usos/{consumo}/desfazer', [UsoDeInsumoController::class, 'desfazer'])->whereNumber('consumo');
Route::post('/insumos/{insumo}/conversao', [ConversaoInsumoController::class, 'store'])->whereNumber('insumo');
Route::post('/insumos/conversoes/{conversao}/desfazer', [ConversaoInsumoController::class, 'desfazer'])->whereNumber('conversao');
