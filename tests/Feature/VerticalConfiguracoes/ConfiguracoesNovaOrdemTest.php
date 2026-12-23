<?php

namespace Tests\Feature\VerticalConfiguracoes;

use App\Models\Animal;
use App\Models\ConfiguracaoFazenda;
use App\Models\Papel;
use App\Models\Piquete;
use App\Models\TaxaDaVendaHistorico;
use App\Models\Usuario;
use App\Models\Venda;
use App\Services\AuthService;
use App\Support\Rebanho\DiasDeGestacao;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalConfiguracoes\Concerns\PreparaConfiguracoes;
use Tests\TestCase;

/** E5-A2.08 (DQ18 e as frases FQ2): os cartões novos das Configurações e a leitura deles. */
class ConfiguracoesNovaOrdemTest extends TestCase
{
    use PreparaConfiguracoes;
    use RefreshDatabase;

    private int $chave = 0;

    /** Muda o relógio e entra de novo: o acesso do setUp vence em 7 dias e vale pela hora da máquina. */
    private function relogioEm(string $quando): void
    {
        Carbon::setTestNow($quando);
        $this->token = Usuario::findOrFail($this->usuario)->createToken('teste')->plainTextToken;
    }

    private function enviar(string $rota, array $campos, ?string $token = null, ?int $fazenda = null, ?string $chave = null)
    {
        return $this->como($token ?? $this->token)->putJson("/api/configuracoes/{$rota}", $campos + [
            'fazenda_id' => $fazenda ?? $this->fazenda, 'chave_idempotencia' => $chave ?? 'k-'.++$this->chave,
        ]);
    }

    private function recusa(string $rota, array $campos, string $frase): void
    {
        $antes = [DB::table('configuracoes_fazenda')->get()->all(), DB::table('valores_desmama_raca')->get()->all(), DB::table('configuracao_fazenda_historico')->count()];
        $this->enviar($rota, $campos)->assertStatus(422)->assertJsonPath('mensagem', $frase);
        $this->assertEquals($antes, [DB::table('configuracoes_fazenda')->get()->all(), DB::table('valores_desmama_raca')->get()->all(), DB::table('configuracao_fazenda_historico')->count()]);
    }

    private function animais(int $quantos, string $categoria, array $extra = []): void
    {
        for ($i = 0; $i < $quantos; $i++) {
            Animal::create($extra + ['fazenda_id' => $this->fazenda, 'custo_aquisicao' => 1500, 'status' => 'ativo', 'categoria' => $categoria]);
        }
    }

    private function historico(): array
    {
        return $this->dono()->getJson("/api/configuracoes/historico?fazenda_id={$this->fazenda}")->json('historico');
    }

    public function test_a_leitura_da_fazenda_nova(): void
    {
        $r = $this->ler()->assertOk();

        $this->assertSame(['desmama_de_meses' => 6, 'desmama_ate_meses' => 10, 'boi_aos_meses' => 24], $r->json('idades'));
        $this->assertSame(['dias_ate_inseminar' => 45], $r->json('inseminacao'));
        $this->assertSame(['valor' => null, 'mes' => null], $r->json('valor_da_propriedade'));
        $this->assertSame(['zebuinas' => 292, 'taurinas' => 282, 'cruzadas' => 286, 'outras' => 285], $r->json('gestacao'));
        $this->assertSame(['taxa' => null], $r->json('taxa_da_venda'));
        $this->assertSame([], $r->json('desmama.racas'));
        $this->assertNull($r->json('tamanho.area_total'));
        $this->assertNull($r->json('tamanho.lotacao_por_ha'));
        $this->assertSame(['unidade_area', 'area_pasto'], $r->json('tamanho.faltam'));
        foreach (['conta_bezerro_animais', 'conta_bezerro_cabecas', 'conta_jovem_animais', 'conta_jovem_cabecas'] as $campo) {
            $this->assertNull($r->json("pastagem.{$campo}"), $campo);
        }
    }

    public function test_a_taxa_da_venda_e_so_leitura(): void
    {
        TaxaDaVendaHistorico::create(['fazenda_id' => $this->fazenda, 'usuario_id' => $this->usuario, 'taxa' => 0.0163, 'vale_a_partir_de' => '2025-01-01', 'quem_paga_padrao' => 'vendedor']);

        $this->assertSame(0.0163, $this->ler()->json('taxa_da_venda.taxa'));
    }

    public function test_o_tamanho_sem_a_unidade_e_recusado(): void
    {
        $this->recusa('tamanho', ['area_total' => 1200], 'Escolha primeiro a unidade de área.');
    }

    public function test_o_tamanho_grava_em_hectares_volta_na_unidade_e_mostra_o_que_falta(): void
    {
        $this->enviar('pastagem', ['unidade_area' => 'alqueire_paulista'])->assertOk();

        $r = $this->enviar('tamanho', ['area_total' => 1200, 'area_pasto' => 850, 'area_outras' => 300])->assertOk();

        $this->assertEquals(1200, $r->json('tamanho.area_total'));
        $this->assertEquals(850, $r->json('tamanho.area_pasto'));
        $this->assertEquals(300, $r->json('tamanho.area_outras'));
        $this->assertEquals(2904, $r->json('tamanho.area_total_ha'));
        $this->assertEquals(2057, $r->json('tamanho.area_pasto_ha'));
        $this->assertEquals(726, $r->json('tamanho.area_outras_ha'));
        $this->assertEquals(50, $r->json('tamanho.falta_para_o_total'));
        $this->assertSame('tamanho', $this->historico()[0]['assunto']);
        $this->assertSame('Ana Ribeiro', $this->historico()[0]['usuario']);
        $this->assertEquals([null, 2057], $this->historico()[0]['alteracoes']['area_pasto_ha']);

        // Mudar a unidade muda como se lê, nunca o que foi gravado.
        $this->enviar('pastagem', ['unidade_area' => 'hectare'])->assertOk();
        $this->assertEquals(2904, $this->ler()->json('tamanho.area_total'));

        // Um campo nulo apaga só ele.
        $this->enviar('tamanho', ['area_outras' => null])->assertOk();
        $this->assertNull($this->ler()->json('tamanho.area_outras'));
        $this->assertEquals(2057, $this->ler()->json('tamanho.area_pasto'));
    }

    public function test_o_pasto_e_as_outras_areas_nao_passam_do_total(): void
    {
        $this->enviar('pastagem', ['unidade_area' => 'hectare'])->assertOk();
        $frase = 'O pasto e as outras áreas somam 1.250 ha, mais que o total de 1.200 ha.';

        $this->recusa('tamanho', ['area_total' => 1200, 'area_pasto' => 850, 'area_outras' => 400], $frase);
        // Contra o que já está gravado.
        $this->enviar('tamanho', ['area_total' => 1200, 'area_pasto' => 850])->assertOk();
        $this->recusa('tamanho', ['area_outras' => 400], $frase);
        $this->recusa('tamanho', ['area_total' => 849.5], 'O pasto e as outras áreas somam 850 ha, mais que o total de 849,5 ha.');
        // Fechar certinho vale.
        $this->enviar('tamanho', ['area_outras' => 350])->assertOk();
        $this->assertEquals(0, $this->ler()->json('tamanho.falta_para_o_total'));
    }

    public function test_a_area_errada_e_recusada(): void
    {
        $this->enviar('pastagem', ['unidade_area' => 'hectare'])->assertOk();
        foreach ([0, -5, 12.345, 'abc', true] as $valor) {
            $this->recusa('tamanho', ['area_pasto' => $valor], 'Informe uma área maior que zero, com até duas casas.');
        }
    }

    public function test_a_lotacao_da_fazenda_inteira_por_hectare_de_pasto(): void
    {
        $this->enviar('pastagem', ['unidade_area' => 'hectare'])->assertOk();
        $this->animais(900, 'adulto');
        $this->animais(35, 'reprodutor');
        $this->animais(7, 'adulto', ['status' => 'vendido']);
        $this->enviar('tamanho', ['area_total' => 1200, 'area_outras' => 300])->assertOk();
        $this->assertNull($this->ler()->json('tamanho.lotacao_por_ha'), 'sem a área de pasto');

        $r = $this->enviar('tamanho', ['area_pasto' => 850])->assertOk();

        $this->assertEquals(935, $r->json('tamanho.cabecas_adultas'));
        $this->assertEquals(1.1, $r->json('tamanho.lotacao_por_ha'));
        $this->assertSame([], $r->json('tamanho.faltam'));
    }

    public function test_tres_bezerros_para_dois_pesam_dois_tercos_no_piquete_e_na_fazenda(): void
    {
        $this->enviar('pastagem', ['unidade_area' => 'hectare'])->assertOk();
        $piquete = Piquete::create(['fazenda_id' => $this->fazenda, 'nome' => 'Sede'])->id;
        $this->animais(3, 'bezerro', ['piquete_id' => $piquete]);
        $this->animais(5, 'adulto', ['piquete_id' => $piquete]);
        $this->enviar('tamanho', ['area_pasto' => 4])->assertOk();
        $this->assertNull($this->ler()->json('tamanho.lotacao_por_ha'), 'sem a conta do bezerro');
        $this->assertSame(['categorias'], $this->ler()->json('tamanho.faltam'));

        $r = $this->enviar('pastagem', ['conta_bezerro_animais' => 3, 'conta_bezerro_cabecas' => 2])->assertOk();

        $this->assertSame([3, 2], [$r->json('pastagem.conta_bezerro_animais'), $r->json('pastagem.conta_bezerro_cabecas')]);
        $this->assertEquals(0.67, $r->json('pastagem.conta_bezerro'), 'o decimal é derivado e gravado junto');
        // 3 x 2/3 + 5 = 7; com o 0,67 arredondado daria 7,01.
        $this->assertEquals(7, $this->ler()->json('tamanho.cabecas_adultas'));
        $this->assertEquals(1.75, $this->ler()->json('tamanho.lotacao_por_ha'));
        $ocupacao = $this->dono()->getJson("/api/piquetes?fazenda_id={$this->fazenda}")->assertOk()->json('piquetes.0.ocupacao');
        $this->assertEquals(7, $ocupacao['cabecas_adultas']);

        $historico = $this->historico()[0];
        $this->assertSame('categorias', $historico['assunto']);
        $this->assertEquals([null, 3], $historico['alteracoes']['conta_bezerro_animais']);
        $this->assertEquals([null, 2], $historico['alteracoes']['conta_bezerro_cabecas']);
        $this->assertEquals([null, 0.67], $historico['alteracoes']['conta_bezerro']);
    }

    public function test_o_decimal_de_antes_grava_a_proporcao_dele(): void
    {
        $this->enviar('pastagem', ['conta_bezerro' => 0.6, 'conta_jovem' => 0.75])->assertOk();

        $linha = ConfiguracaoFazenda::sole();
        $this->assertSame([5, 3, 4, 3], [$linha->conta_bezerro_animais, $linha->conta_bezerro_cabecas, $linha->conta_jovem_animais, $linha->conta_jovem_cabecas]);
    }

    public function test_as_recusas_da_proporcao(): void
    {
        foreach ([[100, 1], [3, 0], [0, 1], [2.5, 1], [3, null], [null, null]] as [$animais, $cabecas]) {
            $this->recusa('pastagem', ['conta_bezerro_animais' => $animais, 'conta_bezerro_cabecas' => $cabecas], 'Use números inteiros, de 1 a 99.');
        }
        $this->recusa('pastagem', ['conta_bezerro_animais' => 3, 'conta_bezerro_cabecas' => 5], 'Um bezerro não pode contar mais que um adulto.');
        $this->recusa('pastagem', ['conta_jovem_animais' => 2, 'conta_jovem_cabecas' => 3], 'Um garrote não pode contar mais que um adulto.');
        $this->enviar('pastagem', ['conta_bezerro_animais' => 99, 'conta_bezerro_cabecas' => 99, 'conta_jovem_animais' => 7, 'conta_jovem_cabecas' => 6])->assertOk();
    }

    public function test_o_valor_convertido_fora_da_faixa_continua_lido_e_nao_trava_o_resto(): void
    {
        // Como a migração deixa o 0,57 (100 para 57) e o 0,00 (1 para 0).
        ConfiguracaoFazenda::create([
            'fazenda_id' => $this->fazenda, 'conta_bezerro' => 0.57, 'conta_bezerro_animais' => 100, 'conta_bezerro_cabecas' => 57,
            'conta_jovem' => 0, 'conta_jovem_animais' => 1, 'conta_jovem_cabecas' => 0,
        ]);
        $iguais = ['conta_bezerro_animais' => 100, 'conta_bezerro_cabecas' => 57, 'conta_jovem_animais' => 1, 'conta_jovem_cabecas' => 0];

        $lido = $this->ler()->json('pastagem');
        $this->assertSame($iguais, array_intersect_key($lido, $iguais));

        // Outro assunto, e o mesmo cartão sem mudar a proporção.
        $this->enviar('pastagem', ['unidade_area' => 'hectare'])->assertOk();
        $this->enviar('idades', ['boi_aos_meses' => 30])->assertOk();
        $historico = count($this->historico());
        $this->enviar('pastagem', $iguais)->assertOk();
        $this->enviar('pastagem', ['conta_bezerro' => 0.57, 'conta_jovem' => 0])->assertOk();
        $this->assertCount($historico, $this->historico(), 'nada mudou');

        // Mudar só o garrote leva o bezerro junto como está.
        $this->enviar('pastagem', ['conta_jovem_animais' => 4, 'conta_jovem_cabecas' => 3] + $iguais)->assertOk();
        $linha = ConfiguracaoFazenda::sole();
        $this->assertSame([100, 57, 4, 3], [$linha->conta_bezerro_animais, $linha->conta_bezerro_cabecas, $linha->conta_jovem_animais, $linha->conta_jovem_cabecas]);

        // Mudar a do bezerro já obedece à faixa.
        $this->recusa('pastagem', ['conta_bezerro_animais' => 100, 'conta_bezerro_cabecas' => 58], 'Use números inteiros, de 1 a 99.');
    }

    public function test_o_valor_da_propriedade(): void
    {
        $this->relogioEm('2026-12-23 12:00:00');

        $r = $this->enviar('valor-da-propriedade', ['valor' => 18000000.25, 'mes' => '2026-03'])->assertOk();

        $this->assertSame(['valor' => 18000000.25, 'mes' => '2026-03'], $r->json('valor_da_propriedade'));
        $this->assertSame('valor_propriedade', $this->historico()[0]['assunto']);
        foreach ([0, -1, 10.005, 'abc'] as $valor) {
            $this->recusa('valor-da-propriedade', ['valor' => $valor, 'mes' => '2026-03'], 'Valor maior que zero, com até 2 casas.');
        }
        foreach ([null, '', '03/2026', '2026-13'] as $mes) {
            $this->recusa('valor-da-propriedade', ['valor' => 100, 'mes' => $mes], 'Informe o mês e o ano da avaliação.');
        }
        $this->recusa('valor-da-propriedade', ['valor' => 100, 'mes' => '2027-01'], 'A avaliação não pode ser de um mês que ainda não chegou.');
        $this->enviar('valor-da-propriedade', ['valor' => 100, 'mes' => '2026-12'])->assertOk();
        $this->enviar('valor-da-propriedade', ['valor' => null, 'mes' => null])->assertOk();
        $this->assertSame(['valor' => null, 'mes' => null], $this->ler()->json('valor_da_propriedade'));
    }

    public function test_as_idades_e_os_dias_ate_a_inseminacao(): void
    {
        $r = $this->enviar('idades', ['desmama_de_meses' => 7, 'desmama_ate_meses' => 11, 'boi_aos_meses' => 30])->assertOk();
        $this->assertSame(['desmama_de_meses' => 7, 'desmama_ate_meses' => 11, 'boi_aos_meses' => 30], $r->json('idades'));
        $this->assertSame('idades', $this->historico()[0]['assunto']);
        $this->assertEquals([6, 7], $this->historico()[0]['alteracoes']['desmama_de_meses']);

        foreach ([0, 61, 6.5, null, 'x'] as $meses) {
            $this->recusa('idades', ['boi_aos_meses' => $meses], 'Use um número inteiro de meses, de 1 a 60.');
        }
        $this->recusa('idades', ['desmama_de_meses' => 12, 'desmama_ate_meses' => 8], 'O começo da desmama tem de ser antes do fim.');
        $this->recusa('idades', ['desmama_de_meses' => 11], 'O começo da desmama tem de ser antes do fim.');
        $this->enviar('idades', ['boi_aos_meses' => 60, 'desmama_de_meses' => 1])->assertOk();

        $this->assertSame(['dias_ate_inseminar' => 180], $this->enviar('inseminacao', ['dias_ate_inseminar' => 180])->assertOk()->json('inseminacao'));
        $this->assertSame('inseminacao', $this->historico()[0]['assunto']);
        foreach ([0, 181, 30.5, null] as $dias) {
            $this->recusa('inseminacao', ['dias_ate_inseminar' => $dias], 'Use um número inteiro de dias, de 1 a 180.');
        }
        $this->enviar('inseminacao', ['dias_ate_inseminar' => 1])->assertOk();
    }

    public function test_as_linhas_por_raca_criam_mudam_e_tiram(): void
    {
        $r = $this->enviar('desmama', ['valor_macho' => 2130, 'racas' => [
            ['raca' => 'Meio-sangue Angus', 'valor_macho' => 2450, 'valor_femea' => 2010],
            ['raca' => 'Guzerá', 'valor_macho' => 2300],
        ]])->assertOk();

        $this->assertSame(['Guzerá', 'Meio-sangue Angus'], array_column($r->json('desmama.racas'), 'raca'));
        [$guzera, $angus] = $r->json('desmama.racas');
        $this->assertEquals([2300, null], [$guzera['valor_macho'], $guzera['valor_femea']]);
        $this->assertEquals(2130, $r->json('desmama.valor_macho'));
        $this->assertSame('desmama', $this->historico()[0]['assunto']);
        $this->assertCount(2, $this->historico()[0]['alteracoes']['racas'][1]);

        foreach (['meio-sangue angus', 'MEIO-SANGUE  ANGUS ', 'Guzera'] as $repetida) {
            $nome = $repetida === 'Guzera' ? 'Guzerá' : 'Meio-sangue Angus';
            $this->recusa('desmama', ['racas' => [['raca' => $repetida, 'valor_macho' => 2000]]], "A raça {$nome} já tem uma linha.");
        }
        $this->recusa('desmama', ['racas' => [['raca' => 'Nelore'], ['raca' => 'NELORE']]], 'A raça Nelore já tem uma linha.');
        $this->recusa('desmama', ['racas' => [['raca' => '  ', 'valor_macho' => 2000]]], 'Informe a raça.');
        $this->recusa('desmama', ['racas' => [['raca' => 'Gir', 'valor_macho' => -1]]], 'Informe um valor maior que zero, com até duas casas, ou deixe vazio.');

        $r = $this->enviar('desmama', [
            'racas' => [['id' => $angus['id'], 'raca' => 'Meio-sangue Angus', 'valor_femea' => 2050]],
            'racas_tiradas' => [$guzera['id']],
        ])->assertOk();
        $this->assertCount(1, $r->json('desmama.racas'));
        $this->assertEquals([2450, 2050], [$r->json('desmama.racas.0.valor_macho'), $r->json('desmama.racas.0.valor_femea')]);
    }

    public function test_a_linha_de_outra_fazenda_nao_se_muda_nem_se_tira(): void
    {
        $dela = $this->enviar('desmama', ['racas' => [['raca' => 'Gir', 'valor_macho' => 1990]]], $this->outroToken, $this->outraFazenda)
            ->assertOk()->json('desmama.racas.0.id');

        $this->recusa('desmama', ['racas' => [['id' => $dela, 'raca' => 'Gir', 'valor_macho' => 1]]], 'Informe a raça.');
        $this->recusa('desmama', ['racas_tiradas' => [$dela]], 'Informe a raça.');
        $this->assertSame([], $this->ler()->json('desmama.racas'));
        $this->assertEquals(1990, $this->ler($this->outraFazenda, $this->outroToken)->json('desmama.racas.0.valor_macho'));
    }

    public function test_a_media_das_vendas_de_cada_raca(): void
    {
        $this->relogioEm('2026-12-23 12:00:00');
        $this->enviar('desmama', ['racas' => [['raca' => 'Meio-sangue Angus'], ['raca' => 'Nelore']]])->assertOk();
        $vender = function (float $valor, array $racas, string $sexo = 'macho'): void {
            $venda = Venda::create([
                'fazenda_id' => $this->fazenda, 'valor_bruto' => $valor, 'data_venda' => '2026-11-01 10:00:00', 'animal_ids' => [], 'cpv' => 0, 'receita_liquida' => $valor,
                'deducao_fiscal' => 0, 'fiscal_e_premissa' => true, 'chave_idempotencia' => 'v-'.++$this->chave,
            ]);
            foreach ($racas as $raca) {
                $animal = Animal::create(['fazenda_id' => $this->fazenda, 'custo_aquisicao' => 100, 'status' => 'vendido', 'categoria' => 'jovem', 'sexo' => $sexo, 'raca' => $raca]);
                DB::table('venda_animal')->insert(['venda_id' => $venda->id, 'animal_id' => $animal->id]);
            }
        };
        $vender(5000, ['meio-sangue angus', 'Meio-sangue Angus']); // 2500 por cabeça
        $vender(1800, ['Nelore']);
        $vender(9000, ['Nelore', 'Gir'], 'femea');                 // raças misturadas: só a média geral

        $desmama = $this->ler()->json('desmama');
        $this->assertEquals(2266.67, $desmama['media_vendas_macho']);
        $this->assertEquals(4500, $desmama['media_vendas_femea']);
        $this->assertEquals([2500, null], [$desmama['racas'][0]['media_vendas_macho'], $desmama['racas'][0]['media_vendas_femea']]);
        $this->assertEquals([1800, null], [$desmama['racas'][1]['media_vendas_macho'], $desmama['racas'][1]['media_vendas_femea']]);
    }

    public function test_o_reenvio_com_a_mesma_chave_nao_grava_de_novo(): void
    {
        $corpo = ['racas' => [['raca' => 'Nelore', 'valor_macho' => 2130]]];
        $this->assertFalse($this->enviar('desmama', $corpo, chave: 'mesma')->json('reenvio_detectado'));

        $r = $this->enviar('desmama', $corpo, chave: 'mesma')->assertOk();

        $this->assertTrue($r->json('reenvio_detectado'));
        $this->assertCount(1, $r->json('desmama.racas'));
        $this->assertCount(1, $this->historico());
    }

    public function test_o_gerente_muda_e_o_vaqueiro_e_quem_e_de_fora_nao(): void
    {
        $tokens = [];
        foreach (['gerente', 'vaqueiro'] as $papel) {
            $pessoa = app(AuthService::class)->registrar(ucfirst($papel), "{$papel}@boaesperanca.com", null, 'senha123');
            Papel::create(['usuario_id' => $pessoa->id, 'fazenda_id' => $this->fazenda, 'papel' => $papel]);
            $tokens[$papel] = Usuario::findOrFail($pessoa->id)->createToken('teste')->plainTextToken;
        }
        $pedidos = [
            'valor-da-propriedade' => ['valor' => 1850000, 'mes' => '2026-03'],
            'idades' => ['boi_aos_meses' => 31],
            'inseminacao' => ['dias_ate_inseminar' => 52],
            'desmama' => ['racas' => [['raca' => 'Gir', 'valor_macho' => 1990]]],
            'pastagem' => ['conta_bezerro_animais' => 3, 'conta_bezerro_cabecas' => 2],
            'tamanho' => ['area_pasto' => 850],
        ];
        $this->enviar('pastagem', ['unidade_area' => 'hectare'])->assertOk();

        foreach ($pedidos as $rota => $campos) {
            foreach ([$tokens['vaqueiro'], $this->outroToken] as $token) {
                $recusa = $this->enviar($rota, $campos, $token);
                $this->assertContains($recusa->status(), [403, 404, 422], $rota);
            }
        }
        $this->assertSame(1, DB::table('configuracao_fazenda_historico')->count());
        $this->assertSame(0, DB::table('valores_desmama_raca')->count());

        foreach ($pedidos as $rota => $campos) {
            $this->enviar($rota, $campos, $tokens['gerente'])->assertOk();
        }
        $this->assertSame('Gerente', $this->historico()[0]['usuario']);
    }

    public function test_campo_desconhecido_e_recusado(): void
    {
        foreach (['tamanho', 'valor-da-propriedade', 'idades', 'inseminacao', 'desmama'] as $rota) {
            $this->enviar($rota, ['dias_de_outra_coisa' => 1])->assertStatus(422)->assertJsonValidationErrors('dias_de_outra_coisa');
        }
    }

    public function test_os_dias_de_gestacao_pela_raca(): void
    {
        foreach ([
            292 => ['Nelore', 'NELORE MOCHO', 'Guzerá', 'tabapua', 'Gir Leiteiro'],
            282 => ['Angus', 'Holandês', 'Holandesa', 'Charolês', 'Red Angus'],
            286 => ['Girolando', 'Purunã', 'Meio-sangue Angus', 'F1 Nelore x Angus', 'Cruzada', 'Gado mestiço', 'mestiça'],
            285 => [null, '', 'Pardo-Suíço', 'Raça desconhecida'],
        ] as $dias => $racas) {
            foreach ($racas as $raca) {
                $this->assertSame($dias, DiasDeGestacao::daRaca($raca), (string) $raca);
            }
        }
    }
}
