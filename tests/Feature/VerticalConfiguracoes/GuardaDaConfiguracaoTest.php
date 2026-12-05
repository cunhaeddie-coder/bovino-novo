<?php

namespace Tests\Feature\VerticalConfiguracoes;

use App\Models\ConfiguracaoFazenda;
use App\Models\ConfiguracaoFazendaHistorico;
use App\Models\Fazenda;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/**
 * PG06b, DAp3 (migração C, "Fechado em 04/12/2026"): as guardas dos modelos
 * das configurações da fazenda. Cada recusa lança LogicException e nada é
 * gravado. Os modelos nascem na PG07; os testes gravam com forceCreate e
 * forceFill para não depender da lista de campos preenchíveis.
 */
class GuardaDaConfiguracaoTest extends TestCase
{
    use RefreshDatabase;

    private int $fazenda;

    private int $usuario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Pedra Branca', 'estado' => 'GO'])->id;
        $this->usuario = app(AuthService::class)->registrar('Helena Prado', 'helena@pedrabranca.com', null, 'senha123')->id;
    }

    private function criar(array $campos): ConfiguracaoFazenda
    {
        return ConfiguracaoFazenda::forceCreate($campos + ['fazenda_id' => $this->fazenda]);
    }

    /** Linha gravada direto no banco, para os casos de atualização. */
    private function linha(array $campos): ConfiguracaoFazenda
    {
        if (isset($campos['meses_seca'])) {
            $campos['meses_seca'] = json_encode($campos['meses_seca']);
        }
        $id = DB::table('configuracoes_fazenda')->insertGetId($campos + [
            'fazenda_id' => $this->fazenda, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ConfiguracaoFazenda::findOrFail($id);
    }

    private function recusaNaCriacao(array $campos): void
    {
        try {
            $this->criar($campos);
            $this->fail('a criação devia ser recusada: '.json_encode($campos));
        } catch (LogicException) {
            $this->assertSame(0, DB::table('configuracoes_fazenda')->count());
        }
    }

    private function recusaNaAtualizacao(ConfiguracaoFazenda $linha, array $campos, array $antes): void
    {
        try {
            $linha->forceFill($campos)->save();
            $this->fail('a atualização devia ser recusada: '.json_encode($campos));
        } catch (LogicException) {
            $gravado = (array) DB::table('configuracoes_fazenda')->where('id', $linha->id)->first();
            foreach ($antes as $campo => $valor) {
                $this->assertEquals($valor, $campo === 'meses_seca' ? json_decode($gravado[$campo], true) : $gravado[$campo], $campo);
            }
        }
    }

    public function test_unidade_outra_sem_nome_ou_sem_hectares_e_recusada_na_criacao(): void
    {
        $this->recusaNaCriacao(['unidade_area' => 'outra', 'unidade_area_hectares' => 3.5]);
        $this->recusaNaCriacao(['unidade_area' => 'outra', 'unidade_area_nome' => '', 'unidade_area_hectares' => 3.5]);
        $this->recusaNaCriacao(['unidade_area' => 'outra', 'unidade_area_nome' => 'Quadra goiana']);
        $this->recusaNaCriacao(['unidade_area' => 'outra', 'unidade_area_nome' => 'Quadra goiana', 'unidade_area_hectares' => 0]);
        $this->recusaNaCriacao(['unidade_area' => 'outra', 'unidade_area_nome' => 'Quadra goiana', 'unidade_area_hectares' => -2]);
    }

    public function test_unidade_fixa_com_nome_ou_hectares_e_recusada_na_criacao(): void
    {
        $this->recusaNaCriacao(['unidade_area' => 'alqueire_paulista', 'unidade_area_nome' => 'Alqueire do Zé']);
        $this->recusaNaCriacao(['unidade_area' => 'alqueire_mineiro', 'unidade_area_hectares' => 4.84]);
        $this->recusaNaCriacao(['unidade_area' => 'hectare', 'unidade_area_nome' => 'Ha', 'unidade_area_hectares' => 1]);
    }

    public function test_unidades_validas_gravam(): void
    {
        $this->criar(['unidade_area' => 'outra', 'unidade_area_nome' => 'Quadra goiana', 'unidade_area_hectares' => 3.5]);
        $linha = ConfiguracaoFazenda::where('fazenda_id', $this->fazenda)->firstOrFail();
        $this->assertSame('Quadra goiana', $linha->unidade_area_nome);

        $outra = Fazenda::create(['nome' => 'Sítio Três Barras', 'estado' => 'MG'])->id;
        ConfiguracaoFazenda::forceCreate(['fazenda_id' => $outra, 'unidade_area' => 'hectare']);
        $this->assertSame(2, DB::table('configuracoes_fazenda')->count());
    }

    public function test_unidade_e_recusada_tambem_na_atualizacao(): void
    {
        $linha = $this->linha(['unidade_area' => 'hectare']);
        $antes = ['unidade_area' => 'hectare', 'unidade_area_nome' => null, 'unidade_area_hectares' => null];

        $this->recusaNaAtualizacao($linha, ['unidade_area' => 'outra'], $antes);
        $this->recusaNaAtualizacao($linha->fresh(), ['unidade_area' => 'outra', 'unidade_area_nome' => 'Quadra', 'unidade_area_hectares' => 0], $antes);
        $this->recusaNaAtualizacao($linha->fresh(), ['unidade_area_nome' => 'Quadra'], $antes);
        $this->recusaNaAtualizacao($linha->fresh(), ['unidade_area' => 'alqueire_paulista', 'unidade_area_hectares' => 2.42], $antes);
    }

    public function test_aguas_seca_com_zero_ou_doze_meses_ou_repetidos_e_recusada(): void
    {
        $this->recusaNaCriacao(['capacidade_estacao' => 'aguas_seca', 'meses_seca' => json_encode([])]);
        $this->recusaNaCriacao(['capacidade_estacao' => 'aguas_seca']);
        $this->recusaNaCriacao(['capacidade_estacao' => 'aguas_seca', 'meses_seca' => json_encode(range(1, 12))]);
        $this->recusaNaCriacao(['capacidade_estacao' => 'aguas_seca', 'meses_seca' => json_encode([5, 6, 6, 7])]);
    }

    public function test_media_ano_com_meses_e_recusada(): void
    {
        $this->recusaNaCriacao(['capacidade_estacao' => 'media_ano', 'meses_seca' => json_encode([6, 7, 8])]);
    }

    public function test_capacidade_valida_grava_de_um_a_onze_meses(): void
    {
        $this->criar(['capacidade_estacao' => 'aguas_seca', 'meses_seca' => json_encode([5, 6, 7, 8, 9])]);
        $this->assertSame([5, 6, 7, 8, 9], ConfiguracaoFazenda::firstOrFail()->meses_seca);

        $outra = Fazenda::create(['nome' => 'Sítio Três Barras', 'estado' => 'MG'])->id;
        ConfiguracaoFazenda::forceCreate(['fazenda_id' => $outra, 'capacidade_estacao' => 'aguas_seca', 'meses_seca' => json_encode(range(1, 11))]);
        $this->assertSame(2, DB::table('configuracoes_fazenda')->count());
    }

    public function test_capacidade_e_recusada_tambem_na_atualizacao(): void
    {
        $linha = $this->linha(['capacidade_estacao' => 'aguas_seca', 'meses_seca' => [6, 7, 8]]);
        $antes = ['capacidade_estacao' => 'aguas_seca', 'meses_seca' => [6, 7, 8]];

        $this->recusaNaAtualizacao($linha, ['meses_seca' => json_encode([])], $antes);
        $this->recusaNaAtualizacao($linha->fresh(), ['meses_seca' => json_encode(range(1, 12))], $antes);
        $this->recusaNaAtualizacao($linha->fresh(), ['meses_seca' => json_encode([3, 4, 4])], $antes);
        $this->recusaNaAtualizacao($linha->fresh(), ['capacidade_estacao' => 'media_ano'], $antes);
    }

    public function test_conta_fora_de_zero_a_um_ou_com_tres_casas_e_recusada(): void
    {
        $this->recusaNaCriacao(['conta_bezerro' => 1.5]);
        $this->recusaNaCriacao(['conta_bezerro' => -0.25]);
        $this->recusaNaCriacao(['conta_jovem' => 1.01]);
        $this->recusaNaCriacao(['conta_jovem' => 0.333]);
        $this->recusaNaCriacao(['conta_bezerro' => 0.5, 'conta_jovem' => 0.755]);
    }

    public function test_conta_valida_grava_e_a_invalida_e_recusada_na_atualizacao(): void
    {
        $this->criar(['conta_bezerro' => 0, 'conta_jovem' => 1]);
        $linha = ConfiguracaoFazenda::firstOrFail();
        $this->assertEquals(0, $linha->conta_bezerro);

        $linha->forceFill(['conta_bezerro' => 0.33, 'conta_jovem' => 0.75])->save();
        $this->assertEquals(0.33, DB::table('configuracoes_fazenda')->value('conta_bezerro'));

        $antes = ['conta_bezerro' => 0.33, 'conta_jovem' => 0.75];
        $this->recusaNaAtualizacao($linha->fresh(), ['conta_bezerro' => 1.2], $antes);
        $this->recusaNaAtualizacao($linha->fresh(), ['conta_jovem' => -0.1], $antes);
        $this->recusaNaAtualizacao($linha->fresh(), ['conta_jovem' => 0.125], $antes);
    }

    private function historico(): ConfiguracaoFazendaHistorico
    {
        $id = DB::table('configuracao_fazenda_historico')->insertGetId([
            'fazenda_id' => $this->fazenda, 'usuario_id' => $this->usuario, 'assunto' => 'capacidade',
            'alteracoes' => json_encode(['capacidade_estacao' => [null, 'media_ano']]),
            'chave_idempotencia' => 'hist-cfg-1', 'created_at' => now(),
        ]);

        return ConfiguracaoFazendaHistorico::findOrFail($id);
    }

    public function test_historico_da_configuracao_recusa_alterar(): void
    {
        $linha = $this->historico();

        try {
            $linha->forceFill(['assunto' => 'categorias'])->save();
            $this->fail('alterar devia ser recusado');
        } catch (LogicException) {
            $this->assertSame('capacidade', DB::table('configuracao_fazenda_historico')->value('assunto'));
        }
    }

    public function test_historico_da_configuracao_recusa_apagar(): void
    {
        $linha = $this->historico();

        try {
            $linha->delete();
            $this->fail('apagar devia ser recusado');
        } catch (LogicException) {
            $this->assertSame(1, DB::table('configuracao_fazenda_historico')->count());
        }
    }
}
