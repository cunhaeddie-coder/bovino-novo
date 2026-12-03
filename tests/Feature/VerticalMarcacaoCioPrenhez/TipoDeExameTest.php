<?php

namespace Tests\Feature\VerticalMarcacaoCioPrenhez;

use App\Models\Animal;
use App\Models\ConfirmacaoPrenhez;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AuthService;
use App\Services\ConfirmacaoPrenhezService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * DAc6 (P7, respondida em 03/12/2026): o tipo de exame é escolha entre quatro:
 * toque (palpação retal), ultrassom, sangue (exame de sangue) e leite (exame de
 * leite). Vale para o que entra; o registro antigo continua sendo lido.
 */
class TipoDeExameTest extends TestCase
{
    use RefreshDatabase;

    private const MENSAGEM = 'Escolha o tipo de exame: toque, ultrassom, exame de sangue ou exame de leite.';

    private int $fazenda;

    private int $jose;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $usuario = app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        $this->jose = $usuario->id;
        Papel::create(['usuario_id' => $this->jose, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->token = Usuario::findOrFail($this->jose)->createToken('teste')->plainTextToken;
    }

    private function vaca(): int
    {
        return Animal::create([
            'fazenda_id' => $this->fazenda, 'custo_aquisicao' => 2200, 'status' => 'ativo',
            'sexo' => 'femea', 'categoria' => 'adulto',
        ])->id;
    }

    private function registrar(int $vaca, string $resultado, string $tipoExame, string $chave): array
    {
        return app(ConfirmacaoPrenhezService::class)->registrar($this->jose, $this->fazenda, $vaca, $resultado, $tipoExame, '2026-11-12', $chave);
    }

    public function test_os_quatro_tipos_sao_aceitos_e_gravados(): void
    {
        foreach (['toque', 'ultrassom', 'sangue', 'leite'] as $tipo) {
            $r = $this->registrar($this->vaca(), 'negativo', $tipo, "exame-{$tipo}");
            $this->assertFalse($r['reenvio_detectado']);
            $this->assertSame($tipo, $r['confirmacao']->fresh()->tipo_exame);
        }
        $this->assertSame(4, ConfirmacaoPrenhez::count());
    }

    public function test_texto_fora_dos_quatro_e_recusado_sem_efeito(): void
    {
        foreach (['ultrassonografia' => 'ex-1', 'palpacao' => 'ex-2', 'Toque' => 'ex-3', '' => 'ex-4', '  ' => 'ex-5'] as $tipo => $chave) {
            try {
                $this->registrar($this->vaca(), 'positivo', (string) $tipo, $chave);
                $this->fail("'{$tipo}' deveria ser recusado");
            } catch (DomainException $e) {
                $this->assertSame(self::MENSAGEM, $e->getMessage(), "tipo '{$tipo}'");
            }
        }
        $this->assertSame(0, ConfirmacaoPrenhez::count());
        $this->assertSame(0, EventoDominio::where('tipo', 'confirmacao_prenhez_registrada')->count());
    }

    public function test_http_recusa_com_a_mensagem_e_aceita_o_exame_de_leite(): void
    {
        $vaca = $this->vaca();
        $auth = fn () => $this->withHeader('Authorization', "Bearer {$this->token}");
        $corpo = ['fazenda_id' => $this->fazenda, 'vaca_id' => $vaca, 'resultado' => 'negativo', 'data_confirmacao' => '2026-11-12'];

        $auth()->postJson('/api/confirmacoes-prenhez', $corpo + ['tipo_exame' => 'ultrassonografia', 'chave_idempotencia' => 'http-ex-1'])
            ->assertStatus(422)->assertJsonPath('mensagem', self::MENSAGEM);
        $this->assertSame(0, ConfirmacaoPrenhez::count());

        $auth()->postJson('/api/confirmacoes-prenhez', $corpo + ['tipo_exame' => 'leite', 'chave_idempotencia' => 'http-ex-2'])
            ->assertStatus(201);
        $this->assertSame('leite', ConfirmacaoPrenhez::sole()->tipo_exame);
    }

    public function test_registro_antigo_com_texto_livre_continua_sendo_lido(): void
    {
        $vaca = $this->vaca();
        ConfirmacaoPrenhez::create([
            'fazenda_id' => $this->fazenda, 'vaca_id' => $vaca, 'resultado' => 'positivo', 'tipo_exame' => 'palpação retal',
            'data_confirmacao' => '2026-06-04', 'data_parto_estimada' => '2027-03-14', 'chave_idempotencia' => 'antigo-1',
        ]);

        $lista = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->getJson("/api/confirmacoes-prenhez?fazenda_id={$this->fazenda}")->assertOk();

        $this->assertSame('palpação retal', $lista->json('confirmacoes.0.tipo_exame'));
        $this->assertSame('2027-03-14', substr($lista->json('confirmacoes.0.data_parto_estimada'), 0, 10));
    }
}
