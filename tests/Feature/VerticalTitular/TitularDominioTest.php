<?php

namespace Tests\Feature\VerticalTitular;

use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\KycService;
use App\Services\TitularService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Teste de domínio do Vertical 25 (Titular) — nasce de VERTICAL-TITULAR.md
 * e SCHEMA-CONTRATO-TITULAR.md. Correção de processo: titularidade jurídica
 * vira entidade própria, compartilhável por várias Fazendas do mesmo
 * produtor.
 */
class TitularDominioTest extends TestCase
{
    use RefreshDatabase;

    private TitularService $service;

    private int $fazendaId;

    private int $usuarioId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(TitularService::class);
        $this->fazendaId = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $this->usuarioId = Usuario::create(['nome' => 'José'])->id;
        Papel::create(['usuario_id' => $this->usuarioId, 'fazenda_id' => $this->fazendaId, 'papel' => 'dono']);
    }

    public function test_vincular_cria_titular_novo(): void
    {
        $fazenda = $this->service->vincular($this->usuarioId, $this->fazendaId, '11144477735', 'cpf');

        $this->assertNotNull($fazenda->titular_id);
        $this->assertSame('11144477735', $fazenda->titular->documento);
        $this->assertSame('cpf', $fazenda->titular->tipo_documento);
    }

    public function test_vincular_reaproveita_titular_existente_pra_outra_fazenda(): void
    {
        $this->service->vincular($this->usuarioId, $this->fazendaId, '11222333000181', 'cnpj');

        $outraFazenda = Fazenda::create(['nome' => 'Fazenda Irmã']);
        Papel::create(['usuario_id' => $this->usuarioId, 'fazenda_id' => $outraFazenda->id, 'papel' => 'dono']);
        $fazenda2 = $this->service->vincular($this->usuarioId, $outraFazenda->id, '11222333000181', 'cnpj');

        $this->assertSame(1, Titular::count());
        $this->assertSame(2, $fazenda2->titular->fazendas()->count());
    }

    /** A10 (etapa 5): o titular da fazenda não se troca pelo vincular; o documento errado se corrige no titular. */
    public function test_vincular_nao_troca_o_titular_da_fazenda(): void
    {
        $this->service->vincular($this->usuarioId, $this->fazendaId, '11144477735', 'cpf');
        $titularId = Fazenda::findOrFail($this->fazendaId)->titular_id;
        app(KycService::class)->enviar($this->usuarioId, $titularId, 'José da Silva', true, true, 'envio-dominio');

        try {
            $this->service->vincular($this->usuarioId, $this->fazendaId, '11222333000181', 'cnpj');
            $this->fail('o vincular devia recusar');
        } catch (DomainException $e) {
            $this->assertSame(TitularService::JA_TEM_TITULAR, $e->getMessage());
        }

        $this->assertSame($titularId, Fazenda::findOrFail($this->fazendaId)->titular_id);
        $this->assertSame(1, Titular::count(), 'a recusa não cria titular');
        $this->assertSame('aprovado', Kyc::where('titular_id', $titularId)->value('status'));
    }

    public function test_vincular_de_novo_o_mesmo_documento_nao_muda_nada(): void
    {
        $primeira = $this->service->vincular($this->usuarioId, $this->fazendaId, '11144477735', 'cpf');
        $segunda = $this->service->vincular($this->usuarioId, $this->fazendaId, '111.444.777-35', 'cpf');

        $this->assertSame($primeira->titular_id, $segunda->titular_id);
        $this->assertSame(1, Titular::count());
    }

    public function test_usuario_sem_relacao_com_fazenda_nao_pode_vincular(): void
    {
        $outraFazenda = Fazenda::create(['nome' => 'Outra']);

        $this->expectException(DomainException::class);
        $this->service->vincular($this->usuarioId, $outraFazenda->id, '11144477735', 'cpf');
    }

    public function test_documento_vazio_e_recusado(): void
    {
        $this->expectException(DomainException::class);
        $this->service->vincular($this->usuarioId, $this->fazendaId, '   ', 'cpf');
    }

    public function test_tipo_documento_invalido_e_recusado(): void
    {
        $this->expectException(DomainException::class);
        $this->service->vincular($this->usuarioId, $this->fazendaId, '11144477735', 'passaporte');
    }
}
