<?php

namespace Tests\Feature\VerticalCompra;

use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\CompraInsumoService;
use App\Services\CompraService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** E5-DF.01 (INV-008): a compra de animal e a de insumo não aceitam data depois do hoje da fazenda. */
class CompraDepoisDeHojeTest extends TestCase
{
    use RefreshDatabase;

    private const RECUSA = 'A data não pode ser depois de hoje.';

    private int $dono;

    private int $fazenda;

    private int $fornecedor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-03-14 15:00:00', 'UTC'));
        $this->dono = Usuario::create(['nome' => 'José'])->id;
        $this->fazenda = Fazenda::create(['nome' => 'Sítio Alegria', 'estado' => 'GO'])->id;
        Papel::create(['usuario_id' => $this->dono, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->fornecedor = Fornecedor::create(['nome' => 'Marília'])->id;
    }

    /** A compra de animal (R$ 8.450,00) ou a de insumo (R$ 1.310,00). */
    private function comprar(string $tipo, string $data, string $chave): array
    {
        if ($tipo === 'animal') {
            return app(CompraService::class)->registrar($this->dono, $this->fazenda, $this->fornecedor, [8450.00], $data, $chave);
        }

        return app(CompraInsumoService::class)->registrar($this->dono, $this->fazenda, $this->fornecedor, [
            ['insumo_novo' => ['nome' => "Sal {$chave}", 'unidade' => 'kg'], 'quantidade' => 10, 'valor_unitario' => 131.00],
        ], $data, $chave);
    }

    private function recusa(string $mensagem, callable $acao): void
    {
        $antes = $this->contagens();
        try {
            $acao();
            $this->fail("A compra deveria ter sido recusada com \"{$mensagem}\".");
        } catch (DomainException $e) {
            $this->assertSame($mensagem, $e->getMessage());
        }
        $this->assertSame($antes, $this->contagens(), 'a recusa não grava nada');
    }

    /** @return array<string, int> */
    private function contagens(): array
    {
        $contagens = [];
        foreach (['compras', 'compra_itens', 'compras_insumo', 'compra_insumo_itens', 'animais', 'insumos', 'obrigacoes_financeiras', 'formas_pagamento', 'lancamentos', 'eventos_dominio'] as $tabela) {
            $contagens[$tabela] = DB::table($tabela)->count();
        }

        return $contagens;
    }

    /** @return array<string, array{0: string}> */
    public static function tipos(): array
    {
        return ['animal' => ['animal'], 'insumo' => ['insumo']];
    }

    #[DataProvider('tipos')]
    public function test_a_compra_com_data_de_amanha_e_recusada_sem_gravar_nada(string $tipo): void
    {
        $this->recusa(self::RECUSA, fn () => $this->comprar($tipo, '2027-03-15', 'amanha'));
    }

    #[DataProvider('tipos')]
    public function test_hoje_e_ontem_passam(string $tipo): void
    {
        $this->assertFalse($this->comprar($tipo, '2027-03-14', 'hoje')['reenvio_detectado']);
        $this->assertFalse($this->comprar($tipo, '2027-03-13', 'ontem')['reenvio_detectado']);
    }

    #[DataProvider('tipos')]
    public function test_o_hoje_e_o_da_fazenda_as_23h30_no_acre(string $tipo): void
    {
        // 14/03 23h30 no Acre (UTC-5) já é 15/03 01h30 em Brasília.
        $this->travelTo(Carbon::parse('2027-03-15 04:30:00', 'UTC'));
        $goias = $this->fazenda;
        $this->assertFalse($this->comprar($tipo, '2027-03-15', 'goias')['reenvio_detectado']);

        $this->fazenda = Fazenda::create(['nome' => 'Sítio do Acre', 'estado' => 'AC'])->id;
        $this->assertNotSame($goias, $this->fazenda);
        Papel::create(['usuario_id' => $this->dono, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);

        $this->recusa(self::RECUSA, fn () => $this->comprar($tipo, '2027-03-15', 'acre'));
    }

    #[DataProvider('tipos')]
    public function test_o_reenvio_da_mesma_chave_devolve_o_ja_gravado(string $tipo): void
    {
        $compra = $this->comprar($tipo, '2027-03-14', 'a-mesma')['compra'];

        // O relógio voltou um dia: a resposta ao reenvio vem antes da conferência da data.
        $this->travelTo(Carbon::parse('2027-03-13 15:00:00', 'UTC'));
        $reenvio = $this->comprar($tipo, '2027-03-14', 'a-mesma');

        $this->assertTrue($reenvio['reenvio_detectado']);
        $this->assertSame($compra->id, $reenvio['compra']->id);
    }

    #[DataProvider('tipos')]
    public function test_o_texto_que_nao_e_data_pede_a_data(string $tipo): void
    {
        $this->recusa('Informe a data.', fn () => $this->comprar($tipo, 'amanhã', 'texto'));
    }
}
