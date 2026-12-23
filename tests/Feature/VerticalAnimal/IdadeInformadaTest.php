<?php

namespace Tests\Feature\VerticalAnimal;

use App\Models\Animal;
use App\Models\InformacaoDeIdade;
use App\Models\Usuario;
use App\Services\TransferenciaFazendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\VerticalAnimal\Concerns\PreparaCorrecaoETroca;
use Tests\TestCase;

/** E5-A2.09 (DN1): a idade informada na chegada, na correção e em vários, o desfazer e a idade nas leituras. */
class IdadeInformadaTest extends TestCase
{
    use PreparaCorrecaoETroca, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-15 15:00:00');
        $this->prepararFazenda();
    }

    private function informar(array $ids, mixed $meses, string $chave = 'idade-1'): TestResponse
    {
        return $this->auth()->postJson('/api/idades', [
            'fazenda_id' => $this->fazenda, 'animal_ids' => $ids, 'idade_hoje_meses' => $meses, 'chave_idempotencia' => $chave,
        ]);
    }

    private function desfazerIdade(int $informacao, string $chave = 'desfaz-idade-1'): TestResponse
    {
        return $this->auth()->postJson("/api/idades/{$informacao}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => $chave]);
    }

    /** @return ?array{dia: string, meses: int, estimada: bool} */
    private function idadeNaFicha(int $animal, ?int $fazenda = null): ?array
    {
        return $this->auth()->getJson("/api/animais/{$animal}?fazenda_id=".($fazenda ?? $this->fazenda))->assertOk()->json('animal.idade');
    }

    private function compra(array $grupos, string $chave = 'compra-idade'): TestResponse
    {
        return $this->auth()->postJson('/api/compras', [
            'fazenda_id' => $this->fazenda, 'fornecedor_id' => $this->fornecedor, 'grupos' => $grupos,
            'data_compra' => '2027-03-01', 'chave_idempotencia' => $chave,
        ]);
    }

    private function grupo(int $quantidade, float $preco, mixed $idade = null): array
    {
        return ['quantidade' => $quantidade, 'sexo' => 'macho', 'categoria' => 'jovem', 'preco_por_cabeca' => $preco]
            + ($idade === null ? [] : ['idade_na_chegada_meses' => $idade]);
    }

    /** @return list<int> */
    private function idsDaCompra(int $compra): array
    {
        return DB::table('compra_itens')->where('compra_id', $compra)->orderBy('animal_id')->pluck('animal_id')->map(fn ($i) => (int) $i)->all();
    }

    private function cria(int $mae, string $nascimento): void
    {
        $this->animal(['tipo_origem' => 'nascido_na_fazenda', 'categoria' => 'bezerro', 'mae_id' => $mae, 'data_entrada' => $nascimento, 'custo_aquisicao' => 0]);
    }

    public function test_quarenta_garrotes_de_12_meses_tem_15_tres_meses_depois_e_cada_grupo_a_sua_idade(): void
    {
        $compra = $this->compra([$this->grupo(40, 2100, 12), $this->grupo(2, 1700, 8), $this->grupo(1, 1900)])->assertCreated()->json('compra.id');
        $this->compra([$this->grupo(40, 2100, 12), $this->grupo(2, 1700, 8), $this->grupo(1, 1900)])->assertOk();
        $ids = $this->idsDaCompra($compra);

        $this->assertSame(1, InformacaoDeIdade::count());
        $this->assertSame(42, DB::table('informacao_idade_animais')->count());

        Carbon::setTestNow('2027-06-01 15:00:00');
        // A sessão de março já venceu.
        $this->token = Usuario::findOrFail($this->usuarioId)->createToken('junho')->plainTextToken;
        $lista = collect($this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}")->assertOk()->json('animais'))->keyBy('id');
        $this->assertSame(['dia' => '2026-03-01', 'meses' => 15, 'estimada' => true], $lista[$ids[0]]['idade']);
        $this->assertSame(15, $lista[$ids[39]]['idade']['meses']);
        $this->assertSame(11, $lista[$ids[40]]['idade']['meses']);
        $this->assertNull($lista[$ids[42]]['idade']);
        $this->assertSame($lista[$ids[41]]['idade'], $this->idadeNaFicha($ids[41]));
        $this->assertNull($this->idadeNaFicha($ids[42]));
    }

    public function test_a_idade_fora_de_0_a_240_e_recusada_com_a_frase_do_grupo_e_nada_e_gravado(): void
    {
        foreach ([241, -1, '12,5', 'doze'] as $i => $idade) {
            $this->compra([$this->grupo(1, 2000, 5), $this->grupo(2, 2150, $idade)], "compra-{$i}")
                ->assertStatus(422)->assertJsonPath('mensagem', 'Grupo 2: a idade tem de ser um número inteiro de meses, de 0 a 240.');
        }
        $this->assertSame(0, Animal::count());
        $this->assertSame(0, InformacaoDeIdade::count());

        $this->compra([$this->grupo(1, 2000, 0), $this->grupo(1, 2150, 240)], 'compra-bordas')->assertCreated();

        $a = $this->animal()->id;
        $this->informar([$a], 241)->assertStatus(422);
        $this->informar([$a], null)->assertStatus(422);
        $this->corrigir($a, ['idade_hoje_meses' => 300])->assertStatus(422);
    }

    public function test_o_rebanho_existente_e_a_troca_gravam_a_idade_do_grupo(): void
    {
        $this->auth()->postJson('/api/patrimonio-inicial', [
            'fazenda_id' => $this->fazenda, 'data_referencia' => '2027-02-10', 'chave_idempotencia' => 'rebanho-1',
            'grupos' => [
                ['quantidade' => 2, 'sexo' => 'femea', 'categoria' => 'adulto', 'valor_por_cabeca' => 3100, 'idade_na_chegada_meses' => 36],
                ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'valor_por_cabeca' => 2200],
            ],
        ])->assertCreated();
        $ids = Animal::orderBy('id')->pluck('id')->all();
        $this->assertSame(['dia' => '2024-02-10', 'meses' => 37, 'estimada' => true], $this->idadeNaFicha($ids[0]));
        $this->assertNull($this->idadeNaFicha($ids[2]));

        $this->auth()->postJson('/api/trocas', [
            'fazenda_id' => $this->fazenda, 'contraparte' => 'Sítio Novo', 'data' => '2027-03-05', 'animal_ids' => [$ids[2]],
            'grupos' => [['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'bezerro', 'idade_na_chegada_meses' => 7]],
            'valor_combinado' => 2350, 'chave_idempotencia' => 'troca-1',
        ])->assertCreated();
        $novo = (int) Animal::orderByDesc('id')->value('id');
        $this->assertSame(['dia' => '2026-08-05', 'meses' => 7, 'estimada' => true], $this->idadeNaFicha($novo));
        $this->assertSame(['rebanho_existente', 'troca'], InformacaoDeIdade::orderBy('id')->pluck('origem')->all());
    }

    public function test_a_idade_fora_de_0_a_240_e_recusada_na_troca_e_no_rebanho_existente_sem_gravar_nada(): void
    {
        $sai = $this->animal()->id;
        $grupo = fn (int $quantidade, int $valor, mixed $idade) => [
            'quantidade' => $quantidade, 'sexo' => 'femea', 'categoria' => 'adulto', 'valor_por_cabeca' => $valor, 'idade_na_chegada_meses' => $idade,
        ];
        $retrato = fn () => $this->fotografia() + $this->contas() + [
            'entradas' => DB::table('entradas_patrimonio_inicial')->count(),
            'trocas' => DB::table('trocas_animais')->count(),
            'idades' => DB::table('informacoes_de_idade')->count() + DB::table('informacao_idade_animais')->count(),
        ];
        $antes = $retrato();
        $frase = 'Grupo 2: a idade tem de ser um número inteiro de meses, de 0 a 240.';

        foreach ([-1, 241, 12.5, '12,5'] as $i => $idade) {
            $this->auth()->postJson('/api/patrimonio-inicial', [
                'fazenda_id' => $this->fazenda, 'data_referencia' => '2027-02-10', 'chave_idempotencia' => "rebanho-fora-{$i}",
                'grupos' => [$grupo(1, 3150, 29), $grupo(2, 2275, $idade)],
            ])->assertStatus(422)->assertJsonPath('mensagem', $frase);

            $this->auth()->postJson('/api/trocas', [
                'fazenda_id' => $this->fazenda, 'contraparte' => 'Sítio Novo', 'data' => '2027-03-05', 'animal_ids' => [$sai],
                'grupos' => [$grupo(1, 1850, 17), $grupo(1, 1640, $idade)],
                'valor_combinado' => 3490, 'chave_idempotencia' => "troca-fora-{$i}",
            ])->assertStatus(422)->assertJsonPath('mensagem', $frase);
        }

        $this->assertSame($antes, $retrato());
    }

    public function test_desfazer_a_compra_com_idade_funciona_e_a_informacao_fica(): void
    {
        $compra = $this->compra([$this->grupo(2, 2050, 14)])->assertCreated()->json('compra.id');

        $this->auth()->postJson("/api/compras/{$compra}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'desfaz-compra'])->assertCreated();

        $this->assertSame(['desfeito'], Animal::distinct()->pluck('status')->all());
        $this->assertSame(1, InformacaoDeIdade::count());
    }

    public function test_informar_a_idade_de_5_grava_uma_operacao_e_se_desfaz_uma_vez_voltando_a_de_antes(): void
    {
        $ids = array_map(fn () => $this->animal()->id, range(1, 5));
        $this->informar([$ids[0]], 20, 'idade-antes')->assertCreated();

        $informacao = $this->informar($ids, 24)->assertCreated()->assertJsonPath('quantidade', 5)->json('informacao_id');
        $this->informar($ids, 24)->assertOk()->assertJsonPath('reenvio_detectado', true);
        $this->informar([$ids[1]], 24)->assertStatus(422);
        $this->assertSame(2, InformacaoDeIdade::count());
        $this->assertSame(24, $this->idadeNaFicha($ids[4])['meses']);

        $this->desfazerIdade($informacao)->assertCreated();
        $this->desfazerIdade($informacao)->assertOk();
        $this->desfazerIdade($informacao, 'outra-chave')->assertStatus(422)->assertJsonPath('mensagem', 'Esta idade já foi desfeita em 15/03/2027.');
        $this->assertSame(20, $this->idadeNaFicha($ids[0])['meses']);
        $this->assertNull($this->idadeNaFicha($ids[4]));
        $this->assertSame(1, DB::table('desfazeres')->where('tipo', 'idade_informada')->count());
        $this->assertSame(1, DB::table('eventos_dominio')->where('tipo', 'idade_desfeita')->count());

        $item = collect($this->historicoDe($ids[0]))->firstWhere('informacao_id', $informacao);
        $this->assertSame(['idade', 'informar', 24, 20, 'Bruno Costa', false], [$item['tipo'], $item['origem'], $item['meses'], $item['meses_antes'], $item['por'], $item['pode_desfazer']]);
        $this->assertSame('2027-03-15', $item['desfeita']['em']);
        $this->assertSame([5, 4], [$item['quantidade'], $item['sem_idade_antes']]);
    }

    public function test_a_idade_da_chegada_nao_se_desfaz_e_o_historico_diz_o_que_foi_informado(): void
    {
        $id = $this->idsDaCompra($this->compra([$this->grupo(1, 2000, 12)])->json('compra.id'))[0];
        $item = collect($this->historicoDe($id))->firstWhere('tipo', 'idade');

        $this->assertSame(['compra', '2027-03-01', 12, null, false], [$item['origem'], $item['data'], $item['meses'], $item['meses_antes'], $item['pode_desfazer']]);
        $this->desfazerIdade($item['informacao_id'])->assertStatus(422);
    }

    public function test_corrigir_o_cadastro_troca_a_idade_e_o_historico_guarda_o_antes(): void
    {
        $a = $this->animal()->id;

        $this->corrigir($a, ['idade_hoje_meses' => 24], 'c-1')->assertCreated();
        $this->corrigir($a, ['idade_hoje_meses' => 24], 'c-igual')->assertCreated()->assertJsonPath('alterado', false);
        $this->corrigir($a, ['idade_hoje_meses' => 30], 'c-2')->assertCreated();
        $this->corrigir($a, ['idade_hoje_meses' => 30], 'c-2')->assertOk()->assertJsonPath('reenvio_detectado', true);

        $this->assertSame(30, $this->idadeNaFicha($a)['meses']);
        $this->assertSame(['correcao', 'correcao'], InformacaoDeIdade::pluck('origem')->all());
        $itens = $this->historicoDe($a);
        $this->assertSame([], array_values(array_filter($itens, fn ($i) => $i['tipo'] === 'idade')));
        $cadastro = array_values(array_filter($itens, fn ($i) => $i['tipo'] === 'cadastro'));
        $this->assertSame([['idade_meses' => 24], ['idade_meses' => 30]], [$cadastro[0]['antes'], $cadastro[0]['depois']]);
        $this->assertSame([['idade_meses' => null], ['idade_meses' => 24]], [$cadastro[1]['antes'], $cadastro[1]['depois']]);
    }

    public function test_o_nascido_na_fazenda_nao_recebe_idade_por_nenhum_caminho(): void
    {
        $nascido = fn (array $extra = []) => $this->animal($extra + ['tipo_origem' => 'nascido_na_fazenda', 'sexo' => 'macho', 'categoria' => 'bezerro', 'data_entrada' => '2026-12-15', 'custo_aquisicao' => 0])->id;
        [$um, $outro] = [$nascido(), $nascido()];
        $comprado = $this->animal()->id;
        $frase = "A idade do bezerro nº {$um} vem do nascimento, em 15/12/2026: não se corrige aqui.";

        $this->corrigir($um, ['idade_hoje_meses' => 9])->assertStatus(422)->assertJsonPath('mensagem', $frase);
        $this->informar([$comprado, $um], 9)->assertStatus(422)->assertJsonPath('mensagem', $frase);
        $this->informar([$comprado, $um, $outro], 9)->assertStatus(422)
            ->assertJsonPath('mensagem', '2 dos escolhidos nasceram na fazenda, e a idade deles vem do nascimento. Tire esses 2 para continuar.');
        $this->assertSame(0, InformacaoDeIdade::count());
        $this->assertSame(['dia' => '2026-12-15', 'meses' => 3, 'estimada' => false], $this->idadeNaFicha($um));
    }

    public function test_a_idade_que_deixaria_a_mae_com_menos_de_15_meses_no_parto_e_recusada(): void
    {
        $vaca = $this->animal(['categoria' => 'adulto'])->id;
        $this->cria($vaca, '2026-12-15');
        $frase = "A vaca nº {$vaca} pariu em 15/12/2026. Com essa idade, ela teria 10 meses no parto. Confira a idade.";

        $this->informar([$vaca], 13)->assertStatus(422)->assertJsonPath('mensagem', $frase);
        $this->corrigir($vaca, ['idade_hoje_meses' => 13])->assertStatus(422)->assertJsonPath('mensagem', $frase);
        $this->informar([$vaca], 17)->assertStatus(422);
        $this->assertSame(0, InformacaoDeIdade::count());
        $this->informar([$vaca], 18)->assertCreated();
    }

    public function test_o_parto_na_fazenda_de_origem_tambem_conta_para_a_mae_transferida(): void
    {
        $destino = $this->outraFazendaDoTitular();
        $vaca = $this->animal(['categoria' => 'adulto'])->id;
        $this->cria($vaca, '2026-12-15');
        app(TransferenciaFazendaService::class)->transferir($this->usuarioId, $this->fazenda, $destino, [$vaca], 'transfere-mae');
        $novo = (int) DB::table('transferencia_animal')->where('animal_origem_id', $vaca)->value('animal_destino_id');

        $this->auth()->postJson('/api/idades', ['fazenda_id' => $destino, 'animal_ids' => [$novo], 'idade_hoje_meses' => 13, 'chave_idempotencia' => 'idade-destino'])
            ->assertStatus(422)->assertJsonPath('mensagem', "A vaca nº {$novo} pariu em 15/12/2026. Com essa idade, ela teria 10 meses no parto. Confira a idade.");
    }

    public function test_o_desfazer_e_recusado_quando_a_idade_que_volta_contradiz_um_parto(): void
    {
        $vaca = $this->animal(['categoria' => 'adulto'])->id;
        $this->informar([$vaca], 8, 'nova')->assertCreated();
        $segunda = $this->informar([$vaca], 48, 'velha')->assertCreated()->json('informacao_id');
        $this->cria($vaca, '2027-03-10');

        $this->desfazerIdade($segunda)->assertStatus(422);

        $this->assertSame(48, $this->idadeNaFicha($vaca)['meses']);
        $this->assertSame(0, DB::table('desfazeres')->where('tipo', 'idade_informada')->count());
    }

    /** A vaca com 8 meses e depois 48 informados na origem, transferida. @return array{int, int, int, int} origem, destino, fazenda de destino, a 2a informação */
    private function vacaTransferidaComDuasIdades(): array
    {
        $destino = $this->outraFazendaDoTitular();
        $vaca = $this->animal(['categoria' => 'adulto'])->id;
        $this->informar([$vaca], 8, 'nova')->assertCreated();
        $segunda = $this->informar([$vaca], 48, 'velha')->assertCreated()->json('informacao_id');
        app(TransferenciaFazendaService::class)->transferir($this->usuarioId, $this->fazenda, $destino, [$vaca], 'transfere-idade');

        return [$vaca, (int) DB::table('transferencia_animal')->where('animal_origem_id', $vaca)->value('animal_destino_id'), $destino, $segunda];
    }

    private function criaNoDestino(int $mae, int $destino): void
    {
        $this->animal(['tipo_origem' => 'nascido_na_fazenda', 'categoria' => 'bezerro', 'mae_id' => $mae, 'data_entrada' => '2027-03-15', 'custo_aquisicao' => 0], $destino);
    }

    public function test_o_desfazer_na_origem_e_recusado_quando_a_idade_herdada_contradiz_um_parto_no_destino(): void
    {
        [, $novo, $destino, $segunda] = $this->vacaTransferidaComDuasIdades();
        $this->criaNoDestino($novo, $destino);

        $this->desfazerIdade($segunda)->assertStatus(422)
            ->assertJsonPath('mensagem', 'Esta idade não se desfaz: um animal que foi para outra fazenda tem um parto que depende dela.');

        $this->assertSame(48, $this->idadeNaFicha($novo, $destino)['meses']);
        $this->assertSame(0, DB::table('desfazeres')->where('tipo', 'idade_informada')->count());
        $this->assertSame(0, DB::table('eventos_dominio')->where('tipo', 'idade_desfeita')->count());
    }

    public function test_o_destino_com_a_propria_idade_mais_nova_nao_segura_o_desfazer_da_origem(): void
    {
        [, $novo, $destino, $segunda] = $this->vacaTransferidaComDuasIdades();
        $this->auth()->postJson('/api/idades', ['fazenda_id' => $destino, 'animal_ids' => [$novo], 'idade_hoje_meses' => 40, 'chave_idempotencia' => 'idade-destino'])
            ->assertCreated();
        $this->criaNoDestino($novo, $destino);

        $this->desfazerIdade($segunda)->assertCreated();

        $this->assertSame(40, $this->idadeNaFicha($novo, $destino)['meses']);
    }

    public function test_animal_de_outra_fazenda_e_recusado_sem_efeito(): void
    {
        $outra = $this->outraFazendaDoTitular();
        $daqui = $this->animal()->id;
        $deLa = $this->animal([], $outra)->id;

        $this->informar([$daqui, $deLa], 19)->assertStatus(422);

        $this->assertSame(0, InformacaoDeIdade::count());
    }
}
