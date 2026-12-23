<?php

namespace Tests\Feature\VerticalEquipe;

use App\Models\Animal;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Papel;
use App\Models\Piquete;
use App\Models\Usuario;
use App\Services\Travas;
use App\Support\Genero;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Jornadas\Apoio\Efeitos;
use Tests\Feature\VerticalEquipe\Apoio\ApoioDaEquipe;
use Tests\TestCase;

/**
 * DA14 (item 5, T46): a equipe da fazenda. Listar (só o dono), tirar, tornar produtor, sair, editar a fazenda e o horário
 * (Desenho 2 do fuso, DAr13). As frases da PR1 e da PR2 se montam com o `Genero`, e não com texto escrito aqui.
 */
class EquipeTest extends TestCase
{
    use ApoioDaEquipe, RefreshDatabase;

    private Usuario $ana;

    private Usuario $beto;

    private Usuario $caio;

    private Fazenda $fazenda;

    private Papel $papelDeBeto;

    private Papel $papelDeCaio;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 12:00:00');
        Mail::fake();
        $this->ana = $this->gente('Ana Ribeiro', 'ana.ribeiro@exemplo.test', Genero::FEMININO);
        $this->beto = $this->gente('Beto Lima', 'beto.lima@exemplo.test', Genero::MASCULINO);
        $this->caio = $this->gente('Caio Nunes', 'caio.nunes@exemplo.test');
        $this->fazenda = $this->fazendaDaDona($this->ana);
        $this->papelDeBeto = $this->papelDe($this->beto, $this->fazenda, 'gerente');
        $this->papelDeCaio = $this->papelDe($this->caio, $this->fazenda, 'gerente');
    }

    private function equipe(?Fazenda $fazenda = null)
    {
        return $this->getJson('/api/fazendas/'.($fazenda ?? $this->fazenda)->id.'/equipe');
    }

    private function acao(string $caminho, ?Fazenda $fazenda = null, array $corpo = [])
    {
        return $this->postJson('/api/fazendas/'.($fazenda ?? $this->fazenda)->id.$caminho, $corpo);
    }

    private function editar(array $corpo, ?Fazenda $fazenda = null)
    {
        return $this->putJson('/api/fazendas/'.($fazenda ?? $this->fazenda)->id, $corpo);
    }

    private function produtor(): string
    {
        return mb_strtolower(Genero::papel('dono', null));
    }

    // --- listar

    public function test_o_dono_ve_o_documento_inteiro_o_voce_e_o_genero_de_cada_pessoa(): void
    {
        $efeitos = Efeitos::de(fn () => $this->como($this->ana)->equipe());
        $efeitos->nadaNovo('listar a equipe');
        $resposta = $efeitos->retorno->assertOk();

        $resposta->assertJsonPath('fazenda.id', $this->fazenda->id)
            ->assertJsonPath('fazenda.nome', 'Fazenda Boa Esperança')
            ->assertJsonPath('fazenda.estado', 'GO')
            ->assertJsonPath('fazenda.fuso', 'America/Sao_Paulo')
            ->assertJsonPath('fazenda.titular', ['id' => $this->fazenda->titular_id, 'nome' => null, 'tipo' => 'cpf', 'documento' => '529.982.247-25'])
            ->assertJsonPath('fazenda.pode_apagar', false);
        $resposta->assertJsonPath('fazenda.motivo_nao_pode_apagar', 'Tire as outras pessoas da equipe antes de apagar.');
        $resposta->assertJsonPath('convites', []);

        $pessoas = collect($resposta->json('pessoas'))->keyBy('nome');
        $this->assertCount(3, $pessoas);
        $this->assertSame(
            [
                'Ana Ribeiro' => ['dono', 'feminino', true],
                'Beto Lima' => ['gerente', 'masculino', false],
                'Caio Nunes' => ['gerente', null, false],
            ],
            $pessoas->map(fn (array $p) => [$p['papel'], $p['genero'], $p['voce']])->all(),
            'o papel, o gênero (PR3) e o voce de cada pessoa',
        );
        $this->assertSame($this->papelDeBeto->id, $pessoas['Beto Lima']['papel_id']);
        $this->assertSame('beto.lima@exemplo.test', $pessoas['Beto Lima']['email']);
        $this->assertNotNull($pessoas['Beto Lima']['desde']);
    }

    public function test_a_lista_traz_os_convites_pendentes_com_o_vencido_e_deixa_de_fora_os_outros(): void
    {
        $this->conviteGravado($this->fazenda, $this->ana, 'diego.melo@exemplo.test', $this->tokenNovo(), ['nome' => 'Diego Melo']);
        $this->conviteGravado($this->fazenda, $this->ana, 'elisa.prado@exemplo.test', $this->tokenNovo(), ['nome' => 'Elisa Prado', 'papel' => 'dono', 'expira_em' => now()->subDay()]);
        $this->conviteGravado($this->fazenda, $this->ana, 'fabio.lins@exemplo.test', $this->tokenNovo(), ['nome' => 'Fabio Lins', 'situacao' => 'cancelado']);
        $this->conviteGravado($this->fazenda, $this->ana, 'gina.alves@exemplo.test', $this->tokenNovo(), ['nome' => 'Gina Alves', 'situacao' => 'aceito']);

        $convites = collect($this->como($this->ana)->equipe()->assertOk()->json('convites'))->keyBy('email');

        $this->assertSame(['diego.melo@exemplo.test', 'elisa.prado@exemplo.test'], $convites->keys()->sort()->values()->all());
        $this->assertSame(['gerente', false], [$convites['diego.melo@exemplo.test']['papel'], $convites['diego.melo@exemplo.test']['vencido']]);
        $this->assertSame(['dono', true], [$convites['elisa.prado@exemplo.test']['papel'], $convites['elisa.prado@exemplo.test']['vencido']]);
        $this->assertSame('Diego Melo', $convites['diego.melo@exemplo.test']['nome']);
        $this->assertNotNull($convites['diego.melo@exemplo.test']['enviado_em']);
        $this->assertNotNull($convites['diego.melo@exemplo.test']['expira_em']);
        $this->assertArrayNotHasKey('genero', $convites['diego.melo@exemplo.test'], 'os convites não levam gênero');
    }

    public function test_so_o_dono_lista_a_equipe_e_quem_saiu_nao_aparece(): void
    {
        $this->assertRecusaUniforme($this->como($this->beto)->equipe(), 'o gerente');

        $fora = $this->gente('Fabio Souza', 'fabio.souza@exemplo.test');
        $this->assertRecusaUniforme($this->como($fora)->equipe(), 'a pessoa de fora');

        $this->encerrar($this->papelDeCaio, 'saiu');
        $nomes = array_column($this->como($this->ana)->equipe()->assertOk()->json('pessoas'), 'nome');
        $this->assertEqualsCanonicalizing(['Ana Ribeiro', 'Beto Lima'], $nomes);
    }

    public function test_o_motivo_de_nao_poder_apagar_e_a_frase_exata_do_apagar_com_os_registros_antes_da_equipe(): void
    {
        $registros = 'Esta fazenda já tem registros e não pode ser apagada.';
        $equipe = 'Tire as outras pessoas da equipe antes de apagar.';
        $this->como($this->ana);

        // Só a equipe (Beto e Caio): a frase da equipe.
        $this->assertSame([false, $equipe], $this->motivoDeApagar());

        // Os dois impedimentos: vale a dos registros.
        Fornecedor::create(['nome' => 'Agropecuária Rio Claro', 'fazenda_dona_id' => $this->fazenda->id]);
        $this->assertSame([false, $registros], $this->motivoDeApagar());

        // Só os registros: a mesma dos registros.
        $this->encerrar($this->papelDeBeto);
        $this->encerrar($this->papelDeCaio);
        $this->assertSame([false, $registros], $this->motivoDeApagar());

        // E o apagar dá a mesma frase que a leitura mostrou.
        $this->postJson("/api/fazendas/{$this->fazenda->id}/apagar", ['nome_confirmacao' => 'Fazenda Boa Esperança'])
            ->assertStatus(422)->assertJsonPath('mensagem', $registros);

        // Sem registro e sem outra pessoa (o convite pendente não conta): pode, e o motivo é nulo.
        Fornecedor::query()->delete();
        $this->conviteGravado($this->fazenda, $this->ana, 'diego.melo@exemplo.test', $this->tokenNovo());
        $this->assertSame([true, null], $this->motivoDeApagar());
    }

    /** @return array{0: bool, 1: ?string} */
    private function motivoDeApagar(): array
    {
        $fazenda = $this->equipe()->assertOk()->json('fazenda');

        return [$fazenda['pode_apagar'], $fazenda['motivo_nao_pode_apagar']];
    }

    public function test_a_fazenda_sem_titular_traz_titular_nulo_e_a_vazia_pode_ser_apagada(): void
    {
        $sozinha = Fazenda::create(['nome' => 'Fazenda Sozinha', 'estado' => 'MT']);
        $this->papelDe($this->ana, $sozinha, 'dono');

        $fazenda = $this->como($this->ana)->equipe($sozinha)->assertOk()->json('fazenda');

        $this->assertNull($fazenda['titular']);
        $this->assertTrue($fazenda['pode_apagar']);
        $this->assertNull($fazenda['motivo_nao_pode_apagar']);
    }

    // --- tirar

    public function test_tirar_o_gerente_encerra_o_papel_corta_o_acesso_e_a_compra_dele_continua_com_o_nome(): void
    {
        $fornecedor = Fornecedor::create(['nome' => 'Agropecuária Rio Claro', 'fazenda_dona_id' => $this->fazenda->id]);
        $compra = (int) $this->como($this->beto)->postJson('/api/compras', [
            'fazenda_id' => $this->fazenda->id, 'fornecedor_id' => $fornecedor->id, 'valores_por_animal' => [3900.00, 4725.00],
            'data_compra' => '2026-12-09', 'chave_idempotencia' => 'compra-do-beto',
        ])->assertSuccessful()->json('compra.id');

        $efeitos = Efeitos::de(fn () => $this->como($this->ana)->acao("/equipe/{$this->papelDeBeto->id}/tirar"));
        $efeitos->exatamente([], ['membro_tirado'], 'tirar o gerente');
        $efeitos->retorno->assertOk();

        $papel = $this->papelDeBeto->fresh();
        $this->assertNull($papel->ativo);
        $this->assertSame($this->ana->id, $papel->encerrado_por_id);
        $this->assertSame('tirado', $papel->motivo_encerramento);
        $this->assertSame('2026-12-10 12:00:00', $papel->encerrado_em->format('Y-m-d H:i:s'));
        $evento = EventoDominio::where('tipo', 'membro_tirado')->sole();
        $this->assertSame([$this->fazenda->id, $this->ana->id], [$evento->fazenda_id, $evento->usuario_id]);

        // A próxima requisição dele já é recusada, em leitura e em gravação.
        $this->assertRecusaUniforme($this->como($this->beto)->getJson("/api/fornecedores?fazenda_id={$this->fazenda->id}"), 'leitura do tirado');
        $this->assertRecusaUniforme($this->postJson('/api/fornecedores', ['fazenda_id' => $this->fazenda->id, 'nome' => 'Sal e Cia', 'chave_idempotencia' => 'depois-de-tirado']), 'gravação do tirado');
        $this->assertSame(0, Fornecedor::where('nome', 'Sal e Cia')->count());

        // A compra que ele fez continua, com o nome dele.
        $detalhe = $this->como($this->ana)->getJson("/api/compras/{$compra}?fazenda_id={$this->fazenda->id}")->assertOk();
        $this->assertSame('Beto Lima', $detalhe->json('registrado_por'));
    }

    public function test_um_produtor_nao_tira_outro_produtor(): void
    {
        $carla = $this->gente('Carla Dias', 'carla.dias@exemplo.test', Genero::FEMININO);
        $papelDeCarla = $this->papelDe($carla, $this->fazenda, 'dono');

        $efeitos = Efeitos::de(fn () => $this->como($this->ana)->acao("/equipe/{$papelDeCarla->id}/tirar"));
        $efeitos->nadaNovo('tirar outro produtor');
        $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', 'Um '.$this->produtor().' não tira outro '.$this->produtor().'.');
        $this->assertTrue($papelDeCarla->fresh()->ativo);
    }

    public function test_ninguem_se_tira(): void
    {
        $papelDeAna = $this->ana->papeis()->sole();

        $efeitos = Efeitos::de(fn () => $this->como($this->ana)->acao("/equipe/{$papelDeAna->id}/tirar"));
        $efeitos->nadaNovo('tirar a si mesma');
        $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', 'Para sair, use "Sair desta fazenda".');
        $this->assertTrue($papelDeAna->fresh()->ativo);
    }

    public function test_so_o_dono_tira_e_torna(): void
    {
        foreach (['tirar', 'tornar-dono'] as $acao) {
            $efeitos = Efeitos::de(fn () => $this->como($this->beto)->acao("/equipe/{$this->papelDeCaio->id}/{$acao}"));
            $efeitos->nadaNovo("{$acao} pelo gerente");
            $this->assertRecusaUniforme($efeitos->retorno, "{$acao} pelo gerente");
        }
        $this->assertTrue($this->papelDeCaio->fresh()->ativo);
        $this->assertSame('gerente', $this->papelDeCaio->fresh()->papel);
    }

    // --- tornar produtor

    public function test_tornar_dono_encerra_o_papel_de_gerente_e_abre_o_de_dono(): void
    {
        $efeitos = Efeitos::de(fn () => $this->como($this->ana)->acao("/equipe/{$this->papelDeBeto->id}/tornar-dono"));
        $efeitos->exatamente(['papeis' => 1], ['papel_alterado'], 'tornar dono');
        $efeitos->retorno->assertOk();

        $antigo = $this->papelDeBeto->fresh();
        $this->assertNull($antigo->ativo);
        $this->assertSame('papel_alterado', $antigo->motivo_encerramento);
        $this->assertSame($this->ana->id, $antigo->encerrado_por_id);

        $novo = Papel::ativos()->where('usuario_id', $this->beto->id)->sole();
        $this->assertSame(['dono', $this->fazenda->id, $this->ana->id], [$novo->papel, $novo->fazenda_id, $novo->concedido_por_id]);
        $evento = EventoDominio::where('tipo', 'papel_alterado')->sole();
        $this->assertSame([$this->fazenda->id, $this->ana->id], [$evento->fazenda_id, $evento->usuario_id]);

        // O novo dono já faz o que só dono faz.
        $this->como($this->beto)->equipe()->assertOk();
    }

    public function test_ninguem_muda_o_proprio_papel_e_so_se_torna_dono_o_gerente(): void
    {
        $papelDeAna = $this->ana->papeis()->sole();
        $carla = $this->gente('Carla Dias', 'carla.dias@exemplo.test', Genero::FEMININO);
        $papelDeCarla = $this->papelDe($carla, $this->fazenda, 'dono');

        $proprio = Efeitos::de(fn () => $this->como($this->ana)->acao("/equipe/{$papelDeAna->id}/tornar-dono"));
        $proprio->nadaNovo('mudar o próprio papel');
        $proprio->retorno->assertStatus(422)->assertJsonPath('mensagem', 'Ninguém muda o próprio papel.');

        $jaDono = Efeitos::de(fn () => $this->como($this->ana)->acao("/equipe/{$papelDeCarla->id}/tornar-dono"));
        $jaDono->nadaNovo('tornar dono quem já é');
        $jaDono->retorno->assertStatus(422)->assertJsonPath('mensagem', 'Esta pessoa já tem o papel de '.Genero::mencaoGeral('dono').'.');
        $this->assertTrue($papelDeCarla->fresh()->ativo);
    }

    // --- sair

    public function test_o_gerente_sai_e_perde_o_acesso_na_proxima_requisicao(): void
    {
        $efeitos = Efeitos::de(fn () => $this->como($this->beto)->acao('/sair'));
        $efeitos->exatamente([], ['membro_saiu'], 'o gerente sai');
        $efeitos->retorno->assertOk();

        $papel = $this->papelDeBeto->fresh();
        $this->assertNull($papel->ativo);
        $this->assertSame('saiu', $papel->motivo_encerramento);
        $this->assertSame($this->beto->id, $papel->encerrado_por_id);
        $this->assertSame($this->beto->id, EventoDominio::where('tipo', 'membro_saiu')->sole()->usuario_id);

        $this->assertRecusaUniforme($this->getJson("/api/fornecedores?fazenda_id={$this->fazenda->id}"), 'o que saiu');
    }

    public function test_o_dono_sai_quando_ha_outro_dono(): void
    {
        $carla = $this->gente('Carla Dias', 'carla.dias@exemplo.test', Genero::FEMININO);
        $this->papelDe($carla, $this->fazenda, 'dono');

        $efeitos = Efeitos::de(fn () => $this->como($this->ana)->acao('/sair'));
        $efeitos->exatamente([], ['membro_saiu'], 'o dono sai com outro dono');
        $efeitos->retorno->assertOk();

        $this->assertSame(0, Papel::ativos()->where('usuario_id', $this->ana->id)->count());
        $this->assertSame(1, Papel::ativos()->where('fazenda_id', $this->fazenda->id)->where('papel', 'dono')->count());
    }

    public function test_o_ultimo_dono_nao_sai_e_a_frase_segue_o_genero_de_quem_pede(): void
    {
        $produtor = $this->produtor();
        $produtora = mb_strtolower(Genero::papel('dono', Genero::FEMININO));
        $esperado = fn (string $quem, string $papel) => "Você é {$quem} {$papel} desta fazenda. Passe o papel de {$produtor} a outra pessoa antes de sair, ou apague a fazenda se ela estiver vazia.";

        $casos = [
            'feminino' => [$this->ana, $esperado('a única', $produtora)],
            'masculino' => [$this->gente('Davi Rocha', 'davi.rocha@exemplo.test', Genero::MASCULINO), $esperado('o único', $produtor)],
            'sem gênero' => [$this->gente('Enzo Pires', 'enzo.pires@exemplo.test'), $esperado('o único', $produtor)],
        ];

        foreach ($casos as $genero => [$pessoa, $frase]) {
            $fazenda = $pessoa->is($this->ana) ? $this->fazenda : $this->fazendaDaDona($pessoa, "Fazenda de {$pessoa->nome}", 'MS', ['masculino' => '11144477735', 'sem gênero' => '39053344705'][$genero]);

            $efeitos = Efeitos::de(fn () => $this->como($pessoa)->acao('/sair', $fazenda));
            $efeitos->nadaNovo("o último dono sai ({$genero})");
            $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', $frase);
            $this->assertTrue($pessoa->papeis()->where('fazenda_id', $fazenda->id)->sole()->ativo, "{$genero}: o papel não mudou");
        }
        $this->assertStringContainsString('a única produtora', $casos['feminino'][1]);
        $this->assertStringContainsString('o único produtor', $casos['masculino'][1]);
    }

    // --- editar a fazenda

    public function test_so_o_dono_edita_a_fazenda(): void
    {
        $efeitos = Efeitos::de(fn () => $this->como($this->beto)->editar(['nome' => 'Fazenda do Gerente', 'estado' => 'GO']));
        $efeitos->nadaNovo('editar pelo gerente');
        $this->assertRecusaUniforme($efeitos->retorno, 'o gerente');
        $this->assertSame('Fazenda Boa Esperança', $this->fazenda->fresh()->nome);
    }

    public function test_editar_o_nome_grava_o_evento_com_o_antes_e_o_depois(): void
    {
        $efeitos = Efeitos::de(fn () => $this->como($this->ana)->editar(['nome' => 'Fazenda Nova Esperança', 'estado' => 'GO']));
        $efeitos->exatamente([], ['fazenda_editada'], 'editar o nome');
        $efeitos->retorno->assertOk()
            ->assertJsonPath('fazenda.nome', 'Fazenda Nova Esperança')
            ->assertJsonPath('fazenda.estado', 'GO')
            ->assertJsonPath('horario_mudou', false);

        $fazenda = $this->fazenda->fresh();
        $this->assertSame(['Fazenda Nova Esperança', 'GO', 'America/Sao_Paulo'], [$fazenda->nome, $fazenda->estado, $fazenda->fuso]);

        $evento = EventoDominio::where('tipo', 'fazenda_editada')->sole();
        $this->assertSame([$this->fazenda->id, $this->ana->id], [$evento->fazenda_id, $evento->usuario_id]);
        $this->assertSame('Fazenda Boa Esperança', $evento->payload['antes']['nome']);
        $this->assertSame('Fazenda Nova Esperança', $evento->payload['depois']['nome']);
    }

    public function test_o_nome_invalido_recusa_sem_gravar(): void
    {
        $efeitos = Efeitos::de(fn () => $this->como($this->ana)->editar(['nome' => 'X', 'estado' => 'GO']));
        $efeitos->nadaNovo('nome curto');
        $efeitos->retorno->assertStatus(422);
        $this->assertSame('Fazenda Boa Esperança', $this->fazenda->fresh()->nome);
    }

    // --- o horário (Desenho 2 do fuso, DAr13)

    /** @return array<string,array{0:string,1:string,2:string,3:bool}> estado de antes, estado novo, fuso novo, horario_mudou */
    public static function trocasDeEstado(): array
    {
        return [
            'MT para GO muda a hora' => ['MT', 'GO', 'America/Sao_Paulo', true],
            'GO para MG, a mesma hora' => ['GO', 'MG', 'America/Sao_Paulo', false],
            'MS para MT, outro fuso com a mesma hora' => ['MS', 'MT', 'America/Cuiaba', false],
        ];
    }

    #[DataProvider('trocasDeEstado')]
    public function test_editar_o_estado_refaz_o_fuso_e_diz_se_a_hora_mudou(string $de, string $para, string $fuso, bool $mudou): void
    {
        $this->fazenda->update(['estado' => $de]);
        $antes = $this->fazenda->fresh()->fuso;
        if ($de === 'MS' || $de === 'MT') {
            $this->assertNotSame($fuso, $antes, 'o caso troca de fuso');
        }

        $efeitos = Efeitos::de(fn () => $this->como($this->ana)->editar(['nome' => 'Fazenda Boa Esperança', 'estado' => $para]));
        $efeitos->exatamente([], ['fazenda_editada'], "{$de} para {$para}");
        $efeitos->retorno->assertOk()->assertJsonPath('fazenda.estado', $para)->assertJsonPath('fazenda.fuso', $fuso)->assertJsonPath('horario_mudou', $mudou);

        $this->assertSame($fuso, $this->fazenda->fresh()->fuso, 'o fuso gravado é o do estado novo');
        $evento = EventoDominio::where('tipo', 'fazenda_editada')->sole();
        $this->assertSame([$de, $antes], [$evento->payload['antes']['estado'], $evento->payload['antes']['fuso']]);
        $this->assertSame([$para, $fuso], [$evento->payload['depois']['estado'], $evento->payload['depois']['fuso']]);
    }

    public function test_amazonas_sem_o_horario_recusa_e_com_o_horario_grava_o_escolhido(): void
    {
        $sem = Efeitos::de(fn () => $this->como($this->ana)->editar(['nome' => 'Fazenda Boa Esperança', 'estado' => 'AM']));
        $sem->nadaNovo('AM sem horário');
        $sem->retorno->assertStatus(422)->assertJsonPath('mensagem', 'Escolha o horário da fazenda.');
        $this->assertSame('GO', $this->fazenda->fresh()->estado);

        $this->editar(['nome' => 'Fazenda Boa Esperança', 'estado' => 'AM', 'fuso' => 'America/Manaus'])
            ->assertOk()->assertJsonPath('fazenda.fuso', 'America/Manaus')->assertJsonPath('horario_mudou', true);
        $this->assertSame('America/Manaus', $this->fazenda->fresh()->fuso);
    }

    public function test_a_equipe_traz_o_fuso_da_fazenda_depois_da_troca(): void
    {
        $this->como($this->ana)->editar(['nome' => 'Fazenda Boa Esperança', 'estado' => 'MT'])->assertOk();

        $this->equipe()->assertOk()->assertJsonPath('fazenda.estado', 'MT')->assertJsonPath('fazenda.fuso', 'America/Cuiaba');
    }

    public function test_depois_da_troca_de_estado_o_hoje_ja_e_o_do_horario_novo(): void
    {
        // 03:30 UTC é 00:30 do dia 08/12 em GO (Brasília) e 22:30 do dia 07/12 no Acre.
        Carbon::setTestNow('2026-12-08 03:30:00');
        $piqueteA = Piquete::create(['fazenda_id' => $this->fazenda->id, 'nome' => 'Açude', 'dias_descanso' => 30])->id;
        $piqueteB = Piquete::create(['fazenda_id' => $this->fazenda->id, 'nome' => 'Grota', 'dias_descanso' => 40])->id;
        $animais = array_map(fn (float $custo) => Animal::create([
            'fazenda_id' => $this->fazenda->id, 'lote_id' => null, 'status' => 'ativo', 'custo_aquisicao' => $custo, 'categoria' => 'adulto', 'sexo' => 'macho',
        ])->id, [1530.00, 1711.00]);
        $mover = fn (int $piquete, string $chave) => $this->postJson('/api/pastagem/movimentos', [
            'fazenda_id' => $this->fazenda->id, 'data' => '2026-12-08', 'chave_idempotencia' => $chave,
            'selecao' => ['tipo' => 'animais', 'animal_ids' => $animais], 'destinos' => [['piquete_id' => $piquete]],
        ]);

        $this->como($this->ana);
        $mover($piqueteA, 'antes-da-troca')->assertCreated();

        $this->editar(['nome' => 'Fazenda Boa Esperança', 'estado' => 'AC'])->assertOk()->assertJsonPath('fazenda.fuso', 'America/Rio_Branco')->assertJsonPath('horario_mudou', true);

        $mover($piqueteB, 'depois-da-troca')->assertStatus(422)->assertJsonPath('mensagem', 'A data não pode ser depois de hoje.');
    }

    /** AL8: quem é gerente de outra fazenda não vira dono desta; a frase não diz onde; sem efeito. Deixou de ser gerente lá, vira. */
    public function test_nao_torna_dono_quem_e_gerente_de_outra_fazenda_e_a_frase_nao_diz_onde(): void
    {
        $dona = $this->gente('Dora Reis', 'dora.reis@exemplo.test');
        $outra = $this->fazendaDaDona($dona, 'Fazenda Segredo', 'MS', '11144477735');
        $papelLa = $this->papelDe($this->beto, $outra, 'gerente');

        $efeitos = Efeitos::de(fn () => $this->como($this->ana)->acao("/equipe/{$this->papelDeBeto->id}/tornar-dono"));
        $efeitos->nadaNovo('tornar dono quem é gerente de outra fazenda');
        $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', 'Não dá para tornar esta pessoa '.$this->produtor().' por aqui. Para ser '.$this->produtor().', ela precisa de uma conta com outro e-mail.');
        $this->assertStringNotContainsString('Segredo', $efeitos->retorno->getContent());
        $this->assertNotNull($this->papelDeBeto->fresh()->ativo);

        // Controle: o outro gerente (sem papel em outra fazenda) vira dono; e o Beto, depois de sair de lá.
        $this->como($this->ana)->acao("/equipe/{$this->papelDeCaio->id}/tornar-dono")->assertOk();
        $this->encerrar($papelLa, 'saiu');
        $this->como($this->ana)->acao("/equipe/{$this->papelDeBeto->id}/tornar-dono")->assertOk();
    }

    /** AL8: a conferência vem depois da trava da conta de quem é promovido; o papel que nasce enquanto ela espera a trava vale. */
    public function test_a_conferencia_do_tornar_dono_vem_depois_da_trava_da_conta(): void
    {
        $dona = $this->gente('Dora Reis', 'dora.reis@exemplo.test');
        $outra = $this->fazendaDaDona($dona, 'Fazenda Segredo', 'MS', '11144477735');
        $beto = $this->beto;
        $this->app->bind(Travas::class, fn () => new class(fn () => $this->papelDe($beto, $outra, 'gerente')) extends Travas
        {
            public function __construct(private \Closure $grava) {}

            public function conta(int $id): void
            {
                parent::conta($id);
                ($this->grava)();
            }
        });

        $this->como($this->ana)->acao("/equipe/{$this->papelDeBeto->id}/tornar-dono")
            ->assertStatus(422)->assertJsonPath('mensagem', 'Não dá para tornar esta pessoa '.$this->produtor().' por aqui. Para ser '.$this->produtor().', ela precisa de uma conta com outro e-mail.');
        $this->assertSame('gerente', Papel::ativos()->where('fazenda_id', $this->fazenda->id)->where('usuario_id', $this->beto->id)->sole()->papel);
    }
}
