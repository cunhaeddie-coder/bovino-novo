<?php

namespace App\Services;

use App\Models\Animal;
use App\Models\ConfirmacaoPrenhez;
use App\Models\EtapaProtocolo;
use App\Models\MarcacaoCio;
use App\Models\Papel;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\Rebanho\DiasDeGestacao;
use App\Support\Rebanho\PresencaNoRebanho;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * O núcleo do Vertical 17 (Marcação de Cio + Confirmação de Prenhez —
 * metade Confirmação de Prenhez). Mesma forma exata de MarcacaoCioService —
 * fato separado, decisão do produtor (VERTICAL-MARCACAO-CIO-PRENHEZ.md §2).
 * INSERT puro; a vaca é travada para a INV-072 (DE6).
 */
class ConfirmacaoPrenhezService
{
    use RegistraEventoDominio;

    private const TIPOS_DE_EXAME = ['toque', 'ultrassom', 'sangue', 'leite'];

    public function buscar(int $usuarioId, int $confirmacaoId): ?ConfirmacaoPrenhez
    {
        $confirmacao = ConfirmacaoPrenhez::find($confirmacaoId);
        if (! $confirmacao) {
            return null;
        }

        if (! app(Acesso::class)->temPapel($usuarioId, $confirmacao->fazenda_id, Papel::QUEM_OPERA)) {
            return null;
        }

        return $confirmacao;
    }

    public function registrar(int $usuarioId, int $fazendaId, int $vacaId, string $resultado, string $tipoExame, string $dataConfirmacao, string $chaveIdempotencia): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = ConfirmacaoPrenhez::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
            return ['reenvio_detectado' => true, 'confirmacao' => $existente];
        }

        $vaca = Animal::where('fazenda_id', $fazendaId)->where('id', $vacaId)->first();
        if (! $vaca) {
            throw new DomainException("Vaca #{$vacaId} não encontrada ou não pertence a esta Fazenda.");
        }
        if ($vaca->sexo === Animal::SEXO_A_SEXAR) {
            throw new DomainException("Vaca #{$vacaId} está sem sexo definido: informe o sexo em Animais antes de usar na Reprodução.");
        }
        if ($vaca->sexo !== Animal::SEXO_FEMEA) {
            throw new DomainException("Vaca #{$vacaId} não é fêmea.");
        }

        if (! in_array($resultado, ['positivo', 'negativo'], true)) {
            throw new DomainException("resultado precisa ser 'positivo' ou 'negativo' (recebido: {$resultado}).");
        }

        if (! in_array($tipoExame, self::TIPOS_DE_EXAME, true)) {
            throw new DomainException('Escolha o tipo de exame: toque, ultrassom, exame de sangue ou exame de leite.');
        }

        $dia = PresencaNoRebanho::diaDoFato($dataConfirmacao);

        try {
            $confirmacao = DB::transaction(function () use ($usuarioId, $fazendaId, $vacaId, $resultado, $tipoExame, $dataConfirmacao, $chaveIdempotencia, $dia) {
                // INV-072 (DE6): a vaca travada e conferida pelo dia do exame (e não por "ativo hoje").
                $linhas = app(Travas::class)->animais([$vacaId]);
                PresencaNoRebanho::conferir($linhas, $dia);

                // SCHEMA-CONTRATO-MARCACAO-CIO-PRENHEZ.md §3 — só existe data de
                // parto estimada quando o resultado é positivo; a duração da
                // gestação é a da raça da vaca (PA9, `DiasDeGestacao`).
                // P10 (a): conta da cobertura (o último cio ou a última inseminação até a data do exame).
                // Lida sob a trava da vaca: um cio lançado ao mesmo tempo entra ou sai por inteiro.
                $base = $resultado === 'positivo' ? $this->baseDoParto($fazendaId, $vacaId, $dataConfirmacao) : null;
                $dataPartoEstimada = $base ? Carbon::parse($base['data'])->addDays(DiasDeGestacao::daRaca($linhas->first()->raca))->toDateString() : null;
                $baseParto = $base['tipo'] ?? null;
                $dataBaseParto = $base['data'] ?? null;

                $confirmacao = ConfirmacaoPrenhez::create([
                    'fazenda_id' => $fazendaId,
                    'vaca_id' => $vacaId,
                    'resultado' => $resultado,
                    'tipo_exame' => $tipoExame,
                    'data_confirmacao' => $dataConfirmacao,
                    'data_parto_estimada' => $dataPartoEstimada,
                    'base_parto' => $baseParto,
                    'data_base_parto' => $dataBaseParto,
                    'chave_idempotencia' => $chaveIdempotencia,
                ]);

                $this->registrarEvento('confirmacao_prenhez_registrada', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'confirmacao_prenhez_registrada', 'confirmacao_id' => $confirmacao->id,
                    'vaca_id' => $vacaId, 'resultado' => $resultado, 'data_parto_estimada' => $dataPartoEstimada,
                    'base_parto' => $baseParto, 'data_base_parto' => $dataBaseParto,
                ], $usuarioId);

                return $confirmacao;
            });

            return ['reenvio_detectado' => false, 'confirmacao' => $confirmacao];
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                return ['reenvio_detectado' => true, 'confirmacao' => ConfirmacaoPrenhez::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->firstOrFail()];
            }
            throw $e;
        }
    }

    /** @return array{tipo: string, data: string}|null o cio no mesmo dia do exame conta ("até a data do exame"). */
    private function baseDoParto(int $fazendaId, int $vacaId, string $dataConfirmacao): ?array
    {
        $limite = Carbon::parse($dataConfirmacao)->toDateString();

        // DE21: o cio e o protocolo desfeitos não são base do parto previsto.
        $cio = MarcacaoCio::where('fazenda_id', $fazendaId)->where('vaca_id', $vacaId)
            ->whereDate('data_marcacao', '<=', $limite)
            ->whereNotExists(fn ($d) => $d->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', 'marcacoes_cio.id')->where('desfazeres.tipo', 'marcacao_cio'))
            ->max('data_marcacao');
        $base = $cio ? ['tipo' => 'cio', 'data' => Carbon::parse($cio)->toDateString()] : null;

        $etapas = EtapaProtocolo::where('fazenda_id', $fazendaId)->where('tipo', 'retirada_ia')
            ->whereNotNull('data_realizada')->whereDate('data_realizada', '<=', $limite)
            ->whereNotExists(fn ($d) => $d->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', 'etapas_protocolo.protocolo_reprodutivo_id')->where('desfazeres.tipo', 'protocolo_reprodutivo'))
            ->with('protocoloReprodutivo')->get();
        foreach ($etapas as $etapa) {
            if (! in_array($vacaId, array_map('intval', $etapa->protocoloReprodutivo->animal_ids ?? []), true)) {
                continue;
            }
            $data = $etapa->data_realizada->toDateString();
            if ($base === null || $data > $base['data']) {
                $base = ['tipo' => 'inseminacao', 'data' => $data];
            }
        }

        return $base;
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
