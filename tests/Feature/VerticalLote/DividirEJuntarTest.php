<?php

namespace Tests\Feature\VerticalLote;

use App\Models\Animal;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Usuario;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\VerticalLote\Concerns\PreparaLote;
use Tests\TestCase;

/**
 * Etapa 4, pacote 4 (E4-A4.02; LP13 a LP18, DE17): dividir um lote, juntar dois e os desfazeres das duas operações.
 * Escritos antes do código: hoje falham porque as rotas `POST /api/lotes/{lote}/dividir`, `.../juntar` e
 * `POST /api/lotes/operacoes/{operacao}/desfazer` não existem.
 *
 * Contrato fixado aqui (a E4-A4.05 e a E4-A4.07 seguem):
 * - os três pedidos mandam `fazenda_id` e `chave_idempotencia`; o dividir manda `nome` e `animal_ids`; o juntar, `outro_lote_id`;
 * - respondem 201 com `reenvio_detectado: false`, e 200 com `true` no reenvio (o molde do `criar` e dos desfazeres);
 * - o corpo traz `operacao: {id, tipo: dividir|juntar, desfeita: {em, por}|null}`, `lote` (o lote da rota, no estado de agora)
 *   e `outro_lote` (o lote novo da divisão, ou o que foi juntado), os dois no formato do resumo do lote;
 * - o desfazer responde com a mesma forma, com `operacao.desfeita` preenchida;
 * - a leitura do lote traz, nas linhas do histórico das operações, `operacao: {id, tipo, outro_lote: {id, nome}, desfeita}` (LP15).
 *
 * Valores diferentes em tudo (R3): cada animal tem um custo próprio, e as somas dos lotes saem diferentes.
 */
class DividirEJuntarTest extends TestCase
{
    use PreparaLote;
    use RefreshDatabase;

    private int $fazenda;

    private int $dono;

    private string $token;

    private string $nomeDoDono;

    /** @var int[] os seis animais do lote "Garrotes", com os custos 1850, 3420, 2710, 990, 1275,50 e 2230,25 */
    private array $animais;

    private int $lote;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->fazenda, $this->dono, $this->token] = $this->fazendaComDono('Sítio Primavera', 'bruno@x.com', true);
        $this->nomeDoDono = Usuario::findOrFail($this->dono)->nome;
        $this->animais = array_map(fn (float $c) => $this->garrote($c)->id, [1850.00, 3420.00, 2710.00, 990.00, 1275.50, 2230.25]);
        $this->lote = $this->criarLote($this->animais, 'Garrotes', 'criar-garrotes');
    }

    // ---- apoio -----------------------------------------------------------------------------------

    private function garrote(float $custo, ?int $fazenda = null): Animal
    {
        return $this->animalSemLote($fazenda ?? $this->fazenda, $custo, ['sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore']);
    }

    /** @param  int[]  $ids */
    private function criarLote(array $ids, string $nome, string $chave): int
    {
        return (int) $this->como($this->token)->postJson('/api/lotes', [
            'fazenda_id' => $this->fazenda, 'nome' => $nome, 'animal_ids' => $ids, 'chave_idempotencia' => $chave,
        ])->assertCreated()->json('lote.id');
    }

    /** @param  int[]  $ids */
    private function dividir(int $lote, array $ids, string $nome, string $chave, ?int $fazenda = null)
    {
        return $this->como($this->token)->postJson("/api/lotes/{$lote}/dividir", [
            'fazenda_id' => $fazenda ?? $this->fazenda, 'nome' => $nome, 'animal_ids' => $ids, 'chave_idempotencia' => $chave,
        ]);
    }

    private function juntar(int $lote, int $outro, string $chave)
    {
        return $this->como($this->token)->postJson("/api/lotes/{$lote}/juntar", [
            'fazenda_id' => $this->fazenda, 'outro_lote_id' => $outro, 'chave_idempotencia' => $chave,
        ]);
    }

    private function desfazerOperacao(int $operacao, string $chave, ?int $fazenda = null)
    {
        return $this->como($this->token)->postJson("/api/lotes/operacoes/{$operacao}/desfazer", [
            'fazenda_id' => $fazenda ?? $this->fazenda, 'chave_idempotencia' => $chave,
        ]);
    }

    /** O lote como a tela o lê (resumo, animais e histórico). @return array<string, mixed> */
    private function ler(int $lote): array
    {
        return $this->como($this->token)->getJson("/api/lotes/{$lote}?fazenda_id={$this->fazenda}")->assertOk()->json('lote');
    }

    /** @return array<int, array<string, mixed>> as linhas do histórico do lote com o tipo dado */
    private function linhas(int $lote, string $tipo): array
    {
        return array_values(array_filter($this->ler($lote)['historico'], fn (array $h) => $h['tipo'] === $tipo));
    }

    /** @param  int[]  $ids @return array<int, int|null> o lote de cada animal */
    private function lotesDe(array $ids): array
    {
        return DB::table('animais')->whereIn('id', $ids)->orderBy('id')->pluck('lote_id', 'id')->map(fn ($l) => $l === null ? null : (int) $l)->all();
    }

    private function custoDe(array $ids): float
    {
        return round((float) DB::table('animais')->whereIn('id', $ids)->sum('custo_aquisicao'), 2);
    }

    /** O que uma recusa não pode mudar: lotes, operações, histórico e o lote de cada animal. @return array<string, mixed> */
    private function fotografia(): array
    {
        return [
            'lotes' => DB::table('lotes')->orderBy('id')->get(['id', 'desfeito_em'])->map(fn ($l) => (array) $l)->all(),
            'operacoes' => Schema::hasTable('lote_operacoes') ? DB::table('lote_operacoes')->count() : 0,
            'historico' => DB::table('lote_historico')->count(),
            'desfazeres' => DB::table('desfazeres')->where('tipo', 'lote_operacao')->count(),
            'animais' => DB::table('animais')->orderBy('id')->pluck('lote_id', 'id')->all(),
        ];
    }

    private function dia(string $instante): string
    {
        return Carbon::parse($instante, 'UTC')->setTimezone('America/Cuiaba')->format('d/m/Y');
    }

    // ---- dividir ---------------------------------------------------------------------------------

    public function test_dividir_leva_os_escolhidos_para_um_lote_novo_sem_mexer_no_custo_de_ninguem(): void
    {
        $leva = [$this->animais[0], $this->animais[2], $this->animais[4]]; // 1850 + 2710 + 1275,50 = 5835,50
        $fica = [$this->animais[1], $this->animais[3], $this->animais[5]]; // 3420 + 990 + 2230,25 = 6640,25
        $custosAntes = DB::table('animais')->orderBy('id')->pluck('custo_aquisicao', 'id')->all();

        $r = $this->dividir($this->lote, $leva, 'Garrotes pesados', 'dividir-1')->assertCreated();

        $r->assertJsonPath('reenvio_detectado', false);
        $r->assertJsonPath('operacao.tipo', 'dividir');
        $r->assertJsonPath('operacao.desfeita', null);
        $r->assertJsonPath('lote.id', $this->lote);
        $r->assertJsonPath('lote.qtd_animais', 3);
        $r->assertJsonPath('lote.custo_total', '6640.25');
        $r->assertJsonPath('outro_lote.nome', 'Garrotes pesados');
        $r->assertJsonPath('outro_lote.qtd_animais', 3);
        $r->assertJsonPath('outro_lote.custo_total', '5835.50');
        $r->assertJsonPath('outro_lote.desfeito_em', null);
        $novo = (int) $r->json('outro_lote.id');
        $this->assertNotSame($this->lote, $novo);

        $esperado = array_fill_keys($leva, $novo) + array_fill_keys($fica, $this->lote);
        ksort($esperado);
        $this->assertSame($esperado, $this->lotesDe(array_merge($leva, $fica)));
        $this->assertEquals($custosAntes, DB::table('animais')->orderBy('id')->pluck('custo_aquisicao', 'id')->all(), 'dividir nunca muda o custo de ninguém');
        $this->assertSame(1, DB::table('lote_operacoes')->count());
        $this->assertSame('dividir', DB::table('lote_operacoes')->value('tipo'));
        $this->assertSame(2, DB::table('lotes')->count());
        $this->assertSame($this->fazenda, (int) DB::table('lotes')->where('id', $novo)->value('fazenda_id'));
    }

    public function test_dividir_vira_evento_e_nao_mexe_no_piquete(): void
    {
        $piquete = DB::table('piquetes')->insertGetId(['fazenda_id' => $this->fazenda, 'nome' => 'Açude', 'dias_descanso' => 30, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('animais')->whereIn('id', $this->animais)->update(['piquete_id' => $piquete]);

        $this->dividir($this->lote, [$this->animais[1], $this->animais[5]], 'Garrotes leves', 'dividir-2')->assertCreated();

        $this->assertSame([$piquete], DB::table('animais')->whereIn('id', $this->animais)->pluck('piquete_id')->unique()->map(fn ($p) => (int) $p)->values()->all());
        $evento = EventoDominio::where('tipo', 'lote_dividido')->sole();
        $this->assertSame($this->fazenda, (int) $evento->fazenda_id);
        $this->assertSame($this->dono, (int) $evento->usuario_id);
    }

    public function test_dividir_grava_o_historico_nos_dois_lotes_com_a_operacao(): void
    {
        $leva = [$this->animais[0], $this->animais[2], $this->animais[4]];
        $r = $this->dividir($this->lote, $leva, 'Garrotes pesados', 'dividir-3')->assertCreated();
        $novo = (int) $r->json('outro_lote.id');
        $operacao = (int) $r->json('operacao.id');

        $saiu = $this->linhas($this->lote, 'dividido');
        $this->assertCount(1, $saiu);
        $this->assertSame($leva, $saiu[0]['animal_ids']);
        $this->assertSame($this->nomeDoDono, $saiu[0]['usuario']);
        $this->assertSame(['id' => $operacao, 'tipo' => 'dividir', 'outro_lote' => ['id' => $novo, 'nome' => 'Garrotes pesados'], 'desfeita' => null], $saiu[0]['operacao']);

        $chegou = $this->linhas($novo, 'veio_da_divisao');
        $this->assertCount(1, $chegou);
        $this->assertSame($leva, $chegou[0]['animal_ids']);
        $this->assertSame(['id' => $operacao, 'tipo' => 'dividir', 'outro_lote' => ['id' => $this->lote, 'nome' => 'Garrotes'], 'desfeita' => null], $chegou[0]['operacao']);

        $this->assertSame('dividido', DB::table('lote_historico')->where('chave_idempotencia', "lote-operacao-{$operacao}:origem")->value('tipo'));
        $this->assertSame('veio_da_divisao', DB::table('lote_historico')->where('chave_idempotencia', "lote-operacao-{$operacao}:destino")->value('tipo'));
    }

    public function test_o_reenvio_do_dividir_devolve_a_mesma_operacao_sem_dividir_de_novo(): void
    {
        $primeiro = $this->dividir($this->lote, [$this->animais[3], $this->animais[4]], 'Garrotes magros', 'dividir-4')->assertCreated();

        $reenvio = $this->dividir($this->lote, [$this->animais[3], $this->animais[4]], 'Garrotes magros', 'dividir-4')->assertOk();

        $reenvio->assertJsonPath('reenvio_detectado', true);
        $reenvio->assertJsonPath('operacao.id', $primeiro->json('operacao.id'));
        $reenvio->assertJsonPath('outro_lote.id', $primeiro->json('outro_lote.id'));
        $this->assertSame(1, DB::table('lote_operacoes')->count());
        $this->assertSame(2, DB::table('lotes')->count());
        $this->assertSame(1, DB::table('lote_historico')->where('tipo', 'dividido')->count());
    }

    public function test_levar_todos_vale_e_o_lote_de_origem_fica_vivo_e_vazio(): void
    {
        $r = $this->dividir($this->lote, $this->animais, 'Todos eles', 'dividir-5')->assertCreated();

        $r->assertJsonPath('lote.qtd_animais', 0);
        $r->assertJsonPath('lote.desfeito_em', null);
        $r->assertJsonPath('outro_lote.qtd_animais', 6);
        $r->assertJsonPath('outro_lote.custo_total', '12475.75');
    }

    public function test_as_recusas_do_dividir_nao_deixam_efeito_nenhum(): void
    {
        $outroLote = $this->criarLote([$this->garrote(1410.75)->id], 'Garrotes leves', 'criar-leves');
        $doOutro = (int) DB::table('animais')->where('lote_id', $outroLote)->value('id');
        $vendido = $this->animais[3];
        app(VendaService::class)->registrar($this->dono, $this->fazenda, [$vendido], 3000.00, '2026-12-05 10:00:00', 'venda-1');
        $livre = $this->garrote(2890.40)->id;
        $dissolvido = $this->criarLote([$this->garrote(1999.10)->id], 'Lote dissolvido', 'criar-dissolvido');
        $this->como($this->token)->postJson("/api/lotes/{$dissolvido}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'dissolve-1'])->assertOk();
        $antes = $this->fotografia();

        $this->dividir($this->lote, [$doOutro], 'Roubado', 'recusa-1')->assertStatus(422)
            ->assertJsonPath('mensagem', 'Um ou mais animais não são ativos deste lote — nenhum efeito parcial aplicado.');
        $this->dividir($this->lote, [$livre], 'Sem lote', 'recusa-2')->assertStatus(422)
            ->assertJsonPath('mensagem', 'Um ou mais animais não são ativos deste lote — nenhum efeito parcial aplicado.');
        $this->dividir($this->lote, [$this->animais[0], $vendido], 'Com o vendido', 'recusa-3')->assertStatus(422)
            ->assertJsonPath('mensagem', 'Um ou mais animais não são ativos deste lote — nenhum efeito parcial aplicado.');
        $this->dividir($this->lote, [], 'Nenhum', 'recusa-4')->assertStatus(422);
        $this->dividir($this->lote, [$this->animais[0]], '   ', 'recusa-5')->assertStatus(422);
        $this->dividir($this->lote, [$this->animais[0]], str_repeat('a', 81), 'recusa-6')->assertStatus(422);
        $this->dividir($dissolvido, [$this->animais[0]], 'Do dissolvido', 'recusa-7')->assertStatus(422)->assertJsonPath('mensagem', 'Lote já desfeito.');
        $this->dividir($this->lote, [$this->animais[0]], 'Outra fazenda', 'recusa-8', Fazenda::create(['nome' => 'Fazenda Vizinha'])->id)->assertStatus(422);
        $this->como($this->token)->postJson("/api/lotes/{$this->lote}/dividir", ['fazenda_id' => $this->fazenda, 'nome' => 'Sem chave', 'animal_ids' => [$this->animais[0]]])->assertStatus(422);

        $this->assertSame($antes, $this->fotografia());
    }

    // ---- juntar ----------------------------------------------------------------------------------

    /** @return array{0: int, 1: int[], 2: int} o lote "Garrotes leves" (dois ativos e um vendido), os três animais e o vendido */
    private function loteLevesComUmVendido(): array
    {
        $ids = array_map(fn (float $c) => $this->garrote($c)->id, [1410.75, 3105.00, 2890.40]);
        $leves = $this->criarLote($ids, 'Garrotes leves', 'criar-leves');
        app(VendaService::class)->registrar($this->dono, $this->fazenda, [$ids[2]], 3300.00, '2026-12-06 10:00:00', 'venda-leves');

        return [$leves, $ids, $ids[2]];
    }

    public function test_juntar_leva_todos_os_animais_do_outro_lote_ate_o_vendido_e_desfaz_o_outro_lote(): void
    {
        [$leves, $ids, $vendido] = $this->loteLevesComUmVendido();

        $r = $this->juntar($this->lote, $leves, 'juntar-1')->assertCreated();

        $r->assertJsonPath('reenvio_detectado', false);
        $r->assertJsonPath('operacao.tipo', 'juntar');
        $r->assertJsonPath('lote.id', $this->lote);
        $r->assertJsonPath('lote.qtd_animais', 8);
        $r->assertJsonPath('lote.custo_total', '16991.50'); // 12475,75 + 1410,75 + 3105,00
        $r->assertJsonPath('outro_lote.id', $leves);
        $r->assertJsonPath('outro_lote.qtd_animais', 0);
        $this->assertNotNull($r->json('outro_lote.desfeito_em'));

        $this->assertSame(array_fill_keys($ids, $this->lote), $this->lotesDe($ids), 'nenhum animal fica apontando para o lote desfeito, nem o vendido');
        $this->assertSame('vendido', DB::table('animais')->where('id', $vendido)->value('status'));
        $lido = $this->ler($this->lote);
        $this->assertSame([$vendido], array_column($lido['sairam_do_rebanho'], 'id'));
        $this->assertSame(1, DB::table('lote_operacoes')->count());
        $this->assertSame('juntar', DB::table('lote_operacoes')->value('tipo'));
    }

    public function test_juntar_grava_o_historico_nos_dois_lotes_e_o_evento(): void
    {
        [$leves, $ids] = $this->loteLevesComUmVendido();

        $r = $this->juntar($this->lote, $leves, 'juntar-2')->assertCreated();
        $operacao = (int) $r->json('operacao.id');

        $recebeu = $this->linhas($this->lote, 'juntou');
        $this->assertCount(1, $recebeu);
        $this->assertSame($ids, $recebeu[0]['animal_ids']);
        $this->assertSame(['id' => $operacao, 'tipo' => 'juntar', 'outro_lote' => ['id' => $leves, 'nome' => 'Garrotes leves'], 'desfeita' => null], $recebeu[0]['operacao']);

        $ficou = $this->linhas($leves, 'foi_juntado');
        $this->assertCount(1, $ficou);
        $this->assertSame($ids, $ficou[0]['animal_ids']);
        $this->assertSame(['id' => $operacao, 'tipo' => 'juntar', 'outro_lote' => ['id' => $this->lote, 'nome' => 'Garrotes'], 'desfeita' => null], $ficou[0]['operacao']);

        $this->assertSame('juntou', DB::table('lote_historico')->where('chave_idempotencia', "lote-operacao-{$operacao}:origem")->value('tipo') ?? DB::table('lote_historico')->where('chave_idempotencia', "lote-operacao-{$operacao}:destino")->value('tipo'));
        $this->assertSame(2, DB::table('lote_historico')->where('chave_idempotencia', 'like', "lote-operacao-{$operacao}:%")->count());
        $evento = EventoDominio::where('tipo', 'lotes_juntados')->sole();
        $this->assertSame($this->fazenda, (int) $evento->fazenda_id);
    }

    public function test_o_reenvio_do_juntar_devolve_a_mesma_operacao(): void
    {
        [$leves] = $this->loteLevesComUmVendido();
        $primeiro = $this->juntar($this->lote, $leves, 'juntar-3')->assertCreated();

        $reenvio = $this->juntar($this->lote, $leves, 'juntar-3')->assertOk();

        $reenvio->assertJsonPath('reenvio_detectado', true);
        $reenvio->assertJsonPath('operacao.id', $primeiro->json('operacao.id'));
        $this->assertSame(1, DB::table('lote_operacoes')->count());
        $this->assertSame(1, DB::table('lote_historico')->where('tipo', 'juntou')->count());
    }

    public function test_as_recusas_do_juntar_nao_deixam_efeito_nenhum(): void
    {
        [$leves] = $this->loteLevesComUmVendido();
        $dissolvido = $this->criarLote([$this->garrote(1999.10)->id], 'Lote dissolvido', 'criar-dissolvido');
        $this->como($this->token)->postJson("/api/lotes/{$dissolvido}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'dissolve-1'])->assertOk();
        $vizinha = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        $alheio = DB::table('lotes')->insertGetId(['fazenda_id' => $vizinha, 'nome' => 'Lote alheio', 'created_at' => now(), 'updated_at' => now()]);
        $antes = $this->fotografia();

        $this->juntar($this->lote, $this->lote, 'recusa-1')->assertStatus(422)->assertJsonPath('mensagem', 'Escolha outro lote para juntar.');
        $this->juntar($this->lote, $dissolvido, 'recusa-2')->assertStatus(422)->assertJsonPath('mensagem', 'Escolha outro lote para juntar.');
        $this->juntar($this->lote, $alheio, 'recusa-3')->assertStatus(422);
        $this->juntar($this->lote, 999999, 'recusa-4')->assertStatus(422);
        $this->juntar($dissolvido, $leves, 'recusa-5')->assertStatus(422)->assertJsonPath('mensagem', 'Lote já desfeito.');
        $this->como($this->token)->postJson("/api/lotes/{$this->lote}/juntar", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'recusa-6'])->assertStatus(422);
        $this->como($this->token)->postJson("/api/lotes/{$this->lote}/juntar", ['fazenda_id' => $this->fazenda, 'outro_lote_id' => $leves])->assertStatus(422);

        $this->assertSame($antes, $this->fotografia());
    }

    // ---- desfazer a divisão ----------------------------------------------------------------------

    /** @return array{0: int, 1: int, 2: int[]} a operação, o lote novo e os animais levados (1850, 2710 e 1275,50) */
    private function dividirTresDeSeis(): array
    {
        $leva = [$this->animais[0], $this->animais[2], $this->animais[4]];
        $r = $this->dividir($this->lote, $leva, 'Garrotes pesados', 'dividir-base')->assertCreated();

        return [(int) $r->json('operacao.id'), (int) $r->json('outro_lote.id'), $leva];
    }

    public function test_desfazer_a_divisao_volta_os_animais_e_deixa_o_lote_novo_desfeito(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 15:00:00', 'UTC'));
        [$operacao, $novo, $leva] = $this->dividirTresDeSeis();
        $this->travelTo(Carbon::parse('2026-12-10 15:00:00', 'UTC'));

        $r = $this->desfazerOperacao($operacao, 'desfaz-div-1')->assertCreated();

        $r->assertJsonPath('reenvio_detectado', false);
        $r->assertJsonPath('operacao.id', $operacao);
        $r->assertJsonPath('operacao.desfeita', ['em' => '2026-12-10', 'por' => $this->nomeDoDono]);
        $r->assertJsonPath('lote.id', $this->lote);
        $r->assertJsonPath('lote.qtd_animais', 6);
        $r->assertJsonPath('lote.custo_total', '12475.75');
        $r->assertJsonPath('outro_lote.id', $novo);
        $r->assertJsonPath('outro_lote.qtd_animais', 0);
        $this->assertNotNull($r->json('outro_lote.desfeito_em'));
        $this->assertSame(array_fill_keys($this->animais, $this->lote), $this->lotesDe($this->animais));

        $desfeito = DB::table('desfazeres')->where('tipo', 'lote_operacao')->sole();
        $this->assertSame($operacao, (int) $desfeito->registro_id);
        $this->assertSame($this->fazenda, (int) $desfeito->fazenda_id);
        $this->assertSame($this->dono, (int) $desfeito->usuario_id);
        $this->assertSame('desfaz-div-1', $desfeito->chave_idempotencia);
        $this->assertSame($this->fazenda, (int) EventoDominio::where('tipo', 'divisao_de_lote_desfeita')->sole()->fazenda_id);

        foreach ([$this->lote, $novo] as $lote) {
            $linhas = $this->linhas($lote, 'divisao_desfeita');
            $this->assertCount(1, $linhas, "o histórico do lote {$lote}");
            $this->assertSame($operacao, $linhas[0]['operacao']['id']);
        }
        $this->assertSame(['em' => '2026-12-10', 'por' => $this->nomeDoDono], $this->linhas($this->lote, 'dividido')[0]['operacao']['desfeita']);
        $this->assertSame(['em' => '2026-12-10', 'por' => $this->nomeDoDono], $this->linhas($novo, 'veio_da_divisao')[0]['operacao']['desfeita']);
    }

    public function test_o_reenvio_do_desfazer_da_divisao_e_outra_chave_nao_desfazem_de_novo(): void
    {
        [$operacao] = $this->dividirTresDeSeis();
        $this->desfazerOperacao($operacao, 'desfaz-div-2')->assertCreated();
        $antes = $this->fotografia();

        $this->desfazerOperacao($operacao, 'desfaz-div-2')->assertOk()->assertJsonPath('reenvio_detectado', true);
        $this->desfazerOperacao($operacao, 'desfaz-div-2-outra')->assertStatus(422);

        $this->assertSame($antes, $this->fotografia());
    }

    public function test_desfazer_a_divisao_aceita_mudancas_que_nao_tocam_os_animais_nem_o_lote_novo(): void
    {
        [$operacao, $novo] = $this->dividirTresDeSeis();
        $livre = $this->garrote(2890.40)->id;
        $this->como($this->token)->postJson("/api/lotes/{$this->lote}/colocar", ['fazenda_id' => $this->fazenda, 'animal_ids' => [$livre], 'chave_idempotencia' => 'colocar-na-origem'])->assertOk();

        $this->desfazerOperacao($operacao, 'desfaz-div-3')->assertCreated();

        $this->assertSame([$livre => $this->lote], $this->lotesDe([$livre]), 'o animal que entrou na origem depois fica onde está');
        $this->assertNotNull(DB::table('lotes')->where('id', $novo)->value('desfeito_em'));
    }

    public function test_recusa_desfazer_a_divisao_se_o_lote_novo_foi_desfeito(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 15:00:00', 'UTC'));
        [$operacao, $novo] = $this->dividirTresDeSeis();
        $this->travelTo(Carbon::parse('2026-12-10 15:00:00', 'UTC'));
        $this->como($this->token)->postJson("/api/lotes/{$novo}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'dissolve-novo'])->assertOk();
        $antes = $this->fotografia();

        $this->desfazerOperacao($operacao, 'desfaz-div-4')->assertStatus(422)
            ->assertJsonPath('mensagem', 'Não dá para desfazer: o lote Garrotes pesados foi desfeito em 10/12/2026.');

        $this->assertSame($antes, $this->fotografia());
    }

    public function test_recusa_desfazer_a_divisao_se_a_origem_foi_desfeita(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 15:00:00', 'UTC'));
        [$operacao] = $this->dividirTresDeSeis();
        $this->travelTo(Carbon::parse('2026-12-10 15:00:00', 'UTC'));
        $this->como($this->token)->postJson("/api/lotes/{$this->lote}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'dissolve-origem'])->assertOk();
        $antes = $this->fotografia();

        $this->desfazerOperacao($operacao, 'desfaz-div-5')->assertStatus(422)
            ->assertJsonPath('mensagem', 'Não dá para desfazer: o lote Garrotes foi desfeito em 10/12/2026.');

        $this->assertSame($antes, $this->fotografia());
    }

    public function test_recusa_desfazer_a_divisao_se_um_animal_dela_mudou_de_lote_e_cita_o_de_menor_numero(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 15:00:00', 'UTC'));
        [$operacao, $novo, $leva] = $this->dividirTresDeSeis();
        $leves = $this->criarLote([$this->garrote(1410.75)->id], 'Garrotes leves', 'criar-leves');
        $this->travelTo(Carbon::parse('2026-12-10 15:00:00', 'UTC'));
        // os dois maiores números da operação saem do lote novo e vão para outro lote; o menor continua
        $saem = [$leva[1], $leva[2]];
        $this->como($this->token)->postJson("/api/lotes/{$novo}/tirar", ['fazenda_id' => $this->fazenda, 'animal_ids' => $saem, 'chave_idempotencia' => 'tira-do-novo'])->assertOk();
        $this->como($this->token)->postJson("/api/lotes/{$leves}/colocar", ['fazenda_id' => $this->fazenda, 'animal_ids' => $saem, 'chave_idempotencia' => 'poe-nos-leves'])->assertOk();
        $antes = $this->fotografia();

        $this->desfazerOperacao($operacao, 'desfaz-div-6')->assertStatus(422)
            ->assertJsonPath('mensagem', "Não dá para desfazer: o garrote nº {$leva[1]} mudou de lote em 10/12/2026, depois da divisão. Para voltar os animais, use Colocar e Tirar.");

        $this->assertSame($antes, $this->fotografia());
    }

    public function test_recusa_desfazer_a_divisao_se_entrou_animal_no_lote_novo(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 15:00:00', 'UTC'));
        [$operacao, $novo] = $this->dividirTresDeSeis();
        $this->travelTo(Carbon::parse('2026-12-10 15:00:00', 'UTC'));
        $livre = $this->garrote(2890.40)->id;
        $this->como($this->token)->postJson("/api/lotes/{$novo}/colocar", ['fazenda_id' => $this->fazenda, 'animal_ids' => [$livre], 'chave_idempotencia' => 'poe-no-novo'])->assertOk();
        $antes = $this->fotografia();

        $this->desfazerOperacao($operacao, 'desfaz-div-7')->assertStatus(422)
            ->assertJsonPath('mensagem', "Não dá para desfazer: o garrote nº {$livre} entrou no lote Garrotes pesados em 10/12/2026, depois da divisão. Para voltar os animais, use Colocar e Tirar.");

        $this->assertSame($antes, $this->fotografia());
    }

    public function test_quem_entrou_no_lote_novo_e_ja_saiu_dele_nao_segura_o_desfazer_da_divisao(): void
    {
        [$operacao, $novo, $leva] = $this->dividirTresDeSeis();
        $livre = $this->garrote(2890.40)->id;
        $this->como($this->token)->postJson("/api/lotes/{$novo}/colocar", ['fazenda_id' => $this->fazenda, 'animal_ids' => [$livre], 'chave_idempotencia' => 'entra-e-sai-1'])->assertOk();
        $this->como($this->token)->postJson("/api/lotes/{$novo}/tirar", ['fazenda_id' => $this->fazenda, 'animal_ids' => [$livre], 'chave_idempotencia' => 'entra-e-sai-2'])->assertOk();

        $this->desfazerOperacao($operacao, 'desfaz-div-saiu')->assertCreated()->assertJsonPath('lote.qtd_animais', 6);

        $this->assertSame(array_fill_keys($leva, $this->lote), $this->lotesDe($leva));
        $this->assertSame([$livre => null], $this->lotesDe([$livre]));
        $this->assertSame(['animal_ids' => $leva], json_decode(DB::table('desfazeres')->where('tipo', 'lote_operacao')->sole()->detalhe, true));
    }

    public function test_quem_entrou_no_lote_novo_e_saiu_do_rebanho_nao_segura_e_fica_sem_lote(): void
    {
        [$operacao, $novo, $leva] = $this->dividirTresDeSeis();
        $morto = $this->garrote(2890.40)->id;
        $this->como($this->token)->postJson("/api/lotes/{$novo}/colocar", ['fazenda_id' => $this->fazenda, 'animal_ids' => [$morto], 'chave_idempotencia' => 'entra-e-morre'])->assertOk();
        Animal::findOrFail($morto)->update(['status' => 'morto', 'data_saida' => now()->toDateString()]);
        $this->assertSame([$morto => $novo], $this->lotesDe([$morto]), 'quem sai do rebanho continua apontando para o lote');

        $this->desfazerOperacao($operacao, 'desfaz-div-morto')->assertCreated()->assertJsonPath('lote.custo_total', '12475.75');

        $this->assertSame(array_fill_keys($leva, $this->lote), $this->lotesDe($leva));
        $this->assertSame(0, DB::table('animais')->where('lote_id', $novo)->count(), 'nenhum animal aponta para lote desfeito');
        $this->assertSame('morto', DB::table('animais')->where('id', $morto)->value('status'));
        $this->assertSame([$morto], json_decode(DB::table('desfazeres')->where('tipo', 'lote_operacao')->sole()->detalhe, true)['ficaram_sem_lote']);
    }

    public function test_quem_saiu_e_voltou_ao_lote_novo_segura_com_a_data_da_volta(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 15:00:00', 'UTC'));
        [$operacao, $novo] = $this->dividirTresDeSeis();
        $livre = $this->garrote(2890.40)->id;
        foreach ([['2026-12-10', 'colocar'], ['2026-12-11', 'tirar'], ['2026-12-13', 'colocar']] as [$dia, $acao]) {
            $this->travelTo(Carbon::parse("{$dia} 15:00:00", 'UTC'));
            $this->como($this->token)->postJson("/api/lotes/{$novo}/{$acao}", ['fazenda_id' => $this->fazenda, 'animal_ids' => [$livre], 'chave_idempotencia' => "volta-{$dia}"])->assertOk();
        }
        $antes = $this->fotografia();

        $this->desfazerOperacao($operacao, 'desfaz-div-volta')->assertStatus(422)
            ->assertJsonPath('mensagem', "Não dá para desfazer: o garrote nº {$livre} entrou no lote Garrotes pesados em 13/12/2026, depois da divisão. Para voltar os animais, use Colocar e Tirar.");

        $this->assertSame($antes, $this->fotografia());
    }

    public function test_na_recusa_o_animal_da_operacao_que_mudou_vem_antes_do_que_entrou(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 15:00:00', 'UTC'));
        [$operacao, $novo, $leva] = $this->dividirTresDeSeis();
        $leves = $this->criarLote([$this->garrote(1410.75)->id], 'Garrotes leves', 'criar-leves');
        $this->travelTo(Carbon::parse('2026-12-10 15:00:00', 'UTC'));
        $livre = $this->garrote(2890.40)->id;
        $this->como($this->token)->postJson("/api/lotes/{$novo}/colocar", ['fazenda_id' => $this->fazenda, 'animal_ids' => [$livre], 'chave_idempotencia' => 'poe-no-novo'])->assertOk();
        $this->como($this->token)->postJson("/api/lotes/{$novo}/tirar", ['fazenda_id' => $this->fazenda, 'animal_ids' => [$leva[0]], 'chave_idempotencia' => 'tira-do-novo'])->assertOk();
        $this->como($this->token)->postJson("/api/lotes/{$leves}/colocar", ['fazenda_id' => $this->fazenda, 'animal_ids' => [$leva[0]], 'chave_idempotencia' => 'poe-nos-leves'])->assertOk();

        $this->desfazerOperacao($operacao, 'desfaz-div-8')->assertStatus(422)
            ->assertJsonPath('mensagem', "Não dá para desfazer: o garrote nº {$leva[0]} mudou de lote em 10/12/2026, depois da divisão. Para voltar os animais, use Colocar e Tirar.");
    }

    // ---- desfazer a junção -----------------------------------------------------------------------

    public function test_desfazer_a_juncao_devolve_os_animais_ao_outro_lote_e_o_reabre(): void
    {
        [$leves, $ids, $vendido] = $this->loteLevesComUmVendido();
        $this->travelTo(Carbon::parse('2026-12-09 15:00:00', 'UTC'));
        $operacao = (int) $this->juntar($this->lote, $leves, 'juntar-base')->assertCreated()->json('operacao.id');
        $this->travelTo(Carbon::parse('2026-12-10 15:00:00', 'UTC'));

        $r = $this->desfazerOperacao($operacao, 'desfaz-jun-1')->assertCreated();

        $r->assertJsonPath('reenvio_detectado', false);
        $r->assertJsonPath('operacao.desfeita', ['em' => '2026-12-10', 'por' => $this->nomeDoDono]);
        $r->assertJsonPath('lote.id', $this->lote);
        $r->assertJsonPath('lote.qtd_animais', 6);
        $r->assertJsonPath('lote.custo_total', '12475.75');
        $r->assertJsonPath('outro_lote.id', $leves);
        $r->assertJsonPath('outro_lote.desfeito_em', null);
        $r->assertJsonPath('outro_lote.qtd_animais', 2);
        $r->assertJsonPath('outro_lote.custo_total', '4515.75');
        $this->assertSame(array_fill_keys($ids, $leves), $this->lotesDe($ids), 'o vendido volta também');
        $this->assertSame($vendido, (int) DB::table('animais')->where('lote_id', $leves)->where('status', 'vendido')->value('id'));

        $this->assertSame('juntar', DB::table('lote_operacoes')->value('tipo'));
        $this->assertSame($operacao, (int) DB::table('desfazeres')->where('tipo', 'lote_operacao')->sole()->registro_id);
        $this->assertSame($this->fazenda, (int) EventoDominio::where('tipo', 'juncao_de_lotes_desfeita')->sole()->fazenda_id);
        foreach ([$this->lote, $leves] as $lote) {
            $linhas = $this->linhas($lote, 'juncao_desfeita');
            $this->assertCount(1, $linhas, "o histórico do lote {$lote}");
            $this->assertSame($operacao, $linhas[0]['operacao']['id']);
        }
        $this->assertSame(['em' => '2026-12-10', 'por' => $this->nomeDoDono], $this->linhas($this->lote, 'juntou')[0]['operacao']['desfeita']);

        $vivos = collect($this->como($this->token)->getJson("/api/lotes?fazenda_id={$this->fazenda}")->assertOk()->json('lotes'))->pluck('id')->all();
        $this->assertContains($leves, $vivos, 'o lote reaberto volta à lista dos lotes vivos');
    }

    public function test_desfazer_a_juncao_nao_leva_o_animal_que_entrou_no_lote_depois(): void
    {
        [$leves] = $this->loteLevesComUmVendido();
        $operacao = (int) $this->juntar($this->lote, $leves, 'juntar-base')->assertCreated()->json('operacao.id');
        $livre = $this->garrote(2890.40)->id;
        $this->como($this->token)->postJson("/api/lotes/{$this->lote}/colocar", ['fazenda_id' => $this->fazenda, 'animal_ids' => [$livre], 'chave_idempotencia' => 'poe-no-junto'])->assertOk();

        $this->desfazerOperacao($operacao, 'desfaz-jun-2')->assertCreated();

        $this->assertSame([$livre => $this->lote], $this->lotesDe([$livre]));
    }

    public function test_recusa_desfazer_a_juncao_se_um_animal_dela_mudou_de_lote(): void
    {
        [$leves, $ids] = $this->loteLevesComUmVendido();
        $this->travelTo(Carbon::parse('2026-12-09 15:00:00', 'UTC'));
        $operacao = (int) $this->juntar($this->lote, $leves, 'juntar-base')->assertCreated()->json('operacao.id');
        $this->travelTo(Carbon::parse('2026-12-10 15:00:00', 'UTC'));
        $this->como($this->token)->postJson("/api/lotes/{$this->lote}/tirar", ['fazenda_id' => $this->fazenda, 'animal_ids' => [$ids[1]], 'chave_idempotencia' => 'tira-do-junto'])->assertOk();
        $antes = $this->fotografia();

        $this->desfazerOperacao($operacao, 'desfaz-jun-3')->assertStatus(422)
            ->assertJsonPath('mensagem', "Não dá para desfazer: o garrote nº {$ids[1]} mudou de lote em 10/12/2026, depois da junção. Para voltar os animais, use Colocar e Tirar.");

        $this->assertSame($antes, $this->fotografia());
    }

    public function test_o_reenvio_do_desfazer_da_juncao_devolve_200(): void
    {
        [$leves] = $this->loteLevesComUmVendido();
        $operacao = (int) $this->juntar($this->lote, $leves, 'juntar-base')->assertCreated()->json('operacao.id');
        $this->desfazerOperacao($operacao, 'desfaz-jun-4')->assertCreated();
        $antes = $this->fotografia();

        $this->desfazerOperacao($operacao, 'desfaz-jun-4')->assertOk()->assertJsonPath('reenvio_detectado', true);
        $this->desfazerOperacao($operacao, 'desfaz-jun-4-outra')->assertStatus(422);

        $this->assertSame($antes, $this->fotografia());
    }

    // ---- as fronteiras do desfazer ---------------------------------------------------------------

    public function test_operacao_de_outra_fazenda_ou_que_nao_existe_e_recusada_sem_efeito(): void
    {
        [$operacao] = $this->dividirTresDeSeis();
        $vizinha = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        $antes = $this->fotografia();

        $this->desfazerOperacao($operacao, 'desfaz-alheio', $vizinha)->assertStatus(422);
        $this->desfazerOperacao(999999, 'desfaz-inexistente')->assertStatus(422);
        $this->como($this->token)->postJson("/api/lotes/operacoes/{$operacao}/desfazer", ['fazenda_id' => $this->fazenda])->assertStatus(422);

        $this->assertSame($antes, $this->fotografia());
    }

    public function test_quem_nao_e_da_fazenda_nao_divide_nem_junta_nem_desfaz(): void
    {
        [$operacao] = $this->dividirTresDeSeis();
        [, , $tokenDeFora] = $this->fazendaComDono('Fazenda do Vizinho', 'vizinho@x.com');
        $antes = $this->fotografia();

        foreach ([
            ["/api/lotes/{$this->lote}/dividir", ['nome' => 'Invasor', 'animal_ids' => [$this->animais[1]]]],
            ["/api/lotes/{$this->lote}/juntar", ['outro_lote_id' => $this->lote + 1]],
            ["/api/lotes/operacoes/{$operacao}/desfazer", []],
        ] as $i => [$rota, $corpo]) {
            $this->como($tokenDeFora)->postJson($rota, $corpo + ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => "invasor-{$i}"])->assertStatus(422);
        }

        $this->assertSame($antes, $this->fotografia());
    }

    // ---- o último peso na leitura do lote (E4-A4.05b, LP19) --------------------------------------

    /** @param  array<int, float>  $pesos animal => peso */
    private function pesarCurral(array $pesos, string $dia, string $chave)
    {
        return $this->como($this->token)->postJson('/api/pesagens', [
            'fazenda_id' => $this->fazenda, 'modo' => 'curral', 'lote_id' => null, 'data' => $dia, 'chave_idempotencia' => $chave,
            'pesagens' => array_map(fn ($id, $peso) => ['animal_id' => $id, 'peso' => $peso], array_keys($pesos), array_values($pesos)),
        ]);
    }

    public function test_a_leitura_do_lote_traz_o_ultimo_peso_de_cada_animal(): void
    {
        Carbon::setTestNow('2026-12-10 12:00:00');
        [$a, $b, $c, $d] = $this->animais;

        $this->como($this->token)->postJson('/api/pesagens', [
            'fazenda_id' => $this->fazenda, 'modo' => 'media', 'lote_id' => $this->lote, 'data' => '2026-11-15', 'chave_idempotencia' => 'p-media',
            'peso_total' => 1980, 'quantidade' => 6,
        ])->assertCreated();
        $this->pesarCurral([$a => 348.5, $c => 301.25, $d => 410.0], '2026-11-20', 'p-antiga')->assertCreated();
        $this->pesarCurral([$a => 352.75], '2026-12-02', 'p-nova')->assertCreated();
        $desfeita = $this->pesarCurral([$d => 999.0], '2026-12-08', 'p-desfeita')->assertCreated()->json('sessao.id');
        $this->como($this->token)->postJson("/api/pesagens/{$desfeita}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'desfaz-p'])->assertSuccessful();
        $semPeso = $this->garrote(1500.0)->id;
        $loteSemPeso = $this->criarLote([$semPeso], 'Sem pesar', 'criar-sem-peso');

        $lidos = collect($this->ler($this->lote)['animais'])->keyBy('id');

        $this->assertEquals(['peso' => 330.0, 'dia' => '2026-11-15', 'media' => true], $lidos[$b]['ultimo_peso'], 'só a média: vale e leva a marca');
        $this->assertEquals(['peso' => 352.75, 'dia' => '2026-12-02', 'media' => false], $lidos[$a]['ultimo_peso'], 'a pesagem mais nova do curral');
        $this->assertEquals(['peso' => 301.25, 'dia' => '2026-11-20', 'media' => false], $lidos[$c]['ultimo_peso']);
        $this->assertEquals(['peso' => 410.0, 'dia' => '2026-11-20', 'media' => false], $lidos[$d]['ultimo_peso'], 'a sessão desfeita não conta: vale a anterior');
        $semLido = $this->ler($loteSemPeso)['animais'][0];
        $this->assertArrayHasKey('ultimo_peso', $semLido);
        $this->assertNull($semLido['ultimo_peso'], 'sem pesagem: null');
    }

    public function test_a_ultima_pesagem_pela_media_leva_a_marca_media(): void
    {
        Carbon::setTestNow('2026-12-10 12:00:00');
        $this->pesarCurral([$this->animais[0] => 340.0], '2026-11-20', 'p-curral')->assertCreated();
        $this->como($this->token)->postJson('/api/pesagens', [
            'fazenda_id' => $this->fazenda, 'modo' => 'media', 'lote_id' => $this->lote, 'data' => '2026-12-05', 'chave_idempotencia' => 'p-media-2',
            'peso_total' => 1800, 'quantidade' => 6,
        ])->assertCreated();

        $lidos = collect($this->ler($this->lote)['animais'])->keyBy('id');

        $this->assertEquals(['peso' => 300.0, 'dia' => '2026-12-05', 'media' => true], $lidos[$this->animais[0]]['ultimo_peso']);
        $this->assertTrue($lidos[$this->animais[5]]['ultimo_peso']['media']);
    }

    public function test_a_leitura_do_lote_faz_o_mesmo_numero_de_consultas_para_3_e_para_12_animais(): void
    {
        $contar = function (int $quantos, string $nome): int {
            $ids = array_map(fn (int $i) => $this->garrote(1000 + $i * 7.5)->id, range(1, $quantos));
            $lote = $this->criarLote($ids, $nome, "criar-{$nome}");
            $this->pesarCurral(array_combine($ids, array_map(fn (int $i) => 300 + $i * 3.5, range(1, $quantos))), '2026-12-01', "pesa-{$nome}")->assertCreated();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->ler($lote);
            // O login grava o `last_used_at` só quando o segundo muda: essa consulta não é da leitura e fica de fora.
            $total = count(array_filter(DB::getQueryLog(), fn (array $q) => ! str_contains($q['query'], 'personal_access_tokens')));
            DB::disableQueryLog();

            return $total;
        };

        $this->assertSame($contar(3, 'Tres'), $contar(12, 'Doze'));
    }
}
