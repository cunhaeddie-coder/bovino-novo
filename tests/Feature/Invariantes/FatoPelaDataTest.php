<?php

namespace Tests\Feature\Invariantes;

use App\Models\Animal;
use App\Models\Compra;
use App\Models\ConfirmacaoPrenhez;
use App\Models\ConsumoInsumo;
use App\Models\EtapaProtocolo;
use App\Models\EventoSaude;
use App\Models\Fazenda;
use App\Models\FormaPagamento;
use App\Models\Fornecedor;
use App\Models\Insumo;
use App\Models\Kyc;
use App\Models\MarcacaoCio;
use App\Models\ObrigacaoFinanceira;
use App\Models\Papel;
use App\Models\Pesagem;
use App\Models\ProducaoLeiteira;
use App\Models\ProtocoloReprodutivo;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\CompraService;
use App\Services\ConfirmacaoPrenhezService;
use App\Services\EventoSaudeService;
use App\Services\FormaPagamentoService;
use App\Services\MarcacaoCioService;
use App\Services\MorteService;
use App\Services\NascimentoService;
use App\Services\PesagemService;
use App\Services\ProducaoLeiteiraService;
use App\Services\ProtocoloReprodutivoService;
use App\Services\TransferenciaFazendaService;
use App\Services\VendaService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * E4-A1.04: a INV-072 (DP3) e o FD2, nos sete lugares onde vale (DE6): saúde, leite, protocolo
 * (cumprir etapa), cio, prenhez, pesagem e a mãe do nascimento.
 *
 * - DP3: o fato com data depois do dia em que o animal saiu (venda, morte, transferência ou pagamento
 *   com animal) é recusado, sem efeito, com "A vaca nº N saiu do rebanho em 05/12/2026. A data não
 *   pode ser depois disso."; o do próprio dia da saída e o de antes entram.
 * - FD2: a data antes do dia em que o animal chegou (aqui, a compra) é recusada com "A novilha nº N
 *   chegou à fazenda em 03/12/2026. A data não pode ser antes disso."; o rebanho que já existia
 *   (sem entrada gravada) não tem limite.
 * - O animal `desfeito` (DE4) é recusado sempre.
 * - O cio e a prenhez trocam o "ativo hoje" pela conferência da data: o de antes da saída, lançado
 *   depois dela, entra.
 *
 * O "hoje" é 10/12/2026 em todas as fazendas (15:00 UTC): nenhuma data de fato aqui é "depois de hoje".
 * Valores e datas diferentes entre si (R3).
 */
class FatoPelaDataTest extends TestCase
{
    use RefreshDatabase;

    private const SAIDA = '2026-12-05';

    private const CHEGADA = '2026-12-03';

    private int $fazenda;

    private int $jose;

    private int $insumo;

    private int $contador = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-10 15:00:00', 'UTC'));

        $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']);
        Kyc::create(['titular_id' => $titular->id, 'status' => 'aprovado', 'verificado_em' => now()]);
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria', 'titular_id' => $titular->id])->id;
        $this->jose = Usuario::create(['nome' => 'José'])->id;
        Papel::create(['usuario_id' => $this->jose, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->insumo = Insumo::create(['fazenda_id' => $this->fazenda, 'nome' => 'Vacina Aftosa', 'quantidade' => 100])->id;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function osSeteLugares(): array
    {
        return [
            'saúde' => ['saude'], 'leite' => ['leite'], 'protocolo' => ['protocolo'], 'cio' => ['cio'],
            'prenhez' => ['prenhez'], 'pesagem' => ['pesagem'], 'mãe do nascimento' => ['mae'],
        ];
    }

    /** @return array<string, array{string, string}> cada lugar com cada saída que existe nesta etapa */
    public static function lugaresEPorQueSaiu(): array
    {
        $casos = [];
        foreach (self::osSeteLugares() as $nome => [$lugar]) {
            $casos["{$nome} / venda"] = [$lugar, 'venda'];
            $casos["{$nome} / morte"] = [$lugar, 'morte'];
        }

        return $casos;
    }

    private function chave(string $prefixo = 'k'): string
    {
        return $prefixo.'-'.(++$this->contador).'-'.uniqid();
    }

    private function vaca(float $custo): Animal
    {
        return Animal::create([
            'fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo',
            'sexo' => 'femea', 'categoria' => 'adulto',
        ]);
    }

    /** A novilha que chegou pela compra de 03/12/2026 (o `data_entrada` nasce na compra, DE6). */
    private function novilhaComprada(float $valor): Animal
    {
        $compra = app(CompraService::class)->registrar(
            $this->jose, $this->fazenda, Fornecedor::create(['nome' => 'Vendedor '.uniqid()])->id,
            [['valor' => $valor, 'sexo' => 'femea', 'categoria' => 'jovem']], self::CHEGADA.' 09:00:00', $this->chave('compra')
        );

        return $compra['animais'][0];
    }

    private function vender(Animal $animal, float $valor): void
    {
        app(VendaService::class)->registrar($this->jose, $this->fazenda, [$animal->id], $valor, self::SAIDA.' 10:00:00', $this->chave('venda'));
    }

    private function morrer(Animal $animal): void
    {
        app(MorteService::class)->registrar($this->jose, $this->fazenda, [$animal->id], 'raio', self::SAIDA.' 09:00:00', $this->chave('morte'));
    }

    private function sair(Animal $animal, string $porQue): void
    {
        $porQue === 'venda' ? $this->vender($animal, 4310.0 + $animal->id) : $this->morrer($animal);
    }

    /** O fato do lugar, no dia dado, no animal dado. */
    private function fato(string $lugar, Animal $animal, string $dia): void
    {
        $animal = $animal->fresh();
        match ($lugar) {
            'saude' => app(EventoSaudeService::class)->registrar(
                $this->jose, $this->fazenda, [$animal->id], $this->insumo, 7.5, 'Vacina aftosa', "{$dia} 08:00:00", $this->chave('saude')
            ),
            'leite' => app(ProducaoLeiteiraService::class)->registrar(
                $this->jose, $this->fazenda, $animal->id, "{$dia} 06:00:00", 18.5, 6.25, $this->chave('leite')
            ),
            'protocolo' => $this->cumprirEtapa($animal, $dia),
            'cio' => app(MarcacaoCioService::class)->registrar(
                $this->jose, $this->fazenda, $animal->id, $this->rufiao()->id, "{$dia} 06:00:00", $this->chave('cio')
            ),
            'prenhez' => app(ConfirmacaoPrenhezService::class)->registrar(
                $this->jose, $this->fazenda, $animal->id, 'positivo', 'toque', "{$dia} 09:00:00", $this->chave('prenhez')
            ),
            'pesagem' => app(PesagemService::class)->registrar(
                $this->jose, $this->fazenda, $animal->id, 312.5, "{$dia} 08:00:00", $this->chave('pesagem')
            ),
            'mae' => app(NascimentoService::class)->registrar(
                $this->jose, $this->fazenda, [['mae_id' => $animal->id, 'sexo' => 'macho', 'peso_nascimento' => 31.5]], "{$dia} 07:00:00", $this->chave('nasc')
            ),
        };
    }

    /**
     * O protocolo é montado direto no banco, com início em 01/01/2018 (antes de toda data de fato destes testes:
     * a feita em antes do começo é a regra da DE8, provada no DataRealTest) e só a etapa de implante feita:
     * assim o teste não depende de a saída ter fechado as etapas (FD1) e prova só a data (INV-072).
     */
    private function cumprirEtapa(Animal $animal, string $dia): void
    {
        $protocolo = ProtocoloReprodutivo::create([
            'fazenda_id' => $this->fazenda, 'animal_ids' => [$animal->id], 'data_inicio' => '2018-01-01 08:00:00',
            'status' => 'em_andamento', 'chave_idempotencia' => $this->chave('prot'),
        ]);
        EtapaProtocolo::create(['fazenda_id' => $this->fazenda, 'protocolo_reprodutivo_id' => $protocolo->id, 'tipo' => 'implante', 'data_prevista' => '2018-01-01', 'data_realizada' => '2018-01-01 08:00:00']);
        EtapaProtocolo::create(['fazenda_id' => $this->fazenda, 'protocolo_reprodutivo_id' => $protocolo->id, 'tipo' => 'prostaglandina', 'data_prevista' => '2018-01-08']);
        EtapaProtocolo::create(['fazenda_id' => $this->fazenda, 'protocolo_reprodutivo_id' => $protocolo->id, 'tipo' => 'retirada_ia', 'data_prevista' => '2018-01-10']);

        app(ProtocoloReprodutivoService::class)->cumprirEtapa($this->jose, $protocolo->id, 'prostaglandina', "{$dia} 00:00:00");
    }

    private function rufiao(): Animal
    {
        return Animal::firstOrCreate(
            ['fazenda_id' => $this->fazenda, 'nome' => 'Faísca'],
            ['lote_id' => null, 'custo_aquisicao' => 8420, 'status' => 'ativo', 'sexo' => 'macho', 'categoria' => 'reprodutor']
        );
    }

    /** O que o lugar grava: sobe com o fato aceito e não muda com o recusado. */
    private function efeitos(string $lugar): int
    {
        return match ($lugar) {
            'saude' => EventoSaude::count() + ConsumoInsumo::count(),
            'leite' => ProducaoLeiteira::count(),
            // O implante já nasce feito com o protocolo montado pelo teste: só a etapa que o fato cumpre conta.
            'protocolo' => EtapaProtocolo::where('tipo', 'prostaglandina')->whereNotNull('data_realizada')->count(),
            'cio' => MarcacaoCio::count(),
            'prenhez' => ConfirmacaoPrenhez::count(),
            'pesagem' => Pesagem::count(),
            'mae' => Animal::whereNotNull('mae_id')->count(),
        };
    }

    private function recusa(string $lugar, Animal $animal, string $dia, string $frase): void
    {
        $antes = $this->efeitos($lugar);
        $estoqueAntes = (float) Insumo::find($this->insumo)->quantidade;

        try {
            $this->fato($lugar, $animal, $dia);
            $this->fail("O fato de {$lugar} em {$dia} devia ter sido recusado.");
        } catch (DomainException $e) {
            $this->assertSame($frase, $e->getMessage());
        }

        $this->assertSame($antes, $this->efeitos($lugar), 'a recusa não grava nada');
        $this->assertEqualsWithDelta($estoqueAntes, (float) Insumo::find($this->insumo)->quantidade, 0.001, 'a recusa não baixa o estoque');
    }

    private function aceita(string $lugar, Animal $animal, string $dia): void
    {
        $antes = $this->efeitos($lugar);
        $this->fato($lugar, $animal, $dia);
        $this->assertGreaterThan($antes, $this->efeitos($lugar), "o fato de {$lugar} em {$dia} devia ter entrado");
    }

    // ---- DP3: depois da saída ------------------------------------------------

    #[DataProvider('lugaresEPorQueSaiu')]
    public function test_a_data_depois_da_saida_e_recusada_com_a_frase_da_dp3(string $lugar, string $porQue): void
    {
        $vaca = $this->vaca(2750.0);
        $this->sair($vaca, $porQue);

        $this->recusa($lugar, $vaca, '2026-12-06', "A vaca nº {$vaca->id} saiu do rebanho em 05/12/2026. A data não pode ser depois disso.");
    }

    #[DataProvider('lugaresEPorQueSaiu')]
    public function test_a_data_do_proprio_dia_da_saida_entra(string $lugar, string $porQue): void
    {
        $vaca = $this->vaca(2890.0);
        $this->sair($vaca, $porQue);

        $this->aceita($lugar, $vaca, self::SAIDA);
    }

    #[DataProvider('lugaresEPorQueSaiu')]
    public function test_o_fato_de_antes_da_saida_lancado_depois_dela_entra(string $lugar, string $porQue): void
    {
        $vaca = $this->vaca(3105.0);
        $this->sair($vaca, $porQue);

        // Lançado em 10/12 (hoje), com a data de 02/12: o atraso vale pela data, não pelo "ativo hoje".
        $this->aceita($lugar, $vaca, '2026-12-02');
    }

    /** DP3: o cio e a prenhez trocam a regra de hoje (o animal no rebanho hoje) pela da data. */
    public function test_o_cio_e_a_prenhez_com_atraso_de_vaca_vendida_entram_pela_data(): void
    {
        $vaca = $this->vaca(2640.0);
        $this->vender($vaca, 5120.0);

        $this->aceita('cio', $vaca, '2026-12-01');
        $this->aceita('prenhez', $vaca, '2026-12-04');

        $this->assertSame('2026-12-01', MarcacaoCio::where('vaca_id', $vaca->id)->sole()->data_marcacao->format('Y-m-d'));
        $this->assertSame('2026-12-04', ConfirmacaoPrenhez::where('vaca_id', $vaca->id)->sole()->data_confirmacao->format('Y-m-d'));
    }

    public function test_a_data_depois_da_saida_por_transferencia_e_recusada(): void
    {
        $this->travelTo(Carbon::parse('2026-12-05 15:00:00', 'UTC'));
        $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cnpj']);
        Fazenda::where('id', $this->fazenda)->update(['titular_id' => $titular->id]);
        $destino = Fazenda::create(['nome' => 'Fazenda Destino', 'titular_id' => $titular->id])->id;
        Papel::create(['usuario_id' => $this->jose, 'fazenda_id' => $destino, 'papel' => 'dono']);
        $vaca = $this->vaca(2980.0);

        app(TransferenciaFazendaService::class)->transferir($this->jose, $this->fazenda, $destino, [$vaca->id], $this->chave('transf'));
        $this->travelTo(Carbon::parse('2026-12-10 15:00:00', 'UTC'));

        $this->recusa('saude', $vaca, '2026-12-06', "A vaca nº {$vaca->id} saiu do rebanho em 05/12/2026. A data não pode ser depois disso.");
    }

    public function test_a_data_depois_da_saida_por_pagamento_com_animal_e_recusada(): void
    {
        $this->travelTo(Carbon::parse('2026-12-05 15:00:00', 'UTC'));
        $vaca = $this->vaca(3340.0);
        $compra = Compra::create([
            'fazenda_id' => $this->fazenda, 'fornecedor_id' => Fornecedor::create(['nome' => 'Marília '.uniqid()])->id,
            'chave_idempotencia' => $this->chave('compra'), 'data_compra' => '2026-01-01', 'valor_total' => 3340,
        ]);
        $obrigacao = ObrigacaoFinanceira::create(['fazenda_id' => $this->fazenda, 'compra_id' => $compra->id, 'direcao' => 'a_pagar', 'valor' => 3340]);
        $parcela = FormaPagamento::create([
            'obrigacao_financeira_id' => $obrigacao->id, 'nome' => 'Parcela única', 'unidade' => 'dinheiro',
            'valor' => 3340, 'data' => '2026-01-10', 'vencimento' => '2026-02-10',
        ]);

        app(FormaPagamentoService::class)->liquidar($this->jose, $parcela->id, $vaca->id, null, 'especie');
        $this->travelTo(Carbon::parse('2026-12-10 15:00:00', 'UTC'));

        $this->assertSame('vendido', $vaca->fresh()->status);
        $this->recusa('saude', $vaca, '2026-12-06', "A vaca nº {$vaca->id} saiu do rebanho em 05/12/2026. A data não pode ser depois disso.");
    }

    // ---- FD2: antes da chegada -----------------------------------------------

    #[DataProvider('osSeteLugares')]
    public function test_a_data_antes_da_chegada_e_recusada_com_a_frase_da_fd2(string $lugar): void
    {
        $novilha = $this->novilhaComprada(3820.0);

        $this->recusa($lugar, $novilha, '2026-12-02', "A novilha nº {$novilha->id} chegou à fazenda em 03/12/2026. A data não pode ser antes disso.");
    }

    #[DataProvider('osSeteLugares')]
    public function test_a_data_do_dia_da_chegada_e_a_de_depois_entram(string $lugar): void
    {
        $novilha = $this->novilhaComprada(3615.0);

        $this->aceita($lugar, $novilha, self::CHEGADA);
        // dois partos da mesma mãe a menos de 330 dias são recusados (INV-073): o dia seguinte tem mãe própria
        $this->aceita($lugar, $lugar === 'mae' ? $this->novilhaComprada(3616.0) : $novilha, '2026-12-04');
    }

    /** O rebanho que já existia quando a fazenda começou a usar o sistema não tem a entrada gravada nem limite. */
    #[DataProvider('osSeteLugares')]
    public function test_o_rebanho_que_ja_existia_nao_tem_limite_de_chegada(string $lugar): void
    {
        $vaca = $this->vaca(2455.0);

        $this->aceita($lugar, $vaca, '2019-03-11');
    }

    // ---- DE4: o animal desfeito ----------------------------------------------

    #[DataProvider('osSeteLugares')]
    public function test_o_animal_desfeito_e_recusado_em_qualquer_data(string $lugar): void
    {
        $vaca = $this->vaca(2210.0);
        $vaca->update(['status' => 'desfeito']);
        $antes = $this->efeitos($lugar);

        $this->assertThrows(fn () => $this->fato($lugar, $vaca, '2026-12-04'), DomainException::class);

        $this->assertSame($antes, $this->efeitos($lugar));
    }
}
