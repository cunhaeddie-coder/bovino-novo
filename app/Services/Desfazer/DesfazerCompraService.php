<?php

namespace App\Services\Desfazer;

use App\Exceptions\RecusaPorFato;
use App\Models\Animal;
use App\Models\Compra;
use App\Models\Desfazer;
use App\Models\FormaPagamento;
use App\Models\ObrigacaoFinanceira;
use App\Services\Acesso;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\Travas;
use App\Support\HojeDaFazenda;
use App\Support\Rebanho\FatoQueSegura;
use App\Support\Rebanho\FraseDoFato;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * E4-A1.07 (DE11, DF1): desfazer a compra de animais lançada por engano. Desfaz a compra inteira; a compra
 * original não muda (INV-026): o desfazer é um fato novo. Tudo numa transação, cada efeito vira registro:
 *  - os animais da compra, com a cria ao pé, ficam `desfeito` (saem do rebanho no dia do desfazer e guardam o
 *    lote e o piquete);
 *  - o que foi pago na data da compra volta como recebido na mesma data (uma obrigação a receber com `desfazer_id`,
 *    uma forma à vista paga e o evento `forma_pagamento_liquidada`, como na compra de insumo);
 *  - as parcelas pendentes ficam canceladas;
 *  - a linha em `desfazeres` e o evento `compra_desfeita`.
 * Recusa, sem efeito, quando um fato posterior segura (`FatoQueSegura`, DE5) ou quando uma parcela foi paga em
 * dia diferente da data da compra: a frase e o fato vão na `RecusaPorFato`.
 *
 * A pesagem de chegada da compra (LP5, LP7) sai junto: a linha do desfazer da sessão (chave `{chave}:pesagem`) e o evento
 * `pesagem_desfeita`, sem segurar a própria compra.
 *
 * Ordem das travas (DE11): a compra (a primeira consulta), depois os animais dela em ordem de id (lidos fora da
 * transação, nota D3 do `DesfazerCompraInsumoService`), a sessão de chegada (LP37), depois as parcelas em ordem de id. O "hoje" da fazenda
 * nasce antes da transação (DAr13).
 */
class DesfazerCompraService
{
    use RegistraEventoDominio;

    /** @return array{reenvio_detectado: bool, desfazer: Desfazer, compra: Compra} */
    public function desfazer(int $usuarioId, int $fazendaId, int $compraId, string $chave, ?string $motivo = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->pelaChave($fazendaId, $chave, $compraId)) {
            return ['reenvio_detectado' => true, 'desfazer' => $existente, 'compra' => Compra::findOrFail($existente->registro_id)];
        }

        // O horário da fazenda (DAr13) é leitura comum: lido aqui, fora da transação, antes das travas.
        $hoje = HojeDaFazenda::de($fazendaId);

        // Os animais da compra, lidos fora da transação (os itens de uma compra não mudam) para travá-los em ordem
        // de id depois da compra e antes de qualquer outra leitura comum (nota D3).
        $animalIds = DB::table('compra_itens')->where('compra_id', $compraId)
            ->whereIn('compra_id', Compra::where('fazenda_id', $fazendaId)->select('id'))
            ->orderBy('animal_id')->pluck('animal_id')->map(fn ($id) => (int) $id)->all();

        // A sessão de chegada da compra (LP7), lida fora da transação: ela nasce com a compra e não muda.
        $sessaoDaChegada = DB::table('sessoes_pesagem')->where('compra_id', $compraId)->where('fazenda_id', $fazendaId)->where('modo', 'chegada')->value('id');
        $sessaoDaChegada = $sessaoDaChegada === null ? null : (int) $sessaoDaChegada;

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $compraId, $chave, $motivo, $hoje, $animalIds, $sessaoDaChegada) {
                $compra = Compra::where('id', $compraId)->where('fazenda_id', $fazendaId)->lockForUpdate()->first();
                if (! $compra) {
                    throw new DomainException('Compra não encontrada.');
                }

                app(Travas::class)->animais($animalIds);
                // Depois dos animais, a linha da sessão de chegada (LP37: a ordem do desfazer da pesagem).
                $chegada = $sessaoDaChegada === null ? null : app(Travas::class)->sessaoPesagem($sessaoDaChegada);

                // A conta da compra e, se houver, a do imposto (DQ11): as parcelas das duas seguem a mesma regra.
                $contas = ObrigacaoFinanceira::where('compra_id', $compra->id)->orderBy('id')->pluck('id')->all();
                $parcelas = DB::table('formas_pagamento')->whereIn('obrigacao_financeira_id', $contas)->orderBy('id')->lockForUpdate()->get();

                // Com a compra travada, ninguém mais a desfaz: as leituras comuns daqui em diante já veem o último commit.
                if ($jaDesfeita = Desfazer::where('tipo', 'compra')->where('registro_id', $compra->id)->first()) {
                    throw new DomainException('Esta compra já foi desfeita em '.Carbon::createFromFormat('!Y-m-d', $hoje->diaDe($jaDesfeita->created_at))->format('d/m/Y').'.');
                }

                $this->recusarSeNasceuDeUmaTroca($compra, $animalIds);
                $this->recusarSeFeitaNoMarketplace($compra);

                $diaDaCompra = $compra->data_compra->format('Y-m-d');
                $this->conferirFatos($animalIds, $diaDaCompra, $parcelas, $chegada === null ? null : ['tipo' => 'sessao_pesagem', 'id' => (int) $chegada->id]);

                // Os animais, com a cria ao pé, saem do rebanho no dia do desfazer (DE4).
                $diaDoDesfazer = $hoje->data();
                $animais = Animal::whereIn('id', $animalIds)->orderBy('id')->get();
                if ($animais->contains(fn (Animal $a) => $a->status !== 'ativo')) {
                    throw new DomainException('Um ou mais animais desta compra já não estão no rebanho: nenhum efeito foi aplicado.');
                }
                $animais->each(fn (Animal $a) => $a->update(['status' => 'desfeito', 'data_saida' => $diaDoDesfazer]));

                $desfazer = Desfazer::create([
                    'fazenda_id' => $fazendaId,
                    'tipo' => 'compra',
                    'registro_id' => $compra->id,
                    'ocorrencia' => 1,
                    'usuario_id' => $usuarioId,
                    'motivo' => $motivo !== null && trim($motivo) !== '' ? $motivo : null,
                    'detalhe' => ['animal_ids' => $animalIds],
                    'chave_idempotencia' => $chave,
                ]);

                // O pago na data da compra volta como recebido na mesma data.
                $volta = round((float) $parcelas->filter(fn ($p) => $p->pago_em !== null)->sum('valor_liquidado_reais'), 2);
                if ($volta > 0) {
                    $recebimento = ObrigacaoFinanceira::create([
                        'fazenda_id' => $fazendaId,
                        'desfazer_id' => $desfazer->id,
                        'direcao' => 'a_receber',
                        'valor' => $volta,
                    ]);
                    $this->criarFormaPagamentoAVista($recebimento, $volta, $diaDaCompra, $usuarioId);
                }

                // As pendentes ficam canceladas (LC8): não se pagam e saem de Pendentes.
                $pendentes = $parcelas->filter(fn ($p) => $p->pago_em === null && $p->cancelada_em === null)->pluck('id')->all();
                if ($pendentes !== []) {
                    DB::table('formas_pagamento')->whereIn('id', $pendentes)->update(['cancelada_em' => now(), 'updated_at' => now()]);
                }

                // A pesagem de chegada sai junto (LP7), a menos que já tenha sido desfeita à mão (LP37): não grava outra linha.
                // O registro dela leva só os animais pesados: a cria ao pé sai com a compra, mas não foi pesada (QP1 = A).
                if ($chegada !== null && ! Desfazer::where('tipo', 'sessao_pesagem')->where('registro_id', $chegada->id)->exists()) {
                    $pesados = DB::table('pesagens')->where('sessao_pesagem_id', $chegada->id)->orderBy('animal_id')->pluck('animal_id')
                        ->map(fn ($i) => (int) $i)->all();
                    app(DesfazerPesagemService::class)->gravar($chegada, $pesados, $usuarioId, $chave.':pesagem', $motivo);
                }

                $this->registrarEvento('compra_desfeita', $fazendaId, $chave, [
                    'tipo' => 'compra_desfeita', 'compra_id' => $compra->id, 'desfazer_id' => $desfazer->id, 'fazenda_id' => $fazendaId,
                    'animal_ids' => $animalIds, 'valor_de_volta' => $volta,
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'desfazer' => $desfazer, 'compra' => $compra];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->pelaChave($fazendaId, $chave, $compraId))) {
                return ['reenvio_detectado' => true, 'desfazer' => $existente, 'compra' => Compra::findOrFail($existente->registro_id)];
            }
            throw $e;
        }
    }

    /**
     * O primeiro fato que segura (LC4, LC6): o dos animais a partir do dia da compra (`>=`) ou a parcela paga em dia
     * diferente da data da compra. A frase e o fato vão na recusa.
     *
     * @param  array<int, int>  $animalIds
     * @param  Collection<int, object>  $parcelas  as das contas da compra, já travadas
     * @param  array{tipo: string, id: int}|null  $exceto  a sessão de chegada da compra, que sai junto e não segura (LP7)
     */
    private function conferirFatos(array $animalIds, string $diaDaCompra, Collection $parcelas, ?array $exceto = null): void
    {
        $parcela = FatoQueSegura::parcelaQueSegura($parcelas, $diaDaCompra);
        $fato = FatoQueSegura::primeiro($animalIds, $diaDaCompra, $parcela === null ? [] : [$parcela], null, [], $exceto);
        if ($fato !== null) {
            throw new RecusaPorFato(FraseDoFato::de($fato, 'compra'), $fato);
        }
    }

    /**
     * A compra do animal recebido em pagamento (a receber, DA8b) não se desfaz direto: o animal entrou pela troca e só volta pelo
     * desfazer do pagamento, que a desfaz em cascata. A detecção é a da venda da troca: a chave `forma-pagamento-<id>[:pagamento-<n>]:recebimento`
     * com a parcela da mesma fazenda, paga em espécie, com o animal desta compra.
     *
     * @param  array<int, int>  $animalIds
     */
    private function recusarSeNasceuDeUmaTroca(Compra $compra, array $animalIds): void
    {
        if (! preg_match('/^forma-pagamento-(\d+)(?::pagamento-\d+)?:recebimento$/', (string) $compra->chave_idempotencia, $achado)) {
            return;
        }

        $parcela = FormaPagamento::with('obrigacaoFinanceira')->find((int) $achado[1]);
        if ($parcela === null
            || (int) $parcela->obrigacaoFinanceira->fazenda_id !== (int) $compra->fazenda_id
            || $parcela->meio_liquidacao !== 'especie'
            || $parcela->animal_id === null
            || ! in_array((int) $parcela->animal_id, $animalIds, true)) {
            return;
        }

        throw new DomainException("A compra #{$compra->id} é o animal recebido em pagamento de '{$parcela->nome}' e não se desfaz: para voltar atrás, desfaça o pagamento de '{$parcela->nome}'.");
    }

    /**
     * A compra do Marketplace não se desfaz por aqui (INV-034): a venda da outra fazenda continuaria valendo, com o
     * dinheiro dos dois lados e os animais fora dos dois rebanhos. É o par da recusa da venda (CV1); o desfazer do
     * Marketplace fica para a etapa dele (conversa da etapa 4, DP1). Achado da revisão R4 do PR #116.
     */
    private function recusarSeFeitaNoMarketplace(Compra $compra): void
    {
        if (DB::table('negociacoes')->where('compra_id', $compra->id)->exists()) {
            throw new DomainException('Feita no Marketplace: não se desfaz por aqui.');
        }
    }

    private function pelaChave(int $fazendaId, string $chave, int $compraId): ?Desfazer
    {
        $existente = Desfazer::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente && ($existente->tipo !== 'compra' || (int) $existente->registro_id !== $compraId)) {
            throw new DomainException('A chave de reenvio já pertence a outro desfazer: nenhum efeito aplicado.');
        }

        return $existente;
    }

    // Mesmo caminho da compra: à vista nasce já paga e emite forma_pagamento_liquidada.
    private function criarFormaPagamentoAVista(ObrigacaoFinanceira $obrigacao, float $valor, string $data, int $usuarioId): FormaPagamento
    {
        $forma = FormaPagamento::create([
            'obrigacao_financeira_id' => $obrigacao->id,
            'nome' => 'à vista',
            'unidade' => 'dinheiro',
            'valor' => $valor,
            'data' => $data,
            'vencimento' => $data,
            'pago_em' => $data,
            'valor_liquidado_reais' => $valor,
            'numero_pagamento' => 1,
        ]);

        $this->registrarEvento('forma_pagamento_liquidada', $obrigacao->fazenda_id, "forma-pagamento-{$forma->id}", FormaPagamento::payloadDaLiquidacao($forma), $usuarioId);

        return $forma;
    }
}
