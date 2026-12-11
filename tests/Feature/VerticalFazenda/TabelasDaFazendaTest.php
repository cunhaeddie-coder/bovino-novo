<?php

namespace Tests\Feature\VerticalFazenda;

use App\Support\TabelasDaFazenda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * DA15 (item 5, T47): a lista do que conta como registro da fazenda fecha com o esquema. Toda tabela com coluna de fazenda
 * (`fazenda_id`, `fazenda_*_id` ou `*_fazenda_id`) está na lista dos registros (`TabelasDaFazenda::REGISTROS`, tabela => colunas
 * que contam) ou na do que não conta (`TabelasDaFazenda::NAO_CONTAM`, tabela => o motivo). Tabela nova sem lista falha aqui.
 * Contrato assumido (a T51 cria): as duas constantes públicas da classe `App\Support\TabelasDaFazenda`.
 */
class TabelasDaFazendaTest extends TestCase
{
    use RefreshDatabase;

    private const COLUNA_DE_FAZENDA = '/^(fazenda_id|fazenda_.+_id|.+_fazenda_id)$/';

    /** O que a DA15 manda ficar de fora, com o motivo: a equipe, o histórico e a própria fazenda. */
    private const FORA_POR_REGRA = ['papeis', 'convites', 'eventos_dominio', 'fazendas'];

    /** @return array<string,list<string>> tabela => colunas de fazenda, de todas as tabelas do esquema */
    private function colunasDeFazendaDoEsquema(): array
    {
        $tabelas = DB::getDriverName() === 'sqlite' ? Schema::getTables() : Schema::getTables(DB::getDatabaseName());
        $achadas = [];
        foreach (array_column($tabelas, 'name') as $tabela) {
            $colunas = array_values(array_filter(Schema::getColumnListing($tabela), fn (string $coluna) => preg_match(self::COLUNA_DE_FAZENDA, $coluna) === 1));
            if ($colunas !== []) {
                $achadas[$tabela] = $colunas;
            }
        }

        return $achadas;
    }

    /** @return list<string> as tabelas do esquema com coluna de fazenda que não estão em nenhuma das duas listas */
    private function semLista(): array
    {
        $listadas = array_merge(array_keys(TabelasDaFazenda::REGISTROS), array_keys(TabelasDaFazenda::NAO_CONTAM));

        return array_values(array_diff(array_keys($this->colunasDeFazendaDoEsquema()), $listadas));
    }

    public function test_toda_tabela_com_coluna_de_fazenda_esta_em_uma_das_duas_listas(): void
    {
        $this->assertSame([], $this->semLista(), 'tabela com coluna de fazenda fora das duas listas de TabelasDaFazenda');
    }

    public function test_o_controle_negativo_tabela_nova_sem_lista_e_apanhada(): void
    {
        $this->assertSame([], $this->semLista());

        Schema::create('tabela_nova_do_teste', function ($tabela) {
            $tabela->id();
            $tabela->unsignedBigInteger('fazenda_id');
        });
        Schema::create('outra_tabela_do_teste', function ($tabela) {
            $tabela->id();
            $tabela->unsignedBigInteger('fazenda_dona_id');
            $tabela->unsignedBigInteger('comprador_fazenda_id');
        });

        $this->assertEqualsCanonicalizing(['tabela_nova_do_teste', 'outra_tabela_do_teste'], $this->semLista());
    }

    public function test_as_listas_so_citam_tabelas_e_colunas_que_existem_no_esquema(): void
    {
        $esquema = $this->colunasDeFazendaDoEsquema();

        foreach (TabelasDaFazenda::REGISTROS as $tabela => $colunas) {
            $this->assertArrayHasKey($tabela, $esquema, "REGISTROS cita a tabela {$tabela}, que não tem coluna de fazenda no esquema");
            $this->assertNotEmpty($colunas, "REGISTROS: {$tabela} sem coluna");
            $this->assertSame([], array_diff($colunas, $esquema[$tabela]), "REGISTROS: {$tabela} cita coluna de fazenda que não existe");
        }
        foreach (array_keys(TabelasDaFazenda::NAO_CONTAM) as $tabela) {
            $this->assertTrue(Schema::hasTable($tabela), "NAO_CONTAM cita a tabela {$tabela}, que não existe");
        }
    }

    public function test_nenhuma_tabela_esta_nas_duas_listas_e_cada_uma_que_nao_conta_diz_o_motivo(): void
    {
        $this->assertSame([], array_values(array_intersect(array_keys(TabelasDaFazenda::REGISTROS), array_keys(TabelasDaFazenda::NAO_CONTAM))));

        foreach (TabelasDaFazenda::NAO_CONTAM as $tabela => $motivo) {
            $this->assertIsString($motivo, "NAO_CONTAM: {$tabela}");
            $this->assertGreaterThan(10, mb_strlen(trim($motivo)), "NAO_CONTAM: {$tabela} sem motivo");
        }
    }

    public function test_a_equipe_o_historico_e_a_fazenda_ficam_fora_dos_registros(): void
    {
        foreach (self::FORA_POR_REGRA as $tabela) {
            $this->assertArrayHasKey($tabela, TabelasDaFazenda::NAO_CONTAM, "{$tabela} não conta como registro (DA15)");
            $this->assertArrayNotHasKey($tabela, TabelasDaFazenda::REGISTROS);
        }
    }

    public function test_os_registros_do_dia_a_dia_contam(): void
    {
        foreach (['animais' => 'fazenda_id', 'lotes' => 'fazenda_id', 'compras' => 'fazenda_id', 'vendas' => 'fazenda_id', 'piquetes' => 'fazenda_id', 'fornecedores' => 'fazenda_dona_id'] as $tabela => $coluna) {
            $this->assertArrayHasKey($tabela, TabelasDaFazenda::REGISTROS, "{$tabela} é registro da fazenda");
            $this->assertContains($coluna, TabelasDaFazenda::REGISTROS[$tabela], "{$tabela}.{$coluna} conta");
        }
    }

    public function test_a_configuracao_e_a_conversa_com_a_agencia_nao_contam_como_registro(): void
    {
        foreach (['configuracoes_fazenda', 'conversas_suporte', 'sugestoes'] as $tabela) {
            $this->assertArrayHasKey($tabela, TabelasDaFazenda::NAO_CONTAM, "{$tabela} não conta (DA15)");
            $this->assertArrayNotHasKey($tabela, TabelasDaFazenda::REGISTROS);
        }
    }
}
