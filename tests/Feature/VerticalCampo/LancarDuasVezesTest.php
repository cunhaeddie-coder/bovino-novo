<?php

namespace Tests\Feature\VerticalCampo;

use App\Models\EventoSaude;
use App\Models\Morte;
use App\Models\Nascimento;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\VerticalCampo\Concerns\PreparaCampo;
use Tests\TestCase;

/**
 * E4-A7.LA1: dois "Lançar como…" do mesmo envio ao mesmo tempo dão a mesma resposta. O segundo pedido espera a trava do envio e, quando ela
 * sai, acha o envio já lançado. Se é o mesmo pedido (a mesma chave, a mesma pessoa, o mesmo tipo de fato), responde igual ao primeiro
 * (`reenvio_detectado`); outra chave, outra pessoa ou outro tipo de fato continuam recusados com a frase de hoje.
 *
 * A corrida se simula escondendo o fato da conferência da chave que vem ANTES da transação (um escopo que vale uma vez só): a chave já
 * está gravada, mas o segundo pedido só a vê depois da trava, como na corrida de verdade.
 */
class LancarDuasVezesTest extends TestCase
{
    use PreparaCampo;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararCampo();
        Carbon::setTestNow('2026-12-08 15:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function lancar(string $rota, array $corpo): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer {$this->token}", 'Accept' => 'application/json'])
            ->postJson($rota, $corpo + ['fazenda_id' => $this->fazenda]);
    }

    /** A conferência da chave antes da transação não vê o fato, uma vez só (o segundo pedido ainda não o tinha visto). */
    private function esconderAConferenciaDaChave(string $modelo): void
    {
        $modelo::addGlobalScope('so_na_primeira', new class implements Scope
        {
            private bool $usado = false;

            public function apply(Builder $builder, Model $model): void
            {
                if (! $this->usado) {
                    $this->usado = true;
                    $builder->whereRaw('1 = 0');
                }
            }
        });
    }

    private function corpoDaMorte(int $animal, string $chave, int $envio): array
    {
        return ['tipo' => 'morte', 'causa' => 'doença', 'animal_ids' => [$animal], 'data' => $this->diaAtras(0), 'chave_idempotencia' => $chave, 'envio_id' => $envio];
    }

    public function test_o_segundo_lancar_da_morte_com_a_mesma_chave_responde_igual_ao_primeiro(): void
    {
        [$a, $b] = $this->bovinos(2);
        $this->como('vaqueiro')->contar('ld-morte', ['alvo_tipo' => 'animal', 'alvo_id' => $a])->assertStatus(201);
        $envio = $this->envioAberto('ld-morte');
        $this->como('gerente');
        $primeira = $this->lancar('/api/mortes', $this->corpoDaMorte($a, 'ld-m1', $envio))->assertStatus(201);
        $this->assertSame(1, DB::table('mortes')->count());
        $eventos = DB::table('eventos_dominio')->count();

        $this->esconderAConferenciaDaChave(Morte::class);
        $segunda = $this->lancar('/api/mortes', $this->corpoDaMorte($a, 'ld-m1', $envio))->assertSuccessful();

        $this->assertTrue($segunda->json('reenvio_detectado'));
        $this->assertSame($primeira->json('morte.id'), $segunda->json('morte.id'));
        $this->assertSame(1, DB::table('mortes')->count());
        $this->assertSame($eventos, DB::table('eventos_dominio')->count(), 'nenhum fato nem evento a mais');
        $this->assertSame('lancado', DB::table('envios_campo')->where('id', $envio)->value('situacao'));
        $this->assertNotSame($b, $a);
    }

    public function test_o_segundo_lancar_da_saude_e_do_nascimento_com_a_mesma_chave_responde_igual_ao_primeiro(): void
    {
        $vaca = $this->bovino(['sexo' => 'femea', 'categoria' => 'vaca']);
        $b = $this->bovino()->id;
        $insumo = $this->comprarVacina();
        $this->como('vaqueiro')->contar('ld-saude', ['alvo_tipo' => 'animal', 'alvo_id' => $b])->assertStatus(201);
        $this->como('vaqueiro')->contar('ld-parto', ['alvo_tipo' => 'animal', 'alvo_id' => $vaca->id])->assertStatus(201);
        $saude = ['animal_ids' => [$b], 'insumo_id' => $insumo, 'quantidade' => 1, 'descricao' => 'Vacina', 'data_aplicacao' => $this->diaAtras(0).' 10:00:00', 'chave_idempotencia' => 'ld-s1', 'envio_id' => $this->envioAberto('ld-saude')];
        $parto = ['modo' => 'um_a_um', 'data' => $this->diaAtras(0), 'chave_idempotencia' => 'ld-p1', 'envio_id' => $this->envioAberto('ld-parto'), 'filhotes' => [['mae_id' => $vaca->id, 'sexo' => 'femea']]];
        $this->como('gerente');
        $s1 = $this->lancar('/api/eventos-saude', $saude)->assertStatus(201);
        $p1 = $this->lancar('/api/nascimentos', $parto)->assertStatus(201);

        $this->esconderAConferenciaDaChave(EventoSaude::class);
        $this->esconderAConferenciaDaChave(Nascimento::class);
        $s2 = $this->lancar('/api/eventos-saude', $saude)->assertSuccessful();
        $p2 = $this->lancar('/api/nascimentos', $parto)->assertSuccessful();

        $this->assertTrue($s2->json('reenvio_detectado'));
        $this->assertTrue($p2->json('reenvio_detectado'));
        $this->assertSame($s1->json('evento.id'), $s2->json('evento.id'));
        $this->assertSame($p1->json('nascimento.id'), $p2->json('nascimento.id'));
        $this->assertSame(1, DB::table('eventos_saude')->count());
        $this->assertSame(1, DB::table('nascimentos')->count());
    }

    public function test_outra_chave_outra_pessoa_ou_outro_tipo_de_fato_continuam_recusados_com_a_frase_de_hoje(): void
    {
        [$a, $b, $c] = $this->bovinos(3);
        $insumo = $this->comprarVacina();
        $this->como('vaqueiro')->contar('ld-ctl', ['alvo_tipo' => 'animal', 'alvo_id' => $a])->assertStatus(201);
        $envio = $this->envioAberto('ld-ctl');
        $this->como('gerente')->lancar('/api/mortes', $this->corpoDaMorte($a, 'ld-c1', $envio))->assertStatus(201);
        $frase = 'Este envio já foi lançado por Beto Lima em 08/12/2026.';
        $antes = DB::table('mortes')->count();

        // A mesma pessoa, outra chave: é outro pedido.
        $r = $this->lancar('/api/mortes', $this->corpoDaMorte($b, 'ld-c2', $envio));
        $this->assertSame([422, $frase], [$r->status(), $r->json('mensagem')]);

        // Outra pessoa, mesma chave: não é o mesmo pedido (a chave vale por fazenda, e quem lançou foi o Beto).
        $this->esconderAConferenciaDaChave(Morte::class);
        $r = $this->como('dono')->lancar('/api/mortes', $this->corpoDaMorte($a, 'ld-c1', $envio));
        $this->assertSame([422, $frase], [$r->status(), $r->json('mensagem')]);

        // A mesma pessoa e a mesma chave, mas o envio foi lançado como outro tipo de fato.
        $r = $this->como('gerente')->lancar('/api/eventos-saude', ['animal_ids' => [$c], 'insumo_id' => $insumo, 'quantidade' => 1, 'descricao' => 'Vacina', 'data_aplicacao' => $this->diaAtras(0).' 10:00:00', 'chave_idempotencia' => 'ld-c1', 'envio_id' => $envio]);
        $this->assertSame([422, $frase], [$r->status(), $r->json('mensagem')]);

        $this->assertSame($antes, DB::table('mortes')->count());
        $this->assertSame(0, DB::table('eventos_saude')->count());
    }
}
