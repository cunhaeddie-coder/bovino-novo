<?php

namespace Tests\Feature\VerticalPesagem;

use App\Models\Animal;
use App\Models\Pesagem;
use App\Support\Rebanho\UltimoPeso;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalPesagem\Concerns\PreparaPesagem;
use Tests\TestCase;

/**
 * Etapa 4, pacote 4 (LP9, LP10, LP11): as três leituras da pesagem, o ganho por dia na leitura e a chave `pesos` da ficha.
 * Escrito antes do código (E4-A4.01), tem de falhar no código de hoje.
 *
 * Contrato escolhido (a E4-A4.04 segue):
 *  - `GET /api/pesagens?fazenda_id=` -> `{sessoes: [...]}`, mais novas primeiro (dia, depois id). Cada sessão:
 *    `{id, data, modo, lote: {id, nome}|null, compra: {id, fornecedor}|null, animais (quantos), media_dos_pesos,
 *    media_dos_ganhos (nulo sem ganho), media_dos_ganhos_media (algum ganho dela saiu de peso pela média, INV-021),
 *    registrado_por (o nome), desfeita: {em, por}|null}`.
 *  - `GET /api/pesagens/{sessao}?fazenda_id=` -> `{sessao: {o mesmo da lista}, animais: [{animal_id, peso, media, anterior: {peso, dia}|null,
 *    ganho, ganho_media}]}`.
 *  - `GET /api/pesagens/animais?fazenda_id=` -> `{animais: [{id, identificacao, nome, sexo, categoria, raca, lote: {id, nome}|null,
 *    ultimo_peso: {peso, dia, media}|null}]}`, só os ativos.
 *  - `UltimoPeso::de(array $animalIds): array`, `[animal_id => ['peso' => float, 'dia' => 'AAAA-MM-DD', 'media' => bool]]`, numa
 *    consulta só (sem N+1), sem a pesagem de sessão desfeita.
 *  - A ficha (`GET /api/animais/{id}`) ganha a chave `pesos` ao lado de `animal` e `historico`: `[{dia, peso, media, na_chegada, ganho,
 *    ganho_media, sessao_pesagem_id, desfeita: {em, por}|null, fazenda: nulo ou o nome da fazenda de origem}]`, mais nova primeiro.
 *    A pesagem não entra no `historico`.
 * Pesos diferentes entre si (R3).
 */
class LeiturasDaPesagemTest extends TestCase
{
    use PreparaPesagem;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    private function sessaoDe(string $chave): int
    {
        return (int) DB::table('sessoes_pesagem')->where('chave_idempotencia', $chave)->value('id');
    }

    private function lista(?int $fazenda = null)
    {
        return $this->auth()->getJson('/api/pesagens?fazenda_id='.($fazenda ?? $this->fazenda));
    }

    /** O animal de uma linha de sessão aberta. */
    private function linhaDoAnimal(int $sessao, int $animal): array
    {
        $resposta = $this->auth()->getJson("/api/pesagens/{$sessao}?fazenda_id={$this->fazenda}")->assertStatus(200);

        return collect($resposta->json('animais'))->firstWhere('animal_id', $animal);
    }

    /**
     * Um animal C com seis pesagens, e o E com duas:
     *  C: d-30 280 | d-20 292 | d-10 330 (média, lote só dele) | d-5 340 | d-2 341,5 (sessão desfeita) | d-1 344
     *  E: d-8 400 | d-4 398,4
     *
     * @return array{c: int, e: int}
     */
    private function cenarioDoGanho(): array
    {
        [$c, $e] = $this->bovinos(2);
        $this->pesar([$c => 280], $this->diaAtras(30), null, 'g-30')->assertStatus(201);
        $this->pesar([$c => 292], $this->diaAtras(20), null, 'g-20')->assertStatus(201);
        $lote = $this->lote('So do C', [$c]);
        $this->pesarPelaMedia($lote, 330, 1, $this->diaAtras(10), 'g-10')->assertStatus(201);
        $this->pesar([$c => 340], $this->diaAtras(5), null, 'g-5')->assertStatus(201);
        $this->pesar([$c => 341.5], $this->diaAtras(2), null, 'g-2')->assertStatus(201);
        $this->desfazerSessao($this->sessaoDe('g-2'), 'desfaz-g-2')->assertStatus(201);
        $this->pesar([$c => 344, $e => 398.4], $this->diaAtras(1), null, 'g-1')->assertStatus(201);
        $this->pesar([$e => 400], $this->diaAtras(8), null, 'e-8')->assertStatus(201);
        $this->pesar([$e => 398.4], $this->diaAtras(4), null, 'e-4')->assertStatus(201);

        return ['c' => $c, 'e' => $e];
    }

    // ---- a lista (LP10) ---------------------------------------------------------------------------

    public function test_a_lista_traz_as_sessoes_mais_novas_primeiro_com_as_medias(): void
    {
        [$a, $b] = $this->bovinos(2);
        $lote = $this->lote('Garrotes do Açude', [$a, $b]);
        $this->pesar([$a => 300, $b => 350], $this->diaAtras(20), null, 'l-20')->assertStatus(201);
        $this->pesar([$a => 330.5, $b => 392.5], $this->diaAtras(10), $lote, 'l-10')->assertStatus(201);

        $resposta = $this->lista()->assertStatus(200);

        $this->assertCount(2, $resposta->json('sessoes'));
        $nova = $resposta->json('sessoes.0');
        $this->assertSame($this->sessaoDe('l-10'), $nova['id']);
        $this->assertSame($this->diaAtras(10), $nova['data']);
        $this->assertSame('curral', $nova['modo']);
        $this->assertSame(['id' => $lote, 'nome' => 'Garrotes do Açude'], $nova['lote']);
        $this->assertNull($nova['compra']);
        $this->assertSame(2, $nova['animais']);
        $this->assertEquals(361.5, $nova['media_dos_pesos']);
        $this->assertEquals(3.65, $nova['media_dos_ganhos'], '(3,05 + 4,25) / 2');
        $this->assertFalse($nova['media_dos_ganhos_media'], 'os dois ganhos saem de pesos exatos');
        $this->assertSame('Bruno Costa', $nova['registrado_por']);
        $this->assertNull($nova['desfeita']);

        $velha = $resposta->json('sessoes.1');
        $this->assertSame($this->sessaoDe('l-20'), $velha['id']);
        $this->assertNull($velha['lote'], 'Animais sem lote');
        $this->assertEquals(325, $velha['media_dos_pesos']);
        $this->assertNull($velha['media_dos_ganhos'], 'sem anterior, sem ganho');
    }

    public function test_a_lista_em_paginas_de_20_da_o_mesmo_que_a_lista_inteira(): void
    {
        [$a, $b] = $this->bovinos(2);
        for ($i = 1; $i <= 23; $i++) {
            $this->pesar([$i % 2 ? $a : $b => 300 + $i * 1.5], $this->diaAtras(40 - $i), null, "p-{$i}")->assertStatus(201);
        }
        $inteira = $this->lista()->assertStatus(200);
        $this->assertCount(23, $inteira->json('sessoes'));
        $this->assertArrayNotHasKey('ha_mais', $inteira->json(), 'sem `pagina`, a resposta de sempre');

        $url = "/api/pesagens?fazenda_id={$this->fazenda}&pagina=";
        $um = $this->auth()->getJson($url.'1')->assertStatus(200)->assertJsonPath('pagina', 1)->assertJsonPath('ha_mais', true);
        $dois = $this->auth()->getJson($url.'2')->assertStatus(200)->assertJsonPath('pagina', 2)->assertJsonPath('ha_mais', false);
        $this->assertCount(20, $um->json('sessoes'));
        // Os ganhos da 1ª página dependem de pesagens que estão na 2ª: têm de sair iguais.
        $this->assertSame($inteira->json('sessoes'), array_merge($um->json('sessoes'), $dois->json('sessoes')));
        $this->assertNotNull($um->json('sessoes.19.media_dos_ganhos'));

        $this->auth()->getJson($url.'3')->assertStatus(200)->assertJsonPath('sessoes', [])->assertJsonPath('ha_mais', false);
        $this->auth()->getJson($url.'0')->assertStatus(422);
    }

    public function test_a_media_dos_ganhos_so_conta_quem_tem_anterior(): void
    {
        [$a, $b, $c] = $this->bovinos(3);
        $this->pesar([$a => 300], $this->diaAtras(20), null, 'm-20')->assertStatus(201);
        $this->pesar([$a => 330.5, $b => 392.5, $c => 280], $this->diaAtras(10), null, 'm-10')->assertStatus(201);

        $sessao = $this->lista()->json('sessoes.0');

        $this->assertSame(3, $sessao['animais']);
        $this->assertEquals(334.33, round($sessao['media_dos_pesos'], 2));
        $this->assertEquals(3.05, $sessao['media_dos_ganhos'], 'só o A tem anterior');
    }

    public function test_a_media_dos_ganhos_leva_a_marca_quando_um_ganho_sai_de_peso_pela_media(): void
    {
        [$a, $b, $c] = $this->bovinos(3);
        $this->pesar([$c => 280], $this->diaAtras(25), null, 'mm-25')->assertStatus(201);
        $lote = $this->lote('Garrotes da Várzea', [$a, $b]);
        $this->pesarPelaMedia($lote, 701.5, 2, $this->diaAtras(20), 'mm-20')->assertStatus(201);
        $this->pesar([$a => 370, $b => 380.5], $this->diaAtras(10), $lote, 'mm-10')->assertStatus(201);
        $this->pesar([$c => 301.6], $this->diaAtras(13), null, 'mm-13')->assertStatus(201);
        $this->pesar([$a => 391.2, $c => 318.4], $this->diaAtras(4), null, 'mm-4')->assertStatus(201);

        $porChave = collect($this->lista()->assertStatus(200)->json('sessoes'))->keyBy('id');

        $curralDepoisDaMedia = $porChave[$this->sessaoDe('mm-10')];
        $this->assertEquals(2.46, $curralDepoisDaMedia['media_dos_ganhos'], '(1,93 + 2,98) / 2: o ganho de cada um, arredondado, (370 - 350,75) / 10 e (380,5 - 350,75) / 10');
        $this->assertTrue($curralDepoisDaMedia['media_dos_ganhos_media'], 'o anterior dos dois é o peso pela média: o curral não tira a marca');

        $this->assertNull($porChave[$this->sessaoDe('mm-20')]['media_dos_ganhos'], 'a média sem anterior não tem ganho');
        $this->assertFalse($porChave[$this->sessaoDe('mm-20')]['media_dos_ganhos_media'], 'sem ganho, sem marca');
        $this->assertFalse($porChave[$this->sessaoDe('mm-13')]['media_dos_ganhos_media'], '280 -> 301,6, exatos');

        $depois = $porChave[$this->sessaoDe('mm-4')];
        $this->assertEquals(2.7, $depois['media_dos_ganhos'], '(3,53 + 1,87) / 2: (391,2 - 370) / 6 e (318,4 - 301,6) / 9');
        $this->assertFalse($depois['media_dos_ganhos_media'], 'os anteriores dos dois já são exatos');
    }

    public function test_a_sessao_desfeita_fica_na_lista_marcada(): void
    {
        [$a] = $this->bovinos(1);
        $this->pesar([$a => 301.5], $this->diaAtras(3), null, 'd-3')->assertStatus(201);
        $this->pesar([$a => 309.0], $this->diaAtras(1), null, 'd-1')->assertStatus(201);
        $this->desfazerSessao($this->sessaoDe('d-3'))->assertStatus(201);

        $resposta = $this->lista();

        $this->assertCount(2, $resposta->json('sessoes'));
        $this->assertNull($resposta->json('sessoes.0.desfeita'));
        $this->assertSame(['em' => $this->hojeDaFazenda(), 'por' => 'Bruno Costa'], $resposta->json('sessoes.1.desfeita'));
    }

    public function test_a_lista_so_traz_as_da_fazenda_e_pede_a_fazenda_e_o_acesso(): void
    {
        [$a] = $this->bovinos(1);
        $this->pesar([$a => 301.5])->assertStatus(201);
        $outra = $this->outraFazendaDoTitular();

        $this->assertCount(0, $this->lista($outra)->assertStatus(200)->json('sessoes'));
        $this->auth()->getJson('/api/pesagens')->assertStatus(422);
        $this->app['auth']->forgetGuards(); // o guard guarda o usuário da chamada anterior
        $this->withHeader('Authorization', 'Bearer invalido')->getJson("/api/pesagens?fazenda_id={$this->fazenda}")->assertStatus(401);
    }

    // ---- a sessão aberta e o ganho por dia (LP9) -----------------------------------------------------

    public function test_a_sessao_aberta_traz_por_animal_o_peso_o_anterior_e_o_ganho(): void
    {
        ['c' => $c, 'e' => $e] = $this->cenarioDoGanho();

        $resposta = $this->auth()->getJson("/api/pesagens/{$this->sessaoDe('g-10')}?fazenda_id={$this->fazenda}")->assertStatus(200);

        $resposta->assertJsonPath('sessao.modo', 'media');
        $resposta->assertJsonPath('sessao.lote.nome', 'So do C');
        $linha = $resposta->json('animais.0');
        $this->assertSame($c, $linha['animal_id']);
        $this->assertEquals(330, $linha['peso']);
        $this->assertTrue($linha['media']);
        $this->assertEquals(292, $linha['anterior']['peso']);
        $this->assertSame($this->diaAtras(20), $linha['anterior']['dia']);
        $this->assertFalse($linha['anterior']['media'], 'o anterior é do curral');
        $this->assertEquals(3.8, $linha['ganho'], '(330 - 292) / 10');
        $this->assertTrue($linha['ganho_media'], 'uma das duas é média (INV-021)');

        $depoisDaMedia = $this->linhaDoAnimal($this->sessaoDe('g-5'), $c);
        $this->assertEquals(330, $depoisDaMedia['anterior']['peso']);
        $this->assertTrue($depoisDaMedia['anterior']['media'], 'o anterior é o peso pela média: leva a marca (INV-021)');
        $this->assertEquals(2, $depoisDaMedia['ganho'], '(340 - 330) / 5');
        $this->assertTrue($depoisDaMedia['ganho_media']);

        $primeira = $this->linhaDoAnimal($this->sessaoDe('g-30'), $c);
        $this->assertNull($primeira['anterior']);
        $this->assertNull($primeira['ganho']);
        $this->assertFalse($primeira['ganho_media']);

        $depoisDaMedia = $this->linhaDoAnimal($this->sessaoDe('g-5'), $c);
        $this->assertEquals(2.0, $depoisDaMedia['ganho'], '(340 - 330) / 5');
        $this->assertTrue($depoisDaMedia['ganho_media']);

        $perdeu = $this->linhaDoAnimal($this->sessaoDe('e-4'), $e);
        $this->assertEquals(-0.4, $perdeu['ganho'], '(398,4 - 400) / 4');
        $this->assertFalse($perdeu['ganho_media']);
    }

    public function test_o_anterior_pula_a_sessao_desfeita(): void
    {
        ['c' => $c] = $this->cenarioDoGanho();

        $linha = $this->linhaDoAnimal($this->sessaoDe('g-1'), $c);

        $this->assertEquals(340, $linha['anterior']['peso'], 'o 341,5 de d-2 foi desfeito');
        $this->assertSame($this->diaAtras(5), $linha['anterior']['dia']);
        $this->assertEquals(1.0, $linha['ganho'], '(344 - 340) / 4');
        $this->assertFalse($linha['ganho_media']);
    }

    public function test_a_pesagem_do_mesmo_dia_nao_conta_como_anterior(): void
    {
        [$d] = $this->bovinos(1);
        $this->pesar([$d => 300], $this->diaAtras(15), null, 'mesmo-1')->assertStatus(201);
        $this->pesar([$d => 305.5], $this->diaAtras(15), null, 'mesmo-2')->assertStatus(201);

        $linha = $this->linhaDoAnimal($this->sessaoDe('mesmo-2'), $d);

        $this->assertNull($linha['anterior']);
        $this->assertNull($linha['ganho']);
    }

    public function test_a_sessao_de_outra_fazenda_e_a_que_nao_existe_dao_a_mesma_resposta(): void
    {
        [$a] = $this->bovinos(1);
        $this->pesar([$a => 301.5])->assertStatus(201);
        $sessao = $this->sessaoDe('curral-1');
        $outra = $this->outraFazendaDoTitular();

        $deFora = $this->auth()->getJson("/api/pesagens/{$sessao}?fazenda_id={$outra}");
        $inexistente = $this->auth()->getJson("/api/pesagens/987654?fazenda_id={$this->fazenda}");

        $deFora->assertStatus(422);
        $this->assertSame($inexistente->json('mensagem'), $deFora->json('mensagem'));
    }

    // ---- os animais ativos e o último peso (LP10) -------------------------------------------------------

    public function test_os_animais_ativos_com_o_ultimo_peso_e_o_lote(): void
    {
        ['c' => $c, 'e' => $e] = $this->cenarioDoGanho();
        $semPeso = $this->bovino(['nome' => 'Mimoso', 'identificacao' => 'BR-4471', 'raca' => 'Gir']);
        $vendido = $this->bovino(['status' => 'vendido', 'data_saida' => $this->diaAtras(1)]);
        $outraFazenda = Animal::create(['fazenda_id' => $this->outraFazendaDoTitular(), 'custo_aquisicao' => 1777, 'status' => 'ativo', 'sexo' => 'femea', 'categoria' => 'adulto']);

        $resposta = $this->auth()->getJson("/api/pesagens/animais?fazenda_id={$this->fazenda}")->assertStatus(200);

        $animais = collect($resposta->json('animais'))->keyBy('id');
        $this->assertEqualsCanonicalizing([$c, $e, $semPeso->id], $animais->keys()->all(), 'só os ativos da fazenda');
        $this->assertFalse($animais->has($vendido->id));
        $this->assertFalse($animais->has($outraFazenda->id));

        $linhaC = $animais[$c];
        $this->assertEquals(344, $linhaC['ultimo_peso']['peso'], 'a pesagem desfeita (341,5) não conta');
        $this->assertSame($this->diaAtras(1), $linhaC['ultimo_peso']['dia']);
        $this->assertFalse($linhaC['ultimo_peso']['media']);
        $this->assertSame(['id' => (int) DB::table('lotes')->value('id'), 'nome' => 'So do C'], $linhaC['lote']);
        $this->assertSame('macho', $linhaC['sexo']);
        $this->assertSame('jovem', $linhaC['categoria']);
        $this->assertSame('Nelore', $linhaC['raca']);
        $this->assertEquals(398.4, $animais[$e]['ultimo_peso']['peso']);

        $this->assertNull($animais[$semPeso->id]['ultimo_peso']);
        $this->assertSame('Mimoso', $animais[$semPeso->id]['nome']);
        $this->assertSame('BR-4471', $animais[$semPeso->id]['identificacao']);
        $this->assertSame('Gir', $animais[$semPeso->id]['raca']);
        $this->assertNull($animais[$semPeso->id]['lote']);
    }

    public function test_o_ultimo_peso_e_o_da_media_quando_a_media_e_a_ultima(): void
    {
        [$a, $b] = $this->bovinos(2);
        $this->pesar([$a => 300, $b => 351], $this->diaAtras(9), null, 'u-9')->assertStatus(201);
        $lote = $this->lote('Garrotes', [$a, $b]);
        $this->pesarPelaMedia($lote, 701.5, 2, $this->diaAtras(3), 'u-3')->assertStatus(201);

        $ultimos = UltimoPeso::de([$a, $b]);

        $this->assertEquals(350.75, $ultimos[$a]['peso']);
        $this->assertTrue($ultimos[$a]['media']);
        $this->assertSame($this->diaAtras(3), $ultimos[$a]['dia']);
        $this->assertEquals(350.75, $ultimos[$b]['peso']);
    }

    public function test_o_ultimo_peso_e_uma_consulta_so_para_muitos_animais(): void
    {
        $animais = $this->bovinos(10);
        $this->pesar(array_combine($animais, array_map(fn ($i) => 300 + $i * 7.25, array_keys($animais))), $this->diaAtras(5), null, 'q-5')->assertStatus(201);
        $this->desfazerSessao($this->sessaoDe('q-5'))->assertStatus(201);
        $this->pesar(array_combine($animais, array_map(fn ($i) => 310 + $i * 3.5, array_keys($animais))), $this->diaAtras(2), null, 'q-2')->assertStatus(201);

        DB::enableQueryLog();
        UltimoPeso::de(array_slice($animais, 0, 2));
        $poucos = count(DB::getQueryLog());
        DB::flushQueryLog();
        $todos = UltimoPeso::de($animais);
        $muitos = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($poucos, $muitos, 'o número de consultas não cresce com os animais (sem N+1)');
        $this->assertLessThanOrEqual(2, $muitos);
        $this->assertCount(10, $todos);
        $this->assertEquals(310 + 3 * 3.5, $todos[$animais[3]]['peso'], 'o do dia -2: o de dia -5 foi desfeito');
        $this->assertSame([], UltimoPeso::de([]));
    }

    // ---- a ficha (LP11) ----------------------------------------------------------------------------------

    public function test_a_ficha_traz_os_pesos_do_mais_novo_ao_mais_antigo_com_o_ganho(): void
    {
        ['c' => $c] = $this->cenarioDoGanho();

        $ficha = $this->auth()->getJson("/api/animais/{$c}?fazenda_id={$this->fazenda}")->assertStatus(200);

        $pesos = $ficha->json('pesos');
        $this->assertSame([$this->diaAtras(1), $this->diaAtras(2), $this->diaAtras(5), $this->diaAtras(10), $this->diaAtras(20), $this->diaAtras(30)], array_column($pesos, 'dia'));
        $this->assertEquals([344, 341.5, 340, 330, 292, 280], array_column($pesos, 'peso'));
        $this->assertSame([false, false, false, true, false, false], array_column($pesos, 'media'));
        $this->assertSame([false, false, false, false, false, false], array_column($pesos, 'na_chegada'));
        $this->assertEquals([1.0, 2.0, 3.8, 1.2, null], array_column(array_filter($pesos, fn ($p) => $p['desfeita'] === null), 'ganho'), 'a linha desfeita não entra na conta das outras');
        $this->assertSame([false, true, true, false, false], array_values(array_column(array_filter($pesos, fn ($p) => $p['desfeita'] === null), 'ganho_media')), 'sem a linha desfeita');
        $this->assertSame($this->sessaoDe('g-1'), $pesos[0]['sessao_pesagem_id']);
        $this->assertNull($pesos[0]['desfeita']);
        $this->assertSame(['em' => $this->hojeDaFazenda(), 'por' => 'Bruno Costa'], $pesos[1]['desfeita'], 'a desfeita fica na ficha, marcada');
        $this->assertSame($this->sessaoDe('g-2'), $pesos[1]['sessao_pesagem_id']);
        $this->assertNull($pesos[0]['fazenda']);
        $this->assertSame([], array_values(array_filter($ficha->json('historico'), fn ($i) => str_contains((string) ($i['tipo'] ?? ''), 'pesagem'))), 'a pesagem não entra no Histórico');
    }

    public function test_a_pesagem_antiga_sem_sessao_aparece_na_ficha_e_nao_na_lista(): void
    {
        [$f] = $this->bovinos(1);
        Pesagem::create(['fazenda_id' => $this->fazenda, 'animal_id' => $f, 'peso' => 271.25, 'data_pesagem' => $this->diaAtras(12).' 08:00:00', 'chave_idempotencia' => 'antiga-1']);

        $pesos = $this->auth()->getJson("/api/animais/{$f}?fazenda_id={$this->fazenda}")->json('pesos');

        $this->assertCount(1, $pesos);
        $this->assertSame($this->diaAtras(12), $pesos[0]['dia']);
        $this->assertEquals(271.25, $pesos[0]['peso']);
        $this->assertNull($pesos[0]['sessao_pesagem_id']);
        $this->assertFalse($pesos[0]['media']);
        $this->assertFalse($pesos[0]['na_chegada']);
        $this->assertNull($pesos[0]['desfeita']);
        $this->assertCount(0, $this->lista()->json('sessoes'), 'sem sessão, fora da lista');
    }

    public function test_o_peso_da_chegada_aparece_na_ficha_marcado_na_chegada(): void
    {
        $resposta = $this->comprarGarrotes($this->diaAtras(10), 'compra-peso', [
            ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'preco_por_cabeca' => '2711.00', 'peso_chegada' => 410, 'peso_chegada_por' => 'cabeca'],
        ]);
        $animal = $resposta['animais'][0];
        $this->pesar([$animal => 444.5], $this->diaAtras(3), null, 'depois-da-chegada')->assertStatus(201);

        $pesos = $this->auth()->getJson("/api/animais/{$animal}?fazenda_id={$this->fazenda}")->json('pesos');

        $this->assertCount(2, $pesos);
        $this->assertFalse($pesos[0]['na_chegada']);
        $this->assertEquals(4.93, $pesos[0]['ganho'], '(444,5 - 410) / 7');
        $this->assertTrue($pesos[1]['na_chegada']);
        $this->assertFalse($pesos[1]['media'], 'um animal só: sem a marca');
        $this->assertEquals(410, $pesos[1]['peso']);
        $this->assertSame($this->diaAtras(10), $pesos[1]['dia']);
    }

    public function test_a_ficha_do_destino_segue_os_pesos_da_origem_marcados_com_a_fazenda(): void
    {
        $destino = $this->outraFazendaDoTitular();
        $compra = $this->comprarGarrotes($this->diaAtras(10), 'compra-transferida', [
            ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'preco_por_cabeca' => '2888.00'],
        ]);
        $x = $compra['animais'][0];
        $this->pesar([$x => 350], $this->diaAtras(8), null, 'o-8')->assertStatus(201);
        $this->pesar([$x => 366.5], $this->diaAtras(6), null, 'o-6')->assertStatus(201);
        $this->auth()->postJson('/api/transferencias', [
            'fazenda_id' => $this->fazenda, 'fazenda_destino_id' => $destino, 'animal_ids' => [$x], 'data' => $this->diaAtras(4), 'chave_idempotencia' => 'transf-x',
        ])->assertStatus(201);
        $noDestino = (int) DB::table('transferencia_animal')->where('animal_origem_id', $x)->value('animal_destino_id');
        $this->pesar([$noDestino => 381.25], $this->diaAtras(2), null, 'd-2', [], $destino)->assertStatus(201);

        $pesos = $this->auth()->getJson("/api/animais/{$noDestino}?fazenda_id={$destino}")->assertStatus(200)->json('pesos');

        $this->assertCount(3, $pesos);
        $this->assertEquals([381.25, 366.5, 350], array_column($pesos, 'peso'));
        $this->assertSame([null, 'Fazenda Boa Vista', 'Fazenda Boa Vista'], array_column($pesos, 'fazenda'));
    }

    public function test_duas_pesagens_no_mesmo_dia_a_ultima_e_a_de_maior_id(): void
    {
        [$a] = $this->bovinos(1);
        $dia = $this->diaAtras(6);
        $this->pesar([$a => 333.5], $dia, null, 'mesmo-dia-1')->assertStatus(201);
        $this->pesar([$a => 321.25], $dia, null, 'mesmo-dia-2')->assertStatus(201);

        $this->assertEquals(321.25, UltimoPeso::de([$a])[$a]['peso'], 'a registrada por último, e não a da hora');
    }
}
