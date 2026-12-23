<?php

namespace Tests\Feature\VerticalVenda;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Usuario;
use App\Models\Venda;
use App\Services\VendaService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** E5-DF.01 (INV-008): a venda não aceita data depois do hoje da fazenda. */
class VendaDepoisDeHojeTest extends TestCase
{
    use RefreshDatabase;

    private const RECUSA = 'A data não pode ser depois de hoje.';

    private int $dono;

    private int $goias;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-03-14 15:00:00', 'UTC'));
        $this->dono = Usuario::create(['nome' => 'José'])->id;
        $this->goias = $this->fazenda('GO');
    }

    private function fazenda(string $estado): int
    {
        $id = Fazenda::create(['nome' => "Sítio {$estado}", 'estado' => $estado])->id;
        Papel::create(['usuario_id' => $this->dono, 'fazenda_id' => $id, 'papel' => 'dono']);

        return $id;
    }

    private function animal(int $fazenda): int
    {
        return Animal::create(['fazenda_id' => $fazenda, 'custo_aquisicao' => 9700.00, 'status' => 'ativo'])->id;
    }

    private function vender(int $fazenda, int $animal, string $data, string $chave): array
    {
        return app(VendaService::class)->registrar($this->dono, $fazenda, [$animal], 21300.00, $data, $chave);
    }

    private function recusa(string $mensagem, callable $acao): void
    {
        $antes = $this->contagens();
        try {
            $acao();
            $this->fail("A venda deveria ter sido recusada com \"{$mensagem}\".");
        } catch (DomainException $e) {
            $this->assertSame($mensagem, $e->getMessage());
        }
        $this->assertSame($antes, $this->contagens(), 'a recusa não grava nada');
    }

    /** @return array<string, int> */
    private function contagens(): array
    {
        $contagens = [];
        foreach (['vendas', 'venda_animal', 'obrigacoes_financeiras', 'formas_pagamento', 'lancamentos', 'lancamentos_fiscais', 'eventos_dominio'] as $tabela) {
            $contagens[$tabela] = DB::table($tabela)->count();
        }
        $contagens['animais_ativos'] = Animal::where('status', 'ativo')->count();

        return $contagens;
    }

    /** @return array<string, array{0: string}> */
    public static function amanha(): array
    {
        return ['so o dia' => ['2027-03-15'], 'com a hora' => ['2027-03-15 00:00:00']];
    }

    #[DataProvider('amanha')]
    public function test_a_venda_com_data_de_amanha_e_recusada_sem_gravar_nada(string $data): void
    {
        $animal = $this->animal($this->goias);

        $this->recusa(self::RECUSA, fn () => $this->vender($this->goias, $animal, $data, 'amanha'));
    }

    public function test_hoje_e_ontem_passam_com_a_data_gravada_como_chegou(): void
    {
        $hoje = $this->vender($this->goias, $this->animal($this->goias), '2027-03-14 18:45:00', 'hoje')['venda'];
        $ontem = $this->vender($this->goias, $this->animal($this->goias), '2027-03-13', 'ontem')['venda'];

        $this->assertSame('2027-03-14 18:45:00', Carbon::parse($hoje->fresh()->data_venda)->format('Y-m-d H:i:s'));
        $this->assertSame('2027-03-13', Carbon::parse($ontem->fresh()->data_venda)->format('Y-m-d'));
    }

    public function test_o_hoje_e_o_da_fazenda_as_23h30_no_acre(): void
    {
        // 14/03 23h30 no Acre (UTC-5) já é 15/03 01h30 em Brasília.
        $this->travelTo(Carbon::parse('2027-03-15 04:30:00', 'UTC'));
        $acre = $this->fazenda('AC');
        $doAcre = $this->animal($acre);

        $this->recusa(self::RECUSA, fn () => $this->vender($acre, $doAcre, '2027-03-15', 'acre'));
        $this->assertFalse($this->vender($this->goias, $this->animal($this->goias), '2027-03-15', 'goias')['reenvio_detectado']);
    }

    public function test_o_reenvio_da_mesma_chave_devolve_o_ja_gravado(): void
    {
        $animal = $this->animal($this->goias);
        $venda = $this->vender($this->goias, $animal, '2027-03-14', 'a-mesma')['venda'];

        // O relógio voltou um dia: a resposta ao reenvio vem antes da conferência da data.
        $this->travelTo(Carbon::parse('2027-03-13 15:00:00', 'UTC'));
        $reenvio = $this->vender($this->goias, $animal, '2027-03-14', 'a-mesma');

        $this->assertTrue($reenvio['reenvio_detectado']);
        $this->assertSame($venda->id, $reenvio['venda']->id);
        $this->assertSame(1, Venda::count());
    }

    public function test_o_texto_que_nao_e_data_pede_a_data(): void
    {
        $animal = $this->animal($this->goias);

        $this->recusa('Informe a data.', fn () => $this->vender($this->goias, $animal, 'amanhã', 'texto'));
        $this->recusa('Informe a data.', fn () => $this->vender($this->goias, $animal, '2027-02-30', 'dia-que-nao-existe'));
    }
}
