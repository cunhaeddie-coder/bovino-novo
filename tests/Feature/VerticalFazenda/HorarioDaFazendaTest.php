<?php

namespace Tests\Feature\VerticalFazenda;

use App\Models\Fazenda;
use App\Support\HorarioDaFazenda;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** DAr13: o horário de cada estado, a tabela das 27 UF e a guarda do modelo (INV-071). */
class HorarioDaFazendaTest extends TestCase
{
    use RefreshDatabase;

    private const BRASILIA = 'America/Sao_Paulo';

    /** @return array<string, array{string, string}> a tabela da DAr13 */
    public static function asVinteESeteUf(): array
    {
        $tabela = [
            'AC' => 'America/Rio_Branco', 'AL' => 'America/Maceio', 'AP' => 'America/Belem',
            'BA' => 'America/Bahia', 'CE' => 'America/Fortaleza', 'DF' => self::BRASILIA,
            'ES' => self::BRASILIA, 'GO' => self::BRASILIA, 'MA' => 'America/Fortaleza',
            'MG' => self::BRASILIA, 'MS' => 'America/Campo_Grande', 'MT' => 'America/Cuiaba',
            'PA' => 'America/Belem', 'PB' => 'America/Fortaleza', 'PE' => 'America/Recife',
            'PI' => 'America/Fortaleza', 'PR' => self::BRASILIA, 'RJ' => self::BRASILIA,
            'RN' => 'America/Fortaleza', 'RO' => 'America/Porto_Velho', 'RR' => 'America/Boa_Vista',
            'RS' => self::BRASILIA, 'SC' => self::BRASILIA, 'SE' => 'America/Maceio',
            'SP' => self::BRASILIA, 'TO' => 'America/Araguaina',
        ];
        $casos = [];
        foreach ($tabela as $uf => $fuso) {
            $casos[$uf] = [$uf, $fuso];
        }
        // O Amazonas tem dois horários: o teste dele é à parte.
        $casos['AM (Manaus)'] = ['AM', 'America/Manaus'];

        return $casos;
    }

    #[DataProvider('asVinteESeteUf')]
    public function test_cada_uf_da_o_horario_da_tabela(string $uf, string $fuso): void
    {
        $this->assertSame($fuso, HorarioDaFazenda::doEstado($uf, 'America/Manaus'));
    }

    public function test_a_tabela_tem_as_27_uf(): void
    {
        $this->assertCount(26, HorarioDaFazenda::POR_ESTADO);
        $this->assertArrayNotHasKey('AM', HorarioDaFazenda::POR_ESTADO);
        $this->assertCount(27, self::asVinteESeteUf());
    }

    public function test_sem_estado_e_brasilia(): void
    {
        $this->assertSame(self::BRASILIA, HorarioDaFazenda::doEstado(null));
        $this->assertSame(self::BRASILIA, HorarioDaFazenda::doEstado(''));
    }

    public function test_amazonas_sem_escolha_recusa_e_com_escolha_grava_a_escolha(): void
    {
        try {
            HorarioDaFazenda::doEstado('AM');
            $this->fail('devia recusar');
        } catch (DomainException $e) {
            $this->assertSame('Escolha o horário da fazenda.', $e->getMessage());
        }
        $this->expectExceptionMessage('Escolha o horário da fazenda.');
        HorarioDaFazenda::doEstado('AM', self::BRASILIA);
    }

    public function test_amazonas_com_eirunepe_grava_eirunepe(): void
    {
        $this->assertSame('America/Eirunepe', HorarioDaFazenda::doEstado('AM', 'America/Eirunepe'));
        $fazenda = Fazenda::create(['nome' => 'Oeste', 'estado' => 'AM', 'fuso' => 'America/Eirunepe']);
        $this->assertSame('America/Eirunepe', $fazenda->fresh()->fuso);
    }

    public function test_fora_do_amazonas_o_segundo_argumento_e_ignorado(): void
    {
        $this->assertSame('America/Cuiaba', HorarioDaFazenda::doEstado('MT', 'America/Manaus'));
    }

    public function test_uf_inexistente_recusa(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Escolha o estado.');
        HorarioDaFazenda::doEstado('XX');
    }

    public function test_o_modelo_poe_o_horario_do_estado(): void
    {
        $this->assertSame('America/Campo_Grande', Fazenda::create(['nome' => 'A', 'estado' => 'MS'])->fresh()->fuso);
        $this->assertSame(self::BRASILIA, Fazenda::create(['nome' => 'B'])->fresh()->fuso);
    }

    public function test_trocar_o_estado_refaz_o_horario(): void
    {
        $fazenda = Fazenda::create(['nome' => 'A', 'estado' => 'MT']);
        $this->assertSame('America/Cuiaba', $fazenda->fresh()->fuso);

        $fazenda->update(['estado' => 'GO']);

        $this->assertSame(self::BRASILIA, $fazenda->fresh()->fuso);
    }

    public function test_trocar_por_amazonas_sem_escolha_lanca(): void
    {
        $fazenda = Fazenda::create(['nome' => 'A', 'estado' => 'MT']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Fazenda no Amazonas precisa da escolha do horário.');
        $fazenda->update(['estado' => 'AM']);
    }

    public function test_horario_posto_a_mao_diferente_do_estado_lanca(): void
    {
        $this->expectException(LogicException::class);
        Fazenda::create(['nome' => 'A', 'estado' => 'MT', 'fuso' => 'America/Manaus']);
    }

    public function test_horario_posto_a_mao_numa_fazenda_que_existe_lanca(): void
    {
        $fazenda = Fazenda::create(['nome' => 'A', 'estado' => 'MT']);

        $this->expectException(LogicException::class);
        $fazenda->update(['fuso' => 'America/Manaus']);
    }

    public function test_sair_do_amazonas_refaz_o_horario(): void
    {
        $fazenda = Fazenda::create(['nome' => 'A', 'estado' => 'AM', 'fuso' => 'America/Manaus']);

        $fazenda->update(['estado' => 'AC']);

        $this->assertSame('America/Rio_Branco', $fazenda->fresh()->fuso);
    }
}
