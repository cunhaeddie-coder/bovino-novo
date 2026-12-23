<?php

namespace App\Services;

use App\Exceptions\RecusaPorFato;
use App\Models\Animal;
use App\Models\Desfazer;
use App\Models\FormaPagamento;
use App\Models\LancamentoFiscal;
use App\Models\ObrigacaoFinanceira;
use App\Models\Papel;
use App\Models\Piquete;
use App\Models\TaxaDaVendaHistorico;
use App\Models\Venda;
use App\Services\Concerns\DeclaraParcelas;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\Rebanho\PendenciasDoRebanho;
use App\Support\DiaDoNegocio;
use App\Support\Fiscal\TaxaDaVenda;
use App\Support\HojeDaFazenda;
use App\Support\PiqueteNaFrase;
use App\Support\Rebanho\Identificacao;
use App\Support\Rebanho\PresencaNoRebanho;
use App\Support\Rebanho\ReservaDeVenda;
use App\Support\Rebanho\SaidaDoRebanho;
use App\Support\RotuloDoAnimal;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * O núcleo do Vertical 1 (Venda), nascido de VERTICAL-VENDA.md, traduzindo o
 * mecanismo já provado em bovino-lab/spikes/006-teste-dominio-vertical-venda
 * pra código real. Une: isolamento (INV-029), idempotência de reenvio
 * (INV-028), núcleo atômico (INV-020), outbox (INV-027).
 *
 * A checagem de autorização (SCHEMA-CONTRATO-VENDA.md §8) roda como
 * verificação explícita aqui, antes de qualquer query tocar vendas/animais —
 * Middleware/Policy podem envolver isto quando a camada HTTP existir.
 */
class VendaService
{
    use DeclaraParcelas;
    use RegistraEventoDominio;

    /**
     * Um reenvio só vale quando a venda achada pela chave é a da operação que
     * pediu: os mesmos animais e o mesmo valor. Senão, recusa sem efeito.
     *
     * @param  array<int, int>  $animalIds
     */
    public function garantirVendaDaOperacao(Venda $venda, array $animalIds, float $valorBruto): void
    {
        $idsDaVenda = $venda->animais()->pluck('animais.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $idsPedidos = collect($animalIds)->map(fn ($id) => (int) $id)->sort()->values()->all();

        if ($idsDaVenda !== $idsPedidos || round((float) $venda->valor_bruto, 2) !== round($valorBruto, 2)) {
            throw new DomainException('A chave de reenvio já pertence a outra venda: nenhum efeito aplicado.');
        }
    }

    public function buscar(int $usuarioId, int $vendaId): ?Venda
    {
        $venda = Venda::find($vendaId);
        if (! $venda) {
            return null;
        }

        if (! app(Acesso::class)->temPapel($usuarioId, $venda->fazenda_id, Papel::QUEM_OPERA)) {
            return null;
        }

        return $venda;
    }

    // GATE-DECISAO-DOMINIO-DATA-HORA.md (04/09/2026) — $dataVenda é a data e
    // hora REAIS do fato (declarada pelo chamador, nunca inferida de now()
    // sozinho), distinta de created_at (prova de sistema). Formato
    // 'Y-m-d H:i:s' — mesma disciplina de $dataCompra em CompraService.
    // DAr11: é a hora de parede da fazenda (sem fuso), nunca um instante UTC; quem a
    // gera pelo relógio usa HojeDaFazenda::agora(). O dia dela (AAAA-MM-DD) nunca é convertido.
    //
    // INV-008 (E5-DF.01): o dia não pode ser depois do hoje da fazenda; o reenvio responde antes. `$hoje` é de quem chama já
    // dentro de uma transação (o pagamento com animal), que lê o horário antes dela (DAr13).
    public function registrar(int $usuarioId, int $fazendaId, array $animalIds, float $valorBruto, string $dataVenda, string $chaveIdempotencia, ?array $parcelas = null, ?HojeDaFazenda $hoje = null, ?string $quemPagaImposto = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (! Venda::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->exists()) {
            DiaDoNegocio::conferir($dataVenda, $hoje ?? HojeDaFazenda::de($fazendaId));
        }

        return $this->registrarSemAcesso($usuarioId, $fazendaId, $animalIds, $valorBruto, $dataVenda, $chaveIdempotencia, $parcelas, quemPagaImposto: $quemPagaImposto);
    }

    /**
     * A venda sem a conferência do `Acesso`, só para a conclusão da negociação (P12 = a, DA21): a confirmação é da fazenda, e quem
     * confirmou o lado fica como autor mesmo que já tenha saído da equipe. O `Acesso` de quem faz a segunda confirmação fica no
     * `NegociacaoService::confirmar`. Nenhum outro serviço chama este método.
     *
     * `$animaisJaTravados`: as linhas dos animais que o chamador já travou nesta transação (a troca da negociação os trava na
     * ordem da DA23, antes do fornecedor e das fazendas). Com elas, a venda não trava de novo: nenhuma trava nova depois da
     * primeira gravação (DA13). Sem elas (a venda direta), a venda trava pela `Travas::animais`.
     *
     * `$recusaCustoPendente`: a recusa do custo pendente (CV1, DCV1). A conclusão da negociação a passa como `false` só
     * quando quem confirma por último é o comprador (DCV2, VP3 = A): ele não vê o custo de outra fazenda, e a venda fecha marcada
     * "custo pendente" (CV2). A confirmação do vendedor recusa.
     *
     * `$reservaExceto`: a separação ou a GTA que está concluindo (`['separacao_venda' => id]` ou `['gta' => id]`): os animais dela
     * passam pela conferência dos reservados (DE18, LSV6).
     *
     * `$quemPagaImposto` (IM2): `comprador` ou `vendedor`. Sem ele (a GTA, a separação e o Marketplace), vale o padrão da taxa do dia.
     */
    /** CV1-F1 (aprovada): o valor de desmama do sexo não está nas Configurações. Troca a frase aqui, numa linha. */
    public const CUSTO_PENDENTE_SEM_VALOR = '%s está com o custo pendente. Informe o valor de desmama nas Configurações antes de vender.';

    /** CV1-F2 (aprovada, VP1 = A): o valor do sexo já está nas Configurações, e ninguém o aplicou ao animal. */
    public const CUSTO_PENDENTE_COM_VALOR = '%s está com o custo pendente. Use o valor de desmama das Configurações antes de vender.';

    public function registrarSemAcesso(int $usuarioId, int $fazendaId, array $animalIds, float $valorBruto, string $dataVenda, string $chaveIdempotencia, ?array $parcelas = null, ?Collection $animaisJaTravados = null, bool $recusaCustoPendente = true, array $reservaExceto = [], ?string $quemPagaImposto = null): array
    {
        // Gate de Decisão de Domínio do Vertical Compra (27/08/2026) —
        // correção simétrica: a mesma lacuna (chave vazia aceita
        // silenciosamente) existia aqui também, nunca testada.
        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        // INV-002 — venda sem valor não tem consequência financeira real
        // (conferência das invariantes, 27/10/2026). GTA, Separação e
        // Marketplace já recusavam na entrada; a venda direta não.
        if ($valorBruto <= 0) {
            throw new DomainException("Venda exige valor maior que zero (recebido: {$valorBruto}).");
        }

        $this->conferirQuemPaga($quemPagaImposto);

        // DA27 (1d) — cada parcela declarada é conferida antes de abrir a transação. A soma se confere lá dentro: o total
        // é o valor a receber, que depende da taxa do dia (IM2, INV-031). null = o "à vista" de sempre.
        if ($parcelas !== null) {
            $this->validarParcelasDeclaradas($parcelas, $this->somaDasParcelas($parcelas));
        }

        // chave_idempotencia é escopada por Fazenda (revisão adversarial,
        // 26/08/2026) — uma colisão de chave com OUTRA Fazenda nunca pode
        // devolver a Venda de outra Fazenda (isso seria vazamento via INV-029).
        if ($existente = Venda::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
            return ['reenvio_detectado' => true, 'venda' => $existente];
        }

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $animalIds, $valorBruto, $dataVenda, $chaveIdempotencia, $parcelas, $animaisJaTravados, $recusaCustoPendente, $reservaExceto, $quemPagaImposto) {
                // DAp15, regra 1: os animais travados só pela chave, em ordem de id; a fazenda e o `status` se
                // conferem em PHP, nas linhas travadas (que vêm atuais). Sem filtro de `status` na consulta (M1).
                $linhas = $animaisJaTravados ?? app(Travas::class)->animais(array_map('intval', $animalIds));
                $animais = Animal::hydrate(
                    $linhas->filter(fn ($a) => (int) $a->fazenda_id === $fazendaId && $a->status === 'ativo')->map(fn ($a) => (array) $a)->values()->all()
                );

                if ($animais->count() !== count($animalIds)) {
                    // Achado real, confirmado contra MySQL (Spike 007, Ataque
                    // A — bovino-lab): uma transação CONCORRENTE com a MESMA
                    // chave_idempotencia pode ter vendido esses animais
                    // primeiro. Isso não é pedido inválido, é reenvio que
                    // perdeu a corrida pelo lock — sem esta checagem, INV-028
                    // se rompe sob concorrência real (SQLite nunca provou
                    // isso, porque lockForUpdate() é um no-op nesse driver).
                    $concorrente = Venda::where('fazenda_id', $fazendaId)
                        ->where('chave_idempotencia', $chaveIdempotencia)
                        ->lockForUpdate()
                        ->first();
                    if ($concorrente) {
                        return ['reenvio_detectado' => true, 'venda' => $concorrente];
                    }

                    throw new DomainException(
                        'Um ou mais animais pedidos não pertencem a esta Fazenda ou já não estão ativos — nenhum efeito parcial aplicado.'
                    );
                }

                // INV-008 — a saída, o pagamento à vista e o lançamento fiscal
                // ficam na data real da venda, nunca na da digitação (mesma
                // disciplina de MorteService e CompraService).
                $diaDaVenda = Carbon::parse($dataVenda)->toDateString();
                // DQ10: a trava do Responsável Fiscal e a taxa do dia, depois dos animais e antes da primeira gravação.
                $taxaDoDia = $this->taxaDoDiaTravada($fazendaId, $diaDaVenda);

                // DE18 (LSV6): o animal separado para venda ou na GTA emitida não sai por outra venda. A separação e a GTA que estão
                // concluindo passam o `reservaExceto`: os animais delas são os desta venda.
                ReservaDeVenda::conferir($linhas->filter(fn ($a) => (int) $a->fazenda_id === $fazendaId && $a->status === 'ativo'), $reservaExceto);

                // CV1 = A (DCV1): o animal com o custo pendente não sai por venda. Lê os `$animais` feitos das linhas
                // travadas (DCV5), antes do primeiro efeito, e a transação de fora se desfaz inteira.
                if ($recusaCustoPendente) {
                    PendenciasDoRebanho::recusarCustoPendente(
                        $fazendaId, $animais->map(fn (Animal $a) => (object) $a->getAttributes()), self::CUSTO_PENDENTE_SEM_VALOR, self::CUSTO_PENDENTE_COM_VALOR
                    );
                }

                // INV-072, do lado da saída: o dia antes da chegada ou antes de um fato já lançado é recusado, sem efeito.
                PresencaNoRebanho::conferirSaida($animais->map(fn (Animal $a) => (object) $a->getAttributes()), $diaDaVenda);
                $animais->each(fn (Animal $a) => $a->update(['status' => 'vendido', 'data_saida' => $diaDaVenda]));

                $idsVendidos = $animais->pluck('id')->values()->all();

                // E4 (DA10) — todo animal tem custo próprio, em lote ou não: o CPV é a
                // soma do custo de cada animal e o lote não é lido nem mexido (formar
                // lote não muda o custo). O custo de cada animal fica gravado na venda
                // (venda_animal.custo, DA2): é ele que a correção usa depois.
                $custosPorAnimal = [];
                foreach ($animais as $animal) {
                    if ($animal->custo_aquisicao === null) {
                        throw new DomainException("Animal {$animal->id} sem custo de aquisição: a venda não pode calcular o CPV.");
                    }
                    $custosPorAnimal[$animal->id] = round((float) $animal->custo_aquisicao, 2);
                }
                $cpv = round(array_sum($custosPorAnimal), 2);

                $imposto = $this->calcularImposto($taxaDoDia, $valorBruto, $quemPagaImposto);
                [$deducaoFiscal, $ehPremissa, $taxaAplicada] = [$imposto['imposto'], $imposto['premissa'], $imposto['taxa']];
                $valorAReceber = $imposto['valor_a_receber'];
                $receitaLiquida = round($valorBruto - $cpv - $deducaoFiscal, 2);
                if ($parcelas !== null && $this->somaDasParcelas($parcelas) !== $valorAReceber) {
                    throw new DomainException('As parcelas somam R$ '.number_format($this->somaDasParcelas($parcelas), 2, ',', '.').', e o valor a receber é R$ '.number_format($valorAReceber, 2, ',', '.').'.');
                }

                $venda = Venda::create([
                    'fazenda_id' => $fazendaId,
                    'venda_original_id' => null,
                    'chave_idempotencia' => $chaveIdempotencia,
                    'animal_ids' => $idsVendidos,
                    'data_venda' => $dataVenda,
                    'valor_bruto' => $valorBruto,
                    'cpv' => $cpv,
                    'deducao_fiscal' => $deducaoFiscal,
                    'fiscal_e_premissa' => $ehPremissa,
                    'receita_liquida' => $receitaLiquida,
                    'quem_paga_imposto' => $imposto['quem_paga_imposto'],
                ]);

                // SCHEMA-CONTRATO-CONFIGURACAO-FISCAL.md §4 — achado real,
                // reabre o Vertical 1: o fato fiscal nunca ficava
                // persistido em lugar nenhum (LAB-SA-001/013/021), só
                // dentro do cálculo de receita_liquida. INV-061.
                LancamentoFiscal::create([
                    'venda_id' => $venda->id,
                    'deducao_fiscal' => $deducaoFiscal,
                    'taxa_aplicada' => $taxaAplicada,
                    'fiscal_e_premissa' => $ehPremissa,
                    'data_lancamento' => $dataVenda,
                ]);

                // SCHEMA-CONTRATO-INTELIGENCIA-MERCADO.md §5 — pivot venda_animal,
                // pré-requisito pra consultar Venda pelo lado do Animal (cotações
                // por raça/estado). Acompanha o que este método já decidiu, nunca
                // reabre nenhuma checagem nova.
                $venda->animais()->attach(
                    collect($idsVendidos)->mapWithKeys(fn (int $id) => [$id => ['custo' => $custosPorAnimal[$id]]])->all()
                );

                // SCHEMA-CONTRATO-FORMA-PAGAMENTO.md §3, Opção A — Venda
                // nunca gerou nenhuma Obrigação Financeira antes desta
                // frente (assimetria real com Compra, achada só agora).
                // direcao=a_receber (é a Fazenda quem vai receber); valor é o que o comprador paga: o bruto combinado, menos o
                // imposto quando é ele que desconta (IM2). Nunca a receita_liquida, que já é líquida de CPV.
                $obrigacao = ObrigacaoFinanceira::create([
                    'fazenda_id' => $fazendaId,
                    'venda_id' => $venda->id,
                    'direcao' => 'a_receber',
                    'valor' => $valorAReceber,
                ]);

                if ($parcelas === null) {
                    $this->criarFormaPagamentoAVista($obrigacao, $valorAReceber, $diaDaVenda, $usuarioId);
                } else {
                    $this->criarParcelasDeclaradas($obrigacao, $parcelas, $diaDaVenda, $usuarioId);
                }

                // FD1 (DE7, LC20): as etapas abertas dos protocolos dos animais vendidos ficam "não feitas", e o `saida_id`
                // é o id da RAIZ da cadeia (aqui, a própria venda) para o anular e a correção acharem as etapas qualquer
                // que seja a versão. A venda da troca (o animal entregue em pagamento) passa por aqui também.
                SaidaDoRebanho::fecharProtocolos(array_map('intval', $idsVendidos), $diaDaVenda, 'venda', $venda->id);

                $this->registrarEvento('venda_concluida', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'venda_concluida', 'venda_id' => $venda->id, 'fazenda_id' => $fazendaId,
                ], $usuarioId);

                return [
                    'reenvio_detectado' => false,
                    'venda' => $venda,
                    'ids_vendidos' => $idsVendidos,
                    'cpv' => $cpv,
                    'deducao_fiscal' => $deducaoFiscal,
                    'fiscal_e_premissa' => $ehPremissa,
                    'receita_liquida' => $receitaLiquida,
                ];
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                return ['reenvio_detectado' => true, 'venda' => Venda::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->firstOrFail()];
            }
            throw $e;
        }
    }

    /**
     * Correção do fato Venda (VERTICAL-VENDA.md §3c / INV-026). NUNCA faz
     * UPDATE na versão corrigida — cria um novo registro que a referencia.
     *
     * Decisões do produtor (28/10/2026, VERTICAL-VENDA.md §12): corrigir é
     * consertar um erro de registro (V1) — a venda passa a valer uma vez só,
     * pela versão atual, na mesma data real da venda, e a Carteira recebe só
     * a diferença (LancamentoService). Correções encadeiam (V2): só a versão
     * atual pode ser corrigida, e a correção simultânea da mesma versão é
     * recusada.
     *
     * Revisão adversarial (26/08/2026): $novosAnimalIds só pode REMOVER
     * animais da versão corrigida, nunca introduzir um id que ela nunca teve
     * — VERTICAL-VENDA.md §3c/Caso B só descreve correção como redução
     * (28→26), nunca expansão, e um id não pertencente à venda nunca passou
     * por nenhuma checagem de disponibilidade/Fazenda. Aceitar isso sem
     * validar permitia "anexar" um animal de qualquer Fazenda a uma correção
     * sem nunca tocar o registro real desse animal.
     */
    public function corrigir(int $usuarioId, int $vendaId, array $novosAnimalIds, float $novoValorBruto, string $chaveIdempotencia, ?string $quemPagaImposto = null): array
    {
        // Gate de Decisão de Domínio do Vertical Compra (27/08/2026) —
        // mesma correção simétrica de registrar().
        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        // DA12, INV-029: a venda que não existe e a de outra fazenda recebem a mesma recusa igual do Acesso.
        $versao = Venda::find($vendaId);
        app(Acesso::class)->garantirOperarRegistro($usuarioId, $versao?->fazenda_id);
        $fazendaId = $versao->fazenda_id;
        $idsDaVersao = $versao->animal_ids;

        // Reenvio vem antes da checagem de versão atual: a versão já foi
        // corrigida justamente por este mesmo pedido.
        if ($existente = $this->correcaoDaChave($fazendaId, $chaveIdempotencia, $versao)) {
            return ['reenvio_detectado' => true, 'venda' => $existente, 'correcao' => $existente];
        }

        // O horário da fazenda (DAr13) é leitura comum: lido antes da transação e das travas.
        $horario = HojeDaFazenda::de($fazendaId);

        $this->conferirPedidoDeCorrecao($versao, $horario, $novosAnimalIds, $novoValorBruto, $quemPagaImposto);

        $idsQueSaem = array_values(array_diff($idsDaVersao, $novosAnimalIds));
        // LC20: as etapas fechadas pela venda têm o id da raiz da cadeia; lido aqui, fora da transação (a cadeia não muda).
        $raizId = $this->raizDaCadeia($versao)->id;

        try {
            return DB::transaction(function () use ($usuarioId, $versao, $fazendaId, $idsDaVersao, $idsQueSaem, $novosAnimalIds, $novoValorBruto, $chaveIdempotencia, $horario, $raizId, $quemPagaImposto) {
                // V2 — duas correções simultâneas da mesma versão: a segunda
                // espera este lock, vê a primeira e é recusada. O UNIQUE em
                // vendas.venda_original_id é a última barreira.
                Venda::whereKey($versao->id)->lockForUpdate()->first();

                // C6 (DE10) — o reenvio simultâneo: a correção de mesma chave já pode ter sido gravada entre a conferência de
                // fora e esta trava. Reconhece o registro, com trava, antes de qualquer recusa (molde do `registrar`).
                if ($concorrente = Venda::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->lockForUpdate()->first()) {
                    $this->conferirCorrecaoDaChave($concorrente, $versao);

                    return ['reenvio_detectado' => true, 'venda' => $concorrente, 'correcao' => $concorrente];
                }

                $this->garantirVersaoAtual($versao, $horario, 'corrigir');

                // E4-A1.09b (D1, QL3 A): só se corrige a venda recebida inteira, em dinheiro, no dia dela. A cadeia inteira é
                // travada na ordem do `anular` (as obrigações em ordem de id, depois as parcelas em ordem de id), e a recusa
                // vem antes de qualquer efeito.
                $versoesIds = $this->idsDaCadeia($versao);
                $obrigacoes = ObrigacaoFinanceira::whereIn('venda_id', $versoesIds)->orderBy('id')->lockForUpdate()->get();
                $parcelas = FormaPagamento::whereIn('obrigacao_financeira_id', $obrigacoes->pluck('id')->all())->orderBy('id')->lockForUpdate()->get();
                $this->recusarSeNaoRecebidaInteiraNoDia($obrigacoes, $parcelas, $versoesIds, $versao->data_venda->toDateString());

                // DA2 — o custo de cada animal gravado na versão que está
                // sendo corrigida; nunca a média da venda.
                $custosDaVersao = DB::table('venda_animal')
                    ->where('venda_id', $versao->id)
                    ->pluck('custo', 'animal_id')
                    ->map(fn ($c) => $c === null ? null : round((float) $c, 2))
                    ->all();
                // A marca "o custo era a média do lote" (venda antiga, DA11) passa para a
                // versão nova junto com o custo, que continua sendo esse mesmo número.
                $marcasDaVersao = DB::table('venda_animal')
                    ->where('venda_id', $versao->id)
                    ->pluck('custo_era_media_do_lote', 'animal_id')
                    ->map(fn ($m) => (bool) $m)
                    ->all();
                foreach ($idsDaVersao as $idDaVersao) {
                    if (($custosDaVersao[$idDaVersao] ?? null) === null) {
                        throw new DomainException("Venda #{$versao->id} sem o custo gravado do animal {$idDaVersao}: a correção não pode calcular o CPV.");
                    }
                }

                if ($idsQueSaem) {
                    // bovino-lab/spikes/007-concorrencia-real-mysql/run_correcao.php,
                    // Ataque F — confirmado por execução real: sem o filtro
                    // por status, duas correções concorrentes devolvendo o
                    // MESMO animal creditavam o lote duas vezes (INV-001
                    // violado — o lote passava a "ter" um animal a mais do
                    // que fisicamente existe). Espelha o filtro que
                    // registrar() já usa pro caminho inverso (vender).
                    // Agora pela `Travas::animais` (só pela chave, em ordem de id); a fazenda e o `status` se conferem em PHP.
                    $animaisQueVoltam = Animal::hydrate(
                        app(Travas::class)->animais(array_map('intval', $idsQueSaem))
                            ->filter(fn ($a) => (int) $a->fazenda_id === $fazendaId && $a->status === 'vendido')->map(fn ($a) => (array) $a)->values()->all()
                    );

                    // DAp13: o devolvido volta ao último piquete. Os piquetes deles são travados em
                    // ordem de id e o arquivado_em é conferido sob a trava, antes de mudar qualquer
                    // linha: nenhum animal ativo fica num piquete arquivado.
                    $piquetesDeVolta = Piquete::whereIn('id', $animaisQueVoltam->pluck('piquete_id')->filter()->unique()->all())
                        ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                    foreach ($animaisQueVoltam->sortBy('id') as $animal) {
                        $piquete = $piquetesDeVolta->get($animal->piquete_id);
                        if ($piquete !== null && $piquete->arquivado_em !== null) {
                            throw new DomainException(RotuloDoAnimal::de($animal->sexo, $animal->categoria, (int) $animal->id, true).' volta para o '.PiqueteNaFrase::de($piquete->nome).', que está arquivado: reative o '.PiqueteNaFrase::de($piquete->nome).' antes de corrigir a venda.');
                        }
                        // RB6 (LC2.6): o brinco que outro animal ativo tomou enquanto este estava fora recusa a correção inteira.
                        Identificacao::conferirVolta($fazendaId, $animal);
                    }
                    Identificacao::conferirVoltaJunta($animaisQueVoltam->sortBy('id'));
                }

                // DQ10: a trava do Responsável Fiscal e a taxa do dia da venda, depois dos animais e dos piquetes e antes da
                // primeira gravação.
                $taxaDoDia = $this->taxaDoDiaTravada($fazendaId, $versao->data_venda->toDateString());

                if ($idsQueSaem) {
                    foreach ($animaisQueVoltam as $animal) {
                        $animal->update(['status' => 'ativo', 'data_saida' => null]);
                    }

                    // LC20: o animal que volta reabre as etapas que a venda fechou, só as dele. A correção só tira animais da
                    // venda (nunca põe um novo), então não há o que fechar nela: o `fecharProtocolos` é só do registrar.
                    SaidaDoRebanho::reabrirProtocolos('venda', $raizId, $animaisQueVoltam->pluck('id')->map(fn ($id) => (int) $id)->all());
                }

                $imposto = $this->calcularImposto($taxaDoDia, $novoValorBruto, $quemPagaImposto ?? $versao->quem_paga_imposto ?? 'vendedor');
                [$deducaoFiscal, $ehPremissa, $taxaAplicada] = [$imposto['imposto'], $imposto['premissa'], $imposto['taxa']];
                $valorAReceber = $imposto['valor_a_receber'];
                $novoCpv = round(array_sum(array_map(fn (int $id) => $custosDaVersao[$id], $novosAnimalIds)), 2);
                $novaReceitaLiquida = round($novoValorBruto - $novoCpv - $deducaoFiscal, 2);

                // V1 (28/10/2026) — a correção conserta o registro de uma
                // venda que aconteceu numa data real: a versão nova mantém
                // essa data (INV-008). O momento da correção fica em
                // created_at. Substitui a regra de 04/09 (GATE-DECISAO-
                // DOMINIO-DATA-HORA.md), que datava a correção pelo clique.
                $correcao = Venda::create([
                    'fazenda_id' => $fazendaId,
                    'venda_original_id' => $versao->id,
                    'chave_idempotencia' => $chaveIdempotencia,
                    'animal_ids' => $novosAnimalIds,
                    'data_venda' => $versao->data_venda,
                    'valor_bruto' => $novoValorBruto,
                    'cpv' => $novoCpv,
                    'deducao_fiscal' => $deducaoFiscal,
                    'fiscal_e_premissa' => $ehPremissa,
                    'receita_liquida' => $novaReceitaLiquida,
                    'quem_paga_imposto' => $imposto['quem_paga_imposto'],
                ]);

                // SCHEMA-CONTRATO-CONFIGURACAO-FISCAL.md §4 — a correção é
                // seu próprio fato (INV-026), ganha seu próprio
                // LancamentoFiscal, igual a registrar(). INV-061.
                LancamentoFiscal::create([
                    'venda_id' => $correcao->id,
                    'deducao_fiscal' => $deducaoFiscal,
                    'taxa_aplicada' => $taxaAplicada,
                    'fiscal_e_premissa' => $ehPremissa,
                    'data_lancamento' => $versao->data_venda,
                ]);

                // SCHEMA-CONTRATO-INTELIGENCIA-MERCADO.md §5 — a correção é sua
                // própria linha (INV-026), então ganha sua própria pivot
                // venda_animal, igual a registrar(). Sem isso, a query de
                // cotações (que passa a ignorar o original já corrigido) ficaria
                // sem nenhuma linha pra esta venda.
                $correcao->animais()->attach(
                    collect($novosAnimalIds)->mapWithKeys(fn (int $id) => [$id => ['custo' => $custosDaVersao[$id], 'custo_era_media_do_lote' => $marcasDaVersao[$id] ?? false]])->all()
                );

                // Mesmo padrão de registrar() — a correção é um novo fato
                // (venda imutável, INV-026), então ganha sua própria
                // Obrigação Financeira refletindo o valor bruto corrigido,
                // nunca uma atualização da obrigação da versão anterior. A
                // venda vale pela versão atual (Venda::atuais()); na Carteira,
                // o lançamento desta forma é só a diferença (V1).
                $novaObrigacao = ObrigacaoFinanceira::create([
                    'fazenda_id' => $fazendaId,
                    'venda_id' => $correcao->id,
                    'direcao' => 'a_receber',
                    'valor' => $valorAReceber,
                ]);

                $this->criarFormaPagamentoAVista($novaObrigacao, $valorAReceber, $versao->data_venda->toDateString(), $usuarioId);

                $this->registrarEvento('venda_corrigida', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'venda_corrigida', 'venda_original_id' => $versao->id,
                    'correcao_id' => $correcao->id, 'fazenda_id' => $fazendaId,
                ], $usuarioId);

                return [
                    'reenvio_detectado' => false,
                    'venda' => $correcao,
                    'correcao' => $correcao,
                    'venda_original_id' => $versao->id,
                    'ids_que_saem' => $idsQueSaem,
                    'novo_cpv' => $novoCpv,
                    'nova_deducao_fiscal' => $deducaoFiscal,
                    'nova_receita_liquida' => $novaReceitaLiquida,
                ];
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                $existente = $this->correcaoDaChave($fazendaId, $chaveIdempotencia, $versao);
                if ($existente) {
                    return ['reenvio_detectado' => true, 'venda' => $existente, 'correcao' => $existente];
                }
                // UNIQUE em venda_original_id: outra correção da mesma versão
                // entrou primeiro (V2).
                $this->garantirVersaoAtual($versao, $horario, 'corrigir');
                // O UNIQUE do brinco pegou o que a conferência não viu (LC2.6): a mesma frase.
                foreach (DB::table('animais')->whereIn('id', array_map('intval', $idsQueSaem))->whereNotNull('identificacao')->orderBy('id')->get(['id', 'sexo', 'categoria', 'identificacao']) as $a) {
                    Identificacao::conferirVolta($fazendaId, $a);
                }
            }
            throw $e;
        }
    }

    /**
     * A prévia da Nova venda (INV-020, DQ10): só lê, com as recusas e o cálculo do `registrar`, sem gravar e sem travar.
     *
     * @param  array<int, int>  $animalIds
     * @return array<string, mixed>
     */
    public function previa(int $usuarioId, int $fazendaId, array $animalIds, float $valorBruto, string $dataVenda, ?string $quemPagaImposto = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        $this->conferirQuemPaga($quemPagaImposto);
        if ($valorBruto <= 0) {
            throw new DomainException("Venda exige valor maior que zero (recebido: {$valorBruto}).");
        }
        $dia = DiaDoNegocio::conferir($dataVenda, HojeDaFazenda::de($fazendaId));

        $linhas = DB::table('animais')->whereIn('id', array_map('intval', $animalIds))->orderBy('id')->get()
            ->filter(fn ($a) => (int) $a->fazenda_id === $fazendaId && $a->status === 'ativo')->values();
        if ($linhas->count() !== count($animalIds)) {
            throw new DomainException('Um ou mais animais pedidos não pertencem a esta Fazenda ou já não estão ativos — nenhum efeito parcial aplicado.');
        }
        ReservaDeVenda::conferir($linhas);
        PendenciasDoRebanho::recusarCustoPendente($fazendaId, $linhas, self::CUSTO_PENDENTE_SEM_VALOR, self::CUSTO_PENDENTE_COM_VALOR);
        PresencaNoRebanho::conferirSaida($linhas, $dia);

        $cpv = 0.0;
        foreach ($linhas as $linha) {
            if ($linha->custo_aquisicao === null) {
                throw new DomainException("Animal {$linha->id} sem custo de aquisição: a venda não pode calcular o CPV.");
            }
            $cpv += round((float) $linha->custo_aquisicao, 2);
        }

        return $this->apresentarPrevia(round($cpv, 2), $valorBruto, $this->calcularImposto(TaxaDaVenda::em($fazendaId, $dia), $valorBruto, $quemPagaImposto));
    }

    /**
     * A prévia da Corrigir venda: as recusas e o cálculo do `corrigir`, sem gravar e sem travar. O dia é o da venda, e sem
     * "quem paga" no pedido vale o da versão que se corrige.
     *
     * @param  array<int, int>  $novosAnimalIds
     * @return array<string, mixed>
     */
    public function previaDaCorrecao(int $usuarioId, int $vendaId, array $novosAnimalIds, float $novoValorBruto, ?string $quemPagaImposto = null): array
    {
        $versao = Venda::find($vendaId);
        app(Acesso::class)->garantirOperarRegistro($usuarioId, $versao?->fazenda_id);
        $fazendaId = (int) $versao->fazenda_id;
        $this->conferirPedidoDeCorrecao($versao, HojeDaFazenda::de($fazendaId), $novosAnimalIds, $novoValorBruto, $quemPagaImposto);

        $versoesIds = $this->idsDaCadeia($versao);
        $obrigacoes = ObrigacaoFinanceira::whereIn('venda_id', $versoesIds)->orderBy('id')->get();
        $parcelas = FormaPagamento::whereIn('obrigacao_financeira_id', $obrigacoes->pluck('id')->all())->orderBy('id')->get();
        $this->recusarSeNaoRecebidaInteiraNoDia($obrigacoes, $parcelas, $versoesIds, $versao->data_venda->toDateString());

        $custos = DB::table('venda_animal')->where('venda_id', $versao->id)->pluck('custo', 'animal_id');
        $cpv = 0.0;
        foreach ($novosAnimalIds as $id) {
            if (($custos[$id] ?? null) === null) {
                throw new DomainException("Venda #{$versao->id} sem o custo gravado do animal {$id}: a correção não pode calcular o CPV.");
            }
            $cpv += round((float) $custos[$id], 2);
        }

        $imposto = $this->calcularImposto(
            TaxaDaVenda::em($fazendaId, $versao->data_venda->toDateString()), $novoValorBruto, $quemPagaImposto ?? $versao->quem_paga_imposto ?? 'vendedor'
        );

        return $this->apresentarPrevia(round($cpv, 2), $novoValorBruto, $imposto);
    }

    /**
     * @param  array{imposto: float, premissa: bool, taxa: ?float, quem_paga_imposto: string, valor_a_receber: float}  $imposto
     * @return array<string, mixed>
     */
    private function apresentarPrevia(float $cpv, float $valorBruto, array $imposto): array
    {
        $dinheiro = fn (float $valor) => number_format($valor, 2, '.', '');

        return [
            'custo' => $dinheiro($cpv),
            'taxa' => $imposto['taxa'] === null ? null : number_format($imposto['taxa'], 4, '.', ''),
            'fiscal_e_premissa' => $imposto['premissa'],
            'imposto' => $dinheiro($imposto['imposto']),
            'receita_liquida' => $dinheiro(round($valorBruto - $cpv - $imposto['imposto'], 2)),
            'quem_paga_imposto' => $imposto['quem_paga_imposto'],
            'valor_a_receber' => $dinheiro($imposto['valor_a_receber']),
        ];
    }

    /**
     * As recusas do pedido de correção que não dependem de trava. Servem ao `corrigir` e à prévia dele.
     *
     * @param  array<int, int>  $novosAnimalIds
     */
    private function conferirPedidoDeCorrecao(Venda $versao, HojeDaFazenda $horario, array $novosAnimalIds, float $novoValorBruto, ?string $quemPagaImposto): void
    {
        $idsDaVersao = $versao->animal_ids;
        $this->conferirQuemPaga($quemPagaImposto);

        $this->recusarVendaDoMarketplace($versao);
        $this->recusarVendaDeTroca($versao, anular: false);
        $this->recusarSeAnulada($versao, $horario);

        if ($novoValorBruto <= 0) {
            throw new DomainException("Correção de venda exige valor maior que zero (recebido: {$novoValorBruto}).");
        }

        if (empty($novosAnimalIds)) {
            throw new DomainException('A correção mantém ao menos 1 animal na venda.');
        }

        if (array_diff($novosAnimalIds, $idsDaVersao)) {
            throw new DomainException(
                'Correção só pode remover animais da venda, nunca incluir um animal que não fazia parte dela.'
            );
        }

        $this->garantirVersaoAtual($versao, $horario, 'corrigir');

        // GT1: a venda da GTA só corrige o valor; tirar animal é pela GTA.
        $mesmosAnimais = array_map('intval', $novosAnimalIds);
        $dosAnimais = array_map('intval', $idsDaVersao);
        sort($mesmosAnimais);
        sort($dosAnimais);
        if ($mesmosAnimais !== $dosAnimais) {
            $this->recusarVendaDaGta($versao);
        }
    }

    /**
     * Anular a venda (DE10, DP2, LC16, LC19, LC20, LC21). A venda que não aconteceu: cria a versão nova com zero animais e R$ 0,00
     * (`vendas.anulacao`), na data da venda, pelo mesmo caminho da correção (INV-026, V1). Nada gravado muda.
     *
     * Efeitos, numa transação: os animais voltam a `ativo` e ao último piquete (DAp13); as parcelas pendentes de TODAS as versões
     * da cadeia ficam canceladas (`cancelada_em`); as etapas de protocolo que a venda fechou reabrem (`reabrirProtocolos('venda',
     * $raizId)`, DE7/LC20); a anulação ganha o `LancamentoFiscal` de zero e não tem obrigação nem parcela (a guarda DA9 não deixa
     * forma de R$ 0); o evento `venda_anulada` leva a Carteira de volta pelo `LancamentoService::processarAnulacao` (só a diferença).
     *
     * Recusas, todas sem efeito: a venda do Marketplace (CV1) e a da troca (QL2); a anulação (terminal, LC19) e a versão antiga;
     * a parcela de qualquer versão recebida em dia diferente do dia da venda (a paga na data volta pela diferença); o piquete
     * arquivado (LC16).
     *
     * Ordem das travas (DA13: nenhuma trava nova depois do primeiro `registrarEvento`): a versão; a venda de mesma chave (C6, o
     * reenvio simultâneo); as obrigações da cadeia em ordem de id; as parcelas dessas obrigações em ordem de id (a ordem de
     * `liquidar` e `editar`: obrigação, depois parcela); os animais em ordem de id; os piquetes deles em ordem de id; a trava
     * compartilhada da fazenda vem por último, no `registrarEvento`. O estado (paga, cancelada, status, arquivado) se confere sob a trava.
     *
     * @return array{reenvio_detectado: bool, venda: Venda, venda_original_id?: int}
     */
    public function anular(int $usuarioId, int $vendaId, string $chaveIdempotencia): array
    {
        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        // DA12, INV-029: a venda que não existe e a de outra fazenda recebem a mesma recusa igual do Acesso.
        $versao = Venda::find($vendaId);
        app(Acesso::class)->garantirOperarRegistro($usuarioId, $versao?->fazenda_id);
        $fazendaId = (int) $versao->fazenda_id;

        // C6: o reenvio vem antes de qualquer recusa (a versão já foi substituída justamente por este pedido).
        if ($existente = $this->anulacaoDaChave($fazendaId, $chaveIdempotencia, $versao)) {
            return ['reenvio_detectado' => true, 'venda' => $existente, 'venda_original_id' => $existente->venda_original_id];
        }

        $horario = HojeDaFazenda::de($fazendaId);

        $this->recusarVendaDoMarketplace($versao);
        $this->recusarVendaDeTroca($versao, anular: true);
        $this->garantirVersaoAtual($versao, $horario, 'anular');
        $this->recusarVendaDaGta($versao);

        try {
            return DB::transaction(function () use ($usuarioId, $versao, $fazendaId, $chaveIdempotencia, $horario) {
                return $this->anularNaTransacao($usuarioId, $versao, $fazendaId, $chaveIdempotencia, $horario, 'anular a venda');
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                if ($existente = $this->anulacaoDaChave($fazendaId, $chaveIdempotencia, $versao)) {
                    return ['reenvio_detectado' => true, 'venda' => $existente, 'venda_original_id' => $existente->venda_original_id];
                }
                // UNIQUE em venda_original_id: outra correção ou anulação da mesma versão entrou primeiro (V2).
                $this->garantirVersaoAtual($versao, $horario, 'anular');
                // O UNIQUE do brinco pegou o que a conferência não viu (LC2.6): a mesma frase.
                foreach (DB::table('animais')->whereIn('id', array_map('intval', $versao->animal_ids))->whereNotNull('identificacao')->orderBy('id')->get(['id', 'sexo', 'categoria', 'identificacao']) as $a) {
                    Identificacao::conferirVolta($fazendaId, $a);
                }
            }
            throw $e;
        }
    }

    /**
     * O corpo do anular, já dentro da transação (E4-A5.04, LSV9): o `anular` o chama, e o desfazer da conclusão da GTA também, pela
     * `anularPelaGta`, na mesma transação do desfazer. `$desfazendo` é o verbo das frases derivadas ("anular a venda", "desfazer a conclusão").
     *
     * @return array{reenvio_detectado: bool, venda: Venda, venda_original_id: int}
     */
    private function anularNaTransacao(int $usuarioId, Venda $versao, int $fazendaId, string $chaveIdempotencia, HojeDaFazenda $horario, string $desfazendo): array
    {
        // 1. A versão, e o reenvio simultâneo (C6) antes das recusas.
        Venda::whereKey($versao->id)->lockForUpdate()->first();
        if ($concorrente = Venda::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->lockForUpdate()->first()) {
            $this->conferirAnulacaoDaChave($concorrente, $versao);

            return ['reenvio_detectado' => true, 'venda' => $concorrente, 'venda_original_id' => $concorrente->venda_original_id];
        }
        $this->garantirVersaoAtual($versao, $horario, 'anular');

        // 2. A cadeia inteira: as obrigações e as parcelas, em ordem de id.
        $raiz = $this->raizDaCadeia($versao);
        $versoesIds = $this->idsDaCadeia($versao);
        $obrigacoes = ObrigacaoFinanceira::whereIn('venda_id', $versoesIds)->orderBy('id')->lockForUpdate()->get();
        $parcelas = FormaPagamento::whereIn('obrigacao_financeira_id', $obrigacoes->pluck('id')->all())->orderBy('id')->lockForUpdate()->get();

        $diaDaVenda = $versao->data_venda->toDateString();
        $this->recusarSeRecebidaNoutroDia($obrigacoes, $parcelas, $versoesIds, $diaDaVenda, $desfazendo !== 'anular a venda');

        // 3. Os animais e os piquetes (DAp13), conferidos sob a trava antes de mudar qualquer linha.
        $idsDosAnimais = array_map('intval', $versao->animal_ids);
        $linhas = app(Travas::class)->animais($idsDosAnimais);
        foreach ($linhas as $linha) {
            if ((int) $linha->fazenda_id !== $fazendaId || $linha->status !== 'vendido') {
                throw new DomainException("Um ou mais animais da venda #{$versao->id} já não estão vendidos: nenhum efeito foi aplicado.");
            }
        }
        if ($linhas->count() !== count($idsDosAnimais)) {
            throw new DomainException("Um ou mais animais da venda #{$versao->id} não foram achados: nenhum efeito foi aplicado.");
        }
        $piquetes = app(Travas::class)->piquetes($linhas->pluck('piquete_id')->filter()->all());
        foreach ($linhas as $linha) {
            $piquete = $piquetes->get($linha->piquete_id);
            if ($piquete !== null && $piquete->arquivado_em !== null) {
                $nome = PiqueteNaFrase::de($piquete->nome);
                throw new DomainException(RotuloDoAnimal::de($linha->sexo, $linha->categoria, (int) $linha->id, true)." volta para o {$nome}, que está arquivado: reative o {$nome} antes de {$desfazendo}.");
            }
            // RB6 (LC2.6): o brinco que outro animal ativo tomou enquanto este estava fora recusa a anulação inteira.
            Identificacao::conferirVolta($fazendaId, $linha);
        }
        Identificacao::conferirVoltaJunta($linhas);

        // 4. Os efeitos.
        foreach (Animal::whereIn('id', $idsDosAnimais)->orderBy('id')->get() as $animal) {
            $animal->update(['status' => 'ativo', 'data_saida' => null]);
        }
        foreach ($parcelas as $parcela) {
            if ($parcela->pago_em === null && $parcela->cancelada_em === null) {
                $parcela->update(['cancelada_em' => now()]);
            }
        }
        SaidaDoRebanho::reabrirProtocolos('venda', (int) $raiz->id);

        // Imposto zero: só a taxa e a premissa do dia, em leitura comum (depois da primeira gravação, nenhuma trava nova).
        ['premissa' => $ehPremissa, 'taxa' => $taxaAplicada] = $this->calcularImposto(TaxaDaVenda::em($fazendaId, $diaDaVenda), 0.0, $versao->quem_paga_imposto);
        $anulacao = Venda::create([
            'fazenda_id' => $fazendaId,
            'venda_original_id' => $versao->id,
            'chave_idempotencia' => $chaveIdempotencia,
            'animal_ids' => [],
            'data_venda' => $versao->data_venda,
            'valor_bruto' => 0,
            'cpv' => 0,
            'deducao_fiscal' => 0,
            'fiscal_e_premissa' => $ehPremissa,
            'receita_liquida' => 0,
            'quem_paga_imposto' => $versao->quem_paga_imposto,
            'anulacao' => true,
        ]);

        // O fato fiscal da anulação é seu próprio fato (INV-026, INV-061): imposto zero, que fecha o da versão atual.
        LancamentoFiscal::create([
            'venda_id' => $anulacao->id,
            'deducao_fiscal' => 0,
            'taxa_aplicada' => $taxaAplicada,
            'fiscal_e_premissa' => $ehPremissa,
            'data_lancamento' => $versao->data_venda,
        ]);

        // 5. O evento, por último (DA13): a Carteira lança só a diferença, na data da venda.
        $this->registrarEvento('venda_anulada', $fazendaId, $chaveIdempotencia, [
            'tipo' => 'venda_anulada', 'venda_original_id' => $versao->id,
            'anulacao_id' => $anulacao->id, 'fazenda_id' => $fazendaId,
        ], $usuarioId);

        return ['reenvio_detectado' => false, 'venda' => $anulacao, 'venda_original_id' => $versao->id];
    }

    /**
     * A anulação da venda da GTA, para o desfazer da conclusão (E4-A5.04, LSV9): o caminho de dentro do `anular`, sem a recusa da venda
     * da GTA, sem o `Acesso` de novo e com o `HojeDaFazenda` que o chamador criou antes da transação. Roda na transação do desfazer
     * (quem chama já a abriu e já travou a GTA). As recusas são as do anular, com o verbo "desfazer a conclusão".
     *
     * @return array{reenvio_detectado: bool, venda: Venda, venda_original_id: int}
     */
    public function anularPelaGta(int $usuarioId, int $vendaId, string $chaveIdempotencia, HojeDaFazenda $horario): array
    {
        $versao = Venda::findOrFail($vendaId);
        $this->garantirVersaoAtual($versao, $horario, 'anular');

        return $this->anularNaTransacao($usuarioId, $versao, (int) $versao->fazenda_id, $chaveIdempotencia, $horario, 'desfazer a conclusão');
    }

    /**
     * O reenvio do anular: a venda de mesma chave tem de ser uma anulação, e da MESMA venda (a mesma cadeia), senão a chave é de
     * outra operação e o pedido é recusado sem efeito (achado da revisão do pacote 1).
     */
    private function anulacaoDaChave(int $fazendaId, string $chave, Venda $versao): ?Venda
    {
        $existente = Venda::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente !== null) {
            $this->conferirAnulacaoDaChave($existente, $versao);
        }

        return $existente;
    }

    /**
     * O reenvio do corrigir: a venda de mesma chave tem de ser uma correção, e da MESMA cadeia, senão a chave é de outra operação
     * (de uma venda, de uma anulação ou de outra cadeia) e o pedido é recusado sem efeito (E4-A2.10, ponto 3).
     */
    private function correcaoDaChave(int $fazendaId, string $chave, Venda $versao): ?Venda
    {
        $existente = Venda::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente !== null) {
            $this->conferirCorrecaoDaChave($existente, $versao);
        }

        return $existente;
    }

    private function conferirCorrecaoDaChave(Venda $existente, Venda $versao): void
    {
        if ($existente->anulacao || $existente->venda_original_id === null || $this->raizDaCadeia($existente)->id !== $this->raizDaCadeia($versao)->id) {
            throw new DomainException('A chave de reenvio já pertence a outra venda: nenhum efeito aplicado.');
        }
    }

    private function conferirAnulacaoDaChave(Venda $existente, Venda $versao): void
    {
        if (! $existente->anulacao || $this->raizDaCadeia($existente)->id !== $this->raizDaCadeia($versao)->id) {
            throw new DomainException('A chave de reenvio já pertence a outra venda: nenhum efeito aplicado.');
        }
    }

    /** A cadeia da venda, da raiz até a versão atual (ids em ordem). */
    private function idsDaCadeia(Venda $versao): array
    {
        $ids = [(int) $this->raizDaCadeia($versao)->id];
        while (($proxima = Venda::where('venda_original_id', end($ids))->value('id')) !== null) {
            $ids[] = (int) $proxima;
        }

        return $ids;
    }

    /**
     * As parcelas de cada versão da cadeia, na ordem da conta (por vencimento, depois id), com a posição (1, 2, ...) que a frase
     * usa: a "Nª parcela" é a posição na conta, nunca o nome (LC4). Serve ao anular e ao corrigir.
     *
     * @param  Collection<int, ObrigacaoFinanceira>  $obrigacoes
     * @param  Collection<int, FormaPagamento>  $parcelas
     * @param  array<int, int>  $versoesIds  da raiz até a versão atual
     * @return list<array{0: int, 1: FormaPagamento}>
     */
    private function parcelasNaOrdemDaConta($obrigacoes, $parcelas, array $versoesIds): array
    {
        $saida = [];
        foreach ($versoesIds as $versaoId) {
            $obrigacao = $obrigacoes->firstWhere('venda_id', $versaoId);
            if ($obrigacao === null) {
                continue;
            }
            $daConta = $parcelas->where('obrigacao_financeira_id', $obrigacao->id)
                ->sortBy(fn (FormaPagamento $f) => [$f->vencimento?->format('Y-m-d') ?? '', $f->id])->values();
            foreach ($daConta as $posicao => $parcela) {
                $saida[] = [$posicao + 1, $parcela];
            }
        }

        return $saida;
    }

    /**
     * DE10: a parcela recebida em dia diferente do dia da venda, ou recebida com animal em qualquer dia, em qualquer versão da
     * cadeia, segura o anular. A paga em dinheiro no dia da venda (a "à vista" criada com ela) não segura e volta pela diferença da Carteira. A "Nª parcela" é a posição na conta
     * (por vencimento, depois id), nunca o nome (LC4).
     *
     * @param  Collection<int, ObrigacaoFinanceira>  $obrigacoes
     * @param  Collection<int, FormaPagamento>  $parcelas
     * @param  array<int, int>  $versoesIds  da raiz até a versão atual
     */
    private function recusarSeRecebidaNoutroDia($obrigacoes, $parcelas, array $versoesIds, string $diaDaVenda, bool $pelaGta = false): void
    {
        foreach ($this->parcelasNaOrdemDaConta($obrigacoes, $parcelas, $versoesIds) as [$posicao, $parcela]) {
            // A paga com animal (`especie`) segura em qualquer dia, inclusive o da venda: o animal recebido não volta com a venda.
            if ($parcela->pago_em !== null && ($parcela->pago_em->toDateString() !== $diaDaVenda || $parcela->meio_liquidacao === 'especie')) {
                if ($pelaGta) {
                    // Desenho 14: a recusa do desfazer da conclusão da GTA, com o fato da parcela para o atalho da tela.
                    throw new RecusaPorFato(
                        "Não dá para desfazer: a venda desta GTA tem a {$posicao}ª parcela recebida em ".$parcela->pago_em->format('d/m/Y').'.',
                        ['tipo' => 'forma_pagamento', 'id' => (int) $parcela->id, 'animal_id' => null, 'data' => $parcela->pago_em->toDateString()],
                    );
                }
                $valor = number_format((float) ($parcela->valor_liquidado_reais ?? $parcela->valor), 2, ',', '.');
                throw new DomainException("Não dá para anular: a {$posicao}ª parcela, de R$ {$valor}, foi recebida em ".$parcela->pago_em->format('d/m/Y').'. A volta de uma venda que aconteceu é uma devolução, que ainda não existe.');
            }
        }
    }

    /**
     * E4-A1.09b (D1, QL3 A, 12/12/2026): a correção cria a versão nova "à vista, recebida no dia da venda" (V1), então só se corrige
     * a venda recebida inteira, em dinheiro, no dia dela. A parcela não cancelada de qualquer versão da cadeia que está a receber,
     * foi recebida noutro dia, foi recebida com animal ou é em arroba recusa a correção, sem efeito (nada foi gravado quando a recusa
     * sai). A paga no dia da venda, em dinheiro, não segura. A "Nª parcela" é a posição na conta (LC4), como no `recusarSeRecebidaNoutroDia`.
     *
     * @param  Collection<int, ObrigacaoFinanceira>  $obrigacoes
     * @param  Collection<int, FormaPagamento>  $parcelas
     * @param  array<int, int>  $versoesIds  da raiz até a versão atual
     */
    private function recusarSeNaoRecebidaInteiraNoDia($obrigacoes, $parcelas, array $versoesIds, string $diaDaVenda): void
    {
        $regra = 'Só se corrige a venda recebida inteira no dia dela';
        foreach ($this->parcelasNaOrdemDaConta($obrigacoes, $parcelas, $versoesIds) as [$posicao, $parcela]) {
            if ($parcela->cancelada_em !== null) {
                continue;
            }
            if ($parcela->unidade === 'arroba') {
                $arrobas = rtrim(rtrim(number_format((float) $parcela->valor, 2, ',', '.'), '0'), ',');
                throw new DomainException("Não dá para corrigir: a {$posicao}ª parcela, de {$arrobas} arrobas, é em arroba. {$regra}, em dinheiro: para mudar esta, anule a venda e lance de novo.");
            }
            $valor = number_format((float) ($parcela->valor_liquidado_reais ?? $parcela->valor), 2, ',', '.');
            if ($parcela->pago_em === null) {
                throw new DomainException("Não dá para corrigir: a {$posicao}ª parcela, de R$ {$valor}, ainda não foi recebida. {$regra}: para mudar esta, anule a venda e lance de novo.");
            }
            if ($parcela->pago_em->toDateString() !== $diaDaVenda) {
                throw new DomainException("Não dá para corrigir: a {$posicao}ª parcela, de R$ {$valor}, foi recebida em ".$parcela->pago_em->format('d/m/Y').". {$regra}: desfaça esse recebimento, anule a venda e lance de novo.");
            }
            if ($parcela->meio_liquidacao === 'especie') {
                throw new DomainException("Não dá para corrigir: a {$posicao}ª parcela, de R$ {$valor}, foi recebida com um animal. {$regra}, em dinheiro: desfaça esse recebimento, anule a venda e lance de novo.");
            }
        }
    }

    /**
     * DA30 (1d, 01/12/2026) — a venda que nasceu de pagamento com animal não se
     * corrige nem se anula por aqui. Corrigir só a venda desligaria o valor dela
     * do valor da troca e da diferença já criada, e a Carteira lançaria como
     * recebido o que não entrou. A regra é a da DA19 (a mesma do
     * DetalheNegocioService): a chave da RAIZ da cadeia é
     * forma-pagamento-<id>:especie (ou `:pagamento-<n>:especie`) E a parcela <id>
     * é da mesma fazenda, foi paga em espécie e o animal dela está na venda. A
     * venda direta enviada à mão com essa chave (parcela paga em dinheiro)
     * continua corrigível. Mudar uma regra é mudar a outra. A mesma detecção do
     * `DesfazerPagamentoService`, que desfaz a troca pelo pagamento (DF3).
     *
     * QL2 (12/12/2026): o anular nasce com a frase nova (opção A); o corrigir
     * mantém a de hoje até o produtor responder.
     */
    private function recusarVendaDeTroca(Venda $versao, bool $anular): void
    {
        $raiz = $this->raizDaCadeia($versao);

        if (! preg_match('/^forma-pagamento-(\d+)(?::pagamento-\d+)?:especie$/', (string) $raiz->chave_idempotencia, $achado)) {
            return;
        }

        $parcela = FormaPagamento::with('obrigacaoFinanceira')->find((int) $achado[1]);
        if ($parcela === null
            || $parcela->obrigacaoFinanceira->fazenda_id !== $raiz->fazenda_id
            || $parcela->meio_liquidacao !== 'especie'
            || $parcela->animal_id === null
            || ! in_array($parcela->animal_id, $raiz->animal_ids, true)) {
            return;
        }

        throw new DomainException($anular
            ? "A venda #{$versao->id} é o animal entregue em pagamento de '{$parcela->nome}' e não se corrige nem se anula: para voltar atrás, desfaça o pagamento de '{$parcela->nome}'."
            : "A venda #{$versao->id} é o animal entregue em pagamento de '{$parcela->nome}' e não se corrige: a troca é definitiva, como qualquer liquidação.");
    }

    /**
     * DE10, GT1 (DE18): a venda que nasceu da conclusão de uma GTA só tem o "Corrigir o valor": o anular e o corrigir dos animais
     * são recusados e mandam abrir a GTA. A GTA da venda se acha pela chave da RAIZ da cadeia (`{chave da GTA}:venda`, ou `:venda-2`
     * depois do desfazer), na mesma fazenda.
     */
    private function recusarVendaDaGta(Venda $versao): void
    {
        $raiz = $this->raizDaCadeia($versao);
        if (! preg_match('/^(.+):venda(?:-2)?$/s', (string) $raiz->chave_idempotencia, $achado)) {
            return;
        }

        $gta = DB::table('gtas')->where('fazenda_id', $raiz->fazenda_id)->where('chave_idempotencia', $achado[1])->first(['data_emissao']);
        if ($gta === null) {
            return;
        }

        throw new DomainException('Feita pela GTA de '.Carbon::parse((string) $gta->data_emissao)->format('d/m/Y').': para tirar animais ou desfazer, abra a GTA.');
    }

    /** CV1 (DE10) — a venda do Marketplace (a raiz da cadeia tem negociação) não se corrige nem se anula por aqui. */
    private function recusarVendaDoMarketplace(Venda $versao): void
    {
        if (DB::table('negociacoes')->where('venda_id', $this->raizDaCadeia($versao)->id)->exists()) {
            throw new DomainException('Feita no Marketplace: não se corrige nem se anula por aqui.');
        }
    }

    private function raizDaCadeia(Venda $versao): Venda
    {
        $raiz = $versao;
        while ($raiz->venda_original_id !== null) {
            $raiz = Venda::findOrFail($raiz->venda_original_id);
        }

        return $raiz;
    }

    /**
     * LC19 — a anulação é terminal: anular ou corrigir a anulação, ou uma versão cuja substituta (em qualquer ponto da cadeia
     * para baixo) é a anulação, recusa com a data da anulação.
     */
    private function recusarSeAnulada(Venda $versao, HojeDaFazenda $horario): void
    {
        $atual = $versao;
        while (true) {
            if ($atual->anulacao) {
                throw new DomainException('Esta venda já foi anulada em '.Carbon::createFromFormat('!Y-m-d', $horario->diaDe($atual->created_at))->format('d/m/Y').'.');
            }
            // A venda da troca desfeita pelo desfazer do pagamento (DF3) não se anula nem se corrige: ela já não
            // vale. Sem isto, o pedido caía na recusa genérica dos animais que já não estão vendidos.
            $desfeita = Desfazer::where('fazenda_id', $atual->fazenda_id)->where('tipo', 'venda')->where('registro_id', $atual->id)->first();
            if ($desfeita !== null) {
                throw new DomainException('Esta venda já foi desfeita em '.Carbon::createFromFormat('!Y-m-d', $horario->diaDe($desfeita->created_at))->format('d/m/Y').'.');
            }
            $seguinte = Venda::where('venda_original_id', $atual->id)->first();
            if ($seguinte === null) {
                return;
            }
            $atual = $seguinte;
        }
    }

    // V2 (28/10/2026) — só a versão atual de uma venda pode ser corrigida (ou anulada);
    // corrigir de novo é sempre sobre a correção mais recente. A anulação é terminal (LC19).
    private function garantirVersaoAtual(Venda $versao, HojeDaFazenda $horario, string $verbo = 'corrigir'): void
    {
        $this->recusarSeAnulada($versao, $horario);

        $substituta = Venda::where('venda_original_id', $versao->id)->first();
        if ($substituta) {
            $acao = $verbo === 'anular' ? 'anular' : 'corrigir';
            throw new DomainException("Esta venda acabou de ser corrigida (pela venda #{$substituta->id}). Abra a venda de novo para {$acao} a versão atual.");
        }
    }

    /** DQ10: trava a linha do Responsável Fiscal e lê a taxa do dia depois dela. Só dentro de uma transação. */
    private function taxaDoDiaTravada(int $fazendaId, string $dia): ?TaxaDaVendaHistorico
    {
        app(Travas::class)->responsavelFiscal($fazendaId);

        return TaxaDaVenda::em($fazendaId, $dia, atual: true);
    }

    /**
     * O imposto da venda (IM1, IM2): o mesmo cálculo para o registrar, o corrigir e as duas prévias (INV-020). A taxa é a do dia
     * da venda; sem linha no histórico, imposto zero e premissa (INV-063). Quem paga: o pedido, ou o padrão da taxa, ou o
     * vendedor. Quando o comprador desconta, o valor a receber é o bruto menos o imposto.
     *
     * @return array{imposto: float, premissa: bool, taxa: ?float, quem_paga_imposto: string, valor_a_receber: float}
     */
    private function calcularImposto(?TaxaDaVendaHistorico $linha, float $valorBruto, ?string $quemPagaImposto): array
    {
        $taxa = $linha === null ? null : (float) $linha->taxa;
        $imposto = $taxa === null ? 0.0 : round($valorBruto * $taxa, 2);
        $quemPaga = $quemPagaImposto ?? $linha?->quem_paga_padrao ?? 'vendedor';

        return [
            'imposto' => $imposto,
            'premissa' => $linha === null,
            'taxa' => $taxa,
            'quem_paga_imposto' => $quemPaga,
            'valor_a_receber' => round($quemPaga === 'comprador' ? $valorBruto - $imposto : $valorBruto, 2),
        ];
    }

    private function conferirQuemPaga(?string $quemPagaImposto): void
    {
        if (! in_array($quemPagaImposto, [null, 'comprador', 'vendedor'], true)) {
            throw new DomainException('Quem paga o imposto?');
        }
    }

    private function somaDasParcelas(array $parcelas): float
    {
        return round(array_sum(array_map(fn ($p) => is_array($p) ? round((float) ($p['valor'] ?? 0), 2) : 0.0, $parcelas)), 2);
    }

    // VERTICAL-FORMA-PAGAMENTO.md §3 — mesmo padrão de CompraService/CompraInsumoService.
    //
    // SCHEMA-CONTRATO-CARTEIRA.md §4 — achado real ao implementar o
    // Vertical 27: à vista nasce JÁ paga, sem nunca passar por
    // FormaPagamentoService::liquidar() — antes desta correção, o evento
    // forma_pagamento_liquidada nunca era emitido pra este caminho (o mais
    // comum do projeto), deixando a Carteira cega pra toda Venda à vista.
    // valor_liquidado_reais também passa a ser gravado aqui, mesmo
    // cálculo que liquidar() faz pra unidade=dinheiro (valor = valor
    // liquidado, sem conversão de arroba).
    private function criarFormaPagamentoAVista(ObrigacaoFinanceira $obrigacao, float $valorTotal, string $data, int $usuarioId): FormaPagamento
    {
        $forma = FormaPagamento::create([
            'obrigacao_financeira_id' => $obrigacao->id,
            'nome' => 'à vista',
            'unidade' => 'dinheiro',
            'valor' => $valorTotal,
            'data' => $data,
            'vencimento' => $data,
            'pago_em' => $data,
            'valor_liquidado_reais' => $valorTotal,
        ]);

        $this->registrarEvento('forma_pagamento_liquidada', $obrigacao->fazenda_id, "forma-pagamento-{$forma->id}", FormaPagamento::payloadDaLiquidacao($forma), $usuarioId);

        return $forma;
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
