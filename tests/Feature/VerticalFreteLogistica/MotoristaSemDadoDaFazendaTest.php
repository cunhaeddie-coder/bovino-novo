<?php

namespace Tests\Feature\VerticalFreteLogistica;

use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\PropostaFreteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MontaFrete;
use Tests\TestCase;

/**
 * INV-029 (LFR6, FM3 = A): o motorista aprovado vê o pedido aberto sem o nome da fazenda, o lugar do embarque, o telefone e o id da
 * fazenda; o telefone e o lugar só chegam a quem a fazenda contratou, e o frete de outro motorista, o aberto e o que a contratação
 * desfez recebem a mesma recusa.
 */
class MotoristaSemDadoDaFazendaTest extends TestCase
{
    use MontaFrete, RefreshDatabase;

    private function como(Usuario $u): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$u->createToken('t')->plainTextToken);
    }

    public function test_o_pedido_aberto_nao_traz_nada_que_identifique_a_fazenda(): void
    {
        $fazenda = Fazenda::create(['nome' => 'Fazenda Santa Rita do Pantanal']);
        $dono = Usuario::create(['nome' => 'José da Silva Prado', 'email' => 'prado@fazenda.com']);
        Papel::create(['usuario_id' => $dono->id, 'fazenda_id' => $fazenda->id, 'papel' => 'dono']);
        $ordem = $this->pedirFrete($dono->id, $fazenda->id, 'p1', ['embarque' => 'Retiro do Jacaré, porteira vermelha', 'telefone_contato' => '(67) 99777-1234', 'observacao' => 'Gado manso']);
        $m = $this->motoristaAprovado();

        $r = $this->como($m->usuario)->getJson('/api/motorista/fretes-abertos')->assertOk();
        $corpo = $r->getContent();

        $this->assertSame([$ordem->id], collect($r->json('fretes_abertos'))->pluck('id')->all());
        $this->assertSame('Gado manso', $r->json('fretes_abertos.0.observacao'));
        foreach (['Santa Rita', 'Prado', 'prado@fazenda.com', 'Retiro do Jacaré', 'porteira', '99777', '997771234', 'fazenda_id', 'embarque', 'telefone', 'chave_idempotencia'] as $naoPode) {
            $this->assertStringNotContainsString($naoPode, $corpo, "o pedido aberto trouxe: {$naoPode}");
        }
        // o destino é o do frete (parte do pedido), não da fazenda
        $this->assertSame('Frigorífico Pantanal', $r->json('fretes_abertos.0.destino.nome'));
    }

    public function test_o_lance_e_a_lista_de_lances_tambem_nao_trazem_dado_da_fazenda(): void
    {
        $fazenda = Fazenda::create(['nome' => 'Fazenda Santa Rita do Pantanal']);
        $dono = Usuario::create(['nome' => 'José da Silva Prado']);
        Papel::create(['usuario_id' => $dono->id, 'fazenda_id' => $fazenda->id, 'papel' => 'dono']);
        $ordem = $this->pedirFrete($dono->id, $fazenda->id, 'p1', ['telefone_contato' => '(67) 99777-1234']);
        $m = $this->motoristaAprovado();

        $lance = $this->como($m->usuario)->postJson("/api/motorista/fretes-abertos/{$ordem->id}/lances", ['valor' => 4900.00, 'chave_idempotencia' => 'k1'])->assertCreated();
        $lista = $this->como($m->usuario)->getJson('/api/motorista/lances')->assertOk();

        foreach ([$lance->getContent(), $lista->getContent()] as $corpo) {
            foreach (['Santa Rita', 'Prado', '99777', 'fazenda', 'embarque', 'telefone'] as $naoPode) {
                $this->assertStringNotContainsString($naoPode, $corpo, "trouxe: {$naoPode}");
            }
        }
        $this->assertStringContainsString('"valor":"4900.00"', str_replace(' ', '', $lista->getContent()));
    }

    public function test_o_contratado_ve_o_telefone_e_o_embarque_so_depois_de_contratado_e_nunca_o_cpf_nem_o_email_do_dono(): void
    {
        $fazenda = Fazenda::create(['nome' => 'Fazenda Santa Rita do Pantanal']);
        $dono = Usuario::create(['nome' => 'José da Silva Prado', 'email' => 'prado@fazenda.com', 'celular' => '67988880000']);
        Papel::create(['usuario_id' => $dono->id, 'fazenda_id' => $fazenda->id, 'papel' => 'dono']);
        $ordem = $this->pedirFrete($dono->id, $fazenda->id, 'p1', ['embarque' => 'Retiro do Jacaré', 'telefone_contato' => '(67) 99777-1234']);
        $m = $this->motoristaAprovado();
        $lance = app(PropostaFreteService::class)->darLance($m->usuario_id, $ordem->id, 5300.00, 'k1')['proposta'];

        $this->como($m->usuario)->getJson("/api/motorista/fretes/{$ordem->id}")->assertStatus(422)->assertJsonPath('mensagem', 'Este frete não foi encontrado.');

        app(PropostaFreteService::class)->aceitarProposta($dono->id, $ordem->id, $lance->id, '2026-12-31');
        $r = $this->como($m->usuario)->getJson("/api/motorista/fretes/{$ordem->id}")->assertOk();

        $this->assertSame('(67) 99777-1234', $r->json('frete.telefone_contato'));
        $this->assertSame('Retiro do Jacaré', $r->json('frete.embarque'));
        $this->assertSame('contratado', $r->json('frete.situacao'));
        foreach (['prado@fazenda.com', '67988880000', 'José da Silva Prado'] as $naoPode) {
            $this->assertStringNotContainsString($naoPode, $r->getContent());
        }
    }

    public function test_pedido_de_outra_fazenda_e_o_que_nao_existe_recebem_a_mesma_recusa_no_frete(): void
    {
        $fazenda = Fazenda::create(['nome' => 'Fazenda Alegria']);
        $dono = Usuario::create(['nome' => 'José']);
        Papel::create(['usuario_id' => $dono->id, 'fazenda_id' => $fazenda->id, 'papel' => 'dono']);
        $ordem = $this->pedirFrete($dono->id, $fazenda->id, 'p1');
        $m = $this->motoristaAprovado();

        $existe = $this->como($m->usuario)->getJson("/api/motorista/fretes/{$ordem->id}");
        $nao = $this->como($m->usuario)->getJson('/api/motorista/fretes/987654');

        $this->assertSame($existe->getContent(), $nao->getContent());
        $this->assertSame(422, $existe->getStatusCode());
    }
}
