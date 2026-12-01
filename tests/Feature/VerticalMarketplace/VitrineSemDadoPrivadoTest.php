<?php

namespace Tests\Feature\VerticalMarketplace;

use App\Models\Animal;
use App\Models\Anuncio;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Lote;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\AuthService;
use App\Services\NegociacaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Etapa 1b, achado A3 (SCHEMA-CONTRATO-MARKETPLACE.md §11, DA4): a vitrine e a
 * lista de negociações devolvem lista fechada de campos. Nunca custo, lote,
 * mãe, datas do animal, Titular nem chave de idempotência.
 */
class VitrineSemDadoPrivadoTest extends TestCase
{
    use RefreshDatabase;

    private const PROIBIDOS = [
        'custo_aquisicao', 'lote_id', 'mae_id', 'peso_nascimento', 'data_saida', 'titular_id', 'chave_idempotencia',
    ];

    private int $vendedora;

    private int $compradora;

    private string $tokenVendedor;

    private string $tokenComprador;

    private string $tokenSemFazenda;

    private int $anuncioId;

    private int $negociacaoId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vendedora = $this->fazenda('Fazenda Boa Vista', 'joao@x.com', 'tokenVendedor');
        $this->compradora = $this->fazenda('Sítio Primavera', 'maria@x.com', 'tokenComprador');
        app(AuthService::class)->registrar('Visitante', 'visitante@x.com', null, 'senha123');
        $this->tokenSemFazenda = $this->postJson('/api/auth/login', ['identificador' => 'visitante@x.com', 'senha' => 'senha123'])->json('token');

        $lote = Lote::create(['fazenda_id' => $this->vendedora, 'qtd_animais' => 2, 'custo_aquisicao' => 4321.09]);
        $mae = Animal::create(['fazenda_id' => $this->vendedora, 'custo_aquisicao' => 10, 'status' => 'ativo']);
        $a1 = Animal::create([
            'fazenda_id' => $this->vendedora, 'lote_id' => $lote->id, 'mae_id' => $mae->id,
            'peso_nascimento' => 31.5, 'raca' => 'Nelore', 'categoria' => 'novilha', 'status' => 'ativo',
        ]);
        $a2 = Animal::create(['fazenda_id' => $this->vendedora, 'custo_aquisicao' => 987.65, 'raca' => 'Angus', 'categoria' => 'boi', 'status' => 'ativo']);
        $anuncio = Anuncio::create(['fazenda_id' => $this->vendedora, 'preco_total' => 5555.55, 'status' => 'ativo', 'publicado_em' => now()]);
        $anuncio->animais()->attach([$a1->id, $a2->id]);
        $this->anuncioId = $anuncio->id;

        $joao = Usuario::where('email', 'joao@x.com')->value('id');
        $maria = Usuario::where('email', 'maria@x.com')->value('id');
        $servico = app(NegociacaoService::class);
        $this->negociacaoId = $servico->propor($maria, $anuncio->id, $this->compradora, 5100.10, 'neg-vit')['negociacao']->id;
        $servico->aceitar($joao, $this->negociacaoId);
    }

    private function fazenda(string $nome, string $email, string $propriedadeToken): int
    {
        $fazenda = Fazenda::create(['nome' => $nome, 'estado' => 'MT']);
        $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']);
        $fazenda->update(['titular_id' => $titular->id]);
        Kyc::create(['titular_id' => $titular->id, 'status' => 'aprovado', 'verificado_em' => now()]);
        $usuario = app(AuthService::class)->registrar($nome, $email, null, 'senha123');
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $fazenda->id, 'papel' => 'dono']);
        $this->{$propriedadeToken} = $this->postJson('/api/auth/login', ['identificador' => $email, 'senha' => 'senha123'])->json('token');

        return $fazenda->id;
    }

    private function como(string $token): self
    {
        Auth::forgetGuards();

        return $this->withHeader('Authorization', "Bearer {$token}");
    }

    private function assertSemDadoPrivado(string $json): void
    {
        foreach (self::PROIBIDOS as $campo) {
            $this->assertStringNotContainsString("\"{$campo}\"", $json, "vazou_{$campo}");
        }
        foreach (['987.65', '4321.09'] as $valor) {
            $this->assertStringNotContainsString($valor, $json, "vazou_valor_{$valor}");
        }
    }

    public function test_vitrine_para_usuario_sem_fazenda_nao_tem_dado_privado(): void
    {
        $r = $this->como($this->tokenSemFazenda)->getJson('/api/anuncios');

        $r->assertOk();
        $this->assertCount(1, $r->json('anuncios'));
        $this->assertSemDadoPrivado($r->getContent());
        $this->assertSame('Fazenda Boa Vista', $r->json('anuncios.0.fazenda.nome'));
        $this->assertSame('MT', $r->json('anuncios.0.fazenda.estado'));
        $this->assertEquals(5555.55, $r->json('anuncios.0.preco_total'));
        $this->assertSame('ativo', $r->json('anuncios.0.status'));
        $this->assertCount(2, $r->json('anuncios.0.animais'));
        $racas = collect($r->json('anuncios.0.animais'))->pluck('raca')->sort()->values()->all();
        $this->assertSame(['Angus', 'Nelore'], $racas);
        $this->assertSame('boi', collect($r->json('anuncios.0.animais'))->firstWhere('raca', 'Angus')['categoria']);
    }

    public function test_lista_de_negociacoes_nao_tem_dado_privado_nos_dois_lados(): void
    {
        foreach ([[$this->tokenVendedor, $this->vendedora], [$this->tokenComprador, $this->compradora]] as [$token, $fazenda]) {
            $r = $this->como($token)->getJson("/api/negociacoes?fazenda_id={$fazenda}");

            $r->assertOk();
            $this->assertCount(1, $r->json('negociacoes'));
            $this->assertSemDadoPrivado($r->getContent());
            $this->assertSame('Fazenda Boa Vista', $r->json('negociacoes.0.anuncio.fazenda.nome'));
            $this->assertSame('Sítio Primavera', $r->json('negociacoes.0.fazenda_compradora.nome'));
            $this->assertSame('aceita', $r->json('negociacoes.0.status'));
            $this->assertEquals(5100.10, $r->json('negociacoes.0.preco_proposto'));
            $this->assertEquals(5555.55, $r->json('negociacoes.0.anuncio.preco_total'));
            $this->assertCount(2, $r->json('negociacoes.0.anuncio.animais'));
        }
    }

    public function test_a_lista_da_propria_fazenda_continua_com_os_dados_dela(): void
    {
        $r = $this->como($this->tokenVendedor)->getJson("/api/anuncios?fazenda_id={$this->vendedora}");

        $r->assertOk();
        $this->assertStringContainsString('987.65', $r->getContent());
    }
}
