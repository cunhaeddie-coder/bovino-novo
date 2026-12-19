<?php

namespace Tests\Feature\VerticalFreteLogistica;

use App\Models\Fazenda;
use App\Models\Motorista;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AuthService;
use App\Services\ConfiguracaoPlataformaService;
use App\Services\MotoristaService;
use App\Services\PropostaFreteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MontaFrete;
use Tests\TestCase;

/**
 * INV-029 e FM4: a fazenda vê do motorista o nome e a placa; depois de contratar, o telefone. Nunca o CPF, a CNH nem o e-mail. A conferência
 * é pelo corpo inteiro de cada resposta da fazenda no frete, procurando os valores (não as chaves).
 */
class DadosDoMotoristaNaFazendaTest extends TestCase
{
    use MontaFrete, RefreshDatabase;

    private const CPF = '52998224725';

    private const CNH = '70123498765';

    private const TELEFONE = '(67) 99871-2345';

    private int $fazenda;

    private string $tokenDaFazenda;

    private string $tokenDoMotorista;

    private Usuario $conta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Sigilo'])->id;
        $dono = app(AuthService::class)->registrar('Dona Sigilo', 'dona@sigilo.com', null, 'senha123');
        Papel::create(['usuario_id' => $dono->id, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->tokenDaFazenda = Usuario::where('email', 'dona@sigilo.com')->firstOrFail()->createToken('teste')->plainTextToken;
        app(ConfiguracaoPlataformaService::class)->definirComissaoFrete(Usuario::create(['nome' => 'Admin', 'eh_administrador' => true])->id, 10.0);

        $this->conta = $this->contaDeMotorista('Motorista Sigiloso');
        $motorista = app(MotoristaService::class)->cadastrar($this->conta->id, [
            'documento' => self::CPF, 'cnh' => self::CNH, 'placa' => 'QRS7T89', 'telefone' => self::TELEFONE, 'cidade' => 'Dourados', 'uf' => 'MS',
        ]);
        app(MotoristaService::class)->aprovar($motorista->id);
        $this->tokenDoMotorista = $this->conta->createToken('teste')->plainTextToken;
    }

    private function fazenda(): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', "Bearer {$this->tokenDaFazenda}");
    }

    /** Nenhum valor pessoal em lugar nenhum do corpo; o telefone só quando a contratação já valeu. */
    private function conferir(TestResponse $resposta, bool $comTelefone, string $onde): void
    {
        $corpo = $resposta->getContent();
        foreach ([self::CPF, self::CNH, preg_replace('/\D/', '', self::CNH), 'documento', $this->conta->email] as $proibido) {
            $this->assertStringNotContainsString((string) $proibido, $corpo, "{$onde}: apareceu {$proibido}");
        }
        $this->assertStringNotContainsString('"cnh"', $corpo, $onde);
        $temTelefone = str_contains($corpo, self::TELEFONE) || str_contains($corpo, '67998712345');
        $this->assertSame($comTelefone, $temTelefone, "{$onde}: telefone ".($comTelefone ? 'faltou' : 'apareceu'));
    }

    public function test_nenhuma_resposta_da_fazenda_leva_cpf_cnh_ou_email_e_o_telefone_so_depois_de_contratar(): void
    {
        $solicitar = $this->fazenda()->postJson('/api/ordens-frete', ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'sigilo-1'] + $this->pedidoDeFrete());
        $solicitar->assertCreated();
        $this->conferir($solicitar, false, 'solicitar');
        $ordem = $solicitar->json('ordem_frete.id');

        $lance = app(PropostaFreteService::class)->darLance($this->conta->id, $ordem, 3100.00, 'lance-sigilo-1')['proposta'];

        $this->conferir($this->fazenda()->getJson("/api/ordens-frete?fazenda_id={$this->fazenda}"), false, 'lista com lance');
        $mostrar = $this->fazenda()->getJson("/api/ordens-frete/{$ordem}?fazenda_id={$this->fazenda}");
        $this->conferir($mostrar, false, 'show com lance');
        $this->assertSame('Motorista Sigiloso', $mostrar->json('ordem_frete.lances.0.motorista.nome'));

        $aceitar = $this->fazenda()->postJson("/api/ordens-frete/{$ordem}/aceitar-proposta", ['proposta_id' => $lance->id, 'vencimento' => '2026-12-31']);
        $aceitar->assertOk();
        $this->conferir($aceitar, true, 'aceitar-proposta');

        $this->conferir($this->fazenda()->getJson("/api/ordens-frete?fazenda_id={$this->fazenda}"), true, 'lista contratada');
        $this->conferir($this->fazenda()->getJson("/api/ordens-frete/{$ordem}?fazenda_id={$this->fazenda}"), true, 'show contratada');

        $concluir = $this->fazenda()->postJson("/api/ordens-frete/{$ordem}/concluir", []);
        $concluir->assertOk();
        $this->conferir($concluir, true, 'concluir');
    }

    public function test_desfazer_e_cancelar_nao_levam_os_dados_do_motorista(): void
    {
        $contratado = $this->freteContratado(Usuario::where('email', 'dona@sigilo.com')->value('id'), $this->fazenda, Motorista::where('usuario_id', $this->conta->id)->firstOrFail(), 2750.00, 'sigilo-2');

        $desfazer = $this->fazenda()->postJson("/api/ordens-frete/{$contratado->id}/desfazer-contratacao", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'sigilo-desfazer-2']);
        $desfazer->assertCreated();
        $this->conferir($desfazer, false, 'desfazer-contratacao');

        $aberto = $this->pedirFrete(Usuario::where('email', 'dona@sigilo.com')->value('id'), $this->fazenda, 'sigilo-3');
        app(PropostaFreteService::class)->darLance($this->conta->id, $aberto->id, 2890.00, 'lance-sigilo-3');
        $cancelar = $this->fazenda()->postJson("/api/ordens-frete/{$aberto->id}/cancelar");
        $cancelar->assertOk();
        $this->conferir($cancelar, false, 'cancelar');
    }

    public function test_o_motorista_ve_os_proprios_dados_na_leitura_do_cadastro(): void
    {
        $this->app['auth']->forgetGuards();
        $resposta = $this->withHeader('Authorization', "Bearer {$this->tokenDoMotorista}")->getJson('/api/motorista');

        $resposta->assertOk();
        $resposta->assertJsonPath('motorista.documento', self::CPF);
        $resposta->assertJsonPath('motorista.cnh', self::CNH);
        $resposta->assertJsonPath('motorista.telefone', '67998712345');
    }
}
