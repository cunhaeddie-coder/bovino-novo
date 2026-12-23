<?php

namespace App\Services;

use App\Models\Animal;
use App\Models\EntradaPatrimonioInicial;
use App\Models\EntradaPatrimonioInicialAnimal;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\Rebanho\InformarIdadeService;
use App\Support\GruposDeAnimais;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Rebanho existente (DA8): o fato que traz para o sistema os animais que a
 * fazenda já tinha. Sem dinheiro: nenhuma obrigação, parcela, lançamento
 * fiscal, compra nem fornecedor. O valor é declarado pelo produtor e vira o
 * custo de cada animal.
 */
class PatrimonioInicialService
{
    use RegistraEventoDominio;

    /**
     * @param  array<int,array<string,mixed>>  $grupos  grupos pela DA6 (valor_por_cabeca obrigatório)
     * @return array{reenvio_detectado:bool,entrada:EntradaPatrimonioInicial,animais?:array<int,Animal>}
     */
    public function registrar(int $usuarioId, int $fazendaId, array $grupos, string $dataReferencia, string $chaveIdempotencia): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->entradaDaChave($fazendaId, $chaveIdempotencia)) {
            return ['reenvio_detectado' => true, 'entrada' => $existente];
        }

        try {
            $data = Carbon::parse($dataReferencia)->toDateString();
        } catch (Throwable) {
            throw new DomainException('data_referencia inválida.');
        }

        $lista = GruposDeAnimais::paraRebanhoExistente($grupos);

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $lista, $data, $chaveIdempotencia) {
                $total = '0.00';
                foreach ($lista as $a) {
                    $total = bcadd($total, $a['valor'], 2);
                }

                $entrada = EntradaPatrimonioInicial::create([
                    'fazenda_id' => $fazendaId,
                    'usuario_id' => $usuarioId,
                    'data_referencia' => $data,
                    'quantidade' => count($lista),
                    'valor_total_declarado' => $total,
                    'chave_idempotencia' => $chaveIdempotencia,
                ]);

                $animais = [];
                $idades = [];
                foreach ($lista as $a) {
                    $animal = Animal::create([
                        'fazenda_id' => $fazendaId,
                        'lote_id' => null,
                        'custo_aquisicao' => $a['valor'],
                        'status' => 'ativo',
                        'tipo_origem' => 'patrimonio_inicial',
                        'sexo' => $a['sexo'],
                        'categoria' => $a['categoria'],
                        'raca' => $a['raca'],
                    ]);

                    EntradaPatrimonioInicialAnimal::create([
                        'entrada_id' => $entrada->id,
                        'animal_id' => $animal->id,
                        'valor_declarado' => $a['valor'],
                        'sexo_declarado' => $a['sexo'],
                        'categoria_declarada' => $a['categoria'],
                        'raca_declarada' => $a['raca'],
                    ]);

                    $animais[] = $animal;
                    if (isset($a['idade_meses'])) {
                        $idades[$animal->id] = $a['idade_meses'];
                    }
                }

                // DN1: a idade informada no dia de referência, na mesma transação.
                app(InformarIdadeService::class)->registrarNaChegada($usuarioId, $fazendaId, 'rebanho_existente', $data, $chaveIdempotencia, $idades);

                $this->registrarEvento('patrimonio_inicial_registrado', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'patrimonio_inicial_registrado', 'entrada_id' => $entrada->id, 'fazenda_id' => $fazendaId,
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'entrada' => $entrada, 'animais' => $animais];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->entradaDaChave($fazendaId, $chaveIdempotencia))) {
                return ['reenvio_detectado' => true, 'entrada' => $existente];
            }
            throw $e;
        }
    }

    /**
     * As entradas da fazenda, mais recentes primeiro, com os grupos como
     * foram declarados (colunas *_declarado, nunca o estado atual do animal).
     *
     * @return array<int,array<string,mixed>>
     */
    public function listar(int $usuarioId, int $fazendaId): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        $entradas = EntradaPatrimonioInicial::where('fazenda_id', $fazendaId)
            ->orderByDesc('data_referencia')->orderByDesc('id')->get();

        $itens = DB::table('entrada_patrimonio_inicial_animais')
            ->whereIn('entrada_id', $entradas->pluck('id'))
            ->orderBy('id')
            ->get(['entrada_id', 'valor_declarado', 'sexo_declarado', 'categoria_declarada', 'raca_declarada'])
            ->groupBy('entrada_id');

        return $entradas->map(function (EntradaPatrimonioInicial $e) use ($itens) {
            $grupos = [];
            foreach ($itens->get($e->id, collect()) as $i) {
                $chave = implode('|', [$i->sexo_declarado, $i->categoria_declarada, $i->raca_declarada, $i->valor_declarado]);
                $grupos[$chave] ??= [
                    'quantidade' => 0,
                    'sexo' => $i->sexo_declarado,
                    'categoria' => $i->categoria_declarada,
                    'raca' => $i->raca_declarada,
                    'valor_por_cabeca' => number_format((float) $i->valor_declarado, 2, '.', ''),
                ];
                $grupos[$chave]['quantidade']++;
            }

            return [
                'id' => $e->id,
                'data_referencia' => $e->data_referencia->toDateString(),
                'quantidade' => $e->quantidade,
                'valor_total_declarado' => (string) $e->valor_total_declarado,
                'grupos' => array_values($grupos),
            ];
        })->all();
    }

    private function entradaDaChave(int $fazendaId, string $chave): ?EntradaPatrimonioInicial
    {
        return EntradaPatrimonioInicial::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
    }
}
