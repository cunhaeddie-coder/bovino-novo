<?php

use App\Http\Controllers\Api\FazendaController;
use Illuminate\Support\Facades\Route;

/*
 * Rotas da fazenda e da equipe (DA10 em diante). Incluído por routes/api.php dentro do grupo `auth:sanctum`.
 * O limite de fazendas por dia conta no serviço (DA5b), só quando a fazenda nasce.
 */
Route::post('/fazendas', [FazendaController::class, 'store']);
