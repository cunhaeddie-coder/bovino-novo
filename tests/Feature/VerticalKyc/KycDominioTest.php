<?php

namespace Tests\Feature\VerticalKyc;

use App\Models\Animal;
use App\Models\EmbargoIbama;
use App\Models\EnvioDeVerificacao;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AnuncioService;
use App\Services\KycService;
use App\Services\NegociacaoService;
use App\Services\TitularService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Teste de domínio do Vertical 23 (KYC), reaberto pelo Vertical 25
 * (Titular) — nasce de VERTICAL-KYC.md/SCHEMA-CONTRATO-KYC.md e
 * VERTICAL-TITULAR.md/SCHEMA-CONTRATO-TITULAR.md. Reproduz LAB-FA-028
 * (aprovação automática), hoje pela verificação da DQ13-R (etapa 5).
 */
class KycDominioTest extends TestCase
{
    use RefreshDatabase;

    private TitularService $titulares;

    private KycService $kyc;

    private AnuncioService $anuncios;

    private NegociacaoService $negociacoes;

    private int $fazendaId;

    private int $usuarioId;

    private const CPF_VALIDO = '11144477735';

    private const CNPJ_VALIDO = '11222333000181';

    protected function setUp(): void
    {
        parent::setUp();
        $this->titulares = app(TitularService::class);
        $this->kyc = app(KycService::class);
        $this->anuncios = app(AnuncioService::class);
        $this->negociacoes = app(NegociacaoService::class);

        $this->fazendaId = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $this->usuarioId = Usuario::create(['nome' => 'José'])->id;
        Papel::create(['usuario_id' => $this->usuarioId, 'fazenda_id' => $this->fazendaId, 'papel' => 'dono']);
    }

    // ── KycService — a verificação automática (DQ13-R) ──────────────────

    private function vincular(string $documento, string $tipo, ?int $fazendaId = null, ?int $usuarioId = null): int
    {
        return $this->titulares->vincular($usuarioId ?? $this->usuarioId, $fazendaId ?? $this->fazendaId, $documento, $tipo)->titular_id;
    }

    private function verificar(int $titularId, ?int $usuarioId = null): void
    {
        $this->kyc->enviar($usuarioId ?? $this->usuarioId, $titularId, 'José da Silva', true, true, "envio-{$titularId}");
    }

    private function vincularEVerificar(string $documento, string $tipo): int
    {
        $titularId = $this->vincular($documento, $tipo);
        $this->verificar($titularId);

        return $titularId;
    }

    private function recusaDoEnvio(int $titularId): string
    {
        try {
            $this->verificar($titularId);
        } catch (DomainException $e) {
            return $e->getMessage();
        }
        $this->fail('o envio devia ser recusado');
    }

    public function test_enviar_cpf_valido_aprova(): void
    {
        $titularId = $this->vincularEVerificar(self::CPF_VALIDO, 'cpf');

        $this->assertSame('aprovado', Kyc::where('titular_id', $titularId)->value('status'));
    }

    public function test_enviar_cnpj_valido_aprova(): void
    {
        $titularId = $this->vincularEVerificar(self::CNPJ_VALIDO, 'cnpj');

        $this->assertSame('aprovado', Kyc::where('titular_id', $titularId)->value('status'));
    }

    /** INV-048 — o dígito errado recusa e não grava. */
    public function test_enviar_cpf_com_checksum_invalido_recusa_e_nao_grava_inv048(): void
    {
        $titularId = $this->vincular('11144477736', 'cpf'); // último dígito errado

        $this->assertSame(TitularService::DOCUMENTO_INVALIDO, $this->recusaDoEnvio($titularId));
        $this->assertSame([0, 0], [Kyc::count(), EnvioDeVerificacao::count()]);
    }

    public function test_enviar_cpf_com_todos_digitos_iguais_recusa_e_nao_grava(): void
    {
        $titularId = $this->vincular('11111111111', 'cpf');

        $this->assertSame(TitularService::DOCUMENTO_INVALIDO, $this->recusaDoEnvio($titularId));
        $this->assertSame([0, 0], [Kyc::count(), EnvioDeVerificacao::count()]);
    }

    /** INV-048 — o Bovino não consulta o IBAMA: a linha na tabela antiga não reprova. */
    public function test_enviar_com_embargo_na_tabela_antiga_aprova_inv048(): void
    {
        EmbargoIbama::create(['documento' => self::CPF_VALIDO, 'situacao' => 'ativo']);

        $titularId = $this->vincularEVerificar(self::CPF_VALIDO, 'cpf');

        $this->assertSame('aprovado', Kyc::where('titular_id', $titularId)->value('status'));
    }

    /** A10 (etapa 5): a fazenda não troca de titular, então a verificação de um documento nunca passa para outro. */
    public function test_a_fazenda_nao_troca_de_titular_e_o_kyc_fica_onde_estava(): void
    {
        $titularId = $this->vincularEVerificar(self::CPF_VALIDO, 'cpf');

        try {
            $this->vincular(self::CNPJ_VALIDO, 'cnpj');
            $this->fail('o vincular devia recusar');
        } catch (DomainException $e) {
            $this->assertSame(TitularService::JA_TEM_TITULAR, $e->getMessage());
        }

        $this->assertSame($titularId, Kyc::sole()->titular_id);
    }

    /** Titular do Vertical 25 — duas Fazendas do mesmo documento compartilham o Kyc. */
    public function test_duas_fazendas_do_mesmo_titular_compartilham_o_kyc(): void
    {
        $this->vincularEVerificar(self::CNPJ_VALIDO, 'cnpj');

        $outraFazenda = Fazenda::create(['nome' => 'Fazenda Irmã']);
        Papel::create(['usuario_id' => $this->usuarioId, 'fazenda_id' => $outraFazenda->id, 'papel' => 'dono']);
        $this->vincular(self::CNPJ_VALIDO, 'cnpj', $outraFazenda->id);

        // A segunda Fazenda já publica sem novo envio — a verificação é do Titular.
        $animal = Animal::create(['fazenda_id' => $outraFazenda->id, 'custo_aquisicao' => 1000, 'status' => 'ativo']);
        $anuncio = $this->anuncios->publicar($this->usuarioId, $outraFazenda->id, 1350, [$animal->id], 'anuncio-k1')['anuncio'];

        $this->assertSame('ativo', $anuncio->status);
        $this->assertSame(1, Kyc::count());
    }

    public function test_quem_nao_e_dono_nao_envia_a_verificacao_do_titular(): void
    {
        $titularId = $this->vincular(self::CPF_VALIDO, 'cpf');
        $estranho = Usuario::create(['nome' => 'Estranho'])->id;

        $this->expectException(DomainException::class);
        $this->verificar($titularId, $estranho);
    }

    // ── AnuncioService — gate de KYC ao publicar (INV-046) ──────────────

    public function test_publicar_anuncio_sem_titular_vinculado_e_recusado(): void
    {
        $animal = Animal::create(['fazenda_id' => $this->fazendaId, 'custo_aquisicao' => 1000, 'status' => 'ativo']);

        $this->expectException(DomainException::class);
        $this->anuncios->publicar($this->usuarioId, $this->fazendaId, 1000, [$animal->id], 'anuncio-k2');
    }

    public function test_publicar_anuncio_exige_kyc_aprovado_inv046(): void
    {
        $this->titulares->vincular($this->usuarioId, $this->fazendaId, self::CPF_VALIDO, 'cpf'); // vinculado, mas sem KYC submetido ainda
        $animal = Animal::create(['fazenda_id' => $this->fazendaId, 'custo_aquisicao' => 1000, 'status' => 'ativo']);

        $this->expectException(DomainException::class);
        $this->anuncios->publicar($this->usuarioId, $this->fazendaId, 1000, [$animal->id], 'anuncio-k3');
    }

    public function test_publicar_anuncio_funciona_com_kyc_aprovado(): void
    {
        $this->vincularEVerificar(self::CPF_VALIDO, 'cpf');
        $animal = Animal::create(['fazenda_id' => $this->fazendaId, 'custo_aquisicao' => 1000, 'status' => 'ativo']);

        $anuncio = $this->anuncios->publicar($this->usuarioId, $this->fazendaId, 1000, [$animal->id], 'anuncio-k4')['anuncio'];

        $this->assertSame('ativo', $anuncio->status);
        $this->assertNotNull($anuncio->publicado_em);
        $this->assertSame(1, $anuncio->animais()->count());
    }

    public function test_publicar_anuncio_com_kyc_suspenso_e_recusado(): void
    {
        $titularId = $this->vincularEVerificar(self::CPF_VALIDO, 'cpf');
        Kyc::where('titular_id', $titularId)->update(['status' => 'suspenso']);
        $animal = Animal::create(['fazenda_id' => $this->fazendaId, 'custo_aquisicao' => 1000, 'status' => 'ativo']);

        $this->expectException(DomainException::class);
        $this->anuncios->publicar($this->usuarioId, $this->fazendaId, 1000, [$animal->id], 'anuncio-k5');
    }

    public function test_publicar_anuncio_sem_relacao_com_fazenda_e_recusado(): void
    {
        $this->vincularEVerificar(self::CPF_VALIDO, 'cpf');
        $outraFazenda = Fazenda::create(['nome' => 'Outra']);
        $animal = Animal::create(['fazenda_id' => $this->fazendaId, 'custo_aquisicao' => 1000, 'status' => 'ativo']);

        $this->expectException(DomainException::class);
        $this->anuncios->publicar($this->usuarioId, $outraFazenda->id, 1000, [$animal->id], 'anuncio-k6');
    }

    // ── NegociacaoService::propor() — gate de KYC do comprador (INV-047) ─

    public function test_propor_negociacao_exige_kyc_aprovado_do_comprador_inv047(): void
    {
        $this->vincularEVerificar(self::CPF_VALIDO, 'cpf');
        $animal = Animal::create(['fazenda_id' => $this->fazendaId, 'custo_aquisicao' => 1000, 'status' => 'ativo']);
        $anuncio = $this->anuncios->publicar($this->usuarioId, $this->fazendaId, 1000, [$animal->id], 'anuncio-k7')['anuncio'];

        // Comprador SEM Titular/KYC.
        $fazendaCompradora = Fazenda::create(['nome' => 'Compradora']);
        $usuarioComprador = Usuario::create(['nome' => 'Maria']);
        Papel::create(['usuario_id' => $usuarioComprador->id, 'fazenda_id' => $fazendaCompradora->id, 'papel' => 'dono']);

        $this->expectException(DomainException::class);
        $this->negociacoes->propor($usuarioComprador->id, $anuncio->id, $fazendaCompradora->id, 1000, 'neg-1');
    }

    public function test_propor_negociacao_funciona_com_kyc_aprovado_do_comprador(): void
    {
        $this->vincularEVerificar(self::CPF_VALIDO, 'cpf');
        $animal = Animal::create(['fazenda_id' => $this->fazendaId, 'custo_aquisicao' => 1000, 'status' => 'ativo']);
        $anuncio = $this->anuncios->publicar($this->usuarioId, $this->fazendaId, 1000, [$animal->id], 'anuncio-k8')['anuncio'];

        $fazendaCompradora = Fazenda::create(['nome' => 'Compradora']);
        $usuarioComprador = Usuario::create(['nome' => 'Maria']);
        Papel::create(['usuario_id' => $usuarioComprador->id, 'fazenda_id' => $fazendaCompradora->id, 'papel' => 'dono']);
        $titularComprador = $this->vincular(self::CNPJ_VALIDO, 'cnpj', $fazendaCompradora->id, $usuarioComprador->id);
        $this->verificar($titularComprador, $usuarioComprador->id);

        $resultado = $this->negociacoes->propor($usuarioComprador->id, $anuncio->id, $fazendaCompradora->id, 1000, 'neg-2');

        $this->assertFalse($resultado['reenvio_detectado']);
        $this->assertSame('proposta', $resultado['negociacao']->status);
    }
}
