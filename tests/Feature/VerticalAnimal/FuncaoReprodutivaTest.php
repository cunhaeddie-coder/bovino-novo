<?php

namespace Tests\Feature\VerticalAnimal;

use App\Models\Animal;
use App\Models\AnimalCadastroHistorico;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AuthService;
use App\Support\HojeDaFazenda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

/**
 * DAc5 (P3): a marca de reprodução. POST /api/animais/{animal}/funcao-reprodutiva
 * {fazenda_id, funcao: rufiao|touro|null, chave_idempotencia}.
 * Garrote (jovem): futuro rufião ou futuro touro; boi adulto e touro
 * (reprodutor): rufião; bezerro, fêmea, a sexar e vendido: nada.
 */
class FuncaoReprodutivaTest extends TestCase
{
    use RefreshDatabase;

    private int $fazenda;

    private int $ana;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Boa Vista'])->id;
        $usuario = app(AuthService::class)->registrar('Ana Ribeiro', 'ana@fazenda.com', null, 'senha123');
        $this->ana = $usuario->id;
        Papel::create(['usuario_id' => $this->ana, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->token = Usuario::findOrFail($this->ana)->createToken('teste')->plainTextToken;
    }

    private function animal(array $extra = []): Animal
    {
        return Animal::create($extra + [
            'fazenda_id' => $this->fazenda, 'custo_aquisicao' => 3100, 'status' => 'ativo',
            'sexo' => 'macho', 'categoria' => 'adulto',
        ]);
    }

    private function marcar(Animal $animal, ?string $funcao, string $chave)
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}")
            ->postJson("/api/animais/{$animal->id}/funcao-reprodutiva", [
                'fazenda_id' => $this->fazenda, 'funcao' => $funcao, 'chave_idempotencia' => $chave,
            ]);
    }

    private function semEfeito($resposta, Animal $animal, string $mensagem): void
    {
        $resposta->assertStatus(422);
        $this->assertStringContainsString($mensagem, $resposta->json('mensagem'));
        $this->assertNull($animal->fresh()->funcao_reprodutiva);
        $this->assertSame(0, AnimalCadastroHistorico::count());
        $this->assertSame(0, EventoDominio::whereIn('tipo', ['funcao_reprodutiva_marcada', 'funcao_reprodutiva_tirada'])->count());
    }

    public function test_garrote_recebe_futuro_rufiao_e_futuro_touro_e_troca_de_um_para_o_outro(): void
    {
        $garrote = $this->animal(['categoria' => 'jovem']);

        $this->marcar($garrote, 'rufiao', 'fn-1')->assertOk()->assertJsonPath('reenvio_detectado', false);
        $this->assertSame('rufiao', $garrote->fresh()->funcao_reprodutiva);

        $this->marcar($garrote, 'touro', 'fn-2')->assertOk();
        $this->assertSame('touro', $garrote->fresh()->funcao_reprodutiva);

        $trilhas = AnimalCadastroHistorico::orderBy('id')->get();
        $this->assertCount(2, $trilhas);
        $this->assertSame(['funcao_reprodutiva' => null], $trilhas[0]->alteracoes[0]['antes']);
        $this->assertSame(['funcao_reprodutiva' => 'rufiao'], $trilhas[0]->alteracoes[0]['depois']);
        $this->assertSame(['funcao_reprodutiva' => 'rufiao'], $trilhas[1]->alteracoes[0]['antes']);
        $this->assertSame(['funcao_reprodutiva' => 'touro'], $trilhas[1]->alteracoes[0]['depois']);
        $this->assertSame($this->ana, $trilhas[0]->usuario_id);
        $this->assertSame(2, EventoDominio::where('tipo', 'funcao_reprodutiva_marcada')->count());
    }

    public function test_a_trilha_guarda_a_categoria_do_dia_e_a_ficha_a_devolve_mesmo_depois_de_mudar_de_categoria(): void
    {
        $garrote = $this->animal(['categoria' => 'jovem']);
        $this->marcar($garrote, 'touro', 'fn-dia')->assertOk();
        $garrote->update(['categoria' => 'reprodutor', 'funcao_reprodutiva' => null]);

        $ficha = $this->withHeader('Authorization', "Bearer {$this->token}")->getJson("/api/animais/{$garrote->id}?fazenda_id={$this->fazenda}")->assertOk();
        $cadastro = array_values(array_filter($ficha->json('historico'), fn ($i) => $i['tipo'] === 'cadastro'));

        $this->assertSame('jovem', $cadastro[0]['categoria_do_dia']);
        $this->assertSame('reprodutor', $ficha->json('animal.categoria'));
    }

    public function test_o_registro_antigo_sem_a_categoria_do_dia_a_ficha_calcula_pela_historia_de_categoria(): void
    {
        $garrote = $this->animal(['categoria' => 'jovem']);
        $semMudanca = $this->animal(['categoria' => 'adulto']);
        $this->marcar($garrote, 'touro', 'fn-antigo')->assertOk();
        $this->marcar($semMudanca, 'rufiao', 'fn-sem-mudanca')->assertOk();
        // O registro de antes deste conserto: sem o campo, gravado há dois dias.
        foreach (AnimalCadastroHistorico::all() as $h) {
            $h->alteracoes = array_map(function ($a) {
                unset($a['categoria_do_dia']);

                return $a;
            }, $h->alteracoes);
            $h->save();
        }
        AnimalCadastroHistorico::query()->update(['created_at' => now()->subDays(2)]);

        $this->withHeader('Authorization', "Bearer {$this->token}")->postJson('/api/reclassificacoes/categoria', [
            'fazenda_id' => $this->fazenda, 'categoria' => 'reprodutor', 'animal_ids' => [$garrote->id],
            // O dia da fazenda, e não o do servidor (UTC): às 23h30 de Brasília o UTC já é amanhã, e a data seria recusada.
            'data' => HojeDaFazenda::de($this->fazenda)->data(), 'chave_idempotencia' => 'rc-antigo',
        ])->assertStatus(201);

        $categoriaDoDia = function (Animal $a) {
            $ficha = $this->withHeader('Authorization', "Bearer {$this->token}")->getJson("/api/animais/{$a->id}?fazenda_id={$this->fazenda}")->assertOk();

            return array_values(array_filter($ficha->json('historico'), fn ($i) => $i['tipo'] === 'cadastro'))[0]['categoria_do_dia'];
        };

        $this->assertSame('jovem', $categoriaDoDia($garrote));
        $this->assertSame('adulto', $categoriaDoDia($semMudanca));
    }

    public function test_boi_adulto_e_touro_recebem_rufiao(): void
    {
        $boi = $this->animal(['categoria' => 'adulto']);
        $touro = $this->animal(['categoria' => 'reprodutor']);

        $this->marcar($boi, 'rufiao', 'fn-boi')->assertOk();
        $this->marcar($touro, 'rufiao', 'fn-touro')->assertOk();

        $this->assertSame('rufiao', $boi->fresh()->funcao_reprodutiva);
        $this->assertSame('rufiao', $touro->fresh()->funcao_reprodutiva);
        $this->assertSame(2, AnimalCadastroHistorico::count());
        $this->assertSame(2, EventoDominio::where('tipo', 'funcao_reprodutiva_marcada')->count());
    }

    public function test_bezerro_e_animal_sem_categoria_nao_recebem_marca(): void
    {
        $bezerro = $this->animal(['categoria' => 'bezerro']);
        $semCategoria = $this->animal(['categoria' => null]);

        $this->semEfeito($this->marcar($bezerro, 'rufiao', 'fn-bez'), $bezerro, 'Bezerro não recebe marca de reprodução.');
        $this->semEfeito($this->marcar($semCategoria, 'touro', 'fn-semcat'), $semCategoria, 'não recebe marca de reprodução');
    }

    public function test_touro_no_boi_adulto_e_no_reprodutor_e_recusado(): void
    {
        $boi = $this->animal(['categoria' => 'adulto']);
        $reprodutor = $this->animal(['categoria' => 'reprodutor']);

        $this->semEfeito($this->marcar($boi, 'touro', 'fn-boi-touro'), $boi,
            'No boi adulto, touro é a categoria Reprodutor; trocar a categoria fica para a etapa 4.');
        $this->semEfeito($this->marcar($reprodutor, 'touro', 'fn-rep-touro'), $reprodutor, 'Já é touro pela categoria.');
    }

    public function test_femea_a_sexar_e_vendido_sao_recusados(): void
    {
        $femea = $this->animal(['sexo' => 'femea']);
        $aSexar = $this->animal(['sexo' => 'a_sexar']);
        $vendido = $this->animal(['status' => 'vendido']);

        $this->semEfeito($this->marcar($femea, 'rufiao', 'fn-femea'), $femea, 'A marca de reprodução é só de macho.');
        $this->semEfeito($this->marcar($aSexar, 'rufiao', 'fn-asexar'), $aSexar, "Informe o sexo do nº {$aSexar->id} em Animais antes.");
        $this->semEfeito($this->marcar($vendido, 'rufiao', 'fn-vendido'), $vendido, "O nº {$vendido->id} não está no rebanho.");
    }

    public function test_tirar_a_marca_grava_a_trilha_e_o_evento(): void
    {
        $boi = $this->animal(['funcao_reprodutiva' => 'rufiao']);

        $this->marcar($boi, null, 'fn-tirar')->assertOk();

        $this->assertNull($boi->fresh()->funcao_reprodutiva);
        $trilha = AnimalCadastroHistorico::sole();
        $this->assertSame(['funcao_reprodutiva' => 'rufiao'], $trilha->alteracoes[0]['antes']);
        $this->assertSame(['funcao_reprodutiva' => null], $trilha->alteracoes[0]['depois']);
        $this->assertSame(1, EventoDominio::where('tipo', 'funcao_reprodutiva_tirada')->count());
        $this->assertSame(0, EventoDominio::where('tipo', 'funcao_reprodutiva_marcada')->count());
    }

    public function test_a_mesma_marca_de_novo_nao_tem_efeito_e_o_reenvio_nao_grava_de_novo(): void
    {
        $boi = $this->animal();

        $this->marcar($boi, 'rufiao', 'fn-reenvio')->assertOk()->assertJsonPath('reenvio_detectado', false);
        $this->marcar($boi, 'rufiao', 'fn-reenvio')->assertOk()->assertJsonPath('reenvio_detectado', true);
        $this->marcar($boi, 'rufiao', 'fn-outro-pedido')->assertOk();

        $this->assertSame(1, AnimalCadastroHistorico::count());
        $this->assertSame(1, EventoDominio::where('tipo', 'funcao_reprodutiva_marcada')->count());
    }

    public function test_a_guarda_do_modelo_recusa_o_que_a_tabela_nao_permite(): void
    {
        $bezerro = $this->animal(['categoria' => 'bezerro']);
        $bezerro->funcao_reprodutiva = 'rufiao';
        $this->expectException(LogicException::class);
        $bezerro->save();
    }
}
