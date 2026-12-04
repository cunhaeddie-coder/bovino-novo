<?php

namespace Tests\Feature\VerticalAnimal;

use App\Models\Animal;
use App\Models\AnimalCadastroHistorico;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * DAc5 (P4): o nome do animal. POST /api/animais/{animal}/nome
 * {fazenda_id, nome|null, chave_idempotencia}: dar, trocar e apagar, cada um
 * com a trilha (antes, depois, quem) e o evento `nome_do_animal_alterado`.
 */
class NomeDoAnimalTest extends TestCase
{
    use RefreshDatabase;

    private int $fazenda;

    private int $outraFazenda;

    private int $ana;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Boa Vista'])->id;
        $this->outraFazenda = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        $usuario = app(AuthService::class)->registrar('Ana Ribeiro', 'ana@fazenda.com', null, 'senha123');
        $this->ana = $usuario->id;
        Papel::create(['usuario_id' => $this->ana, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->token = Usuario::findOrFail($this->ana)->createToken('teste')->plainTextToken;
    }

    private function animal(array $extra = [], ?int $fazenda = null): Animal
    {
        return Animal::create($extra + [
            'fazenda_id' => $fazenda ?? $this->fazenda, 'custo_aquisicao' => 2750, 'status' => 'ativo',
            'sexo' => 'femea', 'categoria' => 'adulto',
        ]);
    }

    private function nomear(Animal $animal, ?string $nome, string $chave, ?int $fazenda = null)
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}")
            ->postJson("/api/animais/{$animal->id}/nome", [
                'fazenda_id' => $fazenda ?? $this->fazenda, 'nome' => $nome, 'chave_idempotencia' => $chave,
            ]);
    }

    private function eventos(): int
    {
        return EventoDominio::where('tipo', 'nome_do_animal_alterado')->count();
    }

    public function test_dar_o_nome_grava_a_trilha_e_o_evento(): void
    {
        $animal = $this->animal();

        $this->nomear($animal, 'Mimosa', 'nome-dar-1')->assertOk()->assertJsonPath('reenvio_detectado', false);

        $this->assertSame('Mimosa', $animal->fresh()->nome);
        $trilha = AnimalCadastroHistorico::sole();
        $this->assertSame($this->ana, $trilha->usuario_id);
        $this->assertSame('nome-dar-1', $trilha->chave_idempotencia);
        $this->assertSame([['animal_id' => $animal->id, 'antes' => ['nome' => null], 'depois' => ['nome' => 'Mimosa']]], $trilha->alteracoes);
        $this->assertSame(1, $this->eventos());
    }

    public function test_trocar_e_apagar_o_nome_deixam_cada_um_a_sua_trilha(): void
    {
        $animal = $this->animal(['nome' => 'Mimosa']);

        $this->nomear($animal, 'Estrela', 'nome-trocar-1')->assertOk();
        $this->assertSame('Estrela', $animal->fresh()->nome);

        $this->nomear($animal, null, 'nome-apagar-1')->assertOk();
        $this->assertNull($animal->fresh()->nome);

        $this->assertSame(2, AnimalCadastroHistorico::count());
        $this->assertSame(2, $this->eventos());
        $trilhas = AnimalCadastroHistorico::orderBy('id')->get();
        $this->assertSame(['nome' => 'Mimosa'], $trilhas[0]->alteracoes[0]['antes']);
        $this->assertSame(['nome' => 'Estrela'], $trilhas[0]->alteracoes[0]['depois']);
        $this->assertSame(['nome' => 'Estrela'], $trilhas[1]->alteracoes[0]['antes']);
        $this->assertSame(['nome' => null], $trilhas[1]->alteracoes[0]['depois']);
    }

    public function test_nome_de_uma_letra_ou_de_41_recusa_sem_efeito(): void
    {
        $animal = $this->animal();

        $this->nomear($animal, 'A', 'nome-curto')->assertStatus(422)
            ->assertJsonPath('mensagem', 'O nome tem de 2 a 40 letras.');
        $this->nomear($animal, str_repeat('b', 41), 'nome-longo')->assertStatus(422)
            ->assertJsonPath('mensagem', 'O nome tem de 2 a 40 letras.');

        $this->assertNull($animal->fresh()->nome);
        $this->assertSame(0, AnimalCadastroHistorico::count());
        $this->assertSame(0, $this->eventos());
    }

    public function test_nomes_de_2_e_de_40_letras_valem(): void
    {
        $a = $this->animal();
        $b = $this->animal();

        $this->nomear($a, 'Bé', 'nome-2')->assertOk();
        $this->nomear($b, str_repeat('c', 40), 'nome-40')->assertOk();

        $this->assertSame('Bé', $a->fresh()->nome);
        $this->assertSame(40, mb_strlen($b->fresh()->nome));
    }

    public function test_animal_vendido_ou_morto_nao_recebe_nome(): void
    {
        $vendido = $this->animal(['status' => 'vendido']);
        $morto = $this->animal(['status' => 'morto']);

        $this->nomear($vendido, 'Tarde', 'nome-vendido')->assertStatus(422);
        $this->nomear($morto, 'Tarde', 'nome-morto')->assertStatus(422);

        $this->assertNull($vendido->fresh()->nome);
        $this->assertNull($morto->fresh()->nome);
        $this->assertSame(0, AnimalCadastroHistorico::count());
        $this->assertSame(0, $this->eventos());
    }

    public function test_o_mesmo_nome_de_novo_nao_tem_efeito(): void
    {
        $animal = $this->animal(['nome' => 'Mimosa']);

        $this->nomear($animal, 'Mimosa', 'nome-igual')->assertOk();

        $this->assertSame('Mimosa', $animal->fresh()->nome);
        $this->assertSame(0, AnimalCadastroHistorico::count());
        $this->assertSame(0, $this->eventos());
    }

    public function test_reenvio_com_a_mesma_chave_nao_grava_de_novo(): void
    {
        $animal = $this->animal();

        $this->nomear($animal, 'Mimosa', 'nome-reenvio')->assertOk()->assertJsonPath('reenvio_detectado', false);
        $this->nomear($animal, 'Mimosa', 'nome-reenvio')->assertOk()->assertJsonPath('reenvio_detectado', true);

        $this->assertSame(1, AnimalCadastroHistorico::count());
        $this->assertSame(1, $this->eventos());
    }

    public function test_animal_de_outra_fazenda_e_inexistente_dao_a_mesma_resposta(): void
    {
        $alheio = $this->animal([], $this->outraFazenda);

        $a = $this->nomear($alheio, 'Intruso', 'nome-alheio');
        $a->assertStatus(422);
        $this->withHeader('Authorization', "Bearer {$this->token}")
            ->postJson('/api/animais/999999/nome', ['fazenda_id' => $this->fazenda, 'nome' => 'Intruso', 'chave_idempotencia' => 'nome-x'])
            ->assertStatus(422)
            ->assertJsonPath('mensagem', $a->json('mensagem'));

        $this->assertNull($alheio->fresh()->nome);
        $this->assertSame(0, AnimalCadastroHistorico::count());
    }

    public function test_nomes_iguais_na_mesma_fazenda_valem(): void
    {
        $a = $this->animal();
        $b = $this->animal();

        $this->nomear($a, 'Mimosa', 'nome-dup-1')->assertOk();
        $this->nomear($b, 'Mimosa', 'nome-dup-2')->assertOk();

        $this->assertSame(2, Animal::where('nome', 'Mimosa')->count());
    }
}
