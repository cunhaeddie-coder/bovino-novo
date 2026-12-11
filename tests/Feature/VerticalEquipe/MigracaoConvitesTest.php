<?php

namespace Tests\Feature\VerticalEquipe;

use App\Models\Convite;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Usuario;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** DA2 (etapa 3), migração 5 (T48): `convites` e `papeis.convite_id` sobem, descem e sobem sem perder papel nem fazenda. */
class MigracaoConvitesTest extends TestCase
{
    use RefreshDatabase;

    private function migracao()
    {
        return require __DIR__.'/../../../database/migrations/2026_12_09_100001_convites.php';
    }

    private function pessoa(string $nome): Usuario
    {
        return Usuario::create(['nome' => $nome, 'email' => strtolower($nome).'@exemplo.com']);
    }

    private function convite(Fazenda $fazenda, Usuario $quem, string $hash, ?string $chave = null): Convite
    {
        return Convite::create([
            'fazenda_id' => $fazenda->id, 'email' => 'novo@exemplo.com', 'nome' => 'Novo', 'papel' => 'gerente',
            'convidado_por_id' => $quem->id, 'token_hash' => $hash, 'expira_em' => now()->addDays(7), 'chave_idempotencia' => $chave,
        ]);
    }

    public function test_sobe_com_a_tabela_e_a_coluna_do_papel(): void
    {
        $this->assertTrue(Schema::hasTable('convites'));
        $this->assertTrue(Schema::hasColumns('convites', [
            'id', 'fazenda_id', 'email', 'nome', 'papel', 'convidado_por_id', 'token_hash', 'expira_em', 'situacao', 'aceito_por_id',
            'aceito_em', 'cancelado_por_id', 'cancelado_em', 'reenviado_em', 'chave_idempotencia', 'created_at', 'updated_at',
        ]));
        $this->assertTrue(Schema::hasColumn('papeis', 'convite_id'));

        $dona = $this->pessoa('Ana');
        $fazenda = Fazenda::create(['nome' => 'Boa Esperança', 'estado' => 'GO']);
        $this->assertSame(Convite::PENDENTE, $this->convite($fazenda, $dona, str_repeat('a', 64))->fresh()->situacao);
    }

    public function test_o_token_e_a_chave_nao_se_repetem(): void
    {
        $dona = $this->pessoa('Ana');
        $fazenda = Fazenda::create(['nome' => 'Boa Esperança', 'estado' => 'GO']);
        $outra = Fazenda::create(['nome' => 'Santa Rita', 'estado' => 'GO']);
        $this->convite($fazenda, $dona, str_repeat('a', 64), 'chave-1');

        // A chave é por fazenda: a mesma chave em outra fazenda vale.
        $this->assertNotNull($this->convite($outra, $dona, str_repeat('b', 64), 'chave-1')->id);

        try {
            $this->convite($fazenda, $dona, str_repeat('c', 64), 'chave-1');
            $this->fail('a mesma chave na mesma fazenda devia recusar');
        } catch (QueryException) {
            $this->assertSame(2, Convite::count());
        }

        $this->expectException(QueryException::class);
        $this->convite($fazenda, $dona, str_repeat('a', 64), 'chave-2');
    }

    public function test_desce_sobe_e_desce_de_novo_sem_perder_papel_nem_fazenda(): void
    {
        $dona = $this->pessoa('Ana');
        $fazenda = Fazenda::create(['nome' => 'Boa Esperança', 'estado' => 'GO']);
        $papel = Papel::create(['usuario_id' => $dona->id, 'fazenda_id' => $fazenda->id, 'papel' => 'dono']);

        $migracao = $this->migracao();
        $migracao->down();
        $this->assertFalse(Schema::hasTable('convites'));
        $this->assertFalse(Schema::hasColumn('papeis', 'convite_id'));
        $this->assertSame(1, Papel::count(), 'descer não apaga papel');
        $this->assertSame(1, Fazenda::count(), 'descer não apaga fazenda');
        $this->assertSame('dono', Papel::find($papel->id)->papel);

        $migracao->up();
        $this->assertTrue(Schema::hasTable('convites'));
        $this->assertTrue(Schema::hasColumn('papeis', 'convite_id'));
        $this->assertSame(1, Papel::count());
        $this->assertNull(Papel::find($papel->id)->convite_id);

        $convite = $this->convite($fazenda, $dona, str_repeat('d', 64));
        $papel->update(['convite_id' => $convite->id]);
        $this->assertSame($convite->id, $papel->fresh()->convite->id);

        $migracao->down();
        $migracao->up();
        $this->assertSame(1, Papel::count());
        $this->assertSame(0, Convite::count(), 'o convite era da tabela que desceu');
    }
}
