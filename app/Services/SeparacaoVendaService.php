<?php

namespace App\Services;

use App\Models\EventoDominio;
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
 * O núcleo do Vertical 8 (Separação para Venda — a ponte, 4º e último
 * canal), nascido de VERTICAL-SEPARACAO-VENDA.md, traduzindo
 * SCHEMA-CONTRATO-SEPARACAO-VENDA.md pra código real. A ponte é literal:
 * concluir() chama VendaService::registrar() de verdade — nenhuma lógica de
 * venda nova aqui. Igual GTA, a separação é declarada unilateralmente pela
 * Fazenda de origem (nenhuma Fazenda compradora a autorizar), então cabe
 * numa única transação, sem confirmação em 2 fases.
 *
 * Etapa 4, pacote 5 (DE18, LSV1 a LSV10): separar confere os animais sob a trava (ativos, da fazenda, fora de outra separação e de
 * GTA); concluir leva o dia, quem saiu e o valor final; cancelar leva o motivo. Ordem das travas (DA13): a separação, depois os animais,
 * e a trava da fazenda por último, no primeiro evento.
 */
class SeparacaoVendaService
{
    use RegistraEventoDominio;

    public function buscar(int $usuarioId, int $separacaoId): ?SeparacaoVenda
    {
        $separacao = SeparacaoVenda::find($separacaoId);
        if (! $separacao) {
            return null;
        }

        if (! app(Acesso::class)->temPapel($usuarioId, $separacao->fazenda_id, Papel::QUEM_OPERA)) {
            return null;
        }

        return $separacao;
    }

    public function registrar(int $usuarioId, int $fazendaId, array $animalIds, float $valorTotal, string $dataSeparacao, string $chaveIdempotencia, ?string $comprador = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = SeparacaoVenda::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
            return ['reenvio_detectado' => true, 'separacao' => $existente];
        }

        if (empty($animalIds)) {
            throw new DomainException('Uma separação para venda precisa de pelo menos um animal.');
        }

        if ($valorTotal <= 0) {
            throw new DomainException('O valor combinado tem de ser maior que zero.');
        }

        $ids = array_map('intval', array_values($animalIds));
        if (count(array_unique($ids)) !== count($ids)) {
            throw new DomainException('A separação não aceita o mesmo animal duas vezes.');
        }

        $comprador = $comprador === null || trim($comprador) === '' ? null : trim($comprador);
        if ($comprador !== null && mb_strlen($comprador) > 80) {
            throw new DomainException('O nome de quem compra pode ter no máximo 80 letras.');
        }

        // DE8, INV-008: o dia da separação, nunca depois de hoje da fazenda. O horário nasce antes da transação (DAr13).
        $hoje = HojeDaFazenda::de($fazendaId);
        $dia = DiaDoNegocio::conferir($dataSeparacao, $hoje);

        try {
            $separacao = DB::transaction(function () use ($usuarioId, $fazendaId, $ids, $valorTotal, $dia, $chaveIdempotencia, $comprador) {
                // Os animais, só pela chave e em ordem de id; a fazenda e o status se conferem em PHP, nas linhas travadas.
                $linhas = app(Travas::class)->animais($ids);
                $validos = $linhas->filter(fn ($a) => (int) $a->fazenda_id === $fazendaId && $a->status === 'ativo');
                if ($validos->count() !== count($ids)) {
                    throw new DomainException('Um ou mais animais não são ativos desta fazenda — a separação aceita só animais ativos da própria Fazenda; nenhum efeito aplicado.');
                }
                ReservaDeVenda::conferir($validos);

                $separacao = SeparacaoVenda::create([
                    'fazenda_id' => $fazendaId,
                    'animal_ids' => $ids,
                    'valor_total' => $valorTotal,
                    'status' => 'aberta',
                    'data_separacao' => $dia.' 00:00:00',
                    'comprador' => $comprador,
                    'chave_idempotencia' => $chaveIdempotencia,
                ]);

                $this->registrarEvento('separacao_venda_registrada', $fazendaId, $chaveIdempotencia.':separacao', [
                    'tipo' => 'separacao_venda_registrada', 'separacao_venda_id' => $separacao->id, 'fazenda_id' => $fazendaId,
                    'quantidade' => count($ids), 'valor_total' => number_format($valorTotal, 2, '.', ''),
                ], $usuarioId);

                return $separacao;
            });

            return ['reenvio_detectado' => false, 'separacao' => $separacao];
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                return ['reenvio_detectado' => true, 'separacao' => SeparacaoVenda::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->firstOrFail()];
            }
            throw $e;
        }
    }

    /**
     * Concluir a separação (DE18, DE8, LSV3 a LSV6): o dia ("Saíram em"), quem saiu (parte dos separados) e o valor final. Sem eles
     * (o site de hoje e os testes antigos), vale o de antes: o dia de hoje da fazenda, todos os separados e o valor combinado.
     * A chave do cliente (LSV4) faz o reenvio responder 200 sem gravar, mesmo se a conclusão foi desfeita depois.
     *
     * @param  ?array<int, int>  $queSairam
     */
    public function concluir(int $usuarioId, int $separacaoId, ?string $dia = null, ?array $queSairam = null, ?float $valorFinal = null, ?string $chaveDoPedido = null): array
    {
        $separacao = SeparacaoVenda::find($separacaoId);
        app(Acesso::class)->garantirOperarRegistro($usuarioId, $separacao?->fazenda_id);

        $hoje = HojeDaFazenda::de($separacao->fazenda_id);

        if ($chaveDoPedido !== null && $this->conclusaoDoPedido($separacao, $chaveDoPedido)) {
            return ['reenvio_detectado' => true, 'separacao' => $separacao->fresh()];
        }

        return DB::transaction(function () use ($usuarioId, $separacaoId, $hoje, $dia, $queSairam, $valorFinal, $chaveDoPedido) {
            $separacao = SeparacaoVenda::lockForUpdate()->findOrFail($separacaoId);

            if ($separacao->status === 'concluida') {
                return ['reenvio_detectado' => true, 'separacao' => $separacao];
            }

            if ($separacao->status !== 'aberta') {
                throw new DomainException("Conclusão de separação exige status=aberta (atual: {$separacao->status}).");
            }

            $dia = DiaDoNegocio::conferir($dia ?? $hoje->data(), $hoje, [$separacao->data_separacao->toDateString(), 'da separação']);

            $separados = array_map('intval', $separacao->animal_ids);
            $saem = $queSairam === null ? $separados : array_values(array_unique(array_map('intval', $queSairam)));
            if ($saem === []) {
                throw new DomainException('Marque ao menos um animal que saiu.');
            }
            if (array_diff($saem, $separados) !== []) {
                throw new DomainException('Um ou mais animais não fazem parte desta separação.');
            }
            sort($saem);

            $final = $valorFinal ?? (float) $separacao->valor_total;
            if ($final <= 0) {
                throw new DomainException('O valor final tem de ser maior que zero.');
            }

            // DA13: a separação, depois os animais (SV2 = A: o que morreu ou sumiu não sai por esta venda).
            $linhas = app(Travas::class)->animais($saem);
            foreach ($linhas as $linha) {
                if ($linha->status === 'morto' || $linha->status === 'sumido') {
                    $verbo = $linha->status === 'morto' ? 'morreu' : 'sumiu';
                    $rotulo = RotuloDoAnimal::de($linha->sexo, $linha->categoria, (int) $linha->id, true);

                    throw new DomainException("{$rotulo} {$verbo} em ".Carbon::parse((string) $linha->data_saida)->format('d/m/Y').' e não pode sair nesta venda. Desmarque na lista de quem saiu.');
                }
            }

            $resultadoVenda = app(VendaService::class)->registrarSemAcesso(
                $usuarioId,
                (int) $separacao->fazenda_id,
                $saem,
                $final,
                $dia.' '.substr($hoje->agora(), 11),
                $separacao->chave_idempotencia.':venda',
                null,
                $linhas,
                true,
                ['separacao_venda' => (int) $separacao->id],
            );

            // AU2: o reenvio da venda só vale se ela é a desta conclusão (os mesmos animais e o mesmo valor).
            if ($resultadoVenda['reenvio_detectado']) {
                app(VendaService::class)->garantirVendaDaOperacao($resultadoVenda['venda'], $saem, $final);
            }

            $separacao->update([
                'venda_id' => $resultadoVenda['venda']->id,
                'status' => 'concluida',
                'data_conclusao' => now(),
                'valor_final' => $final,
            ]);

            $this->registrarEvento('separacao_venda_concluida', $separacao->fazenda_id, $separacao->chave_idempotencia, [
                'tipo' => 'separacao_venda_concluida', 'separacao_venda_id' => $separacao->id, 'venda_id' => $resultadoVenda['venda']->id,
                'chave_do_pedido' => $chaveDoPedido, 'dia' => $dia, 'animal_ids' => $saem, 'ficaram' => array_values(array_diff($separados, $saem)),
            ], $usuarioId);

            return ['reenvio_detectado' => false, 'separacao' => $separacao->fresh(), 'venda' => $resultadoVenda['venda']];
        });
    }

    /**
     * Cancelar a separação aberta, com o motivo (DE14, DE18): os animais voltam a ficar livres. O reenvio (a mesma chave do pedido)
     * responde 200 sem gravar.
     */
    public function cancelar(int $usuarioId, int $separacaoId, string $motivo, string $chaveIdempotencia): array
    {
        $separacao = SeparacaoVenda::find($separacaoId);
        app(Acesso::class)->garantirOperarRegistro($usuarioId, $separacao?->fazenda_id);
        $fazendaId = (int) $separacao->fazenda_id;

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }
        if ($existente = $this->eventoDaChave($fazendaId, $chaveIdempotencia, 'separacao_venda_cancelada', $separacaoId)) {
            return ['reenvio_detectado' => true, 'separacao' => $separacao->fresh()];
        }

        $motivo = trim($motivo);
        if ($motivo === '') {
            throw new DomainException('Escreva o motivo do cancelamento.');
        }
        if (mb_strlen($motivo) > 120) {
            throw new DomainException('O motivo pode ter no máximo 120 letras.');
        }

        $hoje = HojeDaFazenda::de($fazendaId);

        try {
            return DB::transaction(function () use ($usuarioId, $separacaoId, $fazendaId, $motivo, $chaveIdempotencia, $hoje) {
                $separacao = SeparacaoVenda::lockForUpdate()->findOrFail($separacaoId);

                // Dois pedidos com a mesma chave ao mesmo tempo: o que esperou a trava acha o evento do primeiro e é o reenvio.
                if ($this->eventoDaChave($fazendaId, $chaveIdempotencia, 'separacao_venda_cancelada', $separacaoId) !== null) {
                    return ['reenvio_detectado' => true, 'separacao' => $separacao];
                }

                if ($separacao->status !== 'aberta') {
                    throw new DomainException(match ($separacao->status) {
                        'cancelada' => 'Esta separação já foi cancelada em '.Carbon::createFromFormat('!Y-m-d', $hoje->diaDe($separacao->cancelada_em))->format('d/m/Y').'.',
                        'concluida' => 'Não dá para cancelar: esta separação já foi concluída.',
                        default => 'Não dá para cancelar: esta separação já virou GTA.',
                    });
                }

                $separacao->update(['status' => 'cancelada', 'cancelada_em' => now(), 'motivo_cancelamento' => $motivo]);

                $this->registrarEvento('separacao_venda_cancelada', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'separacao_venda_cancelada', 'separacao_venda_id' => $separacao->id, 'fazenda_id' => $fazendaId, 'motivo' => $motivo,
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'separacao' => $separacao->fresh()];
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e) && $this->eventoDaChave($fazendaId, $chaveIdempotencia, 'separacao_venda_cancelada', $separacaoId)) {
                return ['reenvio_detectado' => true, 'separacao' => SeparacaoVenda::findOrFail($separacaoId)];
            }
            throw $e;
        }
    }

    /** A conclusão que já nasceu deste pedido (LSV4): o evento guarda a `chave_do_pedido`, mesmo com a conclusão desfeita depois. */
    private function conclusaoDoPedido(SeparacaoVenda $separacao, string $chaveDoPedido): bool
    {
        return EventoDominio::where('fazenda_id', $separacao->fazenda_id)->where('tipo', 'separacao_venda_concluida')->where('payload->separacao_venda_id', (int) $separacao->id)->get()
            ->contains(fn (EventoDominio $e) => (int) ($e->payload['separacao_venda_id'] ?? 0) === (int) $separacao->id && ($e->payload['chave_do_pedido'] ?? null) === $chaveDoPedido);
    }

    /** O evento de um pedido já gravado, achado pela chave dele; de outro registro, a chave é recusada sem efeito. */
    private function eventoDaChave(int $fazendaId, string $chave, string $tipo, int $separacaoId): ?EventoDominio
    {
        $evento = EventoDominio::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave.':evento')->first();
        if ($evento !== null && ($evento->tipo !== $tipo || (int) ($evento->payload['separacao_venda_id'] ?? 0) !== $separacaoId)) {
            throw new DomainException('A chave de reenvio já pertence a outra operação: nenhum efeito aplicado.');
        }

        return $evento;
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
