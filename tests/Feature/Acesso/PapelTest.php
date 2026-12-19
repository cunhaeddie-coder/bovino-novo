<?php

namespace Tests\Feature\Acesso;

use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Usuario;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

/**
 * DA11 (item 4, T32): o papel na fazenda. Só `dono`, `gerente` e `vaqueiro`; um ativo por pessoa e fazenda; encerrar guarda a linha;
 * a relação com a fazenda (`temRelacaoComFazenda`) e o `eu` contam só o papel ativo de fazenda não apagada.
 */
class PapelTest extends TestCase
{
    use RefreshDatabase;

    private function pessoa(string $nome): Usuario
    {
        return Usuario::create(['nome' => $nome, 'email' => strtolower($nome).'@papel.test']);
    }

    private function fazenda(string $nome, string $estado = 'GO'): Fazenda
    {
        return Fazenda::create(['nome' => $nome, 'estado' => $estado]);
    }

    private function encerrar(Papel $papel, string $motivo = 'tirado'): void
    {
        $papel->update(['ativo' => null, 'encerrado_em' => now(), 'motivo_encerramento' => $motivo]);
    }

    public function test_o_papel_aceita_so_dono_gerente_e_vaqueiro(): void
    {
        $ana = $this->pessoa('Ana');
        $fazenda = $this->fazenda('Boa Vista');

        Papel::create(['usuario_id' => $ana->id, 'fazenda_id' => $fazenda->id, 'papel' => 'dono']);
        foreach (['Dono', 'funcionario', 'Vaqueiro', ''] as $invalido) {
            $this->assertThrows(
                fn () => Papel::create(['usuario_id' => $this->pessoa('P'.md5($invalido))->id, 'fazenda_id' => $fazenda->id, 'papel' => $invalido]),
                LogicException::class,
            );
        }
        $this->assertSame(1, Papel::count());
    }

    public function test_so_um_papel_ativo_por_pessoa_e_fazenda(): void
    {
        $ana = $this->pessoa('Ana');
        $fazenda = $this->fazenda('Boa Vista');
        $outra = $this->fazenda('Cerrado');
        Papel::create(['usuario_id' => $ana->id, 'fazenda_id' => $fazenda->id, 'papel' => 'gerente']);

        $this->assertThrows(fn () => Papel::create(['usuario_id' => $ana->id, 'fazenda_id' => $fazenda->id, 'papel' => 'dono']), QueryException::class);
        Papel::create(['usuario_id' => $ana->id, 'fazenda_id' => $outra->id, 'papel' => 'dono']);
        $this->assertSame(2, Papel::ativos()->count());
    }

    public function test_encerrar_guarda_a_linha_e_deixa_abrir_outra(): void
    {
        $ana = $this->pessoa('Ana');
        $beto = $this->pessoa('Beto');
        $fazenda = $this->fazenda('Boa Vista');
        $papel = Papel::create(['usuario_id' => $ana->id, 'fazenda_id' => $fazenda->id, 'papel' => 'gerente']);

        $papel->update([
            'ativo' => null, 'encerrado_em' => '2026-12-09 14:30:00', 'encerrado_por_id' => $beto->id, 'motivo_encerramento' => 'papel_alterado',
        ]);

        $guardado = Papel::findOrFail($papel->id);
        $this->assertNull($guardado->ativo);
        $this->assertSame('2026-12-09', $guardado->encerrado_em->toDateString());
        $this->assertSame($beto->id, $guardado->encerrado_por_id);
        $this->assertSame('papel_alterado', $guardado->motivo_encerramento);
        $this->assertSame('gerente', $guardado->papel);
        $this->assertSame(0, Papel::ativos()->count());

        // Mudar o papel é encerrar e abrir outro (DA11): as duas linhas ficam.
        Papel::create(['usuario_id' => $ana->id, 'fazenda_id' => $fazenda->id, 'papel' => 'dono', 'concedido_por_id' => $beto->id]);
        $this->assertSame(2, Papel::where('usuario_id', $ana->id)->count());
        $this->assertSame(['dono'], Papel::ativos()->pluck('papel')->all());
    }

    public function test_tem_relacao_com_fazenda_conta_so_o_papel_ativo_de_fazenda_nao_apagada(): void
    {
        $ana = $this->pessoa('Ana');
        $viva = $this->fazenda('Boa Vista');
        $tirada = $this->fazenda('Cerrado');
        $apagada = $this->fazenda('Pantanal');
        $semPapel = $this->fazenda('Sul');
        Papel::create(['usuario_id' => $ana->id, 'fazenda_id' => $viva->id, 'papel' => 'gerente']);
        $this->encerrar(Papel::create(['usuario_id' => $ana->id, 'fazenda_id' => $tirada->id, 'papel' => 'dono']));
        Papel::create(['usuario_id' => $ana->id, 'fazenda_id' => $apagada->id, 'papel' => 'dono']);
        $apagada->forceFill(['apagada_em' => now()])->save();

        $this->assertTrue($ana->temRelacaoComFazenda($viva->id));
        $this->assertFalse($ana->temRelacaoComFazenda($tirada->id), 'papel encerrado');
        $this->assertFalse($ana->temRelacaoComFazenda($apagada->id), 'fazenda apagada');
        $this->assertFalse($ana->temRelacaoComFazenda($semPapel->id), 'sem papel');
        $this->assertFalse($ana->temRelacaoComFazenda(987654), 'fazenda inexistente');
    }

    public function test_o_eu_traz_so_os_papeis_ativos_de_fazenda_nao_apagada_e_o_campo_fazendas(): void
    {
        $ana = $this->pessoa('Ana');
        $mt = $this->fazenda('Fazenda Norte', 'MT');
        $ms = $this->fazenda('Fazenda Sul', 'MS');
        $tirada = $this->fazenda('Fazenda Velha', 'GO');
        $apagada = $this->fazenda('Fazenda Morta', 'SP');
        Papel::create(['usuario_id' => $ana->id, 'fazenda_id' => $mt->id, 'papel' => 'dono']);
        Papel::create(['usuario_id' => $ana->id, 'fazenda_id' => $ms->id, 'papel' => 'gerente']);
        $this->encerrar(Papel::create(['usuario_id' => $ana->id, 'fazenda_id' => $tirada->id, 'papel' => 'gerente']), 'saiu');
        Papel::create(['usuario_id' => $ana->id, 'fazenda_id' => $apagada->id, 'papel' => 'dono']);
        $apagada->forceFill(['apagada_em' => now()])->save();

        $eu = $this->withToken($ana->createToken('teste')->plainTextToken)->getJson('/api/auth/eu')->assertOk();

        $papeis = collect($eu->json('usuario.papeis'));
        $this->assertEqualsCanonicalizing([$mt->id, $ms->id], $papeis->pluck('fazenda_id')->all(), 'o campo `papeis` só tem os ativos de fazenda não apagada');
        $this->assertSame(
            [
                ['id' => $mt->id, 'nome' => 'Fazenda Norte', 'estado' => 'MT', 'papel' => 'dono'],
                ['id' => $ms->id, 'nome' => 'Fazenda Sul', 'estado' => 'MS', 'papel' => 'gerente'],
            ],
            $eu->json('fazendas'),
        );
    }

    public function test_o_eu_de_quem_so_tem_papel_encerrado_vem_sem_fazenda(): void
    {
        $ana = $this->pessoa('Ana');
        $this->encerrar(Papel::create(['usuario_id' => $ana->id, 'fazenda_id' => $this->fazenda('Boa Vista')->id, 'papel' => 'dono']));

        $eu = $this->withToken($ana->createToken('teste')->plainTextToken)->getJson('/api/auth/eu')->assertOk();

        $this->assertSame([], $eu->json('usuario.papeis'));
        $this->assertSame([], $eu->json('fazendas'));
    }
}
