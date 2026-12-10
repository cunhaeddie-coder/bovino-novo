<?php

namespace Tests\Feature\VerticalFornecedor;

use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Papel;
use App\Services\AuthService;
use App\Services\FornecedorService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Isolamento do fornecedor entre fazendas (DA2/DA4, INV-029): o de uma
 * fazenda nunca aparece, muda nem vaza para outra, e o fornecedor que não é
 * "da fazenda" (do sistema, ponte do Marketplace, geral antigo) não é
 * tocado por nenhuma ação.
 */
class FornecedorIsolamentoTest extends TestCase
{
    use RefreshDatabase;

    private FornecedorService $fornecedores;

    private int $fazendaA;

    private int $fazendaB;

    private int $jose;

    private int $mariazinha;

    private string $tokenJose;

    private string $tokenMariazinha;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fornecedores = app(FornecedorService::class);

        $this->fazendaA = Fazenda::create(['nome' => 'Sítio Alegria'])->id;
        $this->fazendaB = Fazenda::create(['nome' => 'Chácara da Mariazinha'])->id;
        $auth = app(AuthService::class);
        $jose = $auth->registrar('José', 'jose@fazenda.com', null, 'senha123');
        $mariazinha = $auth->registrar('Mariazinha', 'maria@fazenda.com', null, 'senha456');
        $this->jose = $jose->id;
        $this->mariazinha = $mariazinha->id;
        Papel::create(['usuario_id' => $this->jose, 'fazenda_id' => $this->fazendaA, 'papel' => 'dono']);
        Papel::create(['usuario_id' => $this->mariazinha, 'fazenda_id' => $this->fazendaB, 'papel' => 'dono']);
        $this->tokenJose = $jose->createToken('teste')->plainTextToken;
        $this->tokenMariazinha = $mariazinha->createToken('teste')->plainTextToken;
    }

    private function doA(string $chave = 'a-1'): Fornecedor
    {
        return $this->fornecedores->cadastrar($this->jose, $this->fazendaA, 'Agropecuária Boa Vista', '65999991234', '11222333000181', $chave)['fornecedor'];
    }

    private function doB(string $chave = 'b-1'): Fornecedor
    {
        return $this->fornecedores->cadastrar($this->mariazinha, $this->fazendaB, 'Estância Rio Claro', '65922223333', '52998224725', $chave)['fornecedor'];
    }

    private function recusa(callable $acao, string $trecho): void
    {
        try {
            $acao();
            $this->fail('esperava DomainException, nenhuma foi lançada.');
        } catch (DomainException $e) {
            $this->assertStringContainsStringIgnoringCase($trecho, $e->getMessage());
        }
    }

    public function test_mesma_chave_em_fazendas_diferentes_cria_dois_fornecedores_independentes(): void
    {
        $a = $this->fornecedores->cadastrar($this->jose, $this->fazendaA, 'Casa do Gado', null, null, 'chave-comum');
        $b = $this->fornecedores->cadastrar($this->mariazinha, $this->fazendaB, 'Casa do Sal', null, null, 'chave-comum');

        $this->assertFalse($a['reenvio_detectado']);
        $this->assertFalse($b['reenvio_detectado'], 'b_e_intencao_propria_nao_reenvio_de_a');
        $this->assertNotSame($a['fornecedor']->id, $b['fornecedor']->id);
        $this->assertSame($this->fazendaA, (int) $a['fornecedor']->fresh()->fazenda_dona_id);
        $this->assertSame($this->fazendaB, (int) $b['fornecedor']->fresh()->fazenda_dona_id);
    }

    public function test_mesma_chave_de_arquivar_em_fazendas_diferentes_arquiva_os_dois(): void
    {
        $a = $this->doA();
        $b = $this->doB();

        $this->fornecedores->arquivar($this->jose, $this->fazendaA, $a->id, 'arq-comum');
        $this->fornecedores->arquivar($this->mariazinha, $this->fazendaB, $b->id, 'arq-comum');

        $this->assertNotNull($a->fresh()->arquivado_em);
        $this->assertNotNull($b->fresh()->arquivado_em);
    }

    public function test_usuario_de_uma_fazenda_nao_age_na_outra(): void
    {
        $this->doA();
        $b = $this->doB();

        $this->recusa(fn () => $this->fornecedores->cadastrar($this->jose, $this->fazendaB, 'Intruso Ltda', null, null, 'ataque-1'), 'Fazenda não encontrada');
        $this->recusa(fn () => $this->fornecedores->editar($this->jose, $this->fazendaB, $b->id, 'Renomeado', null, null, 'ataque-2'), 'Fazenda não encontrada');
        $this->recusa(fn () => $this->fornecedores->arquivar($this->jose, $this->fazendaB, $b->id, 'ataque-3'), 'Fazenda não encontrada');
        $this->recusa(fn () => $this->fornecedores->excluir($this->jose, $this->fazendaB, $b->id, 'ataque-4'), 'Fazenda não encontrada');

        $this->assertSame(1, Fornecedor::where('fazenda_dona_id', $this->fazendaB)->count());
        $this->assertSame('Estância Rio Claro', $b->fresh()->nome);
        $this->assertNull($b->fresh()->arquivado_em);
        $this->assertSame(1, EventoDominio::where('fazenda_id', $this->fazendaB)->count(), 'so_o_cadastro_legitimo');
    }

    public function test_fornecedor_de_outra_fazenda_e_nao_encontrado_em_toda_acao_e_nada_muda(): void
    {
        $b = $this->doB();
        $this->fornecedores->arquivar($this->mariazinha, $this->fazendaB, $b->id, 'b-arq');
        $outroB = $this->doB('b-2');
        $eventosAntes = EventoDominio::count();

        // José, na própria fazenda A, mira o id de um fornecedor da B.
        $this->recusa(fn () => $this->fornecedores->editar($this->jose, $this->fazendaA, $outroB->id, 'Renomeado', '65900000000', null, 'x-1'), 'não encontrado');
        $this->recusa(fn () => $this->fornecedores->arquivar($this->jose, $this->fazendaA, $outroB->id, 'x-2'), 'não encontrado');
        $this->recusa(fn () => $this->fornecedores->reativar($this->jose, $this->fazendaA, $b->id, 'x-3'), 'não encontrado');
        $this->recusa(fn () => $this->fornecedores->excluir($this->jose, $this->fazendaA, $outroB->id, 'x-4'), 'não encontrado');

        $this->assertSame('Estância Rio Claro', $outroB->fresh()->nome);
        $this->assertSame('65922223333', $outroB->fresh()->telefone);
        $this->assertNull($outroB->fresh()->arquivado_em);
        $this->assertNotNull($b->fresh()->arquivado_em);
        $this->assertSame($eventosAntes, EventoDominio::count());
    }

    public function test_fornecedor_que_nao_e_da_fazenda_nao_e_tocado_por_nenhuma_acao(): void
    {
        $sistema = Fornecedor::genericoDeAnimalRecebido();
        $ponte = Fornecedor::create(['nome' => 'Ponte do Marketplace', 'fazenda_id' => $this->fazendaB]);
        $geralAntigo = Fornecedor::create(['nome' => 'Fornecedor Geral Antigo']);
        $eventosAntes = EventoDominio::count();

        foreach ([$sistema, $ponte, $geralAntigo] as $i => $intocavel) {
            $this->recusa(fn () => $this->fornecedores->editar($this->jose, $this->fazendaA, $intocavel->id, 'Renomeado', null, null, "e-{$i}"), 'não encontrado');
            $this->recusa(fn () => $this->fornecedores->arquivar($this->jose, $this->fazendaA, $intocavel->id, "a-{$i}"), 'não encontrado');
            $this->recusa(fn () => $this->fornecedores->reativar($this->jose, $this->fazendaA, $intocavel->id, "r-{$i}"), 'não encontrado');
            $this->recusa(fn () => $this->fornecedores->excluir($this->jose, $this->fazendaA, $intocavel->id, "x-{$i}"), 'não encontrado');
        }

        $this->assertSame('Animal recebido em pagamento', $sistema->fresh()->nome);
        $this->assertSame('Ponte do Marketplace', $ponte->fresh()->nome);
        $this->assertSame('Fornecedor Geral Antigo', $geralAntigo->fresh()->nome);
        foreach ([$sistema, $ponte, $geralAntigo] as $intocavel) {
            $this->assertNull($intocavel->fresh()->arquivado_em);
        }
        $this->assertSame($eventosAntes, EventoDominio::count());
    }

    public function test_lista_de_cada_fazenda_traz_so_os_seus_e_nunca_nome_telefone_ou_documento_do_outro(): void
    {
        $this->doA();
        $this->doB();

        $paraA = $this->withHeader('Authorization', "Bearer {$this->tokenJose}")->getJson("/api/fornecedores?fazenda_id={$this->fazendaA}&incluir_arquivados=1");
        // O guard do Sanctum guarda o usuário da primeira requisição; sem isto a segunda sairia como José.
        $this->app['auth']->forgetGuards();
        $paraB = $this->withHeader('Authorization', "Bearer {$this->tokenMariazinha}")->getJson("/api/fornecedores?fazenda_id={$this->fazendaB}&incluir_arquivados=1");

        $paraA->assertOk();
        $paraB->assertOk();
        $this->assertSame(['Agropecuária Boa Vista'], collect($paraA->json('fornecedores'))->pluck('nome')->all());
        $this->assertSame(['Estância Rio Claro'], collect($paraB->json('fornecedores'))->pluck('nome')->all());
        foreach (['Estância Rio Claro', '65922223333', '52998224725'] as $dadoDeB) {
            $this->assertStringNotContainsString($dadoDeB, $paraA->getContent());
        }
        foreach (['Agropecuária Boa Vista', '65999991234', '11222333000181'] as $dadoDeA) {
            $this->assertStringNotContainsString($dadoDeA, $paraB->getContent());
        }
    }

    public function test_listar_a_fazenda_de_outro_e_recusado_sem_revelar_nada(): void
    {
        $this->doB();

        $resposta = $this->withHeader('Authorization', "Bearer {$this->tokenJose}")->getJson("/api/fornecedores?fazenda_id={$this->fazendaB}");

        $resposta->assertStatus(422);
        foreach (['Estância Rio Claro', '65922223333', '52998224725'] as $dadoDeB) {
            $this->assertStringNotContainsString($dadoDeB, $resposta->getContent());
        }
    }

    public function test_rotas_de_acao_sobre_fornecedor_de_outra_fazenda_dao_nao_encontrado_sem_vazar_dados_nem_mudar_nada(): void
    {
        $this->doA();
        $b = $this->doB();
        $jose = fn () => $this->withHeader('Authorization', "Bearer {$this->tokenJose}");

        $respostas = [
            $jose()->putJson("/api/fornecedores/{$b->id}", ['fazenda_id' => $this->fazendaA, 'nome' => 'Renomeado', 'chave_idempotencia' => 'h-1']),
            $jose()->postJson("/api/fornecedores/{$b->id}/arquivar", ['fazenda_id' => $this->fazendaA, 'chave_idempotencia' => 'h-2']),
            $jose()->postJson("/api/fornecedores/{$b->id}/reativar", ['fazenda_id' => $this->fazendaA, 'chave_idempotencia' => 'h-3']),
            $jose()->postJson("/api/fornecedores/{$b->id}/excluir", ['fazenda_id' => $this->fazendaA, 'chave_idempotencia' => 'h-4']),
            // e agindo na fazenda B, onde não tem relação:
            $jose()->putJson("/api/fornecedores/{$b->id}", ['fazenda_id' => $this->fazendaB, 'nome' => 'Renomeado', 'chave_idempotencia' => 'h-5']),
            $jose()->postJson("/api/fornecedores/{$b->id}/excluir", ['fazenda_id' => $this->fazendaB, 'chave_idempotencia' => 'h-6']),
        ];

        foreach ($respostas as $i => $resposta) {
            $resposta->assertStatus(422);
            foreach (['Estância Rio Claro', '65922223333', '52998224725'] as $dado) {
                $this->assertStringNotContainsString($dado, $resposta->getContent(), "resposta {$i} vazou {$dado}");
            }
        }
        foreach ([0, 1, 2, 3] as $i) {
            $this->assertStringContainsStringIgnoringCase('não encontrado', $respostas[$i]->json('mensagem'));
        }

        $banco = $b->fresh();
        $this->assertSame('Estância Rio Claro', $banco->nome);
        $this->assertNull($banco->arquivado_em);
        $this->assertSame(1, EventoDominio::where('fazenda_id', $this->fazendaB)->count());
    }

    public function test_fornecedor_inexistente_e_o_de_outra_fazenda_recebem_a_mesma_resposta(): void
    {
        $b = $this->doB();
        $jose = fn () => $this->withHeader('Authorization', "Bearer {$this->tokenJose}");
        $corpo = ['fazenda_id' => $this->fazendaA, 'chave_idempotencia' => 'mesma-resposta'];

        $deOutra = $jose()->postJson("/api/fornecedores/{$b->id}/arquivar", $corpo);
        $inexistente = $jose()->postJson('/api/fornecedores/999999/arquivar', $corpo);

        $this->assertSame($inexistente->getStatusCode(), $deOutra->getStatusCode());
        $this->assertSame(
            preg_replace('/\d+/', '#', $inexistente->json('mensagem')),
            preg_replace('/\d+/', '#', $deOutra->json('mensagem')),
        );
    }
}
