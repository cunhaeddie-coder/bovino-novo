<?php

namespace App\Services\Desfazer;

use App\Exceptions\RecusaPorFato;
use App\Models\Arrendamento;
use App\Models\Desfazer;
use App\Services\Acesso;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * E4-A3.06 (PA9, DP1): desfazer o contrato de arrendamento lançado por engano. O contrato não muda (INV-026): o desfazer é um fato
 * novo, e "desfeito" se lê de `desfazeres` (tipo `arrendamento`), como na compra. Tudo numa transação:
 *  - as parcelas ainda a pagar ficam canceladas (`cancelada_em`), e saem das contas a pagar ("Saiu com o desfazer");
 *  - a linha em `desfazeres` e o evento `arrendamento_desfeito`.
 * Recusa, sem efeito nenhum, com as frases da FA1: o contrato já desfeito, o encerramento ativo (desfaça-o antes) e a parcela paga
 * (a de menor número; a `RecusaPorFato` leva o fato `forma_pagamento`, sem animal, que o site abre).
 *
 * Ordem das travas (PA9): o contrato; os ids das obrigações, lidos já com o contrato travado (o
 * `arrendamentos:completar-parcelas` cria parcelas num contrato antigo sob a mesma trava; R4 de 15/12/2026); as
 * obrigações em ordem de id; as formas delas em ordem de id, lidas já sob a trava das obrigações (a do `editar` e do `liquidar`, que
 * criam forma nova, como a "Diferença"; INV-028(2): a escrita segue o estado real da linha); só então
 * as leituras comuns (`desfazeres` e `encerramentos_arrendamento`); por último, a trava compartilhada da fazenda, no evento. O "hoje" da
 * fazenda nasce antes da transação (DAr13).
 */
class DesfazerArrendamentoService
{
    use RegistraEventoDominio;

    /** @return array{reenvio_detectado: bool, desfazer: Desfazer, arrendamento: Arrendamento} */
    public function desfazer(int $usuarioId, int $fazendaId, int $arrendamentoId, string $chave, ?string $motivo = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->pelaChave($fazendaId, $chave, $arrendamentoId)) {
            return ['reenvio_detectado' => true, 'desfazer' => $existente, 'arrendamento' => Arrendamento::findOrFail($existente->registro_id)];
        }

        $hoje = HojeDaFazenda::de($fazendaId);

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $arrendamentoId, $chave, $motivo, $hoje) {
                $arrendamento = Arrendamento::where('id', $arrendamentoId)->where('fazenda_id', $fazendaId)->lockForUpdate()->first();
                if (! $arrendamento) {
                    throw new DomainException('Arrendamento não encontrado.');
                }

                // As obrigações, lidas só com o contrato travado: quem cria parcela (o completar-parcelas) trava o contrato antes,
                // então esta leitura já vê as dele. As formas nascem e mudam, e se leem depois, sob a trava das obrigações.
                $obrigacaoIds = DB::table('obrigacoes_financeiras as o')
                    ->join('parcelas_arrendamento as p', 'p.id', '=', 'o.parcela_arrendamento_id')
                    ->where('p.arrendamento_id', $arrendamentoId)->where('p.fazenda_id', $fazendaId)
                    ->orderBy('o.id')->pluck('o.id')->map(fn ($id) => (int) $id)->all();

                $formas = collect();
                if ($obrigacaoIds !== []) {
                    DB::table('obrigacoes_financeiras')->whereIn('id', $obrigacaoIds)->orderBy('id')->lockForUpdate()->get(['id']);
                    $formas = DB::table('formas_pagamento')->whereIn('obrigacao_financeira_id', $obrigacaoIds)->orderBy('id')->lockForUpdate()->get();
                }

                // Com o contrato travado, ninguém mais o desfaz nem o encerra: as leituras comuns daqui em diante já veem o último commit.
                if ($jaDesfeito = Desfazer::where('tipo', 'arrendamento')->where('registro_id', $arrendamento->id)->first()) {
                    throw new DomainException('Este arrendamento já foi desfeito em '.$this->dia($hoje->diaDe($jaDesfeito->created_at)).'.');
                }

                $encerramento = $arrendamento->encerramentos()->whereDoesntHave('desfeita')->orderBy('id')->first();
                if ($encerramento !== null) {
                    throw new DomainException('Não dá para desfazer: o contrato foi encerrado em '.$this->dia($encerramento->data->format('Y-m-d')).'. Desfaça o encerramento antes.');
                }

                $this->recusarSeHaParcelaPaga($arrendamento, $formas);

                $pendentes = $formas->filter(fn ($f) => $f->pago_em === null && $f->cancelada_em === null);
                $valorCancelado = round((float) $pendentes->sum('valor'), 2);

                $desfazer = Desfazer::create([
                    'fazenda_id' => $fazendaId,
                    'tipo' => 'arrendamento',
                    'registro_id' => $arrendamento->id,
                    'ocorrencia' => 1,
                    'usuario_id' => $usuarioId,
                    'motivo' => $motivo !== null && trim($motivo) !== '' ? $motivo : null,
                    'detalhe' => ['forma_pagamento_ids' => $pendentes->pluck('id')->map(fn ($id) => (int) $id)->values()->all()],
                    'chave_idempotencia' => $chave,
                ]);

                // As parcelas a pagar saem das contas (LC8): não se pagam e somem das Pendentes.
                if ($pendentes->isNotEmpty()) {
                    DB::table('formas_pagamento')->whereIn('id', $pendentes->pluck('id')->all())->update(['cancelada_em' => now(), 'updated_at' => now()]);
                }

                $this->registrarEvento('arrendamento_desfeito', $fazendaId, $chave, [
                    'tipo' => 'arrendamento_desfeito', 'arrendamento_id' => $arrendamento->id, 'desfazer_id' => $desfazer->id, 'fazenda_id' => $fazendaId,
                    'forma_pagamento_ids' => $pendentes->pluck('id')->map(fn ($id) => (int) $id)->values()->all(), 'valor_cancelado' => $valorCancelado,
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'desfazer' => $desfazer, 'arrendamento' => $arrendamento];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->pelaChave($fazendaId, $chave, $arrendamentoId))) {
                return ['reenvio_detectado' => true, 'desfazer' => $existente, 'arrendamento' => Arrendamento::findOrFail($existente->registro_id)];
            }
            throw $e;
        }
    }

    /**
     * A parcela paga segura o desfazer (FA1): a frase cita a de menor número, e o fato (`forma_pagamento`, sem animal) vai na recusa.
     *
     * @param  Collection<int, object>  $formas
     */
    private function recusarSeHaParcelaPaga(Arrendamento $arrendamento, $formas): void
    {
        $pagas = $formas->filter(fn ($f) => $f->pago_em !== null);
        if ($pagas->isEmpty()) {
            return;
        }

        $numeros = DB::table('formas_pagamento as f')
            ->join('obrigacoes_financeiras as o', 'o.id', '=', 'f.obrigacao_financeira_id')
            ->join('parcelas_arrendamento as p', 'p.id', '=', 'o.parcela_arrendamento_id')
            ->whereIn('f.id', $pagas->pluck('id')->all())->pluck('p.numero_parcela', 'f.id');

        $forma = $pagas->sortBy(fn ($f) => [(int) $numeros[$f->id], (int) $f->id])->first();
        $dia = substr((string) $forma->pago_em, 0, 10);
        $valor = number_format((float) $forma->valor, 2, ',', '.');

        throw new RecusaPorFato(
            "Não dá para desfazer: a {$numeros[$forma->id]}ª parcela, de R$ {$valor}, foi paga em {$this->dia($dia)}. Desfaça esse pagamento antes.",
            ['tipo' => 'forma_pagamento', 'id' => (int) $forma->id, 'animal_id' => null, 'data' => $dia],
        );
    }

    private function dia(string $diaIso): string
    {
        return Carbon::createFromFormat('!Y-m-d', $diaIso)->format('d/m/Y');
    }

    private function pelaChave(int $fazendaId, string $chave, int $arrendamentoId): ?Desfazer
    {
        $existente = Desfazer::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente && ($existente->tipo !== 'arrendamento' || (int) $existente->registro_id !== $arrendamentoId)) {
            throw new DomainException('A chave de reenvio já pertence a outro desfazer: nenhum efeito aplicado.');
        }

        return $existente;
    }
}
