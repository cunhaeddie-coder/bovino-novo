<?php

namespace Tests\Feature\VerticalAnimal;

use App\Models\Animal;
use App\Models\AnimalCadastroHistorico;
use App\Models\ConfirmacaoPrenhez;
use App\Models\Desfazer;
use App\Models\Fazenda;
use App\Models\Insumo;
use App\Models\Lote;
use App\Models\MarcacaoCio;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AuthService;
use App\Services\ConfirmacaoPrenhezService;
use App\Services\EventoSaudeService;
use App\Services\MarcacaoCioService;
use App\Services\ProtocoloReprodutivoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * DAc7 (B10) — GET /api/animais/{animal}?fazenda_id= : a ficha do animal com
 * os dados e o histórico (cio, montou, prenhez, protocolo, saúde, cadastro),
 * do mais novo ao mais antigo; vendido também abre; outra fazenda e
 * inexistente respondem igual.
 */
class FichaDoAnimalTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private int $usuarioId;

    private int $fazenda;

    private int $outraFazenda;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $this->outraFazenda = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        $usuario = app(AuthService::class)->registrar('Ana Ribeiro', 'ana@fazenda.com', null, 'senha123');
        $this->usuarioId = $usuario->id;
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->token = Usuario::where('email', 'ana@fazenda.com')->firstOrFail()->createToken('teste')->plainTextToken;
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    private function auth(): self
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    private function ficha(int $animal, ?int $fazenda = null)
    {
        return $this->auth()->getJson("/api/animais/{$animal}?fazenda_id=".($fazenda ?? $this->fazenda));
    }

    private function animal(array $extra = [], ?int $fazenda = null): Animal
    {
        static $custo = 3000;
        $custo += 211;

        return Animal::create($extra + [
            'fazenda_id' => $fazenda ?? $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo',
        ]);
    }

    public function test_os_dados_do_animal(): void
    {
        $lote = Lote::create(['fazenda_id' => $this->fazenda, 'nome' => 'Matrizes']);
        $mae = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Gir', 'nome' => 'Estrela']);
        $animal = $this->animal([
            'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Nelore', 'nome' => 'Mimosa', 'tipo_origem' => 'nascimento',
            'lote_id' => $lote->id, 'custo_aquisicao' => 4800, 'mae_id' => $mae->id,
        ]);

        $r = $this->ficha($animal->id)->assertOk();

        $r->assertJsonPath('animal.id', $animal->id)
            ->assertJsonPath('animal.nome', 'Mimosa')
            ->assertJsonPath('animal.sexo', 'femea')
            ->assertJsonPath('animal.categoria', 'adulto')
            ->assertJsonPath('animal.raca', 'Nelore')
            ->assertJsonPath('animal.status', 'ativo')
            ->assertJsonPath('animal.tipo_origem', 'nascimento')
            ->assertJsonPath('animal.custo_aquisicao', '4800.00')
            ->assertJsonPath('animal.lote.id', $lote->id)
            ->assertJsonPath('animal.lote.nome', 'Matrizes')
            ->assertJsonPath('animal.mae.id', $mae->id)
            ->assertJsonPath('animal.mae.nome', 'Estrela')
            ->assertJsonPath('animal.mae.raca', 'Gir')
            ->assertJsonPath('animal.funcao_reprodutiva', null)
            ->assertJsonPath('animal.data_saida', null)
            ->assertJsonPath('historico', []);
    }

    public function test_a_ficha_diz_se_o_custo_e_estimativa(): void
    {
        $estimado = $this->animal(['sexo' => 'macho', 'categoria' => 'jovem', 'tipo_origem' => 'nascido_na_fazenda', 'custo_aquisicao' => 1950, 'custo_e_estimativa' => true]);
        $pendente = $this->animal(['sexo' => 'macho', 'categoria' => 'jovem', 'tipo_origem' => 'nascido_na_fazenda', 'custo_aquisicao' => 0]);
        $comprado = $this->animal(['sexo' => 'macho', 'categoria' => 'jovem', 'tipo_origem' => 'comprado', 'custo_aquisicao' => 2730]);

        $this->ficha($estimado->id)->assertOk()->assertJsonPath('animal.custo_aquisicao', '1950.00')->assertJsonPath('animal.custo_e_estimativa', true);
        $this->ficha($pendente->id)->assertOk()->assertJsonPath('animal.custo_aquisicao', '0.00')->assertJsonPath('animal.custo_e_estimativa', false);
        $this->ficha($comprado->id)->assertOk()->assertJsonPath('animal.custo_e_estimativa', false);
    }

    public function test_historico_da_vaca_na_ordem_do_mais_novo_ao_mais_antigo(): void
    {
        $vaca = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Nelore']);
        $outraVaca = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);
        $faisca = $this->animal(['sexo' => 'macho', 'categoria' => 'adulto', 'raca' => 'Tabapuã', 'nome' => 'Faísca', 'funcao_reprodutiva' => 'rufiao']);

        // 2026-09-10: cadastro (a trilha do nome)
        $this->travelTo('2026-09-10 10:00:00');
        AnimalCadastroHistorico::create([
            'fazenda_id' => $this->fazenda, 'usuario_id' => $this->usuarioId, 'chave_idempotencia' => 'nome-1',
            'alteracoes' => [['animal_id' => $vaca->id, 'antes' => ['nome' => null], 'depois' => ['nome' => 'Mimosa']]],
        ]);
        // trilha de outro animal não entra
        AnimalCadastroHistorico::create([
            'fazenda_id' => $this->fazenda, 'usuario_id' => $this->usuarioId, 'chave_idempotencia' => 'nome-2',
            'alteracoes' => [['animal_id' => $outraVaca->id, 'antes' => ['nome' => null], 'depois' => ['nome' => 'Jóia']]],
        ]);
        $this->voltarAoRelogioDoTeste();

        // 2026-09-20: protocolo (implante cumprido na data de início)
        app(ProtocoloReprodutivoService::class)->iniciar($this->usuarioId, $this->fazenda, [$vaca->id], '2026-09-20', 'prot-1');
        // 2026-10-05: cio
        $cio = MarcacaoCio::create(['fazenda_id' => $this->fazenda, 'vaca_id' => $vaca->id, 'rufiao_id' => $faisca->id, 'data_marcacao' => '2026-10-05 06:00:00', 'chave_idempotencia' => 'cio-1']);
        // 2026-11-02: saúde com 3 animais
        $vacina = Insumo::create(['fazenda_id' => $this->fazenda, 'nome' => 'Vacina contra aftosa', 'quantidade' => 40, 'unidade' => 'dose']);
        $evento = app(EventoSaudeService::class)->registrar($this->usuarioId, $this->fazenda, [$vaca->id, $outraVaca->id, $faisca->id], $vacina->id, 3, 'Vacinação contra aftosa', '2026-11-02 08:00:00', 'saude-1')['evento'];
        // 2026-12-03: prenhez com a base do parto
        $prenhez = ConfirmacaoPrenhez::create([
            'fazenda_id' => $this->fazenda, 'vaca_id' => $vaca->id, 'resultado' => 'positivo', 'tipo_exame' => 'toque',
            'data_confirmacao' => '2026-12-03 09:00:00', 'data_parto_estimada' => '2027-07-15', 'base_parto' => 'cio',
            'data_base_parto' => '2026-10-05', 'chave_idempotencia' => 'prenhez-1',
        ]);
        // cio e saúde de outro animal não entram
        MarcacaoCio::create(['fazenda_id' => $this->fazenda, 'vaca_id' => $outraVaca->id, 'rufiao_id' => $faisca->id, 'data_marcacao' => '2026-10-06 06:00:00', 'chave_idempotencia' => 'cio-2']);

        $h = $this->ficha($vaca->id)->assertOk()->json('historico');

        $this->assertSame(['prenhez', 'saude', 'cio', 'protocolo', 'cadastro'], array_column($h, 'tipo'));
        $this->assertSame(['2026-12-03', '2026-11-02', '2026-10-05', '2026-09-20', '2026-09-10'], array_column($h, 'data'));

        $this->assertSame($prenhez->id, $h[0]['confirmacao_id']);
        $this->assertSame('positivo', $h[0]['resultado']);
        $this->assertSame('toque', $h[0]['tipo_exame']);
        $this->assertSame('2027-07-15', $h[0]['data_parto_estimada']);
        $this->assertSame('cio', $h[0]['base_parto']);
        $this->assertSame('2026-10-05', $h[0]['data_base_parto']);

        $this->assertSame($evento->id, $h[1]['evento_saude_id']);
        $this->assertSame('Vacinação contra aftosa', $h[1]['descricao']);
        $this->assertSame('Vacina contra aftosa', $h[1]['insumo']['nome']);
        $this->assertSame('dose', $h[1]['insumo']['unidade']);
        $this->assertSame('3.00', $h[1]['quantidade']);
        $this->assertSame(3, $h[1]['animais']);

        $this->assertSame($cio->id, $h[2]['marcacao_id']);
        $this->assertSame($faisca->id, $h[2]['quem_montou']['id']);
        $this->assertSame('Faísca', $h[2]['quem_montou']['nome']);
        $this->assertSame('macho', $h[2]['quem_montou']['sexo']);
        $this->assertSame('adulto', $h[2]['quem_montou']['categoria']);
        $this->assertSame('Tabapuã', $h[2]['quem_montou']['raca']);
        $this->assertSame('ativo', $h[2]['quem_montou']['status']);
        $this->assertSame('rufiao', $h[2]['quem_montou']['funcao_reprodutiva']);

        $this->assertSame(['nome' => null], $h[4]['antes']);
        $this->assertSame(['nome' => 'Mimosa'], $h[4]['depois']);
        $this->assertSame('Ana Ribeiro', $h[4]['por']);
    }

    public function test_o_rufiao_mostra_montou_com_a_vaca_e_a_trilha_do_nome(): void
    {
        $vaca = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Girolando', 'nome' => 'Pintada']);
        $faisca = $this->animal(['sexo' => 'macho', 'categoria' => 'adulto', 'nome' => 'Faísca', 'funcao_reprodutiva' => 'rufiao']);

        $this->travelTo('2026-08-14 10:00:00');
        AnimalCadastroHistorico::create([
            'fazenda_id' => $this->fazenda, 'usuario_id' => $this->usuarioId, 'chave_idempotencia' => 'marca-1',
            'alteracoes' => [['animal_id' => $faisca->id, 'antes' => ['funcao_reprodutiva' => null], 'depois' => ['funcao_reprodutiva' => 'rufiao']]],
        ]);
        $this->voltarAoRelogioDoTeste();
        $cio = MarcacaoCio::create(['fazenda_id' => $this->fazenda, 'vaca_id' => $vaca->id, 'rufiao_id' => $faisca->id, 'data_marcacao' => '2026-09-01 06:00:00', 'chave_idempotencia' => 'cio-9']);

        $h = $this->ficha($faisca->id)->assertOk()->json('historico');

        $this->assertSame(['montou', 'cadastro'], array_column($h, 'tipo'));
        $this->assertSame($cio->id, $h[0]['marcacao_id']);
        $this->assertSame($vaca->id, $h[0]['vaca']['id']);
        $this->assertSame('Pintada', $h[0]['vaca']['nome']);
        $this->assertSame('Girolando', $h[0]['vaca']['raca']);
        $this->assertSame(['funcao_reprodutiva' => 'rufiao'], $h[1]['depois']);
    }

    public function test_o_garrote_mostra_a_trilha_da_marca_de_futuro_touro(): void
    {
        $garrote = $this->animal(['sexo' => 'macho', 'categoria' => 'jovem', 'funcao_reprodutiva' => 'touro']);

        $this->travelTo('2026-11-20 10:00:00');
        AnimalCadastroHistorico::create([
            'fazenda_id' => $this->fazenda, 'usuario_id' => $this->usuarioId, 'chave_idempotencia' => 'marca-2',
            'alteracoes' => [['animal_id' => $garrote->id, 'antes' => ['funcao_reprodutiva' => 'rufiao'], 'depois' => ['funcao_reprodutiva' => 'touro']]],
        ]);
        $this->voltarAoRelogioDoTeste();

        $r = $this->ficha($garrote->id)->assertOk();

        $r->assertJsonPath('animal.funcao_reprodutiva', 'touro')
            ->assertJsonPath('animal.categoria', 'jovem')
            ->assertJsonPath('historico.0.tipo', 'cadastro')
            ->assertJsonPath('historico.0.data', '2026-11-20')
            ->assertJsonPath('historico.0.antes.funcao_reprodutiva', 'rufiao')
            ->assertJsonPath('historico.0.depois.funcao_reprodutiva', 'touro')
            ->assertJsonPath('historico.0.por', 'Ana Ribeiro');
    }

    /** DE21 (DC1): o cio, o exame e o protocolo desfeitos ficam na ficha, riscados com `desfeita {em, por}`; o que não foi desfeito leva nulo. */
    public function test_a_ficha_marca_desfeita_no_cio_no_montou_na_prenhez_e_nas_etapas_do_protocolo(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 15:00:00', 'UTC'));
        $vaca = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);
        $outra = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);
        $rufiao = $this->animal(['sexo' => 'macho', 'categoria' => 'reprodutor']);
        $cio = app(MarcacaoCioService::class)->registrar($this->usuarioId, $this->fazenda, $vaca->id, $rufiao->id, '2026-11-20 06:00:00', 'cio-desfeito-da-ficha');
        $cioMantido = app(MarcacaoCioService::class)->registrar($this->usuarioId, $this->fazenda, $outra->id, $rufiao->id, '2026-11-21 06:00:00', 'cio-mantido-da-ficha');
        $exame = app(ConfirmacaoPrenhezService::class)->registrar($this->usuarioId, $this->fazenda, $vaca->id, 'positivo', 'toque', '2026-12-02', 'exame-desfeito-da-ficha');
        $protocolo = app(ProtocoloReprodutivoService::class)->iniciar($this->usuarioId, $this->fazenda, [$vaca->id], '2026-12-01', 'protocolo-desfeito-da-ficha');
        foreach ([['marcacao_cio', $cio['marcacao']->id], ['confirmacao_prenhez', $exame['confirmacao']->id], ['protocolo_reprodutivo', $protocolo['protocolo']->id]] as $i => [$tipo, $id]) {
            Desfazer::create(['fazenda_id' => $this->fazenda, 'tipo' => $tipo, 'registro_id' => $id, 'ocorrencia' => 1, 'usuario_id' => $this->usuarioId, 'chave_idempotencia' => "desfeito-da-ficha-{$i}"]);
        }
        $esperada = ['em' => '2026-12-09', 'por' => 'Ana Ribeiro'];

        $daVaca = collect($this->ficha($vaca->id)->assertOk()->json('historico'))->keyBy('tipo');
        $this->assertSame($esperada, $daVaca['cio']['desfeita']);
        $this->assertSame($esperada, $daVaca['prenhez']['desfeita']);
        $this->assertSame($esperada, $daVaca['protocolo']['desfeita']);

        $doRufiao = collect($this->ficha($rufiao->id)->assertOk()->json('historico'))->where('tipo', 'montou')->keyBy('marcacao_id');
        $this->assertSame($esperada, $doRufiao[$cio['marcacao']->id]['desfeita']);
        $this->assertNull($doRufiao[$cioMantido['marcacao']->id]['desfeita']);

        $daOutra = collect($this->ficha($outra->id)->assertOk()->json('historico'))->keyBy('tipo');
        $this->assertNull($daOutra['cio']['desfeita']);
    }

    public function test_animal_vendido_tambem_abre(): void
    {
        $vendido = $this->animal(['sexo' => 'macho', 'categoria' => 'adulto', 'status' => 'vendido', 'data_saida' => '2026-10-30']);

        $this->ficha($vendido->id)->assertOk()
            ->assertJsonPath('animal.status', 'vendido')
            ->assertJsonPath('animal.data_saida', '2026-10-30');
    }

    public function test_animal_de_outra_fazenda_e_inexistente_respondem_igual(): void
    {
        $alheio = $this->animal(['sexo' => 'femea'], $this->outraFazenda);

        $deOutra = $this->ficha($alheio->id);
        $inexistente = $this->ficha(987654);

        $deOutra->assertStatus(422)->assertJsonPath('mensagem', 'Animal não encontrado.');
        $inexistente->assertStatus(422)->assertJsonPath('mensagem', 'Animal não encontrado.');
    }
}
