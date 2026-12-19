<?php

namespace App\Services;

use App\Models\Desfazer;
use App\Models\EventoDominio;
use App\Models\Gta;
use App\Models\Papel;
use App\Models\SeparacaoVenda;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\DiaDoNegocio;
use App\Support\HojeDaFazenda;
use App\Support\Rebanho\ReservaDeVenda;
use App\Support\RotuloDoAnimal;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * O núcleo do Vertical 6 (GTA — só a ponte), nascido de VERTICAL-GTA.md,
 * traduzindo SCHEMA-CONTRATO-GTA.md pra código real. A ponte é literal:
 * concluir() chama VendaService::registrar() de verdade — nenhuma lógica de
 * venda nova aqui. Diferente do Marketplace, a GTA é emitida unilateralmente
 * (nenhuma Fazenda compradora a autorizar), então cabe numa única transação,
 * sem confirmação em 2 fases.
 *
 * Etapa 4, pacote 5 (DE18, LSV1 a LSV10): a emissão confere os animais sob a trava (e pode nascer de uma separação aberta, SV1 = A);
 * concluir leva o dia e uma chave do cliente; cancelar leva o motivo; o desfazer da conclusão e o do cancelamento estão em
 * `Services/Desfazer`. Ordem das travas (DA13): a GTA (ou a separação e depois a GTA), depois os animais; a trava da fazenda vem por
 * último, no primeiro evento.
 */
class GtaService
{
    use RegistraEventoDominio;

    public function buscar(int $usuarioId, int $gtaId): ?Gta
    {
        $gta = Gta::find($gtaId);
        if (! $gta) {
            return null;
        }

        if (! app(Acesso::class)->temPapel($usuarioId, $gta->fazenda_id, Papel::QUEM_OPERA)) {
            return null;
        }

        return $gta;
    }

    public function registrar(int $usuarioId, int $fazendaId, array $animalIds, string $destino, int $quantidadeDeclarada, float $valorBruto, string $dataEmissao, string $chaveIdempotencia, ?int $separacaoVendaId = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = Gta::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
            return ['reenvio_detectado' => true, 'gta' => $existente];
        }

        if (empty($animalIds)) {
            throw new DomainException('Uma GTA precisa de pelo menos um animal.');
        }

        // SCHEMA-CONTRATO-GTA.md §3 — a checagem de valor/quantidade positiva
        // fica aqui, fora do guard de Model (que só verifica a CORRESPONDÊNCIA
        // entre quantidade_declarada e animal_ids — INV-036).
        if ($valorBruto <= 0) {
            throw new DomainException("GTA exige valor_bruto positivo (recebido: {$valorBruto}).");
        }

        $animalIds = array_values($animalIds);
        $ids = array_map('intval', $animalIds);
        if (count(array_unique($ids)) !== count($ids)) {
            throw new DomainException('A GTA não aceita o mesmo animal duas vezes.');
        }

        // DE8, INV-008: o dia da emissão, nunca depois de hoje da fazenda (a GTA aceitava qualquer texto). O horário nasce antes da transação.
        $hoje = HojeDaFazenda::de($fazendaId);
        $dia = DiaDoNegocio::conferir($dataEmissao, $hoje);

        try {
            $gta = DB::transaction(function () use ($usuarioId, $fazendaId, $ids, $animalIds, $destino, $quantidadeDeclarada, $valorBruto, $dia, $chaveIdempotencia, $separacaoVendaId) {
                // SV1 = A: a GTA que nasce da separação aberta. A separação vem primeiro na ordem das travas (LSV10).
                $separacao = null;
                if ($separacaoVendaId !== null) {
                    $separacao = SeparacaoVenda::where('id', $separacaoVendaId)->where('fazenda_id', $fazendaId)->lockForUpdate()->first();
                    if ($separacao === null || $separacao->status !== 'aberta') {
                        throw new DomainException('A separação já não está aberta: nenhum efeito aplicado.');
                    }
                    if (array_diff($ids, array_map('intval', $separacao->animal_ids)) !== []) {
                        throw new DomainException('A GTA da separação aceita só animais da separação: nenhum efeito aplicado.');
                    }
                }

                // A GTA aceita só animais ativos da própria Fazenda: trava e confere antes de gravar (mesmo padrão do LoteService::criar).
                $validos = app(Travas::class)->animais($ids)
                    ->filter(fn ($a) => (int) $a->fazenda_id === $fazendaId && $a->status === 'ativo');
                if ($validos->count() !== count($ids)) {
                    throw new DomainException('Um ou mais animais não são ativos desta fazenda — a GTA aceita só animais ativos da própria Fazenda; nenhum efeito aplicado.');
                }
                // DE18 (LSV6): o animal separado ou de outra GTA emitida fica de fora; os da separação de origem passam.
                ReservaDeVenda::conferir($validos, $separacao !== null ? ['separacao_venda' => (int) $separacao->id] : []);

                $gta = Gta::create([
                    'fazenda_id' => $fazendaId,
                    'animal_ids' => $animalIds,
                    'destino' => $destino,
                    'quantidade_declarada' => $quantidadeDeclarada,
                    'valor_bruto' => $valorBruto,
                    'status' => 'emitida',
                    'data_emissao' => $dia.' 00:00:00',
                    'chave_idempotencia' => $chaveIdempotencia,
                ]);

                $this->registrarEvento('gta_emitida', $fazendaId, $chaveIdempotencia.':emissao', [
                    'tipo' => 'gta_emitida', 'gta_id' => $gta->id, 'fazenda_id' => $fazendaId, 'quantidade' => count($ids),
                    'separacao_venda_id' => $separacao?->id,
                ], $usuarioId);

                if ($separacao !== null) {
                    $separacao->update(['status' => 'virou_gta', 'gta_id' => $gta->id]);
                    $this->registrarEvento('separacao_venda_virou_gta', $fazendaId, $chaveIdempotencia.':virou-gta', [
                        'tipo' => 'separacao_venda_virou_gta', 'separacao_venda_id' => $separacao->id, 'gta_id' => $gta->id, 'fazenda_id' => $fazendaId,
                    ], $usuarioId);
                }

                return $gta;
            });

            return ['reenvio_detectado' => false, 'gta' => $gta];
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                return ['reenvio_detectado' => true, 'gta' => Gta::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->firstOrFail()];
            }
            throw $e;
        }
    }

    /**
     * Concluir a GTA (DE18, DE8, LSV3 a LSV5): o dia ("Concluída em") é opcional (sem ele, o dia de hoje da fazenda) e a chave do cliente
     * também. Com a chave de uma conclusão que já existe (achada pelo evento, mesmo com a conclusão desfeita depois), responde como
     * reenvio e não grava. A 2ª conclusão, depois do desfazer, grava a venda `{chave}:venda-2` e o evento `{chave}:conclusao-2`.
     */
    public function concluir(int $usuarioId, int $gtaId, ?string $dia = null, ?string $chaveDoPedido = null): array
    {
        $gta = Gta::find($gtaId);
        app(Acesso::class)->garantirOperarRegistro($usuarioId, $gta?->fazenda_id);

        $hoje = HojeDaFazenda::de($gta->fazenda_id);

        if ($chaveDoPedido !== null && $this->conclusaoDoPedido($gta, $chaveDoPedido)) {
            return ['reenvio_detectado' => true, 'gta' => $gta->fresh()];
        }

        return DB::transaction(function () use ($usuarioId, $gtaId, $hoje, $dia, $chaveDoPedido) {
            $gta = Gta::lockForUpdate()->findOrFail($gtaId);

            if ($gta->status === 'concluida') {
                return ['reenvio_detectado' => true, 'gta' => $gta];
            }

            if ($gta->status !== 'emitida') {
                throw new DomainException("Conclusão de GTA exige status=emitida (atual: {$gta->status}).");
            }

            $dia = DiaDoNegocio::conferir($dia ?? $hoje->data(), $hoje, [$gta->data_emissao->toDateString(), 'da emissão da GTA']);

            // DA13: a GTA, depois os animais. O animal que morreu ou sumiu depois da emissão impede a conclusão (SV2 = A).
            $ids = array_map('intval', $gta->animal_ids);
            $linhas = app(Travas::class)->animais($ids);
            foreach ($linhas as $linha) {
                if ($linha->status === 'morto' || $linha->status === 'sumido') {
                    $verbo = $linha->status === 'morto' ? 'morreu' : 'sumiu';
                    $rotulo = RotuloDoAnimal::de($linha->sexo, $linha->categoria, (int) $linha->id);

                    throw new DomainException("Não dá para concluir: {$rotulo} {$verbo} em ".Carbon::parse((string) $linha->data_saida)->format('d/m/Y').'. Cancele esta GTA e emita outra sem '.(str_starts_with($rotulo, 'a ') ? 'ela' : 'ele').'.');
                }
            }

            // A 1ª conclusão grava como sempre (nada gravado muda); a 2ª, depois do desfazer, ganha a numeração (LSV3).
            $numero = Desfazer::where('tipo', 'gta_conclusao')->where('registro_id', $gta->id)->count() + 1;
            $chaveDaVenda = $numero === 1 ? $gta->chave_idempotencia.':venda' : "{$gta->chave_idempotencia}:venda-{$numero}";
            $chaveDoEvento = $numero === 1 ? $gta->chave_idempotencia : "{$gta->chave_idempotencia}:conclusao-{$numero}";

            // A própria checagem interna de VendaService (animais ativos sob a trava e fora de outra reserva) herda a defesa contra
            // concorrência, como o Marketplace. Os animais desta GTA passam pela conferência dos reservados.
            $resultadoVenda = app(VendaService::class)->registrarSemAcesso(
                $usuarioId,
                (int) $gta->fazenda_id,
                $gta->animal_ids,
                (float) $gta->valor_bruto,
                $dia.' '.substr($hoje->agora(), 11),
                $chaveDaVenda,
                null,
                $linhas,
                true,
                ['gta' => (int) $gta->id],
            );

            if ($resultadoVenda['reenvio_detectado']) {
                app(VendaService::class)->garantirVendaDaOperacao(
                    $resultadoVenda['venda'], $gta->animal_ids, (float) $gta->valor_bruto
                );
            }

            $gta->update([
                'venda_id' => $resultadoVenda['venda']->id,
                'status' => 'concluida',
                'data_conclusao' => now(),
            ]);

            $this->registrarEvento('gta_concluida', $gta->fazenda_id, $chaveDoEvento, [
                'tipo' => 'gta_concluida', 'gta_id' => $gta->id, 'venda_id' => $resultadoVenda['venda']->id,
                'chave_do_pedido' => $chaveDoPedido, 'dia' => $dia, 'conclusao' => $numero,
            ], $usuarioId);

            return ['reenvio_detectado' => false, 'gta' => $gta->fresh(), 'venda' => $resultadoVenda['venda']];
        });
    }

    /** Cancelar a GTA emitida, com o motivo (DE14, DE18): os animais voltam a ficar livres. O reenvio responde 200 sem gravar. */
    public function cancelar(int $usuarioId, int $gtaId, string $motivo, string $chaveIdempotencia): array
    {
        $gta = Gta::find($gtaId);
        app(Acesso::class)->garantirOperarRegistro($usuarioId, $gta?->fazenda_id);
        $fazendaId = (int) $gta->fazenda_id;

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }
        $evento = EventoDominio::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia.':evento')->first();
        if ($evento !== null) {
            if ($evento->tipo !== 'gta_cancelada' || (int) ($evento->payload['gta_id'] ?? 0) !== $gtaId) {
                throw new DomainException('A chave de reenvio já pertence a outra operação: nenhum efeito aplicado.');
            }

            return ['reenvio_detectado' => true, 'gta' => $gta->fresh()];
        }

        $motivo = trim($motivo);
        if ($motivo === '') {
            throw new DomainException('Escreva o motivo do cancelamento.');
        }
        if (mb_strlen($motivo) > 120) {
            throw new DomainException('O motivo pode ter no máximo 120 letras.');
        }

        $hoje = HojeDaFazenda::de($fazendaId);

        return DB::transaction(function () use ($usuarioId, $gtaId, $fazendaId, $motivo, $chaveIdempotencia, $hoje) {
            $gta = Gta::lockForUpdate()->findOrFail($gtaId);

            // Dois pedidos com a mesma chave ao mesmo tempo: o que esperou a trava acha o evento do primeiro e é o reenvio (200).
            $evento = EventoDominio::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia.':evento')->first();
            if ($evento !== null && $evento->tipo === 'gta_cancelada' && (int) ($evento->payload['gta_id'] ?? 0) === $gtaId) {
                return ['reenvio_detectado' => true, 'gta' => $gta];
            }

            if ($gta->status !== 'emitida') {
                throw new DomainException(match ($gta->status) {
                    'cancelada' => 'Esta GTA já foi cancelada em '.Carbon::createFromFormat('!Y-m-d', $hoje->diaDe($gta->cancelada_em))->format('d/m/Y').'.',
                    default => 'Não dá para cancelar: esta GTA já foi concluída. Desfaça a conclusão antes.',
                });
            }

            $gta->update(['status' => 'cancelada', 'cancelada_em' => now(), 'motivo_cancelamento' => $motivo]);

            $this->registrarEvento('gta_cancelada', $fazendaId, $chaveIdempotencia, [
                'tipo' => 'gta_cancelada', 'gta_id' => $gta->id, 'fazenda_id' => $fazendaId, 'motivo' => $motivo,
            ], $usuarioId);

            return ['reenvio_detectado' => false, 'gta' => $gta->fresh()];
        });
    }

    /** A conclusão que já nasceu deste pedido (LSV4): o evento guarda a `chave_do_pedido`, mesmo com a conclusão desfeita depois. */
    private function conclusaoDoPedido(Gta $gta, string $chaveDoPedido): bool
    {
        return EventoDominio::where('fazenda_id', $gta->fazenda_id)->where('tipo', 'gta_concluida')->where('payload->gta_id', (int) $gta->id)->get()
            ->contains(fn (EventoDominio $e) => (int) ($e->payload['gta_id'] ?? 0) === (int) $gta->id && ($e->payload['chave_do_pedido'] ?? null) === $chaveDoPedido);
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
