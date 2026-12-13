<?php

// Rotas dos desfazeres da etapa 4 (DE3). Incluído dentro do grupo auth:sanctum de routes/api.php.

use App\Http\Controllers\Api\Desfazer\DesfazerCompraController;
use App\Http\Controllers\Api\Desfazer\DesfazerEventoSaudeController;
use App\Http\Controllers\Api\Desfazer\DesfazerPagamentoController;
use App\Http\Controllers\Api\VendaController;
use Illuminate\Support\Facades\Route;

Route::post('/compras/{compra}/desfazer', [DesfazerCompraController::class, 'desfazer'])->whereNumber('compra');
Route::post('/formas-pagamento/{forma}/desfazer-pagamento', [DesfazerPagamentoController::class, 'desfazer'])->whereNumber('forma');
Route::post('/vendas/{venda}/anular', [VendaController::class, 'anular'])->whereNumber('venda');
Route::post('/eventos-saude/{evento}/desfazer', [DesfazerEventoSaudeController::class, 'desfazer'])->whereNumber('evento');
