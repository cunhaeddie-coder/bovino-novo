<?php

namespace Tests\Feature\VerticalAnimal;

use App\Models\Animal;
use App\Models\AnimalCadastroHistorico;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AnimalCadastroService;
use App\Services\AuthService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * DA7 — "completar dados" (INV-018): AnimalCadastroService::completar(
 * int $usuarioId, int $fazendaId, array $alteracoes, string $chaveIdempotencia): array
 * (devolve ['reenvio_detectado' => bool, ...]) e POST /api/animais/completar.
 * Só preenche o que falta; pedir para mudar valor já informado recusa TUDO.
 *
 * Formato da trilha assumido (a T15 grava assim): `alteracoes` = lista de
 * {animal_id, antes: {sexo, categoria, raca}, depois: {sexo, categoria, raca}}.
 */
class CompletarDadosTest extends TestCase
{
    use RefreshDatabase;

    private function cadastro(): AnimalCadastroService
    {
        return app(AnimalCadastroService::class);
    }

    private int $fazenda;

    private int $outraFazenda;

    private int $jose;

    private int $custo = 2000;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Sítio Alegria'])->id;
        $this->outraFazenda = Fazenda::create(['nome' => 'Sítio Vizinho'])->id;
        $usuario = app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        $this->jose = $usuario->id;
        Papel::create(['usuario_id' => $this->jose, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->token = Usuario::findOrFail($this->jose)->createToken('teste')->plainTextToken;
    }

    private function animal(array $extra = [], ?int $fazenda = null): Animal
    {
        $this->custo += 113;

        return Animal::create($extra + [
            'fazenda_id' => $fazenda ?? $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => $this->custo, 'status' => 'ativo',
        ]);
    }

    private function estado(Animal $animal): array
    {
        $a = $animal->fresh();

        return [$a->sexo, $a->categoria, $a->raca];
    }

    private function recusado(callable $acao, string $trecho): void
    {
        try {
            $acao();
            $this->fail('A ação deveria ser recusada.');
        } catch (DomainException $e) {
            $this->assertStringContainsString($trecho, $e->getMessage());
        }
    }

    private function nada(): void
    {
        $this->assertSame(0, AnimalCadastroHistorico::count(), 'sem_trilha');
        $this->assertSame(0, EventoDominio::where('tipo', 'cadastro_do_animal_completado')->count(), 'sem_evento');
    }

    public function test_completar_18_machos_e_17_femeas_de_35_a_sexar_numa_acao(): void
    {
        $animais = [];
        for ($i = 0; $i < 35; $i++) {
            $animais[] = $this->animal(['sexo' => 'a_sexar', 'categoria' => 'jovem']);
        }
        $alteracoes = [];
        foreach ($animais as $i => $animal) {
            $alteracoes[] = ['animal_id' => $animal->id, 'sexo' => $i < 18 ? 'macho' : 'femea'];
        }

        $r = $this->cadastro()->completar($this->jose, $this->fazenda, $alteracoes, 'completar-35');

        $this->assertFalse($r['reenvio_detectado']);
        $this->assertSame(18, Animal::where('fazenda_id', $this->fazenda)->where('sexo', 'macho')->count());
        $this->assertSame(17, Animal::where('fazenda_id', $this->fazenda)->where('sexo', 'femea')->count());
        $this->assertSame(0, Animal::where('fazenda_id', $this->fazenda)->where('sexo', 'a_sexar')->count());
        $this->assertSame(1, AnimalCadastroHistorico::count(), 'uma_trilha_por_acao');
        $this->assertSame(1, EventoDominio::where('tipo', 'cadastro_do_animal_completado')->count(), 'um_evento_por_acao');
    }

    public function test_completar_categoria_e_raca_so_onde_faltam(): void
    {
        $semTudo = $this->animal(['sexo' => 'femea', 'categoria' => null, 'raca' => null]);
        $semRacaVazia = $this->animal(['sexo' => 'macho', 'categoria' => 'adulto', 'raca' => '']);

        $this->cadastro()->completar($this->jose, $this->fazenda, [
            ['animal_id' => $semTudo->id, 'categoria' => 'jovem', 'raca' => 'Angus'],
            ['animal_id' => $semRacaVazia->id, 'raca' => 'Nelore Mocho'],
        ], 'completar-cat-raca');

        $this->assertSame(['femea', 'jovem', 'Angus'], $this->estado($semTudo));
        $this->assertSame(['macho', 'adulto', 'Nelore Mocho'], $this->estado($semRacaVazia));
    }

    public function test_raca_e_gravada_aparada_e_sem_espacos_repetidos(): void
    {
        $animal = $this->animal(['sexo' => 'macho', 'categoria' => 'adulto']);

        $this->cadastro()->completar($this->jose, $this->fazenda, [
            ['animal_id' => $animal->id, 'raca' => '  Angus    Preto '],
        ], 'completar-raca-normal');

        $this->assertSame('Angus Preto', $animal->fresh()->raca);
    }

    public function test_pedir_para_mudar_sexo_ja_informado_recusa_tudo(): void
    {
        $aSexar = $this->animal(['sexo' => 'a_sexar', 'categoria' => 'jovem']);
        $femea = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);

        $this->recusado(fn () => $this->cadastro()->completar($this->jose, $this->fazenda, [
            ['animal_id' => $aSexar->id, 'sexo' => 'macho', 'raca' => 'Brahman'],
            ['animal_id' => $femea->id, 'sexo' => 'macho'],
        ], 'completar-muda-sexo'), "#{$femea->id}");

        $this->assertSame(['a_sexar', 'jovem', null], $this->estado($aSexar));
        $this->assertSame(['femea', 'adulto', null], $this->estado($femea));
        $this->nada();
    }

    public function test_pedir_para_mudar_categoria_ja_informada_recusa_tudo(): void
    {
        $semCategoria = $this->animal(['sexo' => 'macho', 'categoria' => null]);
        $comCategoria = $this->animal(['sexo' => 'macho', 'categoria' => 'bezerro']);

        $this->recusado(fn () => $this->cadastro()->completar($this->jose, $this->fazenda, [
            ['animal_id' => $semCategoria->id, 'categoria' => 'adulto'],
            ['animal_id' => $comCategoria->id, 'categoria' => 'jovem'],
        ], 'completar-muda-categoria'), "#{$comCategoria->id}");

        $this->assertSame(['macho', null, null], $this->estado($semCategoria));
        $this->assertSame(['macho', 'bezerro', null], $this->estado($comCategoria));
        $this->nada();
    }

    public function test_pedir_para_mudar_raca_ja_informada_recusa_tudo(): void
    {
        $semRaca = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto', 'raca' => null]);
        $comRaca = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Girolando']);

        $this->recusado(fn () => $this->cadastro()->completar($this->jose, $this->fazenda, [
            ['animal_id' => $semRaca->id, 'raca' => 'Gir'],
            ['animal_id' => $comRaca->id, 'raca' => 'Guzerá'],
        ], 'completar-muda-raca'), "#{$comRaca->id}");

        $this->assertNull($semRaca->fresh()->raca);
        $this->assertSame('Girolando', $comRaca->fresh()->raca);
        $this->nada();
    }

    public function test_sexo_so_vai_de_a_sexar_para_macho_ou_femea(): void
    {
        $animal = $this->animal(['sexo' => 'a_sexar', 'categoria' => 'jovem']);

        foreach (['a_sexar', 'indefinido', ''] as $invalido) {
            try {
                $this->cadastro()->completar($this->jose, $this->fazenda, [['animal_id' => $animal->id, 'sexo' => $invalido]], 'completar-sexo-'.$invalido);
                $this->fail("Sexo '{$invalido}' deveria ser recusado.");
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('a_sexar', $animal->fresh()->sexo);
        $this->nada();
    }

    public function test_categoria_fora_dos_codigos_e_recusada(): void
    {
        $animal = $this->animal(['sexo' => 'macho', 'categoria' => null]);

        $this->expectException(DomainException::class);
        try {
            $this->cadastro()->completar($this->jose, $this->fazenda, [['animal_id' => $animal->id, 'categoria' => 'boi']], 'completar-cat-invalida');
        } finally {
            $this->assertNull($animal->fresh()->categoria);
        }
    }

    public function test_reprodutor_so_para_macho(): void
    {
        $femea = $this->animal(['sexo' => 'femea', 'categoria' => null]);
        $aSexar = $this->animal(['sexo' => 'a_sexar', 'categoria' => null]);
        $macho = $this->animal(['sexo' => 'macho', 'categoria' => null]);

        $this->recusado(fn () => $this->cadastro()->completar($this->jose, $this->fazenda, [
            ['animal_id' => $macho->id, 'categoria' => 'reprodutor'],
            ['animal_id' => $femea->id, 'categoria' => 'reprodutor'],
        ], 'completar-repro-femea'), 'reprodutor');
        $this->assertNull($macho->fresh()->categoria, 'o macho da mesma ação também não muda');

        $this->recusado(fn () => $this->cadastro()->completar($this->jose, $this->fazenda, [
            ['animal_id' => $aSexar->id, 'categoria' => 'reprodutor'],
        ], 'completar-repro-a-sexar'), 'reprodutor');
        $this->assertNull($aSexar->fresh()->categoria);
        $this->nada();

        $this->cadastro()->completar($this->jose, $this->fazenda, [['animal_id' => $macho->id, 'categoria' => 'reprodutor']], 'completar-repro-macho');
        $this->assertSame('reprodutor', $macho->fresh()->categoria);
    }

    public function test_trilha_guarda_antes_depois_e_quem(): void
    {
        $a = $this->animal(['sexo' => 'a_sexar', 'categoria' => null, 'raca' => null]);
        $b = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto', 'raca' => null]);

        $this->cadastro()->completar($this->jose, $this->fazenda, [
            ['animal_id' => $a->id, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Angus'],
            ['animal_id' => $b->id, 'raca' => 'Gir'],
        ], 'completar-trilha');

        $trilha = AnimalCadastroHistorico::sole();
        $this->assertSame($this->fazenda, (int) $trilha->fazenda_id);
        $this->assertSame($this->jose, (int) $trilha->usuario_id);
        $this->assertSame('completar-trilha', $trilha->chave_idempotencia);

        $porAnimal = collect($trilha->alteracoes)->keyBy('animal_id');
        $this->assertCount(2, $porAnimal);
        $this->assertSame('a_sexar', $porAnimal[$a->id]['antes']['sexo']);
        $this->assertNull($porAnimal[$a->id]['antes']['categoria']);
        $this->assertNull($porAnimal[$a->id]['antes']['raca']);
        $this->assertSame('macho', $porAnimal[$a->id]['depois']['sexo']);
        $this->assertSame('jovem', $porAnimal[$a->id]['depois']['categoria']);
        $this->assertSame('Angus', $porAnimal[$a->id]['depois']['raca']);
        $this->assertNull($porAnimal[$b->id]['antes']['raca']);
        $this->assertSame('Gir', $porAnimal[$b->id]['depois']['raca']);
        $this->assertSame('adulto', $porAnimal[$b->id]['depois']['categoria']);
    }

    public function test_evento_cadastro_do_animal_completado(): void
    {
        $animal = $this->animal(['sexo' => 'a_sexar', 'categoria' => 'adulto']);

        $this->cadastro()->completar($this->jose, $this->fazenda, [['animal_id' => $animal->id, 'sexo' => 'femea']], 'completar-evento');

        $evento = EventoDominio::where('tipo', 'cadastro_do_animal_completado')->sole();
        $this->assertSame($this->fazenda, (int) $evento->fazenda_id);
        $this->assertSame('completar-evento:evento', $evento->chave_idempotencia);
        $this->assertSame('pendente', $evento->status_consequencia);
    }

    public function test_reenvio_com_a_mesma_chave_nao_tem_efeito(): void
    {
        $animal = $this->animal(['sexo' => 'a_sexar', 'categoria' => 'adulto']);
        $alteracoes = [['animal_id' => $animal->id, 'sexo' => 'macho', 'raca' => 'Nelore']];

        $primeira = $this->cadastro()->completar($this->jose, $this->fazenda, $alteracoes, 'completar-reenvio');
        $segunda = $this->cadastro()->completar($this->jose, $this->fazenda, $alteracoes, 'completar-reenvio');

        $this->assertFalse($primeira['reenvio_detectado']);
        $this->assertTrue($segunda['reenvio_detectado']);
        $this->assertSame(['macho', 'adulto', 'Nelore'], $this->estado($animal));
        $this->assertSame(1, AnimalCadastroHistorico::count());
        $this->assertSame(1, EventoDominio::where('tipo', 'cadastro_do_animal_completado')->count());
    }

    public function test_animal_de_outra_fazenda_recebe_nao_encontrado_e_nada_muda(): void
    {
        $meu = $this->animal(['sexo' => 'a_sexar', 'categoria' => 'jovem']);
        $alheio = $this->animal(['sexo' => 'a_sexar', 'categoria' => 'jovem'], $this->outraFazenda);

        $this->recusado(fn () => $this->cadastro()->completar($this->jose, $this->fazenda, [
            ['animal_id' => $meu->id, 'sexo' => 'macho'],
            ['animal_id' => $alheio->id, 'sexo' => 'macho'],
        ], 'completar-alheio'), 'não encontrado');

        $this->assertSame('a_sexar', $meu->fresh()->sexo);
        $this->assertSame('a_sexar', $alheio->fresh()->sexo);
        $this->nada();
    }

    public function test_animal_inexistente_tem_a_mesma_resposta_do_de_outra_fazenda(): void
    {
        $alheio = $this->animal(['sexo' => 'a_sexar'], $this->outraFazenda);
        $mensagens = [];
        foreach ([$alheio->id, $alheio->id + 9999] as $i => $id) {
            try {
                $this->cadastro()->completar($this->jose, $this->fazenda, [['animal_id' => $id, 'sexo' => 'macho']], "completar-igual-{$i}");
            } catch (DomainException $e) {
                $mensagens[] = $e->getMessage();
            }
        }

        $this->assertCount(2, $mensagens);
        $this->assertSame(str_replace((string) $alheio->id, 'X', $mensagens[0]), str_replace((string) ($alheio->id + 9999), 'X', $mensagens[1]));
    }

    public function test_usuario_sem_relacao_com_a_fazenda_e_recusado(): void
    {
        $alheio = $this->animal(['sexo' => 'a_sexar'], $this->outraFazenda);

        $this->recusado(fn () => $this->cadastro()->completar($this->jose, $this->outraFazenda, [
            ['animal_id' => $alheio->id, 'sexo' => 'macho'],
        ], 'completar-sem-relacao'), 'Fazenda não encontrada.');

        $this->assertSame('a_sexar', $alheio->fresh()->sexo);
        $this->nada();
    }

    public function test_animal_que_nao_esta_ativo_nao_e_completado(): void
    {
        $vendido = $this->animal(['sexo' => 'a_sexar', 'status' => 'vendido']);

        $this->expectException(DomainException::class);
        try {
            $this->cadastro()->completar($this->jose, $this->fazenda, [['animal_id' => $vendido->id, 'sexo' => 'macho']], 'completar-vendido');
        } finally {
            $this->assertSame('a_sexar', $vendido->fresh()->sexo);
        }
    }

    public function test_lista_vazia_e_recusada(): void
    {
        $this->expectException(DomainException::class);
        $this->cadastro()->completar($this->jose, $this->fazenda, [], 'completar-vazio');
    }

    // ---- HTTP ----

    private function auth(): self
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    public function test_http_completar_e_reenvio(): void
    {
        $a = $this->animal(['sexo' => 'a_sexar', 'categoria' => null]);
        $b = $this->animal(['sexo' => 'a_sexar', 'categoria' => null]);
        $corpo = [
            'fazenda_id' => $this->fazenda,
            'chave_idempotencia' => 'completar-http-1',
            'alteracoes' => [
                ['animal_id' => $a->id, 'sexo' => 'macho'],
                ['animal_id' => $b->id, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Angus'],
            ],
        ];

        $this->auth()->postJson('/api/animais/completar', $corpo)->assertOk()->assertJsonPath('reenvio_detectado', false);
        $this->auth()->postJson('/api/animais/completar', $corpo)->assertOk()->assertJsonPath('reenvio_detectado', true);

        $this->assertSame(['macho', null, null], $this->estado($a));
        $this->assertSame(['femea', 'adulto', 'Angus'], $this->estado($b));
        $this->assertSame(1, AnimalCadastroHistorico::count());

        $lista = $this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}")->assertOk();
        $this->assertEquals(['a_sexar' => 0, 'sem_categoria' => 1, 'valor_de_desmama' => 0, 'sugestoes' => [], 'sugestoes_de_idade' => []], $lista->json('pendencias'));
    }

    public function test_http_mudar_valor_informado_retorna_422_e_nada_muda(): void
    {
        $a = $this->animal(['sexo' => 'a_sexar']);
        $b = $this->animal(['sexo' => 'macho']);

        $this->auth()->postJson('/api/animais/completar', [
            'fazenda_id' => $this->fazenda,
            'chave_idempotencia' => 'completar-http-2',
            'alteracoes' => [
                ['animal_id' => $a->id, 'sexo' => 'femea'],
                ['animal_id' => $b->id, 'sexo' => 'femea'],
            ],
        ])->assertStatus(422);

        $this->assertSame('a_sexar', $a->fresh()->sexo);
        $this->assertSame('macho', $b->fresh()->sexo);
        $this->nada();
    }

    public function test_http_animal_de_outra_fazenda_retorna_422_nao_encontrado(): void
    {
        $alheio = $this->animal(['sexo' => 'a_sexar'], $this->outraFazenda);

        $r = $this->auth()->postJson('/api/animais/completar', [
            'fazenda_id' => $this->fazenda,
            'chave_idempotencia' => 'completar-http-3',
            'alteracoes' => [['animal_id' => $alheio->id, 'sexo' => 'macho']],
        ])->assertStatus(422);

        $this->assertStringContainsString('não encontrado', json_encode($r->json(), JSON_UNESCAPED_UNICODE));
        $this->assertSame('a_sexar', $alheio->fresh()->sexo);
    }

    public function test_http_sem_token_retorna_401(): void
    {
        $this->postJson('/api/animais/completar', ['fazenda_id' => $this->fazenda])->assertStatus(401);
    }
}
