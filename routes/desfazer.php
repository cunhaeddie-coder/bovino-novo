<?php

// Rotas dos desfazeres da etapa 4 (DE3). Incluído dentro do grupo auth:sanctum de routes/api.php.

use App\Http\Controllers\Api\ConfirmacaoPrenhezController;
use App\Http\Controllers\Api\Desfazer\DesfazerArrendamentoController;
use App\Http\Controllers\Api\Desfazer\DesfazerCompraController;
use App\Http\Controllers\Api\Desfazer\DesfazerContratacaoFreteController;
use App\Http\Controllers\Api\Desfazer\DesfazerEncerramentoArrendamentoController;
use App\Http\Controllers\Api\Desfazer\DesfazerEventoSaudeController;
use App\Http\Controllers\Api\Desfazer\DesfazerIdadeInformadaController;
use App\Http\Controllers\Api\Desfazer\DesfazerLancamentoCarteiraController;
use App\Http\Controllers\Api\Desfazer\DesfazerPagamentoController;
use App\Http\Controllers\Api\MarcacaoCioController;
use App\Http\Controllers\Api\ProducaoLeiteiraController;
use App\Http\Controllers\Api\ProtocoloReprodutivoController;
use App\Http\Controllers\Api\VendaController;
use Illuminate\Support\Facades\Route;

Route::post('/compras/{compra}/desfazer', [DesfazerCompraController::class, 'desfazer'])->whereNumber('compra');
Route::post('/formas-pagamento/{forma}/desfazer-pagamento', [DesfazerPagamentoController::class, 'desfazer'])->whereNumber('forma');
Route::post('/arrendamentos/{arrendamento}/desfazer', [DesfazerArrendamentoController::class, 'desfazer'])->whereNumber('arrendamento');
Route::post('/encerramentos-arrendamento/{encerramento}/desfazer', [DesfazerEncerramentoArrendamentoController::class, 'desfazer'])->whereNumber('encerramento');
Route::post('/ordens-frete/{ordemFrete}/desfazer-contratacao', [DesfazerContratacaoFreteController::class, 'desfazer'])->whereNumber('ordemFrete');
Route::post('/idades/{informacao}/desfazer', [DesfazerIdadeInformadaController::class, 'desfazer'])->whereNumber('informacao');
Route::post('/vendas/{venda}/anular', [VendaController::class, 'anular'])->whereNumber('venda');
Route::post('/eventos-saude/{evento}/desfazer', [DesfazerEventoSaudeController::class, 'desfazer'])->whereNumber('evento');

// Etapa 5, pacote 4 (DQ12): o lançamento à mão e o saldo de abertura da Carteira, só o dono do titular.
Route::post('/lancamentos/{lancamento}/desfazer', [DesfazerLancamentoCarteiraController::class, 'desfazer'])->whereNumber('lancamento');

// Pacote 2b (DE21): o cio, o exame, o protocolo e o lançamento do leite.
Route::post('/marcacoes-cio/{marcacao}/desfazer', [MarcacaoCioController::class, 'desfazer'])->whereNumber('marcacao');
Route::post('/confirmacoes-prenhez/{confirmacao}/desfazer', [ConfirmacaoPrenhezController::class, 'desfazer'])->whereNumber('confirmacao');
Route::post('/protocolos-reprodutivos/{protocolo}/desfazer', [ProtocoloReprodutivoController::class, 'desfazer'])->whereNumber('protocolo');
Route::post('/producoes-leiteiras/{producao}/desfazer', [ProducaoLeiteiraController::class, 'desfazer'])->whereNumber('producao');
