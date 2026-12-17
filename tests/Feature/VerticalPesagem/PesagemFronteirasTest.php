<?php

namespace Tests\Feature\VerticalPesagem;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Pesagem;
use App\Models\SessaoPesagem;
use App\Models\Usuario;
use App\Services\PesagemService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PesagemFronteirasTest extends TestCase
{
    use RefreshDatabase;

    private PesagemService $pesagens;

    private int $fazenda;

    private int $jose;

    private int $vaca;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pesagens = app(PesagemService::class);
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $this->jose = Usuario::create(['nome' => 'José'])->id;
        Papel::create(['usuario_id' => $this->jose, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->vaca = Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => 5000, 'status' => 'ativo'])->id;
    }

    public function test_chave_idempotencia_vazia_e_recusada(): void
    {
        $this->assertThrows(
            fn () => $this->pesagens->registrar($this->jose, $this->fazenda, $this->vaca, 280.0, '2026-01-01 08:00:00', ''),
            DomainException::class
        );
    }

    public function test_animal_de_outra_fazenda_e_recusado(): void
    {
        $outraFazenda = Fazenda::create(['nome' => 'B'])->id;
        $vacaDeOutraFazenda = Animal::create(['fazenda_id' => $outraFazenda, 'lote_id' => null, 'custo_aquisicao' => 5000, 'status' => 'ativo'])->id;

        $this->assertThrows(
            fn () => $this->pesagens->registrar($this->jose, $this->fazenda, $vacaDeOutraFazenda, 280.0, '2026-01-01 08:00:00', 'x'),
            DomainException::class
        );
    }

    public function test_peso_zero_ou_negativo_e_recusado(): void
    {
        $this->assertThrows(
            fn () => $this->pesagens->registrar($this->jose, $this->fazenda, $this->vaca, 0, '2026-01-01 08:00:00', 'y'),
            DomainException::class
        );
    }

    /** @return array<string, mixed> o corpo da sessão do curral (LP2) para o serviço */
    private function curral(array $pesagens, string $chave = 'sessao-1'): array
    {
        return ['modo' => 'curral', 'lote_id' => null, 'data' => '2026-01-01', 'chave_idempotencia' => $chave, 'pesagens' => $pesagens];
    }

    /** LP1: o `registrarLote` virou a sessão; a sessão sem nenhuma pesagem é recusada com a frase da FPE1. */
    public function test_sessao_sem_nenhuma_pesagem_e_recusada(): void
    {
        $this->assertThrows(
            fn () => $this->pesagens->registrarSessao($this->jose, $this->fazenda, $this->curral([])),
            fn (DomainException $e) => $e->getMessage() === 'Pese ao menos um animal antes de terminar.'
        );
        $this->assertSame(0, SessaoPesagem::count());
    }

    public function test_chave_da_sessao_vazia_e_recusada(): void
    {
        $this->assertThrows(
            fn () => $this->pesagens->registrarSessao($this->jose, $this->fazenda, $this->curral([['animal_id' => $this->vaca, 'peso' => 280.0]], '')),
            DomainException::class
        );
    }

    public function test_usuario_sem_relacao_com_fazenda_nao_registra_sessao(): void
    {
        $mariazinha = Usuario::create(['nome' => 'Mariazinha'])->id;

        $this->assertThrows(
            fn () => $this->pesagens->registrarSessao($mariazinha, $this->fazenda, $this->curral([['animal_id' => $this->vaca, 'peso' => 280.0]])),
            DomainException::class
        );
        $this->assertSame(0, SessaoPesagem::count());
    }

    public function test_o_gerente_registra_a_sessao(): void
    {
        $eddie = Usuario::create(['nome' => 'Eddie'])->id;
        Papel::create(['usuario_id' => $eddie, 'fazenda_id' => $this->fazenda, 'papel' => 'gerente']);

        $registro = $this->pesagens->registrarSessao($eddie, $this->fazenda, $this->curral([['animal_id' => $this->vaca, 'peso' => 291.75]]));

        $this->assertFalse($registro['reenvio_detectado']);
        $this->assertSame($eddie, (int) $registro['sessao']->usuario_id);
    }

    public function test_o_peso_da_sessao_fora_da_faixa_e_recusado_com_a_frase(): void
    {
        foreach ([0, -3.5, 2000.01] as $i => $peso) {
            $this->assertThrows(
                fn () => $this->pesagens->registrarSessao($this->jose, $this->fazenda, $this->curral([['animal_id' => $this->vaca, 'peso' => $peso]], "faixa-{$i}")),
                fn (DomainException $e) => $e->getMessage() === 'O peso tem de ser maior que zero e no máximo 2.000 kg.'
            );
        }
        $this->assertSame(0, Pesagem::count());
    }

    public function test_usuario_sem_relacao_com_fazenda_nao_registra_pesagem(): void
    {
        $mariazinha = Usuario::create(['nome' => 'Mariazinha'])->id;

        $this->assertThrows(
            fn () => $this->pesagens->registrar($mariazinha, $this->fazenda, $this->vaca, 280.0, '2026-01-01 08:00:00', 'ataque-mariazinha'),
            DomainException::class
        );
    }

    /** INV-029 — o gerente tem acesso igual ao dono (F6), sem mecanismo novo (achado de LAB-FA-013 satisfeito de graça). */
    public function test_funcionario_com_relacao_com_a_fazenda_tambem_registra_pesagem(): void
    {
        $eddie = Usuario::create(['nome' => 'Eddie'])->id;
        Papel::create(['usuario_id' => $eddie, 'fazenda_id' => $this->fazenda, 'papel' => 'gerente']);

        $registro = $this->pesagens->registrar($eddie, $this->fazenda, $this->vaca, 280.0, '2026-01-01 08:00:00', 'pesagem-vaqueiro');

        $this->assertFalse($registro['reenvio_detectado']);
    }
}
