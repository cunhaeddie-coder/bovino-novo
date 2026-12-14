<?php

namespace App\Services\Desfazer;

use App\Exceptions\FazendaNaoEncontrada;
use App\Exceptions\RecusaPorFato;
use App\Models\Animal;
use App\Models\Desfazer;
use App\Models\ReclassificacaoCategoria;
use App\Models\ReclassificacaoFinalidade;
use App\Services\Acesso;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\Travas;
use App\Support\HojeDaFazenda;
use App\Support\Rebanho\FatoQueSegura;
use App\Support\Rebanho\FraseDoFato;
use App\Support\RotuloDoAnimal;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * E4-A2.07 (RB4, LC2.5): desfazer a mudança de categoria ou de finalidade. A mudança não muda (INV-026): cada animal volta ao valor de
 * antes dela (`antes`), com a marca de futuro touro na categoria (LC2.19). O que segura (LC2.5): só a mudança seguinte do mesmo tipo
 * no mesmo animal e as saídas (venda, morte, sumiço, transferência, pagamento com animal). Nenhum outro fato depende da categoria. Grava
 * `desfazeres` (tipo `reclassificacao_categoria` ou `reclassificacao_finalidade`) e o evento `reclassificacao_<tipo>_desfeita`.
 *
 * Ordem das travas: a mudança, os animais dela em ordem de id (lidos fora da transação), a fazenda no evento.
 */
class DesfazerReclassificacaoService
{
    use RegistraEventoDominio;

    private const TIPOS = [
        'reclassificacao_categoria' => ['modelo' => ReclassificacaoCategoria::class, 'nome' => 'mudança de categoria'],
        'reclassificacao_finalidade' => ['modelo' => ReclassificacaoFinalidade::class, 'nome' => 'mudança de finalidade'],
    ];

    /** O que segura, além da mudança seguinte do mesmo tipo: as saídas. */
    private const SAIDAS = ['venda', 'morte', 'sumico', 'transferencia', 'forma_pagamento'];

    /** @return array{reenvio_detectado: bool, desfazer: Desfazer, reclassificacao: Model} */
    public function desfazer(int $usuarioId, int $fazendaId, string $tipo, int $reclassificacaoId, string $chave, ?string $motivo = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (! isset(self::TIPOS[$tipo])) {
            throw new DomainException('Tipo de mudança desconhecido.');
        }
        $modelo = self::TIPOS[$tipo]['modelo'];

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->pelaChave($fazendaId, $chave, $tipo, $reclassificacaoId)) {
            return ['reenvio_detectado' => true, 'desfazer' => $existente, 'reclassificacao' => $modelo::findOrFail($existente->registro_id)];
        }

        $hoje = HojeDaFazenda::de($fazendaId);

        $animalIds = collect($modelo::where('id', $reclassificacaoId)->where('fazenda_id', $fazendaId)->first()?->animal_ids ?? [])
            ->map(fn ($id) => (int) $id)->sort()->values()->all();

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $tipo, $modelo, $reclassificacaoId, $chave, $motivo, $hoje, $animalIds) {
                $mudanca = $modelo::where('id', $reclassificacaoId)->where('fazenda_id', $fazendaId)->lockForUpdate()->first();
                if (! $mudanca) {
                    throw new FazendaNaoEncontrada;
                }

                app(Travas::class)->animais($animalIds);

                if ($jaDesfeita = Desfazer::where('tipo', $tipo)->where('registro_id', $mudanca->id)->first()) {
                    throw new DomainException('Esta '.self::TIPOS[$tipo]['nome'].' já foi desfeita em '.Carbon::createFromFormat('!Y-m-d', $hoje->diaDe($jaDesfeita->created_at))->format('d/m/Y').'.');
                }

                $fato = FatoQueSegura::primeiro($animalIds, $mudanca->data->format('Y-m-d'), [], [$tipo, ...self::SAIDAS], [], ['tipo' => $tipo, 'id' => (int) $mudanca->id]);
                if ($fato !== null) {
                    throw new RecusaPorFato(FraseDoFato::de($fato, 'mudança'), $fato);
                }

                if ($mudanca->antes === null) {
                    throw new DomainException('Esta '.self::TIPOS[$tipo]['nome'].' não guardou o valor de antes: não dá para desfazer.');
                }
                $animais = Animal::whereIn('id', $animalIds)->orderBy('id')->get()->keyBy('id');
                if ($animais->contains(fn (Animal $a) => $a->status !== 'ativo')) {
                    throw new DomainException('Um ou mais animais desta mudança já não estão no rebanho: nenhum efeito foi aplicado.');
                }
                // LC2.19: só a marca que a mudança tirou volta (futuro touro que virou reprodutor e segue sem marca). A marca posta
                // depois é outro fato e fica; se ela não vale para a categoria que volta, recusa antes de gravar.
                $gravar = [];
                foreach ($mudanca->antes as $item) {
                    $animal = $animais->get((int) $item['animal_id']);
                    if ($tipo !== 'reclassificacao_categoria') {
                        $gravar[] = [$animal, ['finalidade' => $item['finalidade']]];

                        continue;
                    }
                    $dados = ['categoria' => $item['categoria']];
                    $tirada = ($item['funcao_reprodutiva'] ?? null) === Animal::FUNCAO_TOURO
                        && $animal->categoria === 'reprodutor' && $animal->funcao_reprodutiva === null;
                    $funcao = $tirada ? Animal::FUNCAO_TOURO : $animal->funcao_reprodutiva;
                    if ($tirada) {
                        $dados['funcao_reprodutiva'] = Animal::FUNCAO_TOURO;
                    }
                    $permitidas = $funcao === Animal::FUNCAO_RUFIAO ? ['jovem', 'adulto', 'reprodutor'] : ['jovem'];
                    if ($funcao !== null && ! in_array($item['categoria'], $permitidas, true)) {
                        $marca = $funcao === Animal::FUNCAO_RUFIAO ? 'rufião' : 'futuro touro';
                        $volta = $item['categoria'] === null ? 'a categoria de antes' : RotuloDoAnimal::singularDaCategoria($item['categoria']);
                        throw new DomainException('Não dá para desfazer: '.RotuloDoAnimal::de($animal->sexo, $animal->categoria, (int) $animal->id)." ganhou a marca de {$marca} depois desta mudança, e ela não vale para {$volta}. Tire a marca antes.");
                    }
                    $gravar[] = [$animal, $dados];
                }
                foreach ($gravar as [$animal, $dados]) {
                    $animal->update($dados);
                }

                $desfazer = Desfazer::create([
                    'fazenda_id' => $fazendaId,
                    'tipo' => $tipo,
                    'registro_id' => $mudanca->id,
                    'ocorrencia' => 1,
                    'usuario_id' => $usuarioId,
                    'motivo' => $motivo !== null && trim($motivo) !== '' ? $motivo : null,
                    'detalhe' => ['animal_ids' => $animalIds],
                    'chave_idempotencia' => $chave,
                ]);

                $this->registrarEvento($tipo.'_desfeita', $fazendaId, $chave, [
                    'tipo' => $tipo.'_desfeita', 'reclassificacao_id' => $mudanca->id, 'desfazer_id' => $desfazer->id, 'animal_ids' => $animalIds,
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'desfazer' => $desfazer, 'reclassificacao' => $mudanca];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->pelaChave($fazendaId, $chave, $tipo, $reclassificacaoId))) {
                return ['reenvio_detectado' => true, 'desfazer' => $existente, 'reclassificacao' => $modelo::findOrFail($existente->registro_id)];
            }
            throw $e;
        }
    }

    private function pelaChave(int $fazendaId, string $chave, string $tipo, int $reclassificacaoId): ?Desfazer
    {
        $existente = Desfazer::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente && ($existente->tipo !== $tipo || (int) $existente->registro_id !== $reclassificacaoId)) {
            throw new DomainException('A chave de reenvio já pertence a outro desfazer: nenhum efeito aplicado.');
        }

        return $existente;
    }
}
