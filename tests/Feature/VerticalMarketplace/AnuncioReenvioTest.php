<?php

namespace Tests\Feature\VerticalMarketplace;

use App\Models\Animal;
use App\Models\Anuncio;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\AnuncioService;
use App\Services\AuthService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Etapa 1b, achado C12 (SCHEMA-CONTRATO-MARKETPLACE.md §11): o anúncio ganha
 * chave de idempotência, escopada pela fazenda.
 */
class AnuncioReenvioTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: int, 1: int, 2: int} [fazenda, usuario, animal] */
    private function fazendaComAnimal(string $nome, float $custo): array
    {
        $fazenda = Fazenda::create(['nome' => $nome])->id;
        $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']);
        Fazenda::where('id', $fazenda)->update(['titular_id' => $titular->id]);
        Kyc::create(['titular_id' => $titular->id, 'status' => 'aprovado', 'verificado_em' => now()]);
        $usuario = Usuario::create(['nome' => "Dono {$nome}"])->id;
        Papel::create(['usuario_id' => $usuario, 'fazenda_id' => $fazenda, 'papel' => 'dono']);
        $animal = Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo'])->id;

        return [$fazenda, $usuario, $animal];
    }

    public function test_reenvio_sequencial_com_a_mesma_chave_devolve_o_mesmo_anuncio(): void
    {
        [$fazenda, $usuario, $animal] = $this->fazendaComAnimal('Fazenda Um', 555.55);
        $servico = app(AnuncioService::class);

        $primeiro = $servico->publicar($usuario, $fazenda, 2345.67, [$animal], 'pub-1');
        $segundo = $servico->publicar($usuario, $fazenda, 2345.67, [$animal], 'pub-1');

        $this->assertFalse($primeiro['reenvio_detectado']);
        $this->assertTrue($segundo['reenvio_detectado']);
        $this->assertSame($primeiro['anuncio']->id, $segundo['anuncio']->id);
        $this->assertSame(1, Anuncio::count());
        $this->assertSame('pub-1', Anuncio::sole()->chave_idempotencia);
        $this->assertSame(1, Anuncio::sole()->animais()->count());
    }

    public function test_chaves_diferentes_na_mesma_fazenda_sao_anuncios_diferentes(): void
    {
        [$fazenda, $usuario, $animal] = $this->fazendaComAnimal('Fazenda Dois', 700.10);
        $servico = app(AnuncioService::class);

        $a = $servico->publicar($usuario, $fazenda, 1000.10, [$animal], 'pub-a');
        $b = $servico->publicar($usuario, $fazenda, 1000.10, [$animal], 'pub-b');

        $this->assertNotSame($a['anuncio']->id, $b['anuncio']->id);
        $this->assertFalse($b['reenvio_detectado']);
    }

    public function test_mesma_chave_em_fazendas_diferentes_nao_colide_nem_devolve_o_anuncio_de_outra(): void
    {
        [$fazendaA, $usuarioA, $animalA] = $this->fazendaComAnimal('Fazenda A', 301.01);
        [$fazendaB, $usuarioB, $animalB] = $this->fazendaComAnimal('Fazenda B', 402.02);
        $servico = app(AnuncioService::class);

        $a = $servico->publicar($usuarioA, $fazendaA, 1500.50, [$animalA], 'chave-igual');
        $b = $servico->publicar($usuarioB, $fazendaB, 2600.60, [$animalB], 'chave-igual');

        $this->assertFalse($b['reenvio_detectado']);
        $this->assertNotSame($a['anuncio']->id, $b['anuncio']->id);
        $this->assertSame($fazendaB, $b['anuncio']->fazenda_id);
        $this->assertEquals(2600.60, $b['anuncio']->preco_total);
        $this->assertSame(2, Anuncio::count());
    }

    public function test_chave_vazia_e_recusada(): void
    {
        [$fazenda, $usuario, $animal] = $this->fazendaComAnimal('Fazenda Tres', 111.11);

        $this->expectException(DomainException::class);
        app(AnuncioService::class)->publicar($usuario, $fazenda, 100.00, [$animal], '  ');
    }

    public function test_anuncios_antigos_sem_chave_convivem_na_mesma_fazenda(): void
    {
        [$fazenda, $usuario, $animal] = $this->fazendaComAnimal('Fazenda Quatro', 222.22);
        Anuncio::create(['fazenda_id' => $fazenda, 'preco_total' => 10, 'status' => 'encerrado', 'publicado_em' => now()]);
        Anuncio::create(['fazenda_id' => $fazenda, 'preco_total' => 20, 'status' => 'encerrado', 'publicado_em' => now()]);

        $r = app(AnuncioService::class)->publicar($usuario, $fazenda, 300.30, [$animal], 'nova');

        $this->assertFalse($r['reenvio_detectado']);
        $this->assertSame(3, Anuncio::count());
    }

    public function test_rota_exige_a_chave_e_reenvio_responde_200(): void
    {
        [$fazenda, , $animal] = $this->fazendaComAnimal('Fazenda Http', 333.33);
        $usuario = app(AuthService::class)->registrar('Dono Http', 'http@x.com', null, 'senha123');
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $fazenda, 'papel' => 'dono']);
        $token = $this->postJson('/api/auth/login', ['identificador' => 'http@x.com', 'senha' => 'senha123'])->json('token');
        $corpo = ['fazenda_id' => $fazenda, 'preco_total' => 1234.56, 'animal_ids' => [$animal]];

        $this->withHeader('Authorization', "Bearer {$token}")->postJson('/api/anuncios', $corpo)->assertStatus(422);

        $primeiro = $this->withHeader('Authorization', "Bearer {$token}")->postJson('/api/anuncios', $corpo + ['chave_idempotencia' => 'form-1']);
        $primeiro->assertStatus(201)->assertJsonPath('reenvio_detectado', false);

        $reenvio = $this->withHeader('Authorization', "Bearer {$token}")->postJson('/api/anuncios', $corpo + ['chave_idempotencia' => 'form-1']);
        $reenvio->assertStatus(200)->assertJsonPath('reenvio_detectado', true);
        $this->assertSame($primeiro->json('anuncio.id'), $reenvio->json('anuncio.id'));
        $this->assertSame(1, Anuncio::count());
    }
}
