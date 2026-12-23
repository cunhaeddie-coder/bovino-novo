<?php

namespace App\Services;

use App\Models\Animal;
use App\Models\Nascimento;
use App\Models\Papel;
use App\Services\Campo\EnvioDoCampoService;
use App\Services\Campo\EnvioJaLancadoPeloMesmoPedido;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\HojeDaFazenda;
use App\Support\PiqueteNaFrase;
use App\Support\Rebanho\Identificacao;
use App\Support\Rebanho\IntervaloEntrePartos;
use App\Support\Rebanho\MaeDoParto;
use App\Support\Rebanho\PresencaNoRebanho;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * O nascimento (RB1, desenho 5, DE4, DE6, E4-A2.06): um a um (com a mãe, os gêmeos, o nascido morto) e vários de uma vez
 * (sem a mãe, com a raça e o piquete). Uma operação só (INV-010), numa transação: os bezerros, a linha em `nascimentos` e o
 * evento `nascimento_registrado`.
 *
 *  - O bezerro nasce `bezerro`, macho ou fêmea, com custo zero, no piquete da mãe (ou o escolhido) e com a raça dela (ou a que
 *    se disser), com a `data_entrada` no dia do parto.
 *  - A mãe (LC2.10): só fêmea, da fazenda, no rebanho no dia (INV-072). Travada pela `Travas::animais` antes de qualquer gravação.
 *  - O nascido morto (LC2.8) não cria animal: conta em `nascimentos.mortos` e fica no histórico da mãe. Sem a mãe é recusado.
 *  - O dia vem escolhido (DE8) e não passa do hoje da fazenda (DAr13, lido antes da transação).
 * O desfazer mora em `Desfazer\DesfazerNascimentoService`.
 */
class NascimentoService
{
    use RegistraEventoDominio;

    public function buscar(int $usuarioId, int $nascimentoId): ?Nascimento
    {
        $nascimento = Nascimento::find($nascimentoId);
        if (! $nascimento) {
            return null;
        }

        if (! app(Acesso::class)->temPapel($usuarioId, $nascimento->fazenda_id, Papel::QUEM_OPERA)) {
            return null;
        }

        return $nascimento;
    }

    /**
     * Um a um: cada filhote é `['mae_id' => ?int, 'sexo' => 'macho'|'femea', 'raca' => ?string, 'peso_nascimento' => ?float,
     * 'nome' => ?string, 'identificacao' => ?string, 'nasceu_morto' => ?bool]`. Gêmeos são dois filhotes da mesma mãe.
     *
     * @return array{reenvio_detectado: bool, nascimento: Nascimento}
     */
    public function registrar(int $usuarioId, int $fazendaId, array $filhotes, string $dataNascimento, string $chaveIdempotencia, ?string $confirmaIntervaloCom = null, bool $prematuro = false, ?int $envioId = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        $this->garantirChave($chaveIdempotencia);

        if ($existente = $this->pelaChave($fazendaId, $chaveIdempotencia)) {
            return ['reenvio_detectado' => true, 'nascimento' => $existente];
        }

        if (empty($filhotes)) {
            throw new DomainException('Um Nascimento precisa de pelo menos um animal.');
        }

        $dia = $this->diaConferido($fazendaId, $dataNascimento);

        $vivos = [];
        $mortos = 0;
        $maes = [];
        foreach (array_values($filhotes) as $filhote) {
            $maes[] = isset($filhote['mae_id']) && $filhote['mae_id'] !== '' ? (int) $filhote['mae_id'] : null;
            if (! empty($filhote['nasceu_morto'])) {
                $mortos++;

                continue;
            }
            $sexo = $filhote['sexo'] ?? null;
            if (! in_array($sexo, [Animal::SEXO_MACHO, Animal::SEXO_FEMEA], true)) {
                throw new DomainException('Escolha o sexo.');
            }
            $vivos[] = [
                'sexo' => $sexo,
                'raca' => $this->textoOuNulo($filhote['raca'] ?? null),
                'peso_nascimento' => $filhote['peso_nascimento'] ?? null,
                'nome' => $this->nomeOuNulo($filhote['nome'] ?? null),
                'identificacao' => Identificacao::normalizar($filhote['identificacao'] ?? null),
            ];
        }

        $maeIds = array_values(array_unique($maes, SORT_REGULAR));
        if (count($maeIds) > 1) {
            throw new DomainException('Os filhotes do mesmo parto são da mesma mãe.');
        }
        $maeId = $maeIds[0] ?? null;
        if ($mortos > 0 && $maeId === null) {
            throw new DomainException('O bezerro que nasceu morto fica no histórico da mãe: escolha a mãe.');
        }

        return $this->gravar($usuarioId, $fazendaId, $dia, $chaveIdempotencia, 'um_a_um', $vivos, $mortos, $maeId, null, $confirmaIntervaloCom, $prematuro, $envioId);
    }

    /**
     * Vários de uma vez, sem a mãe: `$machos` e `$femeas` bezerros, com a raça e o piquete escolhidos.
     *
     * @return array{reenvio_detectado: bool, nascimento: Nascimento}
     */
    public function registrarVarios(int $usuarioId, int $fazendaId, string $dataNascimento, int $machos, int $femeas, ?string $raca, ?int $piqueteId, string $chaveIdempotencia): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        $this->garantirChave($chaveIdempotencia);

        if ($existente = $this->pelaChave($fazendaId, $chaveIdempotencia)) {
            return ['reenvio_detectado' => true, 'nascimento' => $existente];
        }

        if ($machos < 0 || $femeas < 0 || $machos + $femeas === 0) {
            throw new DomainException('Informe pelo menos um bezerro.');
        }

        $dia = $this->diaConferido($fazendaId, $dataNascimento);
        $raca = $this->textoOuNulo($raca);

        $vivos = [];
        for ($i = 0; $i < $machos; $i++) {
            $vivos[] = ['sexo' => Animal::SEXO_MACHO, 'raca' => $raca, 'peso_nascimento' => null, 'nome' => null, 'identificacao' => null];
        }
        for ($i = 0; $i < $femeas; $i++) {
            $vivos[] = ['sexo' => Animal::SEXO_FEMEA, 'raca' => $raca, 'peso_nascimento' => null, 'nome' => null, 'identificacao' => null];
        }

        return $this->gravar($usuarioId, $fazendaId, $dia, $chaveIdempotencia, 'varios', $vivos, 0, null, $piqueteId);
    }

    /**
     * @param  list<array<string, mixed>>  $vivos
     * @return array{reenvio_detectado: bool, nascimento: Nascimento}
     */
    private function gravar(int $usuarioId, int $fazendaId, string $dia, string $chave, string $modo, array $vivos, int $mortos, ?int $maeId, ?int $piqueteEscolhido, ?string $confirmaIntervaloCom = null, bool $prematuro = false, ?int $envioId = null): array
    {
        $hoje = $envioId !== null ? HojeDaFazenda::de($fazendaId) : null;

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $dia, $chave, $modo, $vivos, $mortos, $maeId, $piqueteEscolhido, $confirmaIntervaloCom, $prematuro, $envioId, $hoje) {
                $envio = $envioId !== null ? app(EnvioDoCampoService::class)->travarParaLancar($fazendaId, $envioId, $hoje, $usuarioId, 'nascimento') : null;
                // A mãe, travada pela chave e conferida em PHP (a ordem das travas: animais, piquetes, a fazenda no evento).
                $mae = null;
                $intervaloConfirmado = null;
                if ($maeId !== null) {
                    $linhas = app(Travas::class)->animais([$maeId]);
                    $mae = $linhas->first();
                    if ($mae === null || (int) $mae->fazenda_id !== $fazendaId) {
                        throw new DomainException('Uma ou mais mães informadas não pertencem a esta Fazenda.');
                    }
                    MaeDoParto::conferir($mae, $dia);
                    PresencaNoRebanho::conferir($linhas, $dia);
                    $intervaloConfirmado = IntervaloEntrePartos::conferir($fazendaId, $mae, $dia, true, $confirmaIntervaloCom);
                }

                $piqueteId = $mae?->piquete_id;
                if ($piqueteEscolhido !== null) {
                    $piquete = app(Travas::class)->piquetes([$piqueteEscolhido])->get($piqueteEscolhido);
                    if ($piquete === null || (int) $piquete->fazenda_id !== $fazendaId) {
                        throw new DomainException('Piquete não encontrado.');
                    }
                    if ($piquete->arquivado_em !== null) {
                        throw new DomainException('O '.PiqueteNaFrase::de($piquete->nome).' está arquivado: reative antes de registrar o nascimento.');
                    }
                    $piqueteId = $piquete->id;
                }

                $this->conferirIdentificacoes($fazendaId, $vivos);

                $animalIds = [];
                foreach ($vivos as $vivo) {
                    $animal = Animal::create([
                        'fazenda_id' => $fazendaId,
                        'lote_id' => null,
                        'custo_aquisicao' => 0,
                        'status' => 'ativo',
                        'tipo_origem' => 'nascido_na_fazenda',
                        'categoria' => 'bezerro',
                        'sexo' => $vivo['sexo'],
                        'raca' => $vivo['raca'] ?? $mae?->raca,
                        'mae_id' => $maeId,
                        'piquete_id' => $piqueteId,
                        'peso_nascimento' => $vivo['peso_nascimento'],
                        'nome' => $vivo['nome'],
                        'identificacao' => $vivo['identificacao'],
                        'data_entrada' => $dia,
                    ]);
                    $animalIds[] = $animal->id;
                }

                $nascimento = Nascimento::create([
                    'fazenda_id' => $fazendaId,
                    'mae_id' => $maeId,
                    'animal_ids' => $animalIds,
                    'mortos' => $mortos,
                    'modo' => $modo,
                    'prematuro' => $prematuro,
                    'data_nascimento' => $dia,
                    'chave_idempotencia' => $chave,
                ]);

                $this->registrarEvento('nascimento_registrado', $fazendaId, $chave, [
                    'tipo' => 'nascimento_registrado', 'nascimento_id' => $nascimento->id, 'animal_ids' => $animalIds,
                    'mae_id' => $maeId, 'mortos' => $mortos, 'modo' => $modo, 'data' => $dia,
                    'prematuro' => $prematuro, 'intervalo_confirmado' => $intervaloConfirmado,
                ], $usuarioId);

                if ($envio !== null) {
                    app(EnvioDoCampoService::class)->marcarLancado($envio, 'nascimento', (int) $nascimento->id, $usuarioId);
                }

                return ['reenvio_detectado' => false, 'nascimento' => $nascimento];
            });
        } catch (EnvioJaLancadoPeloMesmoPedido $e) {
            // LA1: o segundo "Lançar" do mesmo pedido, que esperou a trava do envio, responde igual ao primeiro.
            $existente = $this->pelaChave($fazendaId, $chave);
            if ($existente === null || (int) $existente->id !== $e->fatoId) {
                throw new DomainException($e->getMessage());
            }

            return ['reenvio_detectado' => true, 'nascimento' => $existente];
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->pelaChave($fazendaId, $chave))) {
                return ['reenvio_detectado' => true, 'nascimento' => $existente];
            }
            if ($e->getCode() === '23000') {
                // O UNIQUE do brinco pegou o que a conferência não viu (a correção do brinco chegou junto): a mesma frase.
                foreach ($vivos as $vivo) {
                    if (($vivo['identificacao'] ?? null) !== null) {
                        Identificacao::conferirLivre($fazendaId, $vivo['identificacao']);
                    }
                }
            }
            throw $e;
        }
    }

    /** A identificação não se repete entre os ativos nem entre os filhotes do mesmo parto. @param list<array<string, mixed>> $vivos */
    private function conferirIdentificacoes(int $fazendaId, array $vivos): void
    {
        $vistas = [];
        foreach ($vivos as $vivo) {
            $identificacao = $vivo['identificacao'] ?? null;
            if ($identificacao === null) {
                continue;
            }
            $chave = mb_strtolower($identificacao);
            if (isset($vistas[$chave])) {
                throw new DomainException("A identificação {$identificacao} está em mais de um bezerro.");
            }
            $vistas[$chave] = true;
            Identificacao::conferirLivre($fazendaId, $identificacao);
        }
    }

    /** O dia do parto: um dia escolhido que não passa do hoje da fazenda (DE8, DAr13). O "hoje" nasce antes da transação. */
    private function diaConferido(int $fazendaId, string $dataNascimento): string
    {
        $hoje = HojeDaFazenda::de($fazendaId);
        $dia = PresencaNoRebanho::diaDoFato($dataNascimento);
        if ($dia > $hoje->data()) {
            throw new DomainException('A data não pode ser depois de hoje.');
        }

        return $dia;
    }

    private function pelaChave(int $fazendaId, string $chave): ?Nascimento
    {
        return Nascimento::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
    }

    private function garantirChave(string $chave): void
    {
        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }
    }

    private function textoOuNulo(mixed $valor): ?string
    {
        $texto = $valor === null ? '' : trim((string) $valor);

        return $texto === '' ? null : $texto;
    }

    private function nomeOuNulo(mixed $valor): ?string
    {
        $nome = $this->textoOuNulo($valor);
        if ($nome !== null && (mb_strlen($nome) < 2 || mb_strlen($nome) > 40)) {
            throw new DomainException('O nome tem de 2 a 40 letras.');
        }

        return $nome;
    }
}
