<?php

namespace Tests\Feature\VerticalFazenda;

use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Motorista;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\Travas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** DA10 (item 3): POST /api/fazendas cria a fazenda, o papel dono, o titular e o evento, numa transação. */
class CriarFazendaTest extends TestCase
{
    use RefreshDatabase;

    private const CPF = '11144477735';

    private const CNPJ = '11222333000181';

    private function pessoa(string $email, bool $confirmado = true): Usuario
    {
        $usuario = Usuario::create(['nome' => 'Ana Ribeiro', 'email' => $email, 'senha' => bcrypt('senha-da-ana-7'), 'eh_administrador' => false]);
        if ($confirmado) {
            $usuario->forceFill(['email_confirmado_em' => now()])->save();
        }

        return $usuario->fresh();
    }

    /** @return array<string, mixed> */
    private function corpo(array $troca = []): array
    {
        return array_merge([
            'nome' => 'Fazenda Boa Vista',
            'estado' => 'GO',
            'documento' => self::CPF,
            'chave_idempotencia' => 'chave-boa-vista-1',
        ], $troca);
    }

    public function test_cria_a_fazenda_o_papel_dono_o_titular_e_o_evento(): void
    {
        $ana = $this->pessoa('ana@exemplo.test');
        Sanctum::actingAs($ana, ['*']);

        $resposta = $this->postJson('/api/fazendas', $this->corpo())
            ->assertCreated()
            ->assertJsonPath('fazenda.nome', 'Fazenda Boa Vista')
            ->assertJsonPath('fazenda.estado', 'GO')
            ->assertJsonPath('fazenda.papel', 'dono')
            ->assertJsonPath('reenvio_detectado', false);

        $id = $resposta->json('fazenda.id');
        $titular = Titular::sole();
        $this->assertSame(self::CPF, $titular->documento);
        $this->assertSame('cpf', $titular->tipo_documento);

        $this->assertDatabaseHas('fazendas', [
            'id' => $id,
            'titular_id' => $titular->id,
            'criada_por_id' => $ana->id,
            'chave_idempotencia' => 'chave-boa-vista-1',
            'ativo' => false,
        ]);
        $this->assertDatabaseHas('papeis', ['usuario_id' => $ana->id, 'fazenda_id' => $id, 'papel' => 'dono']);
        $this->assertSame(1, EventoDominio::where('tipo', 'fazenda_criada')->where('fazenda_id', $id)->count());
    }

    public function test_cnpj_grava_o_tipo_cnpj(): void
    {
        Sanctum::actingAs($this->pessoa('ana@exemplo.test'), ['*']);

        $this->postJson('/api/fazendas', $this->corpo(['documento' => '11.222.333/0001-81']))->assertCreated();

        $this->assertSame(self::CNPJ, Titular::sole()->documento);
        $this->assertSame('cnpj', Titular::sole()->tipo_documento);
    }

    public function test_sem_sessao_recusa(): void
    {
        $this->postJson('/api/fazendas', $this->corpo())->assertUnauthorized();

        $this->assertSame(0, Fazenda::count());
    }

    public function test_email_nao_confirmado_recusa_sem_criar_nada(): void
    {
        Sanctum::actingAs($this->pessoa('ana@exemplo.test', confirmado: false), ['*']);

        $this->postJson('/api/fazendas', $this->corpo())
            ->assertStatus(422)->assertJsonPath('mensagem', 'Confirme o seu e-mail para criar a fazenda.');

        $this->assertSame(0, Fazenda::count());
        $this->assertSame(0, Papel::count());
        $this->assertSame(0, Titular::count());
        $this->assertSame(0, EventoDominio::where('tipo', 'fazenda_criada')->count());
    }

    public function test_nome_estado_e_documento_sao_obrigatorios_e_o_digito_e_conferido(): void
    {
        Sanctum::actingAs($this->pessoa('ana@exemplo.test'), ['*']);

        $this->postJson('/api/fazendas', $this->corpo(['nome' => '']))->assertStatus(422)->assertJsonValidationErrors(['nome' => 'Informe um nome de 2 a 80 letras.']);
        $this->postJson('/api/fazendas', $this->corpo(['nome' => 'A']))->assertStatus(422)->assertJsonValidationErrors(['nome' => 'Informe um nome de 2 a 80 letras.']);
        $this->postJson('/api/fazendas', $this->corpo(['nome' => str_repeat('x', 81)]))->assertStatus(422)->assertJsonValidationErrors(['nome' => 'Informe um nome de 2 a 80 letras.']);
        $this->postJson('/api/fazendas', array_diff_key($this->corpo(), ['estado' => 1]))
            ->assertStatus(422)->assertJsonPath('mensagem', 'Escolha o estado.');
        $this->postJson('/api/fazendas', $this->corpo(['estado' => 'XX']))
            ->assertStatus(422)->assertJsonPath('mensagem', 'Escolha o estado.');
        $this->postJson('/api/fazendas', array_diff_key($this->corpo(), ['documento' => 1]))->assertStatus(422)->assertJsonValidationErrors(['documento' => 'CPF ou CNPJ inválido.']);
        $this->postJson('/api/fazendas', $this->corpo(['documento' => '11144477736']))
            ->assertStatus(422)->assertJsonPath('mensagem', 'CPF ou CNPJ inválido.');
        $this->postJson('/api/fazendas', $this->corpo(['documento' => '11222333000182']))
            ->assertStatus(422)->assertJsonPath('mensagem', 'CPF ou CNPJ inválido.');

        $this->assertSame(0, Fazenda::count());
        $this->assertSame(0, Titular::count());
    }

    public function test_a_mesma_chave_duas_vezes_devolve_a_mesma_fazenda_sem_evento_novo(): void
    {
        $ana = $this->pessoa('ana@exemplo.test');
        Sanctum::actingAs($ana, ['*']);

        $primeira = $this->postJson('/api/fazendas', $this->corpo())->assertCreated()->assertJsonPath('reenvio_detectado', false);
        $segunda = $this->postJson('/api/fazendas', $this->corpo())->assertSuccessful()->assertJsonPath('reenvio_detectado', true);

        $this->assertSame($primeira->json('fazenda.id'), $segunda->json('fazenda.id'));
        $this->assertSame(1, Fazenda::count());
        $this->assertSame(1, Papel::count());
        $this->assertSame(1, EventoDominio::where('tipo', 'fazenda_criada')->count());
    }

    public function test_chaves_diferentes_criam_fazendas_diferentes(): void
    {
        Sanctum::actingAs($this->pessoa('ana@exemplo.test'), ['*']);

        $a = $this->postJson('/api/fazendas', $this->corpo(['chave_idempotencia' => 'chave-a']))->assertCreated();
        $b = $this->postJson('/api/fazendas', $this->corpo(['nome' => 'Fazenda Segunda', 'chave_idempotencia' => 'chave-b']))->assertCreated();

        $this->assertNotSame($a->json('fazenda.id'), $b->json('fazenda.id'));
        $this->assertSame(2, Fazenda::count());
        $this->assertSame(1, Titular::count(), 'o mesmo documento da mesma dona é o mesmo titular');
    }

    public function test_o_sexto_pedido_do_dia_e_recusado_e_o_limite_e_de_cada_conta(): void
    {
        $ana = $this->pessoa('ana@exemplo.test');
        $bia = $this->pessoa('bia@exemplo.test');

        Sanctum::actingAs($ana, ['*']);
        foreach (range(1, 5) as $n) {
            $this->postJson('/api/fazendas', $this->corpo(['nome' => "Fazenda Numero {$n}", 'chave_idempotencia' => "chave-limite-{$n}"]))->assertCreated();
        }
        $this->postJson('/api/fazendas', $this->corpo(['nome' => 'Fazenda Numero 6', 'chave_idempotencia' => 'chave-limite-6']))->assertStatus(429)->assertJsonPath('mensagem', 'Você já criou 5 fazendas hoje. Tente amanhã.');

        $this->assertSame(5, Fazenda::count());

        Sanctum::actingAs($bia, ['*']);
        $this->postJson('/api/fazendas', $this->corpo(['nome' => 'Fazenda da Bia', 'documento' => self::CNPJ, 'chave_idempotencia' => 'chave-bia']))->assertCreated();
        $this->assertSame(6, Fazenda::count());
    }

    public function test_ms_grava_e_devolve_o_horario_de_campo_grande(): void
    {
        Sanctum::actingAs($this->pessoa('ana@exemplo.test'), ['*']);

        $this->postJson('/api/fazendas', $this->corpo(['estado' => 'MS']))
            ->assertCreated()->assertJsonPath('fazenda.fuso', 'America/Campo_Grande');

        $this->assertSame('America/Campo_Grande', Fazenda::sole()->fuso);
    }

    public function test_amazonas_sem_horario_recusa_sem_criar_nada(): void
    {
        Sanctum::actingAs($this->pessoa('ana@exemplo.test'), ['*']);

        $this->postJson('/api/fazendas', $this->corpo(['estado' => 'AM']))
            ->assertStatus(422)->assertJsonPath('mensagem', 'Escolha o horário da fazenda.');
        $this->postJson('/api/fazendas', $this->corpo(['estado' => 'AM', 'fuso' => 'America/Sao_Paulo']))
            ->assertStatus(422)->assertJsonPath('mensagem', 'Escolha o horário da fazenda.');

        $this->assertSame(0, Fazenda::count());
        $this->assertSame(0, Papel::count());
        $this->assertSame(0, Titular::count());
        $this->assertSame(0, EventoDominio::where('tipo', 'fazenda_criada')->count());
    }

    public function test_amazonas_com_horario_grava_a_escolha(): void
    {
        Sanctum::actingAs($this->pessoa('ana@exemplo.test'), ['*']);

        $this->postJson('/api/fazendas', $this->corpo(['estado' => 'AM', 'fuso' => 'America/Eirunepe', 'chave_idempotencia' => 'chave-oeste']))
            ->assertCreated()->assertJsonPath('fazenda.fuso', 'America/Eirunepe');
        $this->postJson('/api/fazendas', $this->corpo(['nome' => 'Fazenda Capital', 'estado' => 'AM', 'fuso' => 'America/Manaus', 'chave_idempotencia' => 'chave-capital']))
            ->assertCreated()->assertJsonPath('fazenda.fuso', 'America/Manaus');

        $this->assertSame('America/Eirunepe', Fazenda::where('nome', 'Fazenda Boa Vista')->sole()->fuso);
        $this->assertSame('America/Manaus', Fazenda::where('nome', 'Fazenda Capital')->sole()->fuso);
    }

    public function test_fora_do_amazonas_o_fuso_mandado_e_ignorado(): void
    {
        Sanctum::actingAs($this->pessoa('ana@exemplo.test'), ['*']);

        $this->postJson('/api/fazendas', $this->corpo(['estado' => 'GO', 'fuso' => 'America/Manaus']))
            ->assertCreated()->assertJsonPath('fazenda.fuso', 'America/Sao_Paulo');

        $this->assertSame('America/Sao_Paulo', Fazenda::sole()->fuso);
    }

    /** AL8: só o dono cria fazenda. A conta gerente é recusada sem efeito; dono e conta nova criam; sair da equipe devolve o direito. */
    public function test_conta_gerente_nao_cria_fazenda_e_volta_a_criar_ao_sair_da_equipe(): void
    {
        $dono = $this->pessoa('dono@exemplo.test');
        Sanctum::actingAs($dono, ['*']);
        $fazendaId = $this->postJson('/api/fazendas', $this->corpo(['nome' => 'Sítio Lua', 'chave_idempotencia' => 'chave-sol']))->assertCreated()->json('fazenda.id');

        $gerente = $this->pessoa('gerente@exemplo.test');
        $papel = Papel::create(['usuario_id' => $gerente->id, 'fazenda_id' => $fazendaId, 'papel' => 'gerente']);
        $fazendas = Fazenda::count();
        $papeis = Papel::count();
        $eventos = EventoDominio::count();

        Sanctum::actingAs($gerente, ['*']);
        $this->postJson('/api/fazendas', $this->corpo(['chave_idempotencia' => 'chave-do-gerente']))
            ->assertStatus(422)
            ->assertJsonPath('mensagem', 'Esta conta é de gerente da Fazenda Sítio Lua e não cria fazenda. Para cadastrar a sua fazenda, crie uma conta de produtor com outro e-mail.');
        $this->assertSame($fazendas, Fazenda::count());
        $this->assertSame($papeis, Papel::count());
        $this->assertSame($eventos, EventoDominio::count());

        // Controle (AL2): o dono cria a segunda fazenda no mesmo CPF.
        Sanctum::actingAs($dono, ['*']);
        $this->postJson('/api/fazendas', $this->corpo(['nome' => 'Fazenda Lua', 'chave_idempotencia' => 'chave-lua']))->assertCreated();

        // Removida da equipe, a conta volta a criar.
        $papel->forceFill(['ativo' => null, 'encerrado_em' => now(), 'motivo_encerramento' => 'tirado'])->save();
        Sanctum::actingAs($gerente, ['*']);
        $this->postJson('/api/fazendas', $this->corpo(['nome' => 'Fazenda Do Ex-Gerente', 'documento' => self::CNPJ, 'chave_idempotencia' => 'chave-ex']))->assertCreated();
    }

    /** AL8 e INV-028: a conferência "é gerente?" vem depois da trava da conta; o papel que nasce enquanto a conta espera a trava vale. */
    public function test_a_conferencia_de_gerente_vem_depois_da_trava_da_conta(): void
    {
        $dono = $this->pessoa('dono@exemplo.test');
        Sanctum::actingAs($dono, ['*']);
        $fazendaId = $this->postJson('/api/fazendas', $this->corpo(['nome' => 'Sítio Lua', 'chave_idempotencia' => 'chave-sol']))->assertCreated()->json('fazenda.id');
        $conta = $this->pessoa('conta@exemplo.test');

        // Quem tinha a trava da conta (o aceite de um convite de gerente) grava o papel enquanto este pedido espera nela.
        $this->app->bind(Travas::class, fn () => new class extends Travas
        {
            public int $conta = 0;

            public int $fazenda = 0;

            public function conta(int $id): void
            {
                parent::conta($id);
                Papel::create(['usuario_id' => $id, 'fazenda_id' => $this->fazenda, 'papel' => 'gerente']);
            }
        });
        $this->app->resolving(Travas::class, fn ($t) => $t->fazenda = $fazendaId);

        Sanctum::actingAs($conta, ['*']);
        $this->postJson('/api/fazendas', $this->corpo(['chave_idempotencia' => 'chave-da-conta']))
            ->assertStatus(422)
            ->assertJsonPath('mensagem', 'Esta conta é de gerente da Fazenda Sítio Lua e não cria fazenda. Para cadastrar a sua fazenda, crie uma conta de produtor com outro e-mail.');
        $this->assertSame(1, Fazenda::count());
    }

    /** FM7 = A: uma conta, um papel. A conta de motorista não cria fazenda, e nada nasce. */
    public function test_a_conta_de_motorista_nao_cria_fazenda(): void
    {
        $carlos = $this->pessoa('carlos@frota.test');
        Motorista::create(['usuario_id' => $carlos->id, 'documento' => '52998224725', 'status' => 'aprovado']);
        Sanctum::actingAs($carlos, ['*']);

        $this->postJson('/api/fazendas', $this->corpo(['chave_idempotencia' => 'chave-motorista']))
            ->assertStatus(422)->assertJsonPath('mensagem', 'Esta conta é de motorista e não cria fazenda. Crie a fazenda com outro e-mail.');

        $this->assertSame(0, Fazenda::count());
        $this->assertSame(0, Papel::count());
        $this->assertSame(0, Titular::count());
        $this->assertSame(0, EventoDominio::where('tipo', 'fazenda_criada')->count());
    }
}
