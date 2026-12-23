<?php

namespace Tests\Feature\VerticalTitular;

use App\Models\EnvioDeVerificacao;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Papel;
use App\Models\SuspensaoDeVerificacao;
use App\Models\Titular;
use App\Support\DeclaracoesDaVerificacao;
use App\Support\MotivoDaSuspensao;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Jornadas\Apoio\Efeitos;
use Tests\Feature\VerticalConfiguracoes\Concerns\PreparaConfiguracoes;
use Tests\TestCase;

/** E5-A3.05 (TIT1): a leitura do titular, só para o dono, com a situação da verificação e os textos das declarações. */
class TitularNaTelaTest extends TestCase
{
    use PreparaConfiguracoes {
        setUp as prepararFazendas;
    }
    use RefreshDatabase;

    private const RECUSA = ['mensagem' => 'Fazenda não encontrada.', 'codigo' => 'fazenda_nao_encontrada'];

    private Titular $titular;

    protected function setUp(): void
    {
        $this->prepararFazendas();
        $this->titular = Titular::create(['documento' => '12345678909', 'tipo_documento' => 'cpf']);
        Fazenda::whereKey($this->fazenda)->update(['titular_id' => $this->titular->id]);
    }

    private function lerTitular(?string $token = null)
    {
        return $this->como($token ?? $this->token)->getJson('/api/titulares/'.$this->titular->id);
    }

    public function test_o_dono_le_o_titular_so_com_as_fazendas_em_que_e_dono(): void
    {
        $segunda = Fazenda::create(['nome' => 'Fazenda Barreiro', 'estado' => 'MT', 'titular_id' => $this->titular->id])->id;
        Papel::create(['usuario_id' => $this->usuario, 'fazenda_id' => $segunda, 'papel' => 'dono']);
        // Do mesmo titular, mas de outra pessoa: não aparece.
        Fazenda::whereKey($this->outraFazenda)->update(['titular_id' => $this->titular->id]);

        $efeitos = Efeitos::de(fn () => $this->lerTitular());
        $efeitos->nadaNovo('ler o titular');

        $efeitos->retorno->assertOk()->assertExactJson([
            'titular' => ['id' => $this->titular->id, 'nome' => null, 'tipo' => 'cpf', 'documento' => '123.456.789-09'],
            'verificacao' => ['situacao' => 'nao_enviada', 'aprovada_em' => null, 'declarante' => null, 'suspensa_em' => null, 'motivo' => null],
            'fazendas' => [['id' => $segunda, 'nome' => 'Fazenda Barreiro'], ['id' => $this->fazenda, 'nome' => 'Fazenda Boa Esperança']],
            'declaracoes' => [
                'declara_uso_do_documento' => 'Declaro que este CPF ou CNPJ é meu ou da empresa que represento, e que posso usá-lo no Bovino.',
                'declara_regularidade_ibama' => 'Declaro que o meu gado e as minhas fazendas estão regulares com o IBAMA, sem embargo ambiental ativo, e que respondo por esta informação.',
            ],
        ]);
    }

    public function test_o_gerente_e_quem_e_de_fora_recebem_a_recusa_uniforme(): void
    {
        Papel::create(['usuario_id' => $this->outroUsuario, 'fazenda_id' => $this->fazenda, 'papel' => 'gerente']);

        $this->lerTitular($this->outroToken)->assertStatus(422)->assertExactJson(self::RECUSA);
        $this->como($this->token)->getJson('/api/titulares/987654321')->assertStatus(422)->assertExactJson(self::RECUSA);
    }

    public function test_a_leitura_diz_aprovada_com_o_instante_e_quem_declarou(): void
    {
        $this->titular->update(['nome' => 'Ribeiro Agropecuária Ltda.']);
        $this->envio();
        Kyc::create(['titular_id' => $this->titular->id, 'status' => 'aprovado', 'verificado_em' => '2026-12-23 14:00:00']);

        $this->lerTitular()->assertOk()
            ->assertJsonPath('titular.nome', 'Ribeiro Agropecuária Ltda.')
            ->assertJsonPath('verificacao', ['situacao' => 'aprovada', 'aprovada_em' => '2026-12-23T14:00:00+00:00', 'declarante' => 'Ana Ribeiro', 'suspensa_em' => null, 'motivo' => null]);
    }

    public function test_a_leitura_diz_suspensa_com_o_instante_e_o_motivo(): void
    {
        $envio = $this->envio();
        Kyc::create(['titular_id' => $this->titular->id, 'status' => 'suspenso', 'verificado_em' => '2026-12-23 14:00:00']);
        SuspensaoDeVerificacao::create([
            'titular_id' => $this->titular->id, 'envio_id' => $envio->id, 'motivo' => MotivoDaSuspensao::USO_DO_DOCUMENTO,
            'suspensa_em' => '2026-12-28 09:00:00', 'suspensa_por_usuario_id' => $this->outroUsuario,
        ]);

        $this->lerTitular()->assertOk()->assertJsonPath('verificacao', [
            'situacao' => 'suspensa', 'aprovada_em' => null, 'declarante' => null, 'suspensa_em' => '2026-12-28T09:00:00+00:00',
            'motivo' => 'denúncia de uso do documento por outra pessoa',
        ]);
    }

    private function envio(): EnvioDeVerificacao
    {
        return EnvioDeVerificacao::create([
            'titular_id' => $this->titular->id, 'usuario_id' => $this->usuario, 'nome' => 'Ribeiro Agropecuária Ltda.',
            'tipo_documento' => 'cpf', 'documento' => '12345678909', 'declaracao_uso' => DeclaracoesDaVerificacao::USO_DO_DOCUMENTO,
            'declaracao_ibama' => DeclaracoesDaVerificacao::REGULARIDADE_IBAMA, 'enviado_em' => '2026-12-23 14:00:00',
            'chave_idempotencia' => 'envio-1',
        ]);
    }
}
