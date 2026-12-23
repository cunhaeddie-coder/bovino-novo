<?php

namespace Tests\Feature\VerticalAnimal;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\InformacaoDeIdade;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\TransferenciaFazendaService;
use App\Support\Rebanho\IdadeDoAnimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** E5-A2.07 (DQ18, DN1): a idade exata do nascido na fazenda, a estimada do resto, a transferência e o desfazer. */
class IdadeDoAnimalTest extends TestCase
{
    use RefreshDatabase;

    private int $usuario;

    /** @var list<int> */
    private array $fazendas;

    private int $chave = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-01 15:00:00');
        $titular = Titular::create(['documento' => '11222333000181', 'tipo_documento' => 'cnpj']);
        $this->usuario = Usuario::create(['nome' => 'José'])->id;
        foreach (['Origem', 'Meio', 'Destino'] as $nome) {
            $id = Fazenda::create(['nome' => $nome, 'titular_id' => $titular->id])->id;
            Papel::create(['usuario_id' => $this->usuario, 'fazenda_id' => $id, 'papel' => 'dono']);
            $this->fazendas[] = $id;
        }
    }

    /** @param  array<string, mixed>  $extra */
    private function animal(string $origem = 'comprado', array $extra = []): int
    {
        return Animal::create($extra + ['fazenda_id' => $this->fazendas[0], 'custo_aquisicao' => 1500, 'status' => 'ativo', 'tipo_origem' => $origem])->id;
    }

    /** @param  array<int, string>  $nascimentos  animal => dia do nascimento estimado */
    private function informar(array $nascimentos, int $fazenda = 0): int
    {
        $informacao = InformacaoDeIdade::create([
            'fazenda_id' => $this->fazendas[$fazenda], 'usuario_id' => $this->usuario, 'origem' => 'informar',
            'dia' => '2027-03-01', 'chave_idempotencia' => 'i-'.++$this->chave,
        ]);
        foreach ($nascimentos as $animal => $dia) {
            $informacao->animais()->create(['animal_id' => $animal, 'nascimento_estimado' => $dia]);
        }

        return $informacao->id;
    }

    private function desfazer(int $informacao): void
    {
        DB::table('desfazeres')->insert([
            'fazenda_id' => $this->fazendas[0], 'tipo' => 'idade_informada', 'registro_id' => $informacao, 'ocorrencia' => 1,
            'usuario_id' => $this->usuario, 'chave_idempotencia' => "d-{$informacao}", 'created_at' => now(),
        ]);
    }

    /** O animal de destino da transferência. */
    private function transferir(int $animal, int $de, int $para): int
    {
        app(TransferenciaFazendaService::class)->transferir($this->usuario, $this->fazendas[$de], $this->fazendas[$para], [$animal], 't-'.++$this->chave);

        return (int) DB::table('transferencia_animal')->where('animal_origem_id', $animal)->value('animal_destino_id');
    }

    private function idade(int $animal, string $hoje): ?array
    {
        return IdadeDoAnimal::de([$animal], $hoje)[$animal];
    }

    public function test_o_nascido_na_fazenda_tem_a_idade_exata_do_parto_em_meses_completos(): void
    {
        $cria = $this->animal('nascido_na_fazenda', ['data_entrada' => '2026-07-15']);

        $this->assertSame(['dia' => '2026-07-15', 'meses' => 7, 'estimada' => false], $this->idade($cria, '2027-03-01'));
        $this->assertSame(7, $this->idade($cria, '2027-03-14')['meses']);
        $this->assertSame(8, $this->idade($cria, '2027-03-15')['meses']);
        $this->assertSame(20, $this->idade($cria, '2028-03-15')['meses']);

        // Idade informada não vale para quem nasceu na fazenda.
        $this->informar([$cria => '2020-01-01']);
        $this->assertSame(['dia' => '2026-07-15', 'meses' => 7, 'estimada' => false], $this->idade($cria, '2027-03-01'));
    }

    public function test_o_comprado_tem_a_idade_da_chegada_estimada_e_anda_com_o_tempo(): void
    {
        $garrote = $this->animal('comprado', ['data_entrada' => '2027-03-01']);
        $this->informar([$garrote => IdadeDoAnimal::nascimentoEstimado('2027-03-01', 12)]);

        $this->assertSame(['dia' => '2026-03-01', 'meses' => 12, 'estimada' => true], $this->idade($garrote, '2027-03-01'));
        $this->assertSame(['dia' => '2026-03-01', 'meses' => 15, 'estimada' => true], $this->idade($garrote, '2027-06-01'));
        // A chegada no fim do mês não perde um mês.
        $this->assertSame('2027-02-28', IdadeDoAnimal::nascimentoEstimado('2027-03-31', 1));
    }

    public function test_sem_idade_e_nulo_mesmo_com_a_data_da_compra(): void
    {
        $comprado = $this->animal('comprado', ['data_entrada' => '2027-01-10']);
        $existente = $this->animal('patrimonio_inicial');
        $nascidoSemData = $this->animal('nascido_na_fazenda');

        $this->assertSame([$comprado => null, $existente => null, $nascidoSemData => null], IdadeDoAnimal::de([$comprado, $existente, $nascidoSemData], '2027-03-01'));
        $this->assertSame([], IdadeDoAnimal::de([], '2027-03-01'));
    }

    public function test_vale_a_ultima_informacao_nao_desfeita(): void
    {
        $vaca = $this->animal();
        $primeira = $this->informar([$vaca => '2024-01-10']);
        $segunda = $this->informar([$vaca => '2025-05-20']);
        $this->assertSame('2025-05-20', $this->idade($vaca, '2027-03-01')['dia']);

        $this->desfazer($segunda);
        $this->assertSame(['dia' => '2024-01-10', 'meses' => 37, 'estimada' => true], $this->idade($vaca, '2027-03-01'));

        $this->desfazer($primeira);
        $this->assertNull($this->idade($vaca, '2027-03-01'));
    }

    public function test_o_desfazer_de_outro_tipo_com_o_mesmo_numero_nao_conta(): void
    {
        $vaca = $this->animal();
        $informacao = $this->informar([$vaca => '2024-01-10']);
        DB::table('desfazeres')->insert([
            'fazenda_id' => $this->fazendas[0], 'tipo' => 'compra', 'registro_id' => $informacao, 'ocorrencia' => 1,
            'usuario_id' => $this->usuario, 'chave_idempotencia' => 'compra-desfeita', 'created_at' => now(),
        ]);

        $this->assertSame('2024-01-10', $this->idade($vaca, '2027-03-01')['dia']);
    }

    public function test_o_transferido_leva_a_idade_da_origem_exata_ou_estimada_por_toda_a_cadeia(): void
    {
        $cria = $this->animal('nascido_na_fazenda', ['data_entrada' => '2026-09-05']);
        $comprado = $this->animal('comprado', ['data_entrada' => '2027-01-10']);
        $semIdade = $this->animal('comprado');
        $this->informar([$comprado => '2025-11-20']);

        $criaNoFim = $this->transferir($this->transferir($cria, 0, 1), 1, 2);
        $compradoNoFim = $this->transferir($this->transferir($comprado, 0, 1), 1, 2);
        $semIdadeNoMeio = $this->transferir($semIdade, 0, 1);

        $this->assertSame([
            $criaNoFim => ['dia' => '2026-09-05', 'meses' => 5, 'estimada' => false],
            $compradoNoFim => ['dia' => '2025-11-20', 'meses' => 15, 'estimada' => true],
            $semIdadeNoMeio => null,
        ], IdadeDoAnimal::de([$criaNoFim, $compradoNoFim, $semIdadeNoMeio], '2027-03-01'));

        // O destino informa outra: a última vale lá, e a origem continua com a dela.
        $nova = $this->informar([$compradoNoFim => '2024-08-02'], 2);
        $this->assertSame('2024-08-02', $this->idade($compradoNoFim, '2027-03-01')['dia']);
        $this->assertSame('2025-11-20', $this->idade($comprado, '2027-03-01')['dia']);
        $this->desfazer($nova);
        $this->assertSame('2025-11-20', $this->idade($compradoNoFim, '2027-03-01')['dia']);
    }

    public function test_a_idade_de_quem_saiu_do_rebanho_para_no_dia_da_saida(): void
    {
        $morto = $this->animal('comprado', ['sexo' => 'macho', 'categoria' => 'adulto']);
        $vivo = $this->animal('comprado', ['sexo' => 'macho', 'categoria' => 'adulto']);
        $this->informar([$morto => '2025-01-20', $vivo => '2025-01-20']);
        Animal::findOrFail($morto)->update(['status' => 'morto', 'data_saida' => '2027-02-25']);
        Carbon::setTestNow('2027-08-20 15:00:00');
        $token = Usuario::findOrFail($this->usuario)->createToken('t')->plainTextToken;
        $f = $this->fazendas[0];

        $lista = collect($this->withToken($token)->getJson("/api/animais?fazenda_id={$f}")->assertOk()->json('animais'))->keyBy('id');
        $this->assertSame(['dia' => '2025-01-20', 'meses' => 25, 'estimada' => true], $lista[$morto]['idade']);
        $this->assertSame(['dia' => '2025-01-20', 'meses' => 31, 'estimada' => true], $lista[$vivo]['idade']);

        $this->withToken($token)->getJson("/api/animais/{$morto}?fazenda_id={$f}")->assertOk()->assertJsonPath('animal.idade.meses', 25);
        $this->withToken($token)->getJson("/api/animais/{$vivo}?fazenda_id={$f}")->assertOk()->assertJsonPath('animal.idade.meses', 31);
    }

    public function test_as_consultas_nao_crescem_com_o_numero_de_animais(): void
    {
        $contar = function (int $quantos): int {
            $ids = [];
            for ($i = 0; $i < $quantos; $i++) {
                $ids[] = $this->animal($i % 2 === 0 ? 'comprado' : 'nascido_na_fazenda', ['data_entrada' => '2026-05-01']);
            }
            $this->informar([$ids[0] => '2025-02-03']);
            DB::flushQueryLog();
            DB::enableQueryLog();
            IdadeDoAnimal::de($ids, '2027-03-01');
            $total = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $total;
        };

        $this->assertSame($contar(4), $contar(40));
    }
}
