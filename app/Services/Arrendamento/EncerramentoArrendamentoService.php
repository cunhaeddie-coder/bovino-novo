<?php

namespace App\Services\Arrendamento;

use App\Exceptions\RecusaPorFato;
use App\Models\Arrendamento;
use App\Models\Desfazer;
use App\Models\EncerramentoArrendamento;
use App\Services\Acesso;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * E4-A3.07 (PA10, AR6): encerrar o contrato de arrendamento num dia, "o dono retomou a terra". O contrato não muda (INV-026): o
 * encerramento é um fato novo em `encerramentos_arrendamento`. Tudo numa transação:
 *  - as parcelas que vencem DEPOIS do dia e ainda estão a pagar ficam canceladas (`cancelada_em`, "Saiu com o encerramento");
 *    as que vencem até o dia, pagas ou não, ficam como estão;
 *  - a linha do encerramento (com os ids das formas que ele cancelou) e o evento `arrendamento_encerrado`.
 * Recusa, sem efeito nenhum, com as frases da FA1: a data depois de hoje (frase do pacote 1), antes do início do contrato, no fim
 * dele ou depois, o contrato desfeito, o encerramento ativo e a parcela paga que vence depois do dia (a de menor número; a
 * `RecusaPorFato` leva o fato `forma_pagamento`, sem animal, que o site abre).
 *
 * Ordem das travas (a do `DesfazerArrendamentoService`): o contrato; os ids das obrigações das parcelas, lidos já com o contrato
 * travado (o `arrendamentos:completar-parcelas` cria parcelas num contrato antigo sob a mesma trava, então uma lista lida antes
 * deixaria escapar as dele; R4 de 15/12/2026); as obrigações em ordem de id; as formas delas em ordem de id (lidas
 * já sob a trava das obrigações, que é a que o `liquidar` e o editar pegam antes de criar uma forma nova); só então as leituras
 * comuns (`desfazeres`, `encerramentos_arrendamento`); por último, a trava compartilhada da fazenda, no evento (DA13).
 */
class EncerramentoArrendamentoService
{
    use RegistraEventoDominio;

    public const COMO_TERMINOU = ['acordo', 'retomada', 'outro'];

    /** @return array{reenvio_detectado: bool, encerramento: EncerramentoArrendamento, arrendamento: Arrendamento} */
    public function encerrar(int $usuarioId, int $fazendaId, int $arrendamentoId, string $data, string $comoTerminou, ?string $observacao, string $chave): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }
        if (! in_array($comoTerminou, self::COMO_TERMINOU, true)) {
            throw new DomainException("Como o contrato terminou tem de ser 'acordo', 'retomada' ou 'outro'.");
        }
        $observacao = $observacao !== null && trim($observacao) !== '' ? trim($observacao) : null;
        if ($observacao !== null && mb_strlen($observacao) > 500) {
            throw new DomainException('A observação aceita até 500 caracteres.');
        }
        $dia = substr($data, 0, 10);

        if ($existente = $this->pelaChave($fazendaId, $chave, $arrendamentoId)) {
            return ['reenvio_detectado' => true, 'encerramento' => $existente, 'arrendamento' => Arrendamento::findOrFail($existente->arrendamento_id)];
        }

        $hoje = HojeDaFazenda::de($fazendaId);
        if ($dia > $hoje->data()) {
            throw new DomainException('A data não pode ser depois de hoje.');
        }

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $arrendamentoId, $dia, $comoTerminou, $observacao, $chave, $hoje) {
                $arrendamento = Arrendamento::where('id', $arrendamentoId)->where('fazenda_id', $fazendaId)->lockForUpdate()->first();
                if (! $arrendamento) {
                    throw new DomainException('Arrendamento não encontrado.');
                }

                // As obrigações das parcelas, lidas só com o contrato travado: quem cria parcela (o completar-parcelas) trava o
                // contrato antes, então esta leitura já vê as dele. Depois elas se travam em ordem de id.
                $obrigacaoIds = DB::table('obrigacoes_financeiras as o')
                    ->join('parcelas_arrendamento as p', 'p.id', '=', 'o.parcela_arrendamento_id')
                    ->where('p.arrendamento_id', $arrendamentoId)->where('p.fazenda_id', $fazendaId)
                    ->orderBy('o.id')->pluck('o.id')->map(fn ($id) => (int) $id)->all();

                $formas = collect();
                if ($obrigacaoIds !== []) {
                    DB::table('obrigacoes_financeiras')->whereIn('id', $obrigacaoIds)->orderBy('id')->lockForUpdate()->get(['id']);
                    $formas = DB::table('formas_pagamento')->whereIn('obrigacao_financeira_id', $obrigacaoIds)->orderBy('id')->lockForUpdate()->get();
                }

                // Com o contrato travado, ninguém mais o encerra nem o desfaz: as leituras comuns daqui em diante já veem o último commit.
                if ($jaDesfeito = Desfazer::where('tipo', 'arrendamento')->where('registro_id', $arrendamento->id)->first()) {
                    throw new DomainException('Este arrendamento já foi desfeito em '.$this->dia($hoje->diaDe($jaDesfeito->created_at)).'.');
                }

                $ativo = $arrendamento->encerramentos()->whereDoesntHave('desfeita')->orderBy('id')->first();
                if ($ativo !== null) {
                    throw new DomainException('Este contrato já foi encerrado em '.$this->dia($ativo->data->format('Y-m-d')).'.');
                }

                $inicio = $arrendamento->data_inicio->format('Y-m-d');
                $fim = $arrendamento->data_fim->format('Y-m-d');
                if ($dia < $inicio) {
                    throw new DomainException('O contrato começou em '.$this->dia($inicio).'. A data não pode ser antes disso.');
                }
                if ($dia >= $fim) {
                    throw new DomainException('O contrato termina em '.$this->dia($fim).': o encerramento tem de ser antes disso.');
                }

                // As parcelas que vencem depois do dia: a paga segura o encerramento, a a pagar sai das contas.
                $depois = $formas->filter(fn ($f) => substr((string) $f->vencimento, 0, 10) > $dia);
                $this->recusarSeHaParcelaPaga($dia, $depois->filter(fn ($f) => $f->pago_em !== null));

                $saem = $depois->filter(fn ($f) => $f->pago_em === null && $f->cancelada_em === null)->values();
                $formaIds = $saem->pluck('id')->map(fn ($id) => (int) $id)->all();
                $valorCancelado = round((float) $saem->sum('valor'), 2);

                $encerramento = EncerramentoArrendamento::create([
                    'fazenda_id' => $fazendaId,
                    'arrendamento_id' => $arrendamento->id,
                    'data' => $dia,
                    'como_terminou' => $comoTerminou,
                    'observacao' => $observacao,
                    'usuario_id' => $usuarioId,
                    'forma_pagamento_ids' => $formaIds,
                    'chave_idempotencia' => $chave,
                ]);

                if ($formaIds !== []) {
                    DB::table('formas_pagamento')->whereIn('id', $formaIds)->update(['cancelada_em' => now(), 'updated_at' => now()]);
                }

                $this->registrarEvento('arrendamento_encerrado', $fazendaId, $chave, [
                    'tipo' => 'arrendamento_encerrado', 'arrendamento_id' => $arrendamento->id, 'encerramento_id' => $encerramento->id, 'fazenda_id' => $fazendaId,
                    'data' => $dia, 'como_terminou' => $comoTerminou, 'observacao' => $observacao,
                    'forma_pagamento_ids' => $formaIds, 'valor_cancelado' => $valorCancelado,
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'encerramento' => $encerramento, 'arrendamento' => $arrendamento];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->pelaChave($fazendaId, $chave, $arrendamentoId))) {
                return ['reenvio_detectado' => true, 'encerramento' => $existente, 'arrendamento' => Arrendamento::findOrFail($existente->arrendamento_id)];
            }
            throw $e;
        }
    }

    /**
     * A parcela paga que vence depois do dia segura o encerramento (FA1): a frase cita a de menor número, e o fato
     * (`forma_pagamento`, sem animal) vai na recusa.
     *
     * @param  Collection<int, object>  $pagas
     */
    private function recusarSeHaParcelaPaga(string $dia, $pagas): void
    {
        if ($pagas->isEmpty()) {
            return;
        }

        $numeros = DB::table('formas_pagamento as f')
            ->join('obrigacoes_financeiras as o', 'o.id', '=', 'f.obrigacao_financeira_id')
            ->join('parcelas_arrendamento as p', 'p.id', '=', 'o.parcela_arrendamento_id')
            ->whereIn('f.id', $pagas->pluck('id')->all())->pluck('p.numero_parcela', 'f.id');

        $forma = $pagas->sortBy(fn ($f) => [(int) $numeros[$f->id], (int) $f->id])->first();
        $pagoEm = substr((string) $forma->pago_em, 0, 10);

        throw new RecusaPorFato(
            "Não dá para encerrar em {$this->dia($dia)}: a {$numeros[$forma->id]}ª parcela, que vence em {$this->dia(substr((string) $forma->vencimento, 0, 10))}, foi paga em {$this->dia($pagoEm)}. Desfaça esse pagamento antes.",
            ['tipo' => 'forma_pagamento', 'id' => (int) $forma->id, 'animal_id' => null, 'data' => $pagoEm],
        );
    }

    private function dia(string $diaIso): string
    {
        return Carbon::createFromFormat('!Y-m-d', $diaIso)->format('d/m/Y');
    }

    private function pelaChave(int $fazendaId, string $chave, int $arrendamentoId): ?EncerramentoArrendamento
    {
        $existente = EncerramentoArrendamento::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente && (int) $existente->arrendamento_id !== $arrendamentoId) {
            throw new DomainException('A chave de reenvio já pertence a outro encerramento: nenhum efeito aplicado.');
        }

        return $existente;
    }
}
