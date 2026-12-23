<?php

namespace Tests\Feature\VerticalFazenda;

use App\Models\Conta;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** DA10: a tabela do titular ao criar a fazenda. Cada linha usa um documento diferente. */
class TitularNoCadastroTest extends TestCase
{
    use RefreshDatabase;

    private const MENSAGEM = 'Este CPF ou CNPJ já é titular de uma fazenda de outra conta. Para usar este documento, fale com o suporte: ajuda@bovino.test.';

    protected function setUp(): void
    {
        parent::setUp();
        config(['bovino.email.suporte' => 'ajuda@bovino.test']);
    }

    private function pessoa(string $nome, string $email): Usuario
    {
        $usuario = Usuario::create(['nome' => $nome, 'email' => $email, 'senha' => bcrypt('senha-forte-77'), 'eh_administrador' => false]);
        $usuario->forceFill(['email_confirmado_em' => now()])->save();

        return $usuario->fresh();
    }

    private function titular(string $documento, string $tipo = 'cpf'): Titular
    {
        return Titular::create(['documento' => $documento, 'tipo_documento' => $tipo]);
    }

    private function fazendaDe(Usuario $pessoa, string $nome, Titular $titular, string $papel = 'dono'): Fazenda
    {
        $fazenda = Fazenda::create(['nome' => $nome, 'estado' => 'GO', 'titular_id' => $titular->id]);
        Papel::create(['usuario_id' => $pessoa->id, 'fazenda_id' => $fazenda->id, 'papel' => $papel]);

        return $fazenda;
    }

    private function criar(Usuario $pessoa, string $documento, string $chave)
    {
        Sanctum::actingAs($pessoa, ['*']);

        return $this->postJson('/api/fazendas', [
            'nome' => 'Fazenda Nova '.$chave, 'estado' => 'GO', 'documento' => $documento, 'chave_idempotencia' => $chave,
        ]);
    }

    /** Nada nasceu e a recusa não traz nada de quem é o documento. */
    private function assertRecusaSemDizerDeQuem($resposta, int $fazendas, int $papeis, int $titulares, array $naoPodeAparecer): void
    {
        $resposta->assertStatus(422)->assertJsonPath('mensagem', self::MENSAGEM);
        $this->assertSame(self::MENSAGEM, $resposta->json('mensagem'));
        foreach ($naoPodeAparecer as $texto) {
            $this->assertStringNotContainsString($texto, $resposta->getContent());
        }
        $this->assertSame($fazendas, Fazenda::count());
        $this->assertSame($papeis, Papel::count());
        $this->assertSame($titulares, Titular::count());
        $this->assertSame(0, EventoDominio::where('tipo', 'fazenda_criada')->count());
    }

    // Linha 1: o documento não existe em titulares.
    public function test_documento_novo_cria_o_titular_e_liga_a_fazenda_nova(): void
    {
        $ana = $this->pessoa('Ana Ribeiro', 'ana@exemplo.test');

        $id = $this->criar($ana, '52998224725', 'c-linha-1')->assertCreated()->json('fazenda.id');

        $titular = Titular::where('documento', '52998224725')->sole();
        $this->assertSame('cpf', $titular->tipo_documento);
        $this->assertSame($titular->id, Fazenda::findOrFail($id)->titular_id);
        $this->assertSame(1, Titular::count());
    }

    // Linha 2: o documento é de uma fazenda em que quem cria é dono ativo.
    public function test_titular_de_fazenda_da_propria_dona_liga_o_mesmo_titular(): void
    {
        $ana = $this->pessoa('Ana Ribeiro', 'ana@exemplo.test');
        $titular = $this->titular('39053344705');
        $primeira = $this->fazendaDe($ana, 'Fazenda Primeira', $titular);

        $id = $this->criar($ana, '390.533.447-05', 'c-linha-2')->assertCreated()->json('fazenda.id');

        $this->assertSame($titular->id, Fazenda::findOrFail($id)->titular_id);
        $this->assertSame($titular->id, $primeira->fresh()->titular_id);
        $this->assertSame(1, Titular::count());
        $this->assertSame(2, Fazenda::where('titular_id', $titular->id)->count());
    }

    // Linha 3: o documento é titular só de fazendas de outras contas.
    public function test_titular_so_de_fazendas_de_outras_contas_recusa_sem_dizer_de_quem(): void
    {
        $ana = $this->pessoa('Ana Ribeiro', 'ana@exemplo.test');
        $bruno = $this->pessoa('Bruno Tavares', 'bruno.tavares@exemplo.test');
        $titular = $this->titular('86288366757');
        $this->fazendaDe($bruno, 'Fazenda Rio Claro', $titular);
        $this->fazendaDe($bruno, 'Fazenda Serra Alta', $titular);

        $resposta = $this->criar($ana, '86288366757', 'c-linha-3');

        $this->assertRecusaSemDizerDeQuem($resposta, 2, 2, 1, ['Bruno', 'Tavares', 'bruno.tavares', 'Rio Claro', 'Serra Alta']);
    }

    public function test_quem_e_so_gerente_da_fazenda_do_titular_e_recusado_como_gerente(): void
    {
        $ana = $this->pessoa('Ana Ribeiro', 'ana@exemplo.test');
        $bruno = $this->pessoa('Bruno Tavares', 'bruno.tavares@exemplo.test');
        $titular = $this->titular('12345678909');
        $this->fazendaDe($bruno, 'Fazenda Rio Claro', $titular);
        $this->fazendaDe($ana, 'Fazenda do Bruno', $titular, 'gerente');

        $resposta = $this->criar($ana, '12345678909', 'c-gerente');

        // AL8: a conta gerente já é recusada antes de olhar o documento; nada nasce.
        $resposta->assertStatus(422)->assertJsonPath('mensagem', 'Esta conta é de gerente da Fazenda do Bruno e não cria fazenda. Para cadastrar a sua fazenda, crie uma conta de produtor com outro e-mail.');
        $this->assertSame(2, Fazenda::count());
        $this->assertSame(1, Titular::count());
    }

    // DA10 (T42): "dono ativo" é papel ativo `dono` de fazenda não apagada.
    public function test_quem_foi_tirado_de_dono_nao_reaproveita_o_titular(): void
    {
        $ana = $this->pessoa('Ana Ribeiro', 'ana@exemplo.test');
        $titular = $this->titular('86288366757');
        $fazenda = $this->fazendaDe($ana, 'Fazenda Rio Claro', $titular);
        Papel::where('usuario_id', $ana->id)->where('fazenda_id', $fazenda->id)
            ->update(['ativo' => null, 'encerrado_em' => now()]);

        $resposta = $this->criar($ana, '86288366757', 'c-tirada');

        $this->assertRecusaSemDizerDeQuem($resposta, 1, 1, 1, ['Rio Claro']);
    }

    public function test_quem_so_e_dono_de_fazenda_apagada_do_titular_nao_reaproveita_o_titular(): void
    {
        $ana = $this->pessoa('Ana Ribeiro', 'ana@exemplo.test');
        $titular = $this->titular('12345678909');
        $fazenda = $this->fazendaDe($ana, 'Fazenda Rio Claro', $titular);
        $fazenda->forceFill(['apagada_em' => now()])->save();

        $resposta = $this->criar($ana, '12345678909', 'c-apagada');

        $this->assertRecusaSemDizerDeQuem($resposta, 1, 1, 1, ['Rio Claro']);
    }

    // Linha 4: titular sem fazenda, sem KYC e sem conta da Carteira.
    public function test_titular_sem_fazenda_sem_kyc_e_sem_conta_liga_o_mesmo_titular(): void
    {
        $ana = $this->pessoa('Ana Ribeiro', 'ana@exemplo.test');
        $titular = $this->titular('01234567890');

        $id = $this->criar($ana, '01234567890', 'c-linha-4')->assertCreated()->json('fazenda.id');

        $this->assertSame($titular->id, Fazenda::findOrFail($id)->titular_id);
        $this->assertSame(1, Titular::count());
    }

    // Linha 5a: titular sem fazenda, mas com KYC.
    public function test_titular_sem_fazenda_mas_com_kyc_recusa(): void
    {
        $ana = $this->pessoa('Ana Ribeiro', 'ana@exemplo.test');
        $titular = $this->titular('11222333000181', 'cnpj');
        Kyc::create(['titular_id' => $titular->id, 'status' => 'aprovado', 'verificado_em' => now()]);

        $resposta = $this->criar($ana, '11222333000181', 'c-linha-5a');

        $this->assertRecusaSemDizerDeQuem($resposta, 0, 0, 1, ['aprovado']);
    }

    // Linha 5b: titular sem fazenda, mas com conta da Carteira.
    public function test_titular_sem_fazenda_mas_com_conta_da_carteira_recusa(): void
    {
        $ana = $this->pessoa('Ana Ribeiro', 'ana@exemplo.test');
        $titular = $this->titular('11444777000161', 'cnpj');
        Conta::create(['titular_id' => $titular->id, 'tipo' => 'bovino', 'nome' => 'Conta Cooperativa Norte']);

        $resposta = $this->criar($ana, '11444777000161', 'c-linha-5b');

        $this->assertRecusaSemDizerDeQuem($resposta, 0, 0, 1, ['Cooperativa Norte']);
    }

    /** O documento do titular se corrige (TIT2): se mudou entre a busca e a trava, a fazenda nova não cai nele. */
    public function test_titular_que_mudou_de_documento_antes_da_trava_nao_recebe_a_fazenda_nova(): void
    {
        $ana = $this->pessoa('Ana Ribeiro', 'ana@exemplo.test');
        $titular = $this->titular('39053344705');
        $primeira = $this->fazendaDe($ana, 'Fazenda Primeira', $titular);

        // A correção de outra pessoa entra logo depois da busca pelo documento.
        $corrigiu = false;
        DB::listen(function ($consulta) use (&$corrigiu, $titular) {
            if (! $corrigiu && str_contains($consulta->sql, 'from "titulares" where "documento"')) {
                $corrigiu = true;
                DB::table('titulares')->where('id', $titular->id)->update(['documento' => '52998224725']);
            }
        });

        $id = $this->criar($ana, '39053344705', 'c-corrida')->assertCreated()->json('fazenda.id');

        $this->assertTrue($corrigiu);
        $novo = Titular::where('documento', '39053344705')->sole();
        $this->assertNotSame($titular->id, $novo->id);
        $this->assertSame($novo->id, Fazenda::findOrFail($id)->titular_id);
        $this->assertSame($titular->id, $primeira->fresh()->titular_id);
        $this->assertSame('52998224725', $titular->fresh()->documento);
    }

    public function test_a_recusa_e_a_mesma_em_todas_as_linhas_que_recusam(): void
    {
        $ana = $this->pessoa('Ana Ribeiro', 'ana@exemplo.test');
        $bruno = $this->pessoa('Bruno Tavares', 'bruno.tavares@exemplo.test');
        $this->fazendaDe($bruno, 'Fazenda Rio Claro', $this->titular('45723174000110', 'cnpj'));
        $comKyc = $this->titular('86288366757');
        Kyc::create(['titular_id' => $comKyc->id, 'status' => 'reprovado', 'verificado_em' => now()]);

        $deOutraConta = $this->criar($ana, '45723174000110', 'c-igual-1')->assertStatus(422)->json('mensagem');
        $comConferencia = $this->criar($ana, '86288366757', 'c-igual-2')->assertStatus(422)->json('mensagem');

        $this->assertSame($deOutraConta, $comConferencia);
    }
}
