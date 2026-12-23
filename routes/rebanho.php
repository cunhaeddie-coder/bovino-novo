<?php

// Rotas do animal (nome, marca de reprodução, ficha) e da reprodução (acertos da etapa 2, item 5).
// Incluído dentro do grupo auth:sanctum de routes/api.php.

use App\Http\Controllers\Api\AnimalController;
use App\Http\Controllers\Api\LoteController;
use App\Http\Controllers\Api\PesagemController;
use App\Http\Controllers\Api\Rebanho\CorrecaoCadastroController;
use App\Http\Controllers\Api\Rebanho\DesmamaController;
use App\Http\Controllers\Api\Rebanho\InformarIdadeController;
use App\Http\Controllers\Api\Rebanho\MorteController;
use App\Http\Controllers\Api\Rebanho\NascimentoController;
use App\Http\Controllers\Api\Rebanho\ReclassificacaoController;
use App\Http\Controllers\Api\Rebanho\TransferenciaController;
use App\Http\Controllers\Api\Rebanho\TrocaController;
use Illuminate\Support\Facades\Route;

Route::post('/animais/{animal}/nome', [AnimalController::class, 'nomear'])->whereNumber('animal');
Route::post('/animais/{animal}/funcao-reprodutiva', [AnimalController::class, 'funcaoReprodutiva'])->whereNumber('animal');
Route::get('/animais/{animal}', [AnimalController::class, 'show'])->whereNumber('animal');
// DN1: "Informar a idade" de vários.
Route::post('/idades', [InformarIdadeController::class, 'store']);
Route::post('/transferencias', [TransferenciaController::class, 'store']);
Route::post('/transferencias/{transferencia}/desfazer', [TransferenciaController::class, 'desfazer'])->whereNumber('transferencia');
Route::post('/animais/{animal}/corrigir-cadastro', [CorrecaoCadastroController::class, 'corrigir'])->whereNumber('animal');
Route::get('/trocas', [TrocaController::class, 'index']);
Route::post('/trocas', [TrocaController::class, 'store']);
Route::post('/trocas/{troca}/desfazer', [TrocaController::class, 'desfazer'])->whereNumber('troca');

// E4-A2.10 (LC2.3): o nascimento, a desmama, a morte ou o sumiço, a volta e as mudanças de categoria e de finalidade, cada um com o desfazer.
Route::post('/nascimentos', [NascimentoController::class, 'store']);
Route::post('/nascimentos/{nascimento}/desfazer', [NascimentoController::class, 'desfazer'])->whereNumber('nascimento');
Route::post('/desmamas', [DesmamaController::class, 'store']);
Route::post('/desmamas/usar-valor', [DesmamaController::class, 'usarValor']);
Route::post('/desmamas/{desmama}/desfazer', [DesmamaController::class, 'desfazer'])->whereNumber('desmama');
Route::post('/mortes', [MorteController::class, 'store']);
Route::post('/mortes/{morte}/desfazer', [MorteController::class, 'desfazer'])->whereNumber('morte');
Route::post('/animais/{animal}/volta', [MorteController::class, 'volta'])->whereNumber('animal');
Route::post('/reclassificacoes/categoria', [ReclassificacaoController::class, 'categoria']);
Route::post('/reclassificacoes/finalidade', [ReclassificacaoController::class, 'finalidade']);
Route::post('/reclassificacoes/categoria/{reclassificacao}/desfazer', [ReclassificacaoController::class, 'desfazerCategoria'])->whereNumber('reclassificacao');
Route::post('/reclassificacoes/finalidade/{reclassificacao}/desfazer', [ReclassificacaoController::class, 'desfazerFinalidade'])->whereNumber('reclassificacao');

// E4-A4.05 (LP13): dividir e juntar lotes, com o desfazer da operação.
Route::post('/lotes/{lote}/dividir', [LoteController::class, 'dividir'])->whereNumber('lote');
Route::post('/lotes/{lote}/juntar', [LoteController::class, 'juntar'])->whereNumber('lote');
Route::post('/lotes/operacoes/{operacao}/desfazer', [LoteController::class, 'desfazerOperacao'])->whereNumber('operacao');

// E4-A4.04 (LP2, LP3, LP6, LP10): a pesagem em sessões (curral e média), o desfazer e as três leituras. `animais` vem antes de `{sessao}`.
Route::post('/pesagens', [PesagemController::class, 'store']);
Route::get('/pesagens', [PesagemController::class, 'index']);
Route::get('/pesagens/animais', [PesagemController::class, 'animais']);
Route::get('/pesagens/{sessao}', [PesagemController::class, 'show'])->whereNumber('sessao');
Route::post('/pesagens/{sessao}/desfazer', [PesagemController::class, 'desfazer'])->whereNumber('sessao');
