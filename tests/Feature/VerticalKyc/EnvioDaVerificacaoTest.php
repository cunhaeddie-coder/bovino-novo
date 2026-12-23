<?php

namespace Tests\Feature\VerticalKyc;

use App\Models\Animal;
use App\Models\EmbargoIbama;
use App\Models\EnvioDeVerificacao;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Notificacao;
use App\Models\Papel;
use App\Models\Titular;
use App\Services\AnuncioService;
use App\Services\OutboxService;
use App\Services\TitularService;
use App\Services\Travas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Jornadas\Apoio\Efeitos;
use Tests\Feature\VerticalConfiguracoes\Concerns\PreparaConfiguracoes;
use Tests\Feature\VerticalMovimentoPastagem\Concerns\TravasQueAnotam;
use Tests\TestCase;

/** E5-A3.06 (VF1, VF2; DQ13-R): o envio da verificação, aprovado na hora. */
class EnvioDaVerificacaoTest extends TestCase
{
    use PreparaConfiguracoes {
        setUp as prepararFazendas;
    }
    use RefreshDatabase;

    private const NOME = 'Ribeiro Agropecuária Ltda.';

    private const RECUSA = ['mensagem' => 'Fazenda não encontrada.', 'codigo' => 'fazenda_nao_encontrada'];

    private const USO = 'Declaro que este CPF ou CNPJ é meu ou da empresa que represento, e que posso usá-lo no Bovino.';

    private const IBAMA = 'Declaro que o meu gado e as minhas fazendas estão regulares com o IBAMA, sem embargo ambiental ativo, e que respondo por esta informação.';

    private Titular $titular;

    private int $barreiro;

    protected function setUp(): void
    {
        $this->prepararFazendas();
        $this->titular = Titular::create(['documento' => '12345678909', 'tipo_documento' => 'cpf']);
        Fazenda::whereKey($this->fazenda)->update(['titular_id' => $this->titular->id]);
        $this->barreiro = Fazenda::create(['nome' => 'Fazenda Barreiro', 'estado' => 'MT', 'titular_id' => $this->titular->id])->id;
        Papel::create(['usuario_id' => $this->usuario, 'fazenda_id' => $this->barreiro, 'papel' => 'dono']);
    }

    private function enviar(array $campos = [], ?string $token = null)
    {
        return $this->como($token ?? $this->token)->postJson('/api/titulares/'.$this->titular->id.'/verificacao', array_merge([
            'nome' => self::NOME, 'declara_uso_do_documento' => true, 'declara_regularidade_ibama' => true,
            'chave_idempotencia' => 'envio-1',
        ], $campos));
    }

    private function recusa(string $frase, array $campos = [], ?string $token = null): void
    {
        $efeitos = Efeitos::de(fn () => $this->enviar($campos, $token));
        $efeitos->retorno->assertStatus(422)->assertExactJson(['mensagem' => $frase]);
        $efeitos->nadaNovo($frase);
    }

    public function test_o_dono_envia_e_a_verificacao_sai_aprovada_na_hora(): void
    {
        // A hora sai do relógio do teste: uma data fixa venceria o acesso criado no setUp quando a CI troca o relógio.
        $agora = now()->startOfSecond();
        $this->travelTo($agora);
        Mail::fake();

        $this->enviar()->assertOk()
            ->assertJsonPath('reenvio_detectado', false)
            ->assertJsonPath('titular.nome', self::NOME)
            ->assertJsonPath('verificacao', ['situacao' => 'aprovada', 'aprovada_em' => $agora->toIso8601String(), 'declarante' => 'Ana Ribeiro', 'suspensa_em' => null, 'motivo' => null]);

        $this->assertSame(self::NOME, $this->titular->fresh()->nome);
        $kyc = Kyc::sole();
        $this->assertSame([$this->titular->id, 'aprovado', null], [$kyc->titular_id, $kyc->status, $kyc->motivo_reprovacao]);
        $envio = EnvioDeVerificacao::sole();
        $this->assertSame(
            [$this->titular->id, $this->usuario, self::NOME, 'cpf', '12345678909', self::USO, self::IBAMA, $agora->format('Y-m-d H:i:s'), 'envio-1'],
            [$envio->titular_id, $envio->usuario_id, $envio->nome, $envio->tipo_documento, $envio->documento, $envio->declaracao_uso, $envio->declaracao_ibama, $envio->enviado_em->format('Y-m-d H:i:s'), $envio->chave_idempotencia],
        );
        $eventos = EventoDominio::where('tipo', 'verificacao_aprovada')->orderBy('fazenda_id')->get();
        $this->assertSame([$this->fazenda, $this->barreiro], $eventos->pluck('fazenda_id')->all());
        $this->assertSame([$this->usuario, $this->usuario], $eventos->pluck('usuario_id')->all());

        app(OutboxService::class)->processarPendentes();
        Mail::assertNothingOutgoing();
        $this->assertSame(0, Notificacao::count());
    }

    public function test_sem_o_nome_ou_sem_uma_declaracao_nada_e_gravado(): void
    {
        $this->recusa('Escreva o nome ou a razão social.', ['nome' => '   ']);
        $this->recusa('Escreva o nome ou a razão social.', ['nome' => null]);
        $this->recusa('Marque as duas declarações para enviar.', ['declara_uso_do_documento' => false]);
        $this->recusa('Marque as duas declarações para enviar.', ['declara_regularidade_ibama' => false]);
        $this->recusa('Marque as duas declarações para enviar.', ['declara_uso_do_documento' => false, 'declara_regularidade_ibama' => false]);
        $this->recusa('Pedido inválido. Recarregue a página e tente de novo.', ['nome' => str_repeat('a', 151)]);
        $this->recusa('Pedido inválido. Recarregue a página e tente de novo.', ['chave_idempotencia' => '']);
    }

    public function test_so_o_dono_envia(): void
    {
        Papel::create(['usuario_id' => $this->outroUsuario, 'fazenda_id' => $this->fazenda, 'papel' => 'gerente']);

        $efeitos = Efeitos::de(fn () => $this->enviar([], $this->outroToken));
        $efeitos->retorno->assertStatus(422)->assertExactJson(self::RECUSA);
        $efeitos->nadaNovo('o gerente');
    }

    public function test_a_mesma_chave_devolve_o_mesmo_envio_sem_repetir(): void
    {
        $this->enviar()->assertOk();
        $efeitos = Efeitos::de(fn () => $this->enviar(['nome' => 'Outro Nome']));

        $efeitos->retorno->assertOk()->assertJsonPath('reenvio_detectado', true)->assertJsonPath('titular.nome', self::NOME);
        $efeitos->nadaNovo('o reenvio');
        $this->assertSame(1, EnvioDeVerificacao::count());
    }

    public function test_o_segundo_dono_recebe_que_ja_foi_aprovada_e_o_nome_nao_muda(): void
    {
        Papel::create(['usuario_id' => $this->outroUsuario, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->enviar()->assertOk();

        $this->recusa('A verificação deste titular já foi aprovada.', ['nome' => 'Agropecuária Ribeiro S.A.', 'chave_idempotencia' => 'envio-2'], $this->outroToken);
        $this->assertSame(self::NOME, $this->titular->fresh()->nome);
    }

    public function test_o_suspenso_recebe_a_frase_da_suspensao(): void
    {
        Kyc::create(['titular_id' => $this->titular->id, 'status' => 'suspenso', 'verificado_em' => now()]);

        $this->recusa('A verificação deste titular está suspensa. Fale com o suporte.');
    }

    /** INV-048: o dígito errado, posto direto no banco, recusa e não grava. */
    public function test_o_digito_errado_recusa_e_nao_grava(): void
    {
        foreach (['11144477736', '11111111111'] as $documento) {
            $this->titular->update(['documento' => $documento]);
            $this->recusa(TitularService::DOCUMENTO_INVALIDO);
        }
        $this->assertNull($this->titular->fresh()->nome);
    }

    /** INV-048: o Bovino não consulta o IBAMA. */
    public function test_com_embargo_na_tabela_antiga_o_envio_e_aprovado(): void
    {
        EmbargoIbama::create(['documento' => '12345678909', 'situacao' => 'ativo']);

        $this->enviar()->assertOk()->assertJsonPath('verificacao.situacao', 'aprovada');
    }

    public function test_a_segunda_fazenda_do_titular_ja_publica(): void
    {
        $this->enviar()->assertOk();
        $animal = Animal::create(['fazenda_id' => $this->barreiro, 'custo_aquisicao' => 1234.56, 'status' => 'ativo']);

        $anuncio = app(AnuncioService::class)->publicar($this->usuario, $this->barreiro, 45000, [$animal->id], 'anuncio-barreiro')['anuncio'];

        $this->assertSame('ativo', $anuncio->status);
    }

    /** DQ13-R, ponto 1: a conta, o titular (exclusiva) e as fazendas; nenhuma trava depois do primeiro evento. */
    public function test_a_ordem_das_travas_do_envio(): void
    {
        $espia = new TravasQueAnotam;
        $this->app->instance(Travas::class, $espia);

        $this->enviar()->assertOk();

        $this->assertSame(['contaCompartilhada', 'titular', 'fazendas', 'papelAtivoCompartilhado', 'papelAtivoCompartilhado'], array_column($espia->chamadas, 0));
        $this->assertSame([$this->titular->id, false], $espia->chamadas[1][1]);
    }
}
