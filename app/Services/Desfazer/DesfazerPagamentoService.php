<?php

namespace App\Services\Desfazer;

use App\Exceptions\RecusaPorFato;
use App\Models\Animal;
use App\Models\Compra;
use App\Models\CompraInsumoDesfeita;
use App\Models\Desfazer;
use App\Models\FormaPagamento;
use App\Models\FormaPagamentoHistorico;
use App\Models\ObrigacaoFinanceira;
use App\Models\Venda;
use App\Services\Acesso;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\Travas;
use App\Support\HojeDaFazenda;
use App\Support\PiqueteNaFrase;
use App\Support\Rebanho\FatoQueSegura;
use App\Support\Rebanho\FraseDoFato;
use App\Support\Rebanho\Identificacao;
use App\Support\Rebanho\SaidaDoRebanho;
use App\Support\RotuloDoAnimal;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * E4-A1.08 (DE9, DF2, DF3, LC7, LC9, LC11, LC13): desfazer o pagamento de uma parcela, em dinheiro, em arroba ou com animal.
 * Nada do que foi gravado muda (INV-026): o desfazer é um fato novo, e tudo vai numa transação.
 *
 * A parcela volta a pendente (o nome, o valor e a unidade de antes, se o animal a dividiu); o lançamento contrário da Carteira
 * nasce do evento `forma_pagamento_desfeita` (LancamentoService::processarDesfeito), na mesma conta e na data do pagamento.
 * `desfazeres` guarda o pagamento (tipo `pagamento`, `ocorrencia` = o número do pagamento) com a chave do cliente K.
 *
 * Com animal, em cascata (LC7), cada passo com a sua linha em `desfazeres` e o seu evento:
 *  - a venda (a pagar) ou a compra (a receber) da troca fica desfeita (`{K}:venda`, `{K}:compra`, evento `venda_desfeita` ou
 *    `compra_desfeita`); o animal entregue volta a `ativo` e ao último piquete (DAp13), com as etapas de protocolo reabertas (DE7); o
 *    animal recebido fica `desfeito` (DE4), ou o desfazer é recusado se ele teve fato depois (DE5);
 *  - toda parcela paga do negócio da troca ("Troca: …") e a diferença (a da conta da parcela ou a do negócio) têm o pagamento
 *    desfeito (`{K}:troca`, `{K}:diferenca`) e ficam canceladas; a diferença em aberto só fica cancelada.
 *
 * Ordem das travas (a de `Travas`, a de `liquidar` e a do `DesfazerCompraService`): a conta da parcela, a parcela, o negócio da troca
 * (a venda ou a compra), os animais e o piquete do animal entregue, a conta do negócio, a diferença e as parcelas do negócio em
 * ordem de id. O estado (paga, cancelada, número do pagamento) se confere sob a trava, nas linhas que vêm atuais. Nenhuma trava
 * nova depois do primeiro `registrarEvento` (DA13): os eventos saem no fim.
 */
class DesfazerPagamentoService
{
    use RegistraEventoDominio;

    /** @return array{reenvio_detectado: bool, desfazer: Desfazer, forma_pagamento: FormaPagamento} */
    public function desfazer(int $usuarioId, int $formaPagamentoId, string $chave, ?string $motivo = null): array
    {
        $forma = FormaPagamento::with('obrigacaoFinanceira')->find($formaPagamentoId);
        app(Acesso::class)->garantirOperarRegistro($usuarioId, $forma?->obrigacaoFinanceira->fazenda_id);
        $fazendaId = (int) $forma->obrigacaoFinanceira->fazenda_id;

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->pelaChave($fazendaId, $chave, $forma->id)) {
            return $this->reenvio($existente);
        }

        // O horário da fazenda (DAr13) é leitura comum: lido aqui, fora da transação, antes das travas.
        $horario = HojeDaFazenda::de($fazendaId);

        try {
            return DB::transaction(fn () => $this->naTransacao($usuarioId, $fazendaId, $forma->id, $forma->obrigacao_financeira_id, $chave, $motivo, $horario));
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->pelaChave($fazendaId, $chave, $forma->id))) {
                return $this->reenvio($existente);
            }
            if ($e->getCode() === '23000' && $forma->animal_id !== null) {
                // O UNIQUE do brinco pegou o que a conferência não viu (LC2.6): a mesma frase.
                $a = DB::table('animais')->where('id', $forma->animal_id)->whereNotNull('identificacao')->first(['id', 'sexo', 'categoria', 'identificacao']);
                if ($a !== null) {
                    Identificacao::conferirVolta($fazendaId, $a);
                }
            }
            throw $e;
        }
    }

    private function naTransacao(int $usuarioId, int $fazendaId, int $formaId, int $obrigacaoId, string $chave, ?string $motivo, HojeDaFazenda $horario): array
    {
        // 1. A conta da parcela e a parcela.
        $obrigacao = ObrigacaoFinanceira::where('id', $obrigacaoId)->lockForUpdate()->firstOrFail();
        $p = FormaPagamento::where('id', $formaId)->lockForUpdate()->firstOrFail();

        // Com a parcela travada, as leituras comuns daqui em diante já veem o último commit: o reenvio que perdeu a corrida
        // pela trava vê a linha do primeiro.
        if ($existente = $this->pelaChave($fazendaId, $chave, $p->id)) {
            return $this->reenvio($existente);
        }

        $this->recusarSeNaoSeDesfaz($p, $obrigacao, $horario);
        $this->recusarSeNaoHaPagamento($p, $horario);

        $numero = (int) $p->numero_pagamento;
        $diaDoDesfazer = $horario->data();
        $paga = [];       // os pagamentos desfeitos: [forma, número, pago em, valor em reais], para o evento de cada um
        $efeitos = [];    // o negócio da troca, para a linha e o evento
        $motivo = $motivo !== null && trim($motivo) !== '' ? $motivo : null;

        // 2. Com animal: o negócio da troca, o animal, as parcelas dele e a diferença.
        $aPagar = $obrigacao->direcao === 'a_pagar';
        $negocio = null;
        $parcelasDoNegocio = collect();
        $resto = null;
        $animal = null;
        if ($p->meio_liquidacao === 'especie') {
            $negocio = $aPagar
                ? Venda::where('fazenda_id', $fazendaId)->where('chave_idempotencia', FormaPagamento::chaveDoPagamento($p->id, $numero, ':especie'))->lockForUpdate()->first()
                : Compra::where('fazenda_id', $fazendaId)->where('chave_idempotencia', FormaPagamento::chaveDoPagamento($p->id, $numero, ':recebimento'))->lockForUpdate()->first();
            if ($negocio === null || $p->animal_id === null) {
                throw new DomainException('O negócio da troca desta parcela não foi achado: nenhum efeito foi aplicado.');
            }

            $animalLinha = app(Travas::class)->animais([$p->animal_id])->first();
            $piquete = $aPagar && $animalLinha?->piquete_id !== null ? app(Travas::class)->piquetes([$animalLinha->piquete_id])->get($animalLinha->piquete_id) : null;
            if ($animalLinha === null || (int) $animalLinha->fazenda_id !== $fazendaId) {
                throw new DomainException('O animal desta troca não foi achado: nenhum efeito foi aplicado.');
            }

            $obrigacaoDoNegocio = ObrigacaoFinanceira::where($aPagar ? 'venda_id' : 'compra_id', $negocio->id)->lockForUpdate()->firstOrFail();
            // A diferença que mora na conta da própria parcela (o animal vale menos, LC9) e as parcelas da conta do negócio.
            $resto = FormaPagamento::where('diferenca_de_forma_pagamento_id', $p->id)->where('diferenca_do_pagamento', $numero)->lockForUpdate()->first();
            $parcelasDoNegocio = FormaPagamento::where('obrigacao_financeira_id', $obrigacaoDoNegocio->id)->orderBy('id')->lockForUpdate()->get();

            $animal = $aPagar ? $this->conferirAnimalEntregue($animalLinha, $piquete) : $this->conferirAnimalRecebido($p, $animalLinha);
        }

        // 3. Os efeitos, todos depois das conferências.
        // A parcela dividida (LC9): lê o nome, o valor e a unidade de antes da última linha do histórico que o `liquidar` gravou.
        $dividida = null;
        if ($resto !== null && (int) $resto->obrigacao_financeira_id === (int) $p->obrigacao_financeira_id) {
            $antes = FormaPagamentoHistorico::where('forma_pagamento_id', $p->id)->orderByDesc('id')->first();
            if ($antes === null) {
                throw new DomainException('O estado de antes da parcela dividida não foi achado: nenhum efeito foi aplicado.');
            }
            $dividida = ['nome' => $antes->nome, 'valor' => (float) $antes->valor, 'unidade' => $antes->unidade];
            FormaPagamentoHistorico::create([
                'forma_pagamento_id' => $p->id, 'nome' => $p->nome, 'valor' => $p->valor, 'unidade' => $p->unidade,
                'vencimento' => $p->vencimento, 'alterado_em' => now(), 'alterado_por' => $usuarioId,
            ]);
        }

        $detalheDoPagamento = [
            'pago_em' => $p->pago_em->toDateString(), 'meio' => $p->meio_liquidacao,
            'cotacao_arroba' => $p->cotacao_arroba_na_liquidacao === null ? null : (float) $p->cotacao_arroba_na_liquidacao,
            'valor_em_reais' => (float) $p->valor_liquidado_reais,
        ];
        if ($p->meio_liquidacao === 'especie') {
            $detalheDoPagamento += ['animal_id' => $p->animal_id, 'valor_animal' => (float) $p->valor_troca, 'dividida' => $dividida];
        }
        $paga[] = [$p, $numero, $detalheDoPagamento, $chave];

        // As parcelas que nasceram deste pagamento: toda paga tem o pagamento desfeito, e todas ficam canceladas.
        $filhas = $parcelasDoNegocio->when($resto !== null && ! $parcelasDoNegocio->contains('id', $resto->id), fn (Collection $c) => $c->push($resto))->sortBy('id');
        foreach ($filhas as $filha) {
            if ($filha->cancelada_em !== null && $filha->pago_em === null) {
                continue;
            }
            if ($filha->pago_em !== null) {
                $paga[] = [$filha, (int) $filha->numero_pagamento, [
                    'pago_em' => $filha->pago_em->toDateString(), 'meio' => $filha->meio_liquidacao, 'cotacao_arroba' => null,
                    'valor_em_reais' => (float) $filha->valor_liquidado_reais, 'pagamento_de_origem' => $p->id,
                ], $chave.($filha->diferenca_de_forma_pagamento_id !== null ? ':diferenca' : ':troca')];
            } else {
                $filha->update(['cancelada_em' => now()]);
            }
        }

        $linhas = [];
        foreach ($paga as [$parcela, $n, $detalhe, $chaveDaLinha]) {
            $linhas[$parcela->id] = Desfazer::create([
                'fazenda_id' => $fazendaId, 'tipo' => 'pagamento', 'registro_id' => $parcela->id, 'ocorrencia' => $n,
                'usuario_id' => $usuarioId, 'motivo' => $parcela->id === $p->id ? $motivo : null, 'detalhe' => $detalhe,
                'chave_idempotencia' => $chaveDaLinha,
            ]);
        }

        // As parcelas filhas pagas voltam a não pagas e ficam canceladas (o negócio delas foi desfeito); a parcela volta a pendente.
        foreach ($paga as [$parcela]) {
            $zera = [
                'pago_em' => null, 'meio_liquidacao' => null, 'valor_liquidado_reais' => null,
                'cotacao_arroba_na_liquidacao' => null, 'animal_id' => null, 'valor_troca' => null,
            ];
            if ($parcela->id === $p->id) {
                if ($dividida !== null) {
                    $zera += ['nome' => $dividida['nome'], 'valor' => $dividida['valor'], 'unidade' => $dividida['unidade']];
                }
            } else {
                $zera['cancelada_em'] = now();
            }
            $parcela->update($zera);
        }

        // O negócio da troca e o animal.
        if ($negocio !== null) {
            $efeitos = $this->desfazerONegocio($usuarioId, $fazendaId, $p, $negocio, $animal, $chave, $diaDoDesfazer, $aPagar);
        }

        // 4. Os eventos, por último: o lançamento contrário de cada pagamento desfeito e o do negócio.
        foreach ($paga as [$parcela, $n, $detalhe]) {
            $this->registrarEvento('forma_pagamento_desfeita', $fazendaId, FormaPagamento::chaveDoPagamento($parcela->id, $n, ':desfeito'), [
                'tipo' => 'forma_pagamento_desfeita', 'forma_pagamento_id' => $parcela->id, 'numero_pagamento' => $n,
                'pago_em' => $detalhe['pago_em'], 'valor_em_reais' => $detalhe['valor_em_reais'],
                'desfazer_id' => $linhas[$parcela->id]->id, 'fazenda_id' => $fazendaId,
            ], $usuarioId);
        }
        foreach ($efeitos as [$tipoDoEvento, $chaveDoEvento, $payload]) {
            $this->registrarEvento($tipoDoEvento, $fazendaId, $chaveDoEvento, $payload, $usuarioId);
        }

        return ['reenvio_detectado' => false, 'desfazer' => $linhas[$p->id], 'forma_pagamento' => $p->fresh()];
    }

    /**
     * O animal entregue (a pagar) volta a `ativo` e ao último piquete (DAp13): o piquete arquivado recusa, sem efeito, na
     * frase da correção com o verbo trocado (LC16).
     */
    private function conferirAnimalEntregue(object $animal, ?object $piquete): object
    {
        if ($animal->status !== 'vendido') {
            throw new DomainException('O animal entregue nesta troca já não está vendido: nenhum efeito foi aplicado.');
        }
        if ($piquete !== null && $piquete->arquivado_em !== null) {
            $nome = PiqueteNaFrase::de($piquete->nome);
            throw new DomainException(RotuloDoAnimal::de($animal->sexo, $animal->categoria, (int) $animal->id, true)." volta para o {$nome}, que está arquivado: reative o {$nome} antes de desfazer o pagamento.");
        }
        // RB6 (LC2.6): o brinco que outro animal ativo tomou enquanto este estava fora recusa a volta, sem efeito.
        Identificacao::conferirVolta((int) $animal->fazenda_id, $animal);

        return $animal;
    }

    /**
     * O animal recebido (a receber) só se desfaz se não teve fato depois (DE5). A parcela é solta do animal antes da conferência,
     * senão o pagamento em animal dela seria o fato que a segura (a recusa desfaz tudo: a transação volta).
     */
    private function conferirAnimalRecebido(FormaPagamento $p, object $animal): object
    {
        if ($animal->status !== 'ativo') {
            throw new DomainException('O animal recebido nesta troca já não está no rebanho: nenhum efeito foi aplicado.');
        }

        $dia = $p->pago_em->toDateString();
        DB::table('formas_pagamento')->where('id', $p->id)->update(['animal_id' => null]);
        $fato = FatoQueSegura::primeiro([(int) $animal->id], $dia);
        if ($fato !== null) {
            throw new RecusaPorFato(FraseDoFato::de($fato, 'compra'), $fato);
        }

        return $animal;
    }

    /**
     * A venda (a pagar) ou a compra (a receber) da troca fica desfeita, e o animal vai junto (LC7, DE4, DE7).
     *
     * @return list<array{0: string, 1: string, 2: array}> o evento do negócio
     */
    private function desfazerONegocio(int $usuarioId, int $fazendaId, FormaPagamento $p, Venda|Compra $negocio, object $animalLinha, string $chave, string $diaDoDesfazer, bool $aPagar): array
    {
        $animal = Animal::findOrFail($animalLinha->id);
        $sufixo = $aPagar ? 'venda' : 'compra';

        if ($aPagar) {
            $animal->update(['status' => 'ativo', 'data_saida' => null]);
            SaidaDoRebanho::reabrirProtocolos('venda', $negocio->id, [$animal->id]);
        } else {
            $animal->update(['status' => 'desfeito', 'data_saida' => $diaDoDesfazer]);
        }

        $linha = Desfazer::create([
            'fazenda_id' => $fazendaId, 'tipo' => $sufixo, 'registro_id' => $negocio->id, 'ocorrencia' => 1, 'usuario_id' => $usuarioId,
            'detalhe' => ['animal_ids' => [$animal->id], 'pagamento_id' => $p->id], 'chave_idempotencia' => "{$chave}:{$sufixo}",
        ]);

        return [[
            $aPagar ? 'venda_desfeita' : 'compra_desfeita', "{$chave}:{$sufixo}", [
                'tipo' => $aPagar ? 'venda_desfeita' : 'compra_desfeita', ($aPagar ? 'venda_id' : 'compra_id') => $negocio->id,
                'desfazer_id' => $linha->id, 'fazenda_id' => $fazendaId, 'animal_ids' => [$animal->id], 'forma_pagamento_id' => $p->id,
            ],
        ]];
    }

    /**
     * LC13: o que não se desfaz por aqui, sem efeito. A volta do dinheiro de um desfazer e a parcela da troca e a diferença (que
     * só se desfazem pela parcela de origem) vêm antes; depois, a parcela de uma operação desfeita ou anulada, cujo dinheiro já voltou.
     */
    private function recusarSeNaoSeDesfaz(FormaPagamento $p, ObrigacaoFinanceira $obrigacao, HojeDaFazenda $horario): void
    {
        if ($obrigacao->desfazer_id !== null || $obrigacao->compra_insumo_desfeita_id !== null) {
            throw new DomainException('Esta parcela é a volta do dinheiro de um desfazer e não se desfaz.');
        }

        if ($origem = $this->parcelaDeOrigem($p, $obrigacao)) {
            throw new DomainException("Esta parcela nasceu do pagamento de '{$origem->nome}': para voltar atrás, desfaça o pagamento de '{$origem->nome}'.");
        }

        $dia = fn ($instante) => Carbon::createFromFormat('!Y-m-d', $horario->diaDe($instante))->format('d/m/Y');
        if ($obrigacao->compra_id !== null && $desfeita = Desfazer::where('tipo', 'compra')->where('registro_id', $obrigacao->compra_id)->first()) {
            throw new DomainException("Esta parcela é da compra #{$obrigacao->compra_id}, desfeita em {$dia($desfeita->created_at)}: o pagamento dela não se desfaz.");
        }
        if ($obrigacao->compra_insumo_id !== null && $desfeita = CompraInsumoDesfeita::where('compra_insumo_id', $obrigacao->compra_insumo_id)->first()) {
            throw new DomainException("Esta parcela é da compra de insumo #{$obrigacao->compra_insumo_id}, desfeita em {$dia($desfeita->created_at)}: o pagamento dela não se desfaz.");
        }
        if ($obrigacao->venda_id !== null) {
            if ($desfeita = Desfazer::where('tipo', 'venda')->where('registro_id', $obrigacao->venda_id)->first()) {
                throw new DomainException("Esta parcela é da venda #{$obrigacao->venda_id}, desfeita em {$dia($desfeita->created_at)}: o pagamento dela não se desfaz.");
            }
            // A venda anulada: alguma versão da cadeia, de baixo para cima, é a anulação.
            $versao = (int) $obrigacao->venda_id;
            $corrigidaEm = null;
            while ($seguinte = DB::table('vendas')->where('venda_original_id', $versao)->first(['id', 'anulacao', 'created_at'])) {
                if ((bool) $seguinte->anulacao) {
                    throw new DomainException("Esta parcela é da venda #{$obrigacao->venda_id}, anulada em {$dia($seguinte->created_at)}: o pagamento dela não se desfaz.");
                }
                $corrigidaEm ??= $seguinte->created_at;
                $versao = (int) $seguinte->id;
            }
            // E4-A1.09b (D3): a versão substituída por uma correção (a que tem sucessora que não é a anulação) não se desfaz: o
            // dinheiro dela vale pela versão atual, e Pagos e recebidos já a esconde.
            if ($corrigidaEm !== null) {
                throw new DomainException("Esta parcela é da venda #{$obrigacao->venda_id}, corrigida em {$dia($corrigidaEm)}: o pagamento dela não se desfaz.");
            }
        }
    }

    /** A parcela de origem de uma parcela que nasceu de um pagamento com animal (a "Troca: …" e a diferença), ou nulo. */
    private function parcelaDeOrigem(FormaPagamento $p, ObrigacaoFinanceira $obrigacao): ?FormaPagamento
    {
        $origemId = $p->diferenca_de_forma_pagamento_id;
        if ($origemId === null) {
            $chave = match (true) {
                $obrigacao->venda_id !== null => DB::table('vendas')->where('id', $obrigacao->venda_id)->value('chave_idempotencia'),
                $obrigacao->compra_id !== null => DB::table('compras')->where('id', $obrigacao->compra_id)->value('chave_idempotencia'),
                default => null,
            };
            if ($chave !== null && preg_match('/^forma-pagamento-(\d+)(?::pagamento-\d+)?:(?:especie|recebimento)$/', (string) $chave, $achado)) {
                $origemId = (int) $achado[1];
            }
        }

        $origem = $origemId === null ? null : FormaPagamento::with('obrigacaoFinanceira')->find($origemId);

        return $origem !== null && (int) $origem->obrigacaoFinanceira->fazenda_id === (int) $obrigacao->fazenda_id ? $origem : null;
    }

    private function recusarSeNaoHaPagamento(FormaPagamento $p, HojeDaFazenda $horario): void
    {
        if ($p->pago_em !== null) {
            return;
        }

        $desfeito = (int) $p->numero_pagamento > 0
            ? Desfazer::where('tipo', 'pagamento')->where('registro_id', $p->id)->where('ocorrencia', $p->numero_pagamento)->first()
            : null;
        if ($desfeito !== null) {
            throw new DomainException('Este pagamento já foi desfeito em '.Carbon::createFromFormat('!Y-m-d', $horario->diaDe($desfeito->created_at))->format('d/m/Y').'.');
        }

        throw new DomainException('Esta parcela ainda não foi paga: não há pagamento para desfazer.');
    }

    private function pelaChave(int $fazendaId, string $chave, int $formaId): ?Desfazer
    {
        $existente = Desfazer::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente && ($existente->tipo !== 'pagamento' || (int) $existente->registro_id !== $formaId)) {
            throw new DomainException('A chave de reenvio já pertence a outro desfazer: nenhum efeito aplicado.');
        }

        return $existente;
    }

    /** @return array{reenvio_detectado: bool, desfazer: Desfazer, forma_pagamento: FormaPagamento} */
    private function reenvio(Desfazer $existente): array
    {
        return ['reenvio_detectado' => true, 'desfazer' => $existente, 'forma_pagamento' => FormaPagamento::findOrFail($existente->registro_id)];
    }
}
