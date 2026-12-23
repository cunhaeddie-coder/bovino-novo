<?php

namespace Tests\Feature\Operacao;

use App\Models\Animal;
use App\Models\Anuncio;
use App\Models\Compra;
use App\Models\Fazenda;
use App\Models\FormaPagamento;
use App\Models\Kyc;
use App\Models\Negociacao;
use App\Models\Papel;
use App\Models\Usuario;
use App\Models\Venda;
use App\Services\FormaPagamentoService;
use App\Services\GtaService;
use App\Services\NegociacaoService;
use App\Services\SeparacaoVendaService;
use App\Services\TransferenciaFazendaService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\TresHorarios;
use Tests\Concerns\VigiaOHorarioForaDaTransacao;
use Tests\Feature\VerticalFormaPagamento\Concerns\PreparaTroca;
use Tests\TestCase;

/**
 * DAr13 (FZ5, FU5): o dinheiro e os negócios entre fazendas falam do horário de cada uma.
 * Goiás (Brasília), Mato Grosso do Sul (1 hora a menos) e Acre (2 horas a menos) no mesmo teste,
 * nos quatro relógios. No Marketplace cada lado grava a hora de parede da própria fazenda e a
 * negociação tem um instante só (`concluida_em`, UTC). Na transferência, "saiu" é o dia da origem
 * e "chegou" é o dia do destino.
 */
class HorarioNosNegociosTest extends TestCase
{
    use PreparaTroca;
    use RefreshDatabase;
    use TresHorarios;
    use VigiaOHorarioForaDaTransacao;

    private const FUSOS = ['goias' => 'America/Sao_Paulo', 'ms' => 'America/Campo_Grande', 'acre' => 'America/Rio_Branco'];

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, string> o dia esperado de cada fazenda */
    private function esperados(string $relogio, string $goias, string $ms, string $acre): array
    {
        $this->travelTo(Carbon::parse($relogio, 'UTC'));

        return ['goias' => $goias, 'ms' => $ms, 'acre' => $acre];
    }

    /** A hora de parede da fazenda no relógio do teste. */
    private function parede(string $chave): string
    {
        return now(self::FUSOS[$chave])->format('Y-m-d H:i:s');
    }

    /** @return array{goias: Fazenda, ms: Fazenda, acre: Fazenda, donos: array<string, Usuario>} */
    private function fazendasDoMesmoTitular(): array
    {
        $f = $this->tresFazendas(mesmoTitular: true);
        Kyc::create(['titular_id' => $f['goias']->titular_id, 'status' => 'aprovado', 'verificado_em' => now()]);

        return $f;
    }

    private function animal(int $fazendaId, float $custo): Animal
    {
        return Animal::create(['fazenda_id' => $fazendaId, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo']);
    }

    /** Anuncia, propõe, aceita e confirma os dois lados: a venda e a compra nascem na 2ª confirmação. */
    private function negociar(int $vendedora, int $donoVendedor, int $compradora, int $donoComprador, array $animais, float $preco, string $chave): Negociacao
    {
        $anuncio = Anuncio::create(['fazenda_id' => $vendedora, 'preco_total' => $preco, 'status' => 'ativo', 'publicado_em' => '2026-01-01']);
        $anuncio->animais()->attach(array_map(fn (Animal $a) => $a->id, $animais));
        $servico = app(NegociacaoService::class);
        $negociacao = $servico->propor($donoComprador, $anuncio->id, $compradora, $preco, $chave)['negociacao'];
        $servico->aceitar($donoVendedor, $negociacao->id);
        $servico->confirmarVendedor($donoVendedor, $negociacao->id);
        $servico->confirmarComprador($donoComprador, $negociacao->id);

        return $negociacao->fresh();
    }

    #[DataProvider('osQuatroRelogios')]
    public function test_o_marketplace_grava_cada_lado_na_hora_da_propria_fazenda(string $relogio, string $goias, string $ms, string $acre): void
    {
        $f = $this->fazendasDoMesmoTitular();
        $d = $f['donos'];
        $animaisDeGoias = [$this->animal($f['goias']->id, 3100.00), $this->animal($f['goias']->id, 2875.50)];
        $animalDoAcre = $this->animal($f['acre']->id, 4210.25);
        $this->travelTo(Carbon::parse($relogio, 'UTC'));

        $primeira = $this->negociar($f['goias']->id, $d['goias']->id, $f['ms']->id, $d['ms']->id, $animaisDeGoias, 8430.00, 'neg-go-ms');
        $segunda = $this->negociar($f['acre']->id, $d['acre']->id, $f['goias']->id, $d['goias']->id, [$animalDoAcre], 5275.60, 'neg-ac-go');

        $this->assertSame('concluida', $primeira->status);
        $vendaGoias = Venda::findOrFail($primeira->venda_id);
        $compraMs = Compra::findOrFail($primeira->compra_id);
        $this->assertEqualsWithDelta(8430.00, (float) $vendaGoias->valor_bruto, 0.001);
        $this->assertSame($this->parede('goias'), $vendaGoias->data_venda->format('Y-m-d H:i:s'), 'a venda de Goiás');
        $this->assertSame($this->parede('ms'), $compraMs->data_compra->format('Y-m-d H:i:s'), 'a compra do Mato Grosso do Sul');
        $this->assertSame($goias, $vendaGoias->data_venda->format('Y-m-d'));
        $this->assertSame($ms, $compraMs->data_compra->format('Y-m-d'));
        $this->assertSame($goias, $animaisDeGoias[0]->fresh()->data_saida->format('Y-m-d'));

        $vendaAcre = Venda::findOrFail($segunda->venda_id);
        $compraGoias = Compra::findOrFail($segunda->compra_id);
        $this->assertEqualsWithDelta(5275.60, (float) $vendaAcre->valor_bruto, 0.001);
        $this->assertSame($this->parede('acre'), $vendaAcre->data_venda->format('Y-m-d H:i:s'), 'a venda do Acre');
        $this->assertSame($this->parede('goias'), $compraGoias->data_compra->format('Y-m-d H:i:s'), 'a compra de Goiás');
        $this->assertSame($acre, $vendaAcre->data_venda->format('Y-m-d'));
        $this->assertSame($acre, $animalDoAcre->fresh()->data_saida->format('Y-m-d'));

        // A negociação tem um instante só, em UTC.
        $this->assertSame(now()->toDateTimeString(), $primeira->concluida_em->toDateTimeString());
        $this->assertSame(now()->toDateTimeString(), $segunda->concluida_em->toDateTimeString());
    }

    #[DataProvider('osQuatroRelogios')]
    /** LC2.22 (DE8): o dia é um só, a saída da origem e a chegada do destino; sem dia no pedido, vale o hoje mais antigo das duas (o do Acre). */
    public function test_a_transferencia_sem_dia_vale_o_menor_hoje_das_duas_fazendas_na_saida_e_na_chegada(string $relogio, string $goias, string $ms, string $acre): void
    {
        $f = $this->fazendasDoMesmoTitular();
        $dono = $f['donos']['goias'];
        Papel::create(['usuario_id' => $dono->id, 'fazenda_id' => $f['acre']->id, 'papel' => 'dono']);
        $animal = $this->animal($f['goias']->id, 2350.00);
        $this->travelTo(Carbon::parse($relogio, 'UTC'));

        app(TransferenciaFazendaService::class)->transferir($dono->id, $f['goias']->id, $f['acre']->id, [$animal->id], 'transf-go-ac');

        $this->assertSame($acre, $animal->fresh()->data_saida->format('Y-m-d'), 'saiu no dia único, o hoje mais antigo das duas');
        $destino = DB::table('transferencia_animal')->where('animal_origem_id', $animal->id)->value('animal_destino_id');
        $donoDoAcre = $f['donos']['acre'];
        // A venda é de 09/12, depois da transferência: o hoje do teste vai para lá (a venda não aceita data depois de hoje).
        $this->travelTo(Carbon::parse('2026-12-09 15:00:00', 'UTC'));
        $venda = app(VendaService::class)->registrar($donoDoAcre->id, $f['acre']->id, [$destino], 2780.00, '2026-12-09 10:00:00', 'venda-acre')['venda'];

        $token = $donoDoAcre->createToken('teste')->plainTextToken;
        $r = $this->como($token)->getJson("/api/vendas/{$venda->id}?fazenda_id={$f['acre']->id}")->assertOk();
        $r->assertJsonPath('venda.animais.0.origem.tipo', 'transferencia');
        $r->assertJsonPath('venda.animais.0.origem.data', $acre);
    }

    #[DataProvider('osQuatroRelogios')]
    public function test_liquidar_grava_o_pago_em_de_cada_fazenda_e_a_troca_na_hora_de_parede_dela(string $relogio, string $goias, string $ms, string $acre): void
    {
        $f = $this->tresFazendas();
        $esperados = $this->esperados($relogio, $goias, $ms, $acre);
        $valores = ['goias' => 1237.40, 'ms' => 2815.90, 'acre' => 964.15];
        $trocas = ['goias' => 1480.00, 'ms' => 3010.30, 'acre' => 1105.75];

        foreach ($valores as $chave => $valor) {
            $token = $f['donos'][$chave]->createToken('teste')->plainTextToken;
            $animal = $this->animal($f[$chave]->id, 2000);
            $p = $this->parcela($f[$chave]->id, 'a_pagar', $valor, "Frete {$chave}");

            $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => $trocas[$chave], 'acerto_diferenca' => 'dinheiro'])->assertOk();

            $this->assertSame($esperados[$chave], $p->fresh()->pago_em->format('Y-m-d'), "pago_em de {$chave}");
            $venda = $this->vendaDaTroca($p);
            $this->assertEqualsWithDelta($trocas[$chave], (float) $venda->valor_bruto, 0.001);
            $this->assertSame($this->parede($chave), $venda->data_venda->format('Y-m-d H:i:s'), "a troca de {$chave}");
            $this->assertSame($esperados[$chave], $animal->fresh()->data_saida->format('Y-m-d'));
        }
    }

    #[DataProvider('osQuatroRelogios')]
    public function test_editar_uma_parcela_para_menos_cria_a_diferenca_no_dia_da_fazenda(string $relogio, string $goias, string $ms, string $acre): void
    {
        $f = $this->tresFazendas();
        $esperados = $this->esperados($relogio, $goias, $ms, $acre);
        $totais = ['goias' => 2000.00, 'ms' => 3400.50, 'acre' => 1750.75];
        $novos = ['goias' => 1500.00, 'ms' => 2900.25, 'acre' => 1200.10];

        foreach ($totais as $chave => $total) {
            $p = $this->parcela($f[$chave]->id, 'a_pagar', $total, "Parcela {$chave}");

            app(FormaPagamentoService::class)->editar($f['donos'][$chave]->id, $p->id, ['valor' => $novos[$chave]]);

            $diferenca = FormaPagamento::where('obrigacao_financeira_id', $p->obrigacao_financeira_id)->where('id', '!=', $p->id)->sole();
            $this->assertEqualsWithDelta(round($total - $novos[$chave], 2), (float) $diferenca->valor, 0.001);
            $this->assertSame($esperados[$chave], $diferenca->data->format('Y-m-d'), "diferença de {$chave}");
        }
    }

    #[DataProvider('osQuatroRelogios')]
    public function test_concluir_a_gta_e_a_separacao_grava_a_venda_na_hora_da_fazenda(string $relogio, string $goias, string $ms, string $acre): void
    {
        $f = $this->tresFazendas();
        $esperados = $this->esperados($relogio, $goias, $ms, $acre);
        $gtas = ['goias' => 112340.00, 'ms' => 98210.50, 'acre' => 45120.75];
        $separacoes = ['goias' => 51234.00, 'ms' => 33410.20, 'acre' => 27890.65];

        foreach ($gtas as $chave => $valor) {
            $dono = $f['donos'][$chave]->id;
            $fazenda = $f[$chave]->id;
            $animais = [$this->animal($fazenda, 900)->id, $this->animal($fazenda, 1100)->id];

            $registro = app(GtaService::class)->registrar($dono, $fazenda, [$animais[0]], 'Frigorífico Central', 1, $valor, '2026-01-01 08:00:00', "gta-{$chave}");
            $venda = app(GtaService::class)->concluir($dono, $registro['gta']->id)['venda'];
            $this->assertEqualsWithDelta($valor, (float) $venda->fresh()->valor_bruto, 0.001);
            $this->assertSame($this->parede($chave), $venda->fresh()->data_venda->format('Y-m-d H:i:s'), "a GTA de {$chave}");
            $this->assertSame($esperados[$chave], Animal::findOrFail($animais[0])->data_saida->format('Y-m-d'));

            $sep = app(SeparacaoVendaService::class)->registrar($dono, $fazenda, [$animais[1]], $separacoes[$chave], '2026-01-01 08:00:00', "sep-{$chave}");
            $venda = app(SeparacaoVendaService::class)->concluir($dono, $sep['separacao']->id)['venda'];
            $this->assertEqualsWithDelta($separacoes[$chave], (float) $venda->fresh()->valor_bruto, 0.001);
            $this->assertSame($this->parede($chave), $venda->fresh()->data_venda->format('Y-m-d H:i:s'), "a separação de {$chave}");
        }
    }
}
