<?php

use App\Http\Controllers\Api\ConviteController;
use App\Http\Controllers\Api\EquipeController;
use App\Http\Controllers\Api\FazendaController;
use Illuminate\Support\Facades\Route;

/*
 * Rotas da fazenda e da equipe (DA10 em diante). Incluído por routes/api.php dentro do grupo `auth:sanctum`.
 * O limite de fazendas por dia conta no serviço (DA5b), só quando a fazenda nasce.
 */
Route::post('/fazendas', [FazendaController::class, 'store']);

// DA14 e DA15 (item 5): a equipe, o convite, editar e apagar. Só o dono, menos o `sair` (dono ou gerente). O limite `convidar`
// (10 por hora por conta, 20 por dia por fazenda, a mesma contagem) conta no controller, depois do `Acesso` e dos campos (DA5b).
Route::get('/fazendas/{fazenda}/equipe', [EquipeController::class, 'index'])->whereNumber('fazenda');
Route::put('/fazendas/{fazenda}', [FazendaController::class, 'update'])->whereNumber('fazenda');
Route::post('/fazendas/{fazenda}/apagar', [FazendaController::class, 'apagar'])->whereNumber('fazenda');
Route::post('/fazendas/{fazenda}/convites', [ConviteController::class, 'convidar'])->whereNumber('fazenda');
Route::post('/fazendas/{fazenda}/convites/{convite}/reenviar', [ConviteController::class, 'reenviar'])->whereNumber(['fazenda', 'convite']);
Route::post('/fazendas/{fazenda}/convites/{convite}/cancelar', [ConviteController::class, 'cancelar'])->whereNumber(['fazenda', 'convite']);
Route::post('/fazendas/{fazenda}/equipe/{papel}/tirar', [EquipeController::class, 'tirar'])->whereNumber(['fazenda', 'papel']);
Route::post('/fazendas/{fazenda}/equipe/{papel}/tornar-dono', [EquipeController::class, 'tornarDono'])->whereNumber(['fazenda', 'papel']);
Route::post('/fazendas/{fazenda}/sair', [EquipeController::class, 'sair'])->whereNumber('fazenda');
