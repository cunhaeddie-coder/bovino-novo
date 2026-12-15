<?php

namespace Tests\Feature\VerticalArrendamento;

use App\Models\Arrendamento;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\ArrendamentoService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ArrendamentoFronteirasTest extends TestCase
{
    use RefreshDatabase;

    private ArrendamentoService $arrendamentos;

    private int $fazenda;

    private int $jose;

    private int $fornecedor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->arrendamentos = app(ArrendamentoService::class);
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $this->jose = Usuario::create(['nome' => 'José'])->id;
        Papel::create(['usuario_id' => $this->jose, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->fornecedor = Fornecedor::create(['nome' => 'Zé da Terra'])->id;
    }

    public function test_chave_idempotencia_vazia_e_recusada(): void
    {
        $this->assertThrows(
            fn () => $this->arrendamentos->registrar($this->jose, $this->fazenda, $this->fornecedor, 1000.00, 'mensal', '2026-01-01', '2026-06-01', ''),
            DomainException::class
        );
    }

    public function test_fornecedor_inexistente_e_recusado(): void
    {
        $this->assertThrows(
            fn () => $this->arrendamentos->registrar($this->jose, $this->fazenda, 999999, 1000.00, 'mensal', '2026-01-01', '2026-06-01', 'x'),
            DomainException::class
        );
    }

    /** Recusa com a frase da FA1 e sem efeito nenhum. */
    private function recusa(string $frase, callable $registrar): void
    {
        try {
            $registrar();
            $this->fail('A recusa não veio.');
        } catch (DomainException $e) {
            $this->assertSame($frase, $e->getMessage());
        }
        $this->assertSame(0, Arrendamento::count());
        $this->assertSame(0, EventoDominio::where('tipo', 'arrendamento_registrado')->count());
    }

    public function test_valor_da_parcela_zero_ou_negativo_e_recusado(): void
    {
        foreach ([0, -10] as $i => $valor) {
            $this->recusa('O valor de cada parcela tem de ser maior que zero.', fn () => $this->arrendamentos->registrar($this->jose, $this->fazenda, $this->fornecedor, $valor, 'mensal', '2026-01-01', '2026-06-01', "y{$i}"));
        }
    }

    public function test_periodicidade_invalida_e_recusada(): void
    {
        $this->assertThrows(
            fn () => $this->arrendamentos->registrar($this->jose, $this->fazenda, $this->fornecedor, 1000.00, 'semanal', '2026-01-01', '2026-06-01', 'z'),
            DomainException::class
        );
    }

    public function test_data_fim_anterior_ou_igual_a_data_inicio_e_recusada(): void
    {
        foreach (['2026-01-01', '2025-12-01'] as $i => $fim) {
            $this->recusa('O fim do contrato tem de ser depois do início.', fn () => $this->arrendamentos->registrar($this->jose, $this->fazenda, $this->fornecedor, 1000.00, 'mensal', '2026-01-01', $fim, "w{$i}"));
        }
    }

    public function test_contrato_que_nao_fecha_periodos_inteiros_traz_as_duas_datas_mais_perto(): void
    {
        $this->recusa(
            'Com parcelas mensais, o contrato tem de fechar meses inteiros: termine em 30/11/2026 (11 meses) ou em 31/12/2026 (12 meses).',
            fn () => $this->arrendamentos->registrar($this->jose, $this->fazenda, $this->fornecedor, 1000.00, 'mensal', '2026-01-01', '2026-12-20', 'n1')
        );
        $this->recusa(
            'Com parcelas anuais, o contrato tem de fechar anos inteiros: termine em 31/12/2026 (1 ano) ou em 31/12/2027 (2 anos).',
            fn () => $this->arrendamentos->registrar($this->jose, $this->fazenda, $this->fornecedor, 1000.00, 'anual', '2026-01-01', '2027-06-30', 'n2')
        );
    }

    public function test_contrato_com_mais_de_120_parcelas_e_recusado(): void
    {
        $this->recusa('O contrato pode ter no máximo 120 parcelas.', fn () => $this->arrendamentos->registrar($this->jose, $this->fazenda, $this->fornecedor, 1000.00, 'mensal', '2026-01-01', '2036-01-31', 'max'));
        // 120 é aceito, com as 120 parcelas.
        $registro = $this->arrendamentos->registrar($this->jose, $this->fazenda, $this->fornecedor, 1000.00, 'mensal', '2026-01-01', '2035-12-31', 'max-120');
        $this->assertSame(120, $registro['arrendamento']->parcelas()->count());
    }

    public function test_primeiro_vencimento_fora_do_intervalo_e_recusado(): void
    {
        $this->recusa(
            'O 1º vencimento tem de ficar entre 01/01/2026, o início do contrato, e 01/02/2026.',
            fn () => $this->arrendamentos->registrar($this->jose, $this->fazenda, $this->fornecedor, 1000.00, 'mensal', '2026-01-01', '2026-06-01', 'pv', '2026-02-02')
        );
        $this->recusa(
            'O 1º vencimento tem de ficar entre 01/01/2026, o início do contrato, e 01/02/2026.',
            fn () => $this->arrendamentos->registrar($this->jose, $this->fazenda, $this->fornecedor, 1000.00, 'mensal', '2026-01-01', '2026-06-01', 'pv2', '2025-12-31')
        );
    }

    public function test_usuario_sem_relacao_com_fazenda_nao_registra_arrendamento(): void
    {
        $mariazinha = Usuario::create(['nome' => 'Mariazinha'])->id;

        $this->assertThrows(
            fn () => $this->arrendamentos->registrar($mariazinha, $this->fazenda, $this->fornecedor, 1000.00, 'mensal', '2026-01-01', '2026-06-01', 'ataque-mariazinha'),
            DomainException::class
        );
        $this->assertSame(0, Arrendamento::count());
    }
}
