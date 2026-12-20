<?php

namespace App\Services;

use App\Models\Animal;
use App\Models\EventoSaude;
use App\Models\Papel;
use App\Services\Campo\EnvioDoCampoService;
use App\Services\Campo\EnvioJaLancadoPeloMesmoPedido;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\HojeDaFazenda;
use App\Support\Rebanho\PresencaNoRebanho;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * O núcleo do Vertical 11 (Evento de Saúde — a ponte, pra Consumo de
 * Insumo), nascido de VERTICAL-EVENTO-SAUDE.md, traduzindo
 * SCHEMA-CONTRATO-EVENTO-SAUDE.md pra código real. A ponte é literal:
 * registrar() chama ConsumoInsumoService::registrar() de verdade — nenhuma
 * lógica de consumo nova aqui. Diferente de Morte (ponte de algoritmo),
 * chamar o Service real é exatamente o comportamento certo: a baixa de
 * estoque de um Evento de Saúde é idêntica à de qualquer outro consumo.
 *
 * Achado do Spike 007 (Ataque CC), revisto na E4-A1.10: o consumo NÃO rodava aninhado numa transação do
 * evento, porque a consulta de "achei o vencedor da corrida" do `ConsumoInsumoService` passava a rodar no
 * snapshot da transação externa (REPEATABLE READ) e podia não enxergar o commit do concorrente. Com a INV-072
 * (DE6) a transação externa nasce travando as linhas dos animais: dois pedidos da mesma chave sobre os mesmos
 * animais se enfileiram nessa trava, e o segundo só faz a primeira leitura comum depois do commit do primeiro.
 * Trava de animais antes de insumo; a prova em MySQL desta ordem é a E4-A1.13.
 *
 * Estendido pelo Vertical 18 (Vacinação Obrigatória, VERTICAL-VACINACAO-
 * OBRIGATORIA.md/SCHEMA-CONTRATO-VACINACAO-OBRIGATORIA.md): registrar()
 * ganha certificado/tipoVacina opcionais, ambos ou nenhum, pra declarar
 * quando a aplicação é também uma vacina fiscalizável por lei — sem
 * vocabulário fechado (a exigência varia por região/estado), sem mudar o
 * comportamento de nenhuma chamada existente.
 *
 * Estendido pelo Vertical 31 (Nutrição, VERTICAL-NUTRICAO.md/SCHEMA-
 * CONTRATO-NUTRICAO.md): registrar() ganha epoca opcional (texto livre,
 * sem par que exija coerência) pra declarar a época do ano de um plano
 * nutricional — ingrediente já vinculado a Insumo real e aplicação a grupo
 * de Animais já resolvidos pelo Vertical 11, única lacuna genuína era o
 * dado sazonal.
 */
class EventoSaudeService
{
    use RegistraEventoDominio;

    public function buscar(int $usuarioId, int $eventoId): ?EventoSaude
    {
        $evento = EventoSaude::find($eventoId);
        if (! $evento) {
            return null;
        }

        if (! app(Acesso::class)->temPapel($usuarioId, $evento->fazenda_id, Papel::QUEM_OPERA)) {
            return null;
        }

        return $evento;
    }

    public function registrar(int $usuarioId, int $fazendaId, array $animalIds, int $insumoId, float $quantidade, string $descricao, string $dataAplicacao, string $chaveIdempotencia, ?string $certificado = null, ?string $tipoVacina = null, ?string $epoca = null, ?string $unidade = null, ?int $envioId = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = EventoSaude::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
            return ['reenvio_detectado' => true, 'evento' => $existente];
        }

        if (empty($animalIds)) {
            throw new DomainException('Um Evento de Saúde precisa de pelo menos um animal.');
        }

        if (trim($descricao) === '') {
            throw new DomainException('Evento de Saúde exige descricao.');
        }

        // SCHEMA-CONTRATO-VACINACAO-OBRIGATORIA.md §2 — guard de aplicação,
        // não constraint de banco: certificado/tipo_vacina são ambos ou
        // nenhum, nunca um sozinho declarando "isto é vacina fiscalizável"
        // pela metade. Mesma disciplina de trim() já usada em chave_idempotencia/
        // descricao — string em branco conta como ausente.
        $certificadoInformado = $certificado !== null && trim($certificado) !== '';
        $tipoVacinaInformado = $tipoVacina !== null && trim($tipoVacina) !== '';
        if ($certificadoInformado !== $tipoVacinaInformado) {
            throw new DomainException('certificado e tipo_vacina devem ser ambos informados ou ambos nulos.');
        }

        $animaisEncontrados = Animal::where('fazenda_id', $fazendaId)->whereIn('id', $animalIds)->count();
        if ($animaisEncontrados !== count(array_unique($animalIds))) {
            throw new DomainException('Um ou mais animais informados não pertencem a esta Fazenda.');
        }

        // INV-072 (DE6): trava as linhas dos animais (em ordem de id, antes do insumo e da trava da fazenda) e confere sob a trava
        // o dia da aplicação. O consumo roda DENTRO desta transação (savepoint): a trava dos animais enfileira dois pedidos
        // da mesma chave sobre os mesmos animais, então o perdedor só lê depois do commit do vencedor (a corrida que a
        // nota da classe descreve, de o perdedor ler o estado de antes, não sobra). A prova em MySQL é a E4-A1.13.
        $dia = PresencaNoRebanho::diaDoFato($dataAplicacao);
        $hoje = $envioId !== null ? HojeDaFazenda::de($fazendaId) : null;

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $animalIds, $insumoId, $quantidade, $descricao, $dataAplicacao, $chaveIdempotencia, $certificado, $tipoVacina, $epoca, $dia, $unidade, $envioId, $hoje) {
                $envio = $envioId !== null ? app(EnvioDoCampoService::class)->travarParaLancar($fazendaId, $envioId, $hoje, $usuarioId, 'evento_saude') : null;
                PresencaNoRebanho::conferir(app(Travas::class)->animais($animalIds), $dia);

                $resultadoConsumo = app(ConsumoInsumoService::class)->registrar(
                    $usuarioId, $fazendaId, $insumoId, $quantidade, $dataAplicacao, $chaveIdempotencia.':consumo', $unidade
                );

                $evento = EventoSaude::create([
                    'fazenda_id' => $fazendaId,
                    'animal_ids' => array_values($animalIds),
                    'descricao' => $descricao,
                    'certificado' => $certificado,
                    'tipo_vacina' => $tipoVacina,
                    'epoca' => $epoca,
                    'consumo_insumo_id' => $resultadoConsumo['consumo']->id,
                    'data_aplicacao' => $dataAplicacao,
                    'chave_idempotencia' => $chaveIdempotencia,
                ]);

                $this->registrarEvento('evento_saude_registrado', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'evento_saude_registrado', 'evento_saude_id' => $evento->id,
                    'consumo_insumo_id' => $resultadoConsumo['consumo']->id, 'animal_ids' => array_values($animalIds),
                    'certificado' => $certificado, 'tipo_vacina' => $tipoVacina, 'epoca' => $epoca,
                ], $usuarioId);

                if ($envio !== null) {
                    app(EnvioDoCampoService::class)->marcarLancado($envio, 'evento_saude', (int) $evento->id, $usuarioId);
                }

                return ['reenvio_detectado' => false, 'evento' => $evento];
            });
        } catch (EnvioJaLancadoPeloMesmoPedido $e) {
            // LA1: o segundo "Lançar" do mesmo pedido, que esperou a trava do envio, responde igual ao primeiro.
            $existente = EventoSaude::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->first();
            if ($existente === null || (int) $existente->id !== $e->fatoId) {
                throw new DomainException($e->getMessage());
            }

            return ['reenvio_detectado' => true, 'evento' => $existente];
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                return ['reenvio_detectado' => true, 'evento' => EventoSaude::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->firstOrFail()];
            }
            throw $e;
        }
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
