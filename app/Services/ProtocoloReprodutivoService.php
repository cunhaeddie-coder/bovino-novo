<?php

namespace App\Services;

use App\Exceptions\PedeConfirmacao;
use App\Models\Animal;
use App\Models\ConfiguracaoFazenda;
use App\Models\Desfazer;
use App\Models\EtapaProtocolo;
use App\Models\Papel;
use App\Models\ProtocoloReprodutivo;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\HojeDaFazenda;
use App\Support\Rebanho\PartosDoRebanho;
use App\Support\Rebanho\PresencaNoRebanho;
use App\Support\Rebanho\SaidaDoRebanho;
use App\Support\RotuloDoAnimal;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * O núcleo do Vertical 13 (Protocolo Reprodutivo — IATF), nascido de
 * VERTICAL-PROTOCOLO-REPRODUTIVO.md, traduzindo
 * SCHEMA-CONTRATO-PROTOCOLO-REPRODUTIVO.md pra código real. Primeira
 * implementação real de INV-014 (protocolo multi-etapa é uma entidade, não
 * eventos soltos). Categoria de risco genuinamente nova: nenhuma
 * consequência financeira/estoque — só máquina de estados sequencial, mais
 * parecida com o recálculo de Lote de MorteService (leitura-e-escrita real
 * sobre um agregado) do que com os INSERTs puros de Nascimento/Folha de
 * Pagamento/Arrendamento.
 */
class ProtocoloReprodutivoService
{
    use RegistraEventoDominio;

    private const ETAPAS_IATF = ['implante', 'prostaglandina', 'retirada_ia'];

    public function buscar(int $usuarioId, int $protocoloId): ?ProtocoloReprodutivo
    {
        $protocolo = ProtocoloReprodutivo::find($protocoloId);
        if (! $protocolo) {
            return null;
        }

        if (! app(Acesso::class)->temPapel($usuarioId, $protocolo->fazenda_id, Papel::QUEM_OPERA)) {
            return null;
        }

        return $protocolo;
    }

    public function iniciar(int $usuarioId, int $fazendaId, array $animalIds, string $dataInicio, string $chaveIdempotencia, bool $confirmaDiasDoParto = false): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = ProtocoloReprodutivo::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
            return ['reenvio_detectado' => true, 'protocolo' => $existente];
        }

        if (empty($animalIds)) {
            throw new DomainException('Um Protocolo Reprodutivo precisa de pelo menos um animal.');
        }

        $animais = Animal::where('fazenda_id', $fazendaId)->whereIn('id', $animalIds)->get();
        if ($animais->count() !== count(array_unique($animalIds))) {
            throw new DomainException('Um ou mais animais informados não pertencem a esta Fazenda.');
        }
        foreach ($animais as $animal) {
            if ($animal->sexo === Animal::SEXO_A_SEXAR) {
                throw new DomainException("Animal #{$animal->id} está sem sexo definido: informe o sexo em Animais antes de usar na Reprodução.");
            }
            if ($animal->sexo !== Animal::SEXO_FEMEA) {
                throw new DomainException("Animal #{$animal->id} não é fêmea.");
            }
        }

        if (! $confirmaDiasDoParto) {
            $this->perguntarDiasDoParto($fazendaId, $animais, $dataInicio);
        }

        try {
            $protocolo = DB::transaction(function () use ($usuarioId, $fazendaId, $animalIds, $dataInicio, $chaveIdempotencia) {
                $protocolo = ProtocoloReprodutivo::create([
                    'fazenda_id' => $fazendaId,
                    'animal_ids' => array_values($animalIds),
                    'data_inicio' => $dataInicio,
                    'status' => 'em_andamento',
                    'chave_idempotencia' => $chaveIdempotencia,
                ]);

                $inicio = Carbon::parse($dataInicio);
                EtapaProtocolo::create([
                    'fazenda_id' => $fazendaId, 'protocolo_reprodutivo_id' => $protocolo->id,
                    'tipo' => 'implante', 'data_prevista' => $inicio, 'data_realizada' => $inicio,
                ]);
                EtapaProtocolo::create([
                    'fazenda_id' => $fazendaId, 'protocolo_reprodutivo_id' => $protocolo->id,
                    'tipo' => 'prostaglandina', 'data_prevista' => $inicio->copy()->addDays(7),
                ]);
                EtapaProtocolo::create([
                    'fazenda_id' => $fazendaId, 'protocolo_reprodutivo_id' => $protocolo->id,
                    'tipo' => 'retirada_ia', 'data_prevista' => $inicio->copy()->addDays(9),
                ]);

                $this->registrarEvento('protocolo_reprodutivo_iniciado', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'protocolo_reprodutivo_iniciado', 'protocolo_id' => $protocolo->id, 'animal_ids' => array_values($animalIds),
                ], $usuarioId);

                return $protocolo;
            });

            return ['reenvio_detectado' => false, 'protocolo' => $protocolo];
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                return ['reenvio_detectado' => true, 'protocolo' => ProtocoloReprodutivo::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->firstOrFail()];
            }
            throw $e;
        }
    }

    /**
     * PA8: o aviso, sem travar, da vaca que seria inseminada (a retirada, 9 dias depois do começo) antes dos dias da fazenda desde o
     * último parto. A frase é a da vaca com menos dias (no empate, a de menor número); `pergunta` leva todas em `animal_ids`.
     *
     * @throws PedeConfirmacao
     */
    private function perguntarDiasDoParto(int $fazendaId, $animais, string $dataInicio): void
    {
        $inseminacao = Carbon::parse($dataInicio)->startOfDay()->addDays(9);
        $dia = $inseminacao->format('Y-m-d');
        $minimo = (int) (ConfiguracaoFazenda::where('fazenda_id', $fazendaId)->first() ?? new ConfiguracaoFazenda)->dias_ate_inseminar;
        $partos = PartosDoRebanho::diasComOrigens($animais->pluck('id')->map(fn ($id) => (int) $id)->all());

        $cedo = [];
        foreach ($animais->sortBy('id') as $animal) {
            $antes = array_filter($partos[$animal->id] ?? [], fn (string $p) => $p <= $dia);
            if ($antes === []) {
                continue;
            }
            $parto = Carbon::createFromFormat('!Y-m-d', max($antes), $inseminacao->getTimezone());
            $dias = (int) round($parto->diffInDays($inseminacao));
            if ($dias < $minimo) {
                $cedo[] = ['animal' => $animal, 'parto' => $parto, 'dias' => $dias];
            }
        }
        if ($cedo === []) {
            return;
        }

        usort($cedo, fn (array $a, array $b) => [$a['dias'], $a['animal']->id] <=> [$b['dias'], $b['animal']->id]);
        ['animal' => $vaca, 'parto' => $parto, 'dias' => $dias] = $cedo[0];
        $serao = $dias === 1 ? 'será 1 dia' : "serão {$dias} dias";
        $rotulo = RotuloDoAnimal::de($vaca->sexo, $vaca->categoria, (int) $vaca->id, true);

        throw new PedeConfirmacao(
            "{$rotulo} pariu em {$parto->format('d/m/Y')}. Na inseminação, em {$inseminacao->format('d/m/Y')}, {$serao}. O costume é esperar {$minimo}. Começar mesmo assim?",
            null,
            PedeConfirmacao::CODIGO_DO_PROTOCOLO,
            ['animal_ids' => array_map(fn (array $c) => (int) $c['animal']->id, $cedo), 'parto' => $parto->format('Y-m-d'), 'inseminacao' => $dia, 'dias' => $dias, 'minimo' => $minimo],
        );
    }

    public function cumprirEtapa(int $usuarioId, int $protocoloId, string $tipoEtapa, string $dataRealizada): array
    {
        $protocolo = ProtocoloReprodutivo::find($protocoloId);
        app(Acesso::class)->garantirOperarRegistro($usuarioId, $protocolo?->fazenda_id);

        if (! in_array($tipoEtapa, self::ETAPAS_IATF, true)) {
            throw new DomainException("tipo_etapa precisa ser 'implante', 'prostaglandina' ou 'retirada_ia' (recebido: {$tipoEtapa}).");
        }

        // INV-008 (DE8): o dia escolhido (a hora que vier é descartada: grava "dia 00:00:00", LC22). O "hoje" é o da fazenda.
        $dia = PresencaNoRebanho::diaDoFato($dataRealizada);
        $hoje = HojeDaFazenda::de($protocolo->fazenda_id);
        $animalIds = array_map('intval', $protocolo->animal_ids ?? []);

        return DB::transaction(function () use ($usuarioId, $protocoloId, $tipoEtapa, $dia, $hoje, $animalIds) {
            // INV-072 (DE6): os animais primeiro, em ordem de id, como a venda e a morte, que depois mexem nas etapas.
            $linhas = app(Travas::class)->animais($animalIds);
            $protocolo = ProtocoloReprodutivo::lockForUpdate()->findOrFail($protocoloId);

            $etapa = EtapaProtocolo::where('protocolo_reprodutivo_id', $protocoloId)
                ->where('tipo', $tipoEtapa)
                ->lockForUpdate()
                ->firstOrFail();

            if ($etapa->data_realizada !== null) {
                return ['reenvio_detectado' => true, 'protocolo' => $protocolo, 'etapa' => $etapa];
            }

            // DE21: o protocolo desfeito não cumpre etapa que falta (sob a trava do protocolo, depois do reenvio da etapa feita).
            if ($jaDesfeito = Desfazer::where('tipo', 'protocolo_reprodutivo')->where('registro_id', $protocoloId)->first()) {
                throw new DomainException('Este protocolo já foi desfeito em '.Carbon::createFromFormat('!Y-m-d', $hoje->diaDe($jaDesfeito->created_at))->format('d/m/Y').'.');
            }

            if ($protocolo->status !== 'em_andamento') {
                throw new DomainException("Protocolo #{$protocoloId} não está em andamento (status atual: {$protocolo->status}).");
            }

            if ($dia > $hoje->data()) {
                throw new DomainException('A data não pode ser depois de hoje.');
            }
            $comeco = $protocolo->data_inicio->format('Y-m-d');
            if ($dia < $comeco) {
                throw new DomainException('A data não pode ser antes do começo do protocolo ('.Carbon::createFromFormat('!Y-m-d', $comeco)->format('d/m/Y').').');
            }

            // QL4: a etapa que a saída fechou ainda se marca como feita, com a data até o dia daquela saída.
            if ($etapa->nao_feita_em !== null && $dia > SaidaDoRebanho::diaDaSaida($etapa)) {
                throw new DomainException(ucfirst(SaidaDoRebanho::fraseDaEtapa($etapa, $animalIds, false)).'. A data não pode ser depois disso.');
            }

            // O protocolo de vários animais vale enquanto algum deles estava no rebanho no dia (LC27): só recusa quando nenhum estava.
            $recusa = null;
            foreach ($linhas as $linha) {
                try {
                    PresencaNoRebanho::conferir([$linha], $dia);
                    $recusa = null;
                    break;
                } catch (DomainException $e) {
                    $recusa ??= $e;
                }
            }
            if ($recusa !== null) {
                throw $recusa;
            }

            // O rastro da etapa que estava fechada vai no evento: a linha perde os três campos logo abaixo.
            $fechadaPor = $etapa->nao_feita_em === null ? [] : [
                'nao_feita_em' => SaidaDoRebanho::diaDaSaida($etapa), 'saida_tipo' => $etapa->saida_tipo, 'saida_id' => (int) $etapa->saida_id,
            ];
            // A etapa feita deixa de ser "não feita": o desfazer da saída só reabre as que continuam fechadas.
            $etapa->forceFill(['data_realizada' => $dia.' 00:00:00', 'nao_feita_em' => null, 'saida_tipo' => null, 'saida_id' => null])->save();

            $etapasCumpridas = EtapaProtocolo::where('protocolo_reprodutivo_id', $protocoloId)
                ->whereNotNull('data_realizada')
                ->count();

            // Sem etapa fechada, o protocolo deixa de estar interrompido (numa gravação só: o concluído não muda mais).
            if (! EtapaProtocolo::where('protocolo_reprodutivo_id', $protocoloId)->whereNotNull('nao_feita_em')->exists()) {
                $protocolo->forceFill(['interrompido_em' => null]);
            }
            if ($etapasCumpridas === count(self::ETAPAS_IATF)) {
                $protocolo->status = 'concluido';
            }
            $protocolo->save();

            $this->registrarEvento('etapa_protocolo_cumprida', $protocolo->fazenda_id, "protocolo:{$protocoloId}:etapa:{$tipoEtapa}:evento", [
                'tipo' => 'etapa_protocolo_cumprida', 'protocolo_id' => $protocoloId,
                'tipo_etapa' => $tipoEtapa, 'status_protocolo' => $protocolo->fresh()->status,
            ] + $fechadaPor, $usuarioId);

            return ['reenvio_detectado' => false, 'protocolo' => $protocolo->fresh(), 'etapa' => $etapa->fresh()];
        });
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
