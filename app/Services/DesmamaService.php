<?php

namespace App\Services;

use App\Exceptions\PedeConfirmacao;
use App\Models\Animal;
use App\Models\AnimalCadastroHistorico;
use App\Models\ConfiguracaoFazenda;
use App\Models\Desmama;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\Rebanho\PendenciasDoRebanho;
use App\Support\HojeDaFazenda;
use App\Support\Rebanho\IdadeDoAnimal;
use App\Support\Rebanho\PresencaNoRebanho;
use App\Support\Rebanho\ValorDeDesmama;
use App\Support\RotuloDoAnimal;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * A desmama (RB2, INV-017, INV-021, E4-A2.06): o bezerro vira garrote (macho) ou novilha (fêmea), categoria `jovem`. O nascido na
 * fazenda ganha o valor de desmama das Configurações (o da raça, ou "Outras raças": `ValorDeDesmama`, VD3) no custo, marcado
 * "estimado" (`custo_e_estimativa`); sem o valor do sexo, o
 * custo fica zero e o animal entra nas pendências (`PendenciasDoRebanho`). O comprado guarda o custo da compra.
 *
 * Numa transação, com os animais travados pela `Travas::animais` (em ordem de id) e conferidos sob a trava (da fazenda, no rebanho no
 * dia, `bezerro`, com sexo): a linha em `desmamas` (com o antes e o depois de cada animal, para o desfazer), os animais e o evento
 * `desmama_registrada`. O valor das Configurações é lido com trava compartilhada, depois dos animais. O desfazer mora em
 * `Desfazer\DesfazerDesmamaService`.
 *
 * DI1 a DI4: com algum bezerro abaixo do começo da faixa das Configurações (a idade no dia da desmama; sem idade, não conta), nada
 * grava sem `$confirmaCedo` (`PedeConfirmacao`, `desmama_pede_confirmacao`). O `motivo` (até 200 letras) vai na linha.
 */
class DesmamaService
{
    use RegistraEventoDominio;

    /** @return array{reenvio_detectado: bool, desmama: Desmama} */
    public function registrar(int $usuarioId, int $fazendaId, array $animalIds, string $dia, string $chave, ?string $motivo = null, bool $confirmaCedo = false): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        $this->garantirChave($chave);

        if ($existente = $this->pelaChave($fazendaId, $chave)) {
            return ['reenvio_detectado' => true, 'desmama' => $existente];
        }

        $ids = $this->idsUnicos($animalIds);
        if ($ids === []) {
            throw new DomainException('Escolha os bezerros que desmamam.');
        }

        $motivo = trim((string) $motivo) ?: null;
        if (mb_strlen((string) $motivo) > 200) {
            throw new DomainException('O motivo pode ter no máximo 200 letras.');
        }

        $hoje = HojeDaFazenda::de($fazendaId);
        $dia = PresencaNoRebanho::diaDoFato($dia);
        if ($dia > $hoje->data()) {
            throw new DomainException('A data não pode ser depois de hoje.');
        }

        try {
            $desmama = DB::transaction(function () use ($usuarioId, $fazendaId, $ids, $dia, $chave, $motivo, $confirmaCedo) {
                $linhas = app(Travas::class)->animais($ids)->keyBy('id');
                foreach ($ids as $id) {
                    $linha = $linhas->get($id);
                    if ($linha === null || (int) $linha->fazenda_id !== $fazendaId) {
                        throw new DomainException('Um ou mais animais pedidos não pertencem a esta Fazenda — nenhum efeito foi aplicado.');
                    }
                }
                PresencaNoRebanho::conferir($linhas->values(), $dia);
                foreach ($ids as $id) {
                    $linha = $linhas->get($id);
                    $rotulo = RotuloDoAnimal::de($linha->sexo, $linha->categoria, $id, true);
                    if ($linha->status !== 'ativo') {
                        throw new DomainException("{$rotulo} não está no rebanho.");
                    }
                    if ($linha->categoria !== 'bezerro') {
                        throw new DomainException($rotulo.' não é '.($linha->sexo === Animal::SEXO_FEMEA ? 'bezerra' : 'bezerro').': só se desmama bezerro ou bezerra.');
                    }
                    if ($linha->sexo === Animal::SEXO_A_SEXAR) {
                        throw new DomainException("Informe o sexo do nº {$id} em Animais antes.");
                    }
                }

                if (! $confirmaCedo) {
                    $this->perguntarSeCedo($fazendaId, $ids, $dia);
                }

                $tabela = ValorDeDesmama::da($fazendaId, travar: true);
                $valores = [];
                foreach ($ids as $id) {
                    $linha = $linhas->get($id);
                    $antes = ['categoria' => $linha->categoria, 'custo' => (float) $linha->custo_aquisicao, 'estimado' => (bool) $linha->custo_e_estimativa];
                    $depois = ['categoria' => 'jovem', 'custo' => $antes['custo'], 'estimado' => $antes['estimado']];
                    if ($linha->tipo_origem === 'nascido_na_fazenda') {
                        $valor = $tabela->de($linha->sexo, $linha->raca);
                        if ($valor !== null) {
                            $depois['custo'] = $valor;
                            $depois['estimado'] = true;
                        }
                    }
                    Animal::where('id', $id)->firstOrFail()->update([
                        'categoria' => 'jovem', 'custo_aquisicao' => $depois['custo'], 'custo_e_estimativa' => $depois['estimado'],
                    ]);
                    $valores[] = ['animal_id' => $id, 'antes' => $antes, 'depois' => $depois];
                }

                $desmama = Desmama::create([
                    'fazenda_id' => $fazendaId, 'dia' => $dia, 'animal_ids' => $ids, 'valores' => $valores,
                    'usuario_id' => $usuarioId, 'chave_idempotencia' => $chave, 'motivo' => $motivo,
                ]);

                $this->registrarEvento('desmama_registrada', $fazendaId, $chave, [
                    'tipo' => 'desmama_registrada', 'desmama_id' => $desmama->id, 'animal_ids' => $ids, 'dia' => $dia,
                    'sem_valor' => collect($valores)->filter(fn ($v) => $v['depois']['custo'] == 0)->pluck('animal_id')->values()->all(),
                ], $usuarioId);

                return $desmama;
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->pelaChave($fazendaId, $chave))) {
                return ['reenvio_detectado' => true, 'desmama' => $existente];
            }
            throw $e;
        }

        return ['reenvio_detectado' => false, 'desmama' => $desmama];
    }

    /**
     * "Usar o valor das Configurações" na pendência (LC2.13): o custo do sexo vai para os animais pendentes, marcado "estimado".
     * Grava uma linha em `animal_cadastro_historico` (`acao: valor_de_desmama`) e o evento `valor_de_desmama_aplicado`. Não tem
     * desfazer próprio: o da desmama devolve o custo de antes dela.
     *
     * @return array{reenvio_detectado: bool, historico: AnimalCadastroHistorico}
     */
    public function usarValorDasConfiguracoes(int $usuarioId, int $fazendaId, array $animalIds, string $chave): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        $this->garantirChave($chave);

        if ($existente = $this->historicoDaChave($fazendaId, $chave)) {
            return ['reenvio_detectado' => true, 'historico' => $existente];
        }

        $ids = $this->idsUnicos($animalIds);
        if ($ids === []) {
            throw new DomainException('Escolha os animais.');
        }

        try {
            $historico = DB::transaction(function () use ($usuarioId, $fazendaId, $ids, $chave) {
                $linhas = app(Travas::class)->animais($ids)->keyBy('id');
                foreach ($ids as $id) {
                    $linha = $linhas->get($id);
                    if ($linha === null || (int) $linha->fazenda_id !== $fazendaId || $linha->status !== 'ativo') {
                        throw new DomainException('Um ou mais animais pedidos não estão no rebanho desta Fazenda — nenhum efeito foi aplicado.');
                    }
                    if (! PendenciasDoRebanho::linhaPendente($linha)) {
                        throw new DomainException(RotuloDoAnimal::de($linha->sexo, $linha->categoria, $id, true).' não está com o valor pendente.');
                    }
                }

                $tabela = ValorDeDesmama::da($fazendaId, travar: true);
                $alteracoes = [];
                foreach ($ids as $id) {
                    $linha = $linhas->get($id);
                    $valor = $tabela->de($linha->sexo, $linha->raca);
                    if ($valor === null) {
                        throw new DomainException('O valor de desmama '.($linha->sexo === Animal::SEXO_FEMEA ? 'da fêmea' : 'do macho').' não está nas Configurações. Informe o valor lá antes.');
                    }
                    Animal::where('id', $id)->firstOrFail()->update(['custo_aquisicao' => $valor, 'custo_e_estimativa' => true]);
                    $alteracoes[] = [
                        'animal_id' => $id, 'acao' => 'valor_de_desmama',
                        'antes' => ['custo_aquisicao' => 0.0, 'custo_e_estimativa' => false],
                        'depois' => ['custo_aquisicao' => $valor, 'custo_e_estimativa' => true],
                    ];
                }

                $historico = AnimalCadastroHistorico::create([
                    'fazenda_id' => $fazendaId, 'usuario_id' => $usuarioId, 'alteracoes' => $alteracoes, 'chave_idempotencia' => $chave,
                ]);
                $this->registrarEvento('valor_de_desmama_aplicado', $fazendaId, $chave, [
                    'tipo' => 'valor_de_desmama_aplicado', 'animal_ids' => $ids, 'alteracoes' => $alteracoes,
                ], $usuarioId);

                return $historico;
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->historicoDaChave($fazendaId, $chave))) {
                return ['reenvio_detectado' => true, 'historico' => $existente];
            }
            throw $e;
        }

        return ['reenvio_detectado' => false, 'historico' => $historico];
    }

    /** A pergunta do DI3: os bezerros com menos que o começo da faixa no dia da desmama. Sem idade, sem aviso (DI2). */
    private function perguntarSeCedo(int $fazendaId, array $ids, string $dia): void
    {
        $config = ConfiguracaoFazenda::where('fazenda_id', $fazendaId)->sharedLock()->first() ?? new ConfiguracaoFazenda;
        $de = $config->desmama_de_meses;

        $novos = [];
        foreach (IdadeDoAnimal::de($ids, $dia) as $id => $idade) {
            if ($idade !== null && $idade['meses'] < $de) {
                $novos[] = ['animal_id' => $id, 'meses' => $idade['meses'], 'estimada' => $idade['estimada']];
            }
        }
        if ($novos === []) {
            return;
        }

        $quantos = count($novos) === 1 ? '1 bezerro tem' : count($novos).' bezerros têm';
        $faixa = $de === 1 ? '1 mês' : "{$de} meses";

        throw new PedeConfirmacao("{$quantos} menos de {$faixa}. Desmamar mesmo assim?", null, PedeConfirmacao::CODIGO_DA_DESMAMA, [
            'animais' => $novos, 'desmama_de_meses' => $de, 'desmama_ate_meses' => $config->desmama_ate_meses,
        ]);
    }

    /** @return list<int> */
    private function idsUnicos(array $animalIds): array
    {
        return array_values(array_unique(array_map('intval', $animalIds)));
    }

    private function pelaChave(int $fazendaId, string $chave): ?Desmama
    {
        return Desmama::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
    }

    private function historicoDaChave(int $fazendaId, string $chave): ?AnimalCadastroHistorico
    {
        return AnimalCadastroHistorico::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
    }

    private function garantirChave(string $chave): void
    {
        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }
    }
}
