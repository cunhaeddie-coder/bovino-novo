<?php

namespace Tests\Feature\VerticalTroca;

use App\Models\Animal;
use App\Services\Desfazer\DesfazerNascimentoService;
use App\Services\NascimentoService;
use App\Services\PesagemService;
use App\Services\ProtocoloReprodutivoService;
use App\Services\VendaService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\Feature\VerticalAnimal\Concerns\PreparaCorrecaoETroca;
use Tests\TestCase;

/**
 * Etapa 4, pacote 2 (RB7, DE5, DE7, desenho 10): "Trocar animais", sem dinheiro. Os animais que saem ficam `trocado`,
 * com o valor combinado repartido entre eles; os que entram ganham o custo e a chegada no dia; nenhuma conta muda. A troca
 * se desfaz pelo molde (os que saem voltam, os que entraram ficam `desfeito`) e a recusa vem com a frase do fato que
 * segura, sem efeito. A saída pela troca confere o dia (INV-072) e fecha o protocolo (FD1). Escritos antes do código
 * (E4-A2.04): hoje falham porque a rota `POST /api/trocas` não existe. Valores diferentes em tudo (R3).
 *
 * As rotas, o corpo (`contraparte`, `animal_ids` dos que saem, `grupos` dos que entram como na compra, `valor_combinado`,
 * `data`) e as chaves da resposta (`troca.id`, `troca.saem[].valor`) estão fixados na LC2.1, LC2.3 e LC2.31. Os que saem
 * dividem o valor igual por cabeça (desenho 10: "cada um sai por R$ 2.450,00", R$ 19.600,00 por 8), com os centavos no
 * último pela ordem de id; os que entram, com mais de um grupo, trazem `valor` por cabeça e a soma de valor x quantidade
 * tem de dar o combinado (LC2.32, QR2 com A; com B, o teste dos dois que entram volta como estava).
 */
class TrocaAnimaisTest extends TestCase
{
    use PreparaCorrecaoETroca;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    /** Os garrotes que saem, comprados há 10 dias, com os preços dados. @return list<int> */
    private function garrotes(array $precos, string $chave = 'compra-garrotes'): array
    {
        return $this->comprarGarrotes($this->dia(10), $chave, array_map(fn (string $preco) => [
            'quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'preco_por_cabeca' => $preco,
        ], $precos))['animais'];
    }

    private function touro(string $identificacao = 'T-100'): array
    {
        return ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'reprodutor', 'raca' => 'Nelore', 'identificacao' => $identificacao];
    }

    /** @param  list<int>  $saem  @param  list<array<string, mixed>>  $entram */
    private function trocar(array $saem, array $entram, string $valor, ?string $dia = null, string $chave = 'troca-1', array $extra = []): TestResponse
    {
        return $this->auth()->postJson('/api/trocas', $extra + [
            'fazenda_id' => $this->fazenda,
            'contraparte' => 'João Batista',
            'data' => $dia ?? $this->dia(2),
            'animal_ids' => $saem,
            'grupos' => $entram,
            'valor_combinado' => $valor,
            'chave_idempotencia' => $chave,
        ]);
    }

    private function desfazerTroca(int $troca, string $chave = 'desfaz-troca-1'): TestResponse
    {
        return $this->auth()->postJson("/api/trocas/{$troca}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => $chave]);
    }

    /** @return list<int> os animais que nasceram depois do id dado (os que entraram) */
    private function nascidosDepoisDe(int $ultimo): array
    {
        $ids = DB::table('animais')->where('id', '>', $ultimo)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertNotEmpty($ids, 'a troca devia ter feito entrar um animal (a rota POST /api/trocas ainda não existe)');

        return $ids;
    }

    private function preco(mixed $valor): string
    {
        return number_format((float) $valor, 2, '.', '');
    }

    private function compraDe(int $animal): int
    {
        return (int) DB::table('compra_itens')->where('animal_id', $animal)->value('compra_id');
    }

    /** @return array<string, mixed> a fotografia que a recusa não pode mexer */
    private function estado(): array
    {
        return $this->fotografia() + ['trocas' => DB::table('trocas_animais')->count(), 'contas' => $this->contas()];
    }

    // ---- a troca: os que saem, o valor repartido e os que entram -------------------------------------

    public function test_a_troca_de_tres_garrotes_por_um_touro_reparte_o_valor_e_nao_mexe_nas_contas(): void
    {
        $garrotes = $this->garrotes(['2310.40', '2475.10', '2590.30']);
        $ultimo = (int) DB::table('animais')->max('id');
        $contas = $this->contas();
        $eventos = $this->eventos();
        $dia = $this->dia(2);

        $resposta = $this->trocar($garrotes, [$this->touro()], '7200.00', $dia, 'troca-tres');

        $resposta->assertStatus(201);
        $resposta->assertJsonPath('reenvio_detectado', false);

        // os que saem ficam trocados, no dia da troca, com o custo de antes e o valor combinado repartido
        $saem = DB::table('animais')->whereIn('id', $garrotes)->orderBy('id')->get();
        $this->assertSame(['2310.40', '2475.10', '2590.30'], $saem->pluck('custo_aquisicao')->map(fn ($v) => $this->preco($v))->all(), 'o custo de quem sai não muda');
        foreach ($saem as $animal) {
            $this->assertSame('trocado', $animal->status);
            $this->assertSame($dia, substr((string) $animal->data_saida, 0, 10));
        }
        $valores = collect($resposta->json('troca.saem'))->keyBy('animal_id');
        foreach ($garrotes as $id) {
            $this->assertEquals(2400.00, $valores[$id]['valor'], 'R$ 7.200,00 repartidos por 3');
        }

        // o que entra: um touro com o valor combinado como custo
        $entrou = $this->nascidosDepoisDe($ultimo);
        $this->assertCount(1, $entrou);
        $touro = DB::table('animais')->where('id', $entrou[0])->first();
        $this->assertSame($this->fazenda, (int) $touro->fazenda_id);
        $this->assertSame('ativo', $touro->status);
        $this->assertSame('macho', $touro->sexo);
        $this->assertSame('reprodutor', $touro->categoria);
        $this->assertSame('Nelore', $touro->raca);
        $this->assertSame('T-100', $touro->identificacao);
        $this->assertSame('7200.00', $this->preco($touro->custo_aquisicao));
        $this->assertSame($dia, substr((string) $touro->data_entrada, 0, 10), 'chegou no dia da troca');
        $this->assertNull($touro->lote_id);

        // uma troca gravada, o evento, e nenhuma conta mexida
        $this->assertSame(1, DB::table('trocas_animais')->count());
        $this->assertGreaterThan($eventos, $this->eventos(), 'a troca vira evento (INV-010)');
        $this->assertSame($contas, $this->contas(), 'sem dinheiro, nada muda nas contas');
        $this->assertSame(3, DB::table('animais')->whereIn('id', $garrotes)->where('status', 'trocado')->count());
    }

    public function test_o_exemplo_do_desenho_oito_garrotes_por_um_touro_de_19600(): void
    {
        $custos = ['2300.00', '2350.00', '2400.00', '2450.00', '2500.00', '2550.00', '2600.00', '2650.00'];
        $garrotes = $this->garrotes($custos);
        $this->assertEquals(19800, array_sum(array_map('floatval', $custos)));
        $ultimo = (int) DB::table('animais')->max('id');

        $resposta = $this->trocar($garrotes, [$this->touro('T-200')], '19600.00', $this->dia(3), 'troca-oito');

        $resposta->assertStatus(201);
        $valores = collect($resposta->json('troca.saem'));
        $this->assertCount(8, $valores);
        foreach ($valores as $linha) {
            $this->assertEquals(2450.00, $linha['valor'], 'cada um sai por R$ 2.450,00');
        }
        $this->assertEquals(19600.00, $valores->sum('valor'));
        $touro = DB::table('animais')->where('id', $this->nascidosDepoisDe($ultimo)[0])->first();
        $this->assertSame('19600.00', $this->preco($touro->custo_aquisicao), 'o touro entra com o valor combinado como custo');
    }

    public function test_quando_entram_dois_o_valor_se_reparte_entre_eles(): void
    {
        $garrotes = $this->garrotes(['2310.40', '2475.10', '2590.30']);
        $ultimo = (int) DB::table('animais')->max('id');
        $touro = ['valor' => '5400.00'] + $this->touro('T-300');
        $novilha = ['quantidade' => 1, 'sexo' => 'femea', 'categoria' => 'jovem', 'raca' => 'Gir', 'identificacao' => 'N-300', 'valor' => '1800.00'];

        $this->trocar($garrotes, [$touro, $novilha], '7200.00', null, 'troca-dois-entram')->assertStatus(201);

        // LC2.32 (QR2 com A): cada grupo traz o valor por cabeça, e é ele o custo de quem entra
        $entraram = DB::table('animais')->whereIn('id', $this->nascidosDepoisDe($ultimo))->orderBy('id')->get();
        $this->assertCount(2, $entraram);
        $this->assertSame(['5400.00', '1800.00'], $entraram->pluck('custo_aquisicao')->map(fn ($v) => $this->preco($v))->all());
        $this->assertSame(['reprodutor', 'jovem'], $entraram->pluck('categoria')->all());
    }

    public function test_a_soma_dos_valores_dos_que_entram_tem_de_fechar_com_o_combinado(): void
    {
        $garrotes = $this->garrotes(['2310.40', '2475.10', '2590.30']);
        $foto = $this->estado();
        $novilha = ['quantidade' => 1, 'sexo' => 'femea', 'categoria' => 'jovem', 'raca' => 'Gir', 'identificacao' => 'N-310'];

        // a frase está na FR1: só a recusa (422) e a falta de efeito
        $this->trocar($garrotes, [['valor' => '5400.00'] + $this->touro('T-310'), ['valor' => '1800.01'] + $novilha], '7200.00', null, 'soma-passa')->assertStatus(422);
        $this->trocar($garrotes, [['valor' => '5400.00'] + $this->touro('T-311'), ['valor' => '1700.00'] + $novilha], '7200.00', null, 'soma-falta')->assertStatus(422);
        $this->trocar($garrotes, [$this->touro('T-312'), $novilha], '7200.00', null, 'sem-valor-nos-grupos')->assertStatus(422);
        $this->assertSame($foto, $this->estado());

        // controle: a soma fecha, e o valor é por cabeça (2 x 1500,00 + 1 x 4200,00 = 7200,00)
        $ultimo = (int) DB::table('animais')->max('id');
        $duas = ['quantidade' => 2, 'sexo' => 'femea', 'categoria' => 'jovem', 'raca' => 'Gir', 'valor' => '1500.00'];
        $this->trocar($garrotes, [$duas, ['valor' => '4200.00'] + $this->touro('T-313')], '7200.00', null, 'soma-fecha')->assertStatus(201);
        $custos = DB::table('animais')->whereIn('id', $this->nascidosDepoisDe($ultimo))->orderBy('id')->pluck('custo_aquisicao')->map(fn ($v) => $this->preco($v))->all();
        $this->assertSame(['1500.00', '1500.00', '4200.00'], $custos);
    }

    public function test_os_centavos_que_sobram_vao_no_ultimo_dos_que_saem_e_dos_que_entram_de_um_grupo_so(): void
    {
        $garrotes = $this->garrotes(['2310.40', '2475.10', '2590.30']);
        $ultimo = (int) DB::table('animais')->max('id');
        $tres = ['quantidade' => 3, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Gir'];

        $resposta = $this->trocar($garrotes, [$tres], '1000.00', null, 'troca-centavos');

        $resposta->assertStatus(201);
        $saem = collect($resposta->json('troca.saem'))->sortBy('animal_id')->pluck('valor')->map(fn ($v) => $this->preco($v))->all();
        $this->assertSame(['333.33', '333.33', '333.34'], $saem, 'o último, pela ordem de id, leva o centavo');
        $custos = DB::table('animais')->whereIn('id', $this->nascidosDepoisDe($ultimo))->orderBy('id')->pluck('custo_aquisicao')->map(fn ($v) => $this->preco($v))->all();
        $this->assertSame(['333.33', '333.33', '333.34'], $custos, 'com um grupo só, igual por cabeça e o centavo no último');
    }

    public function test_o_protocolo_do_animal_que_sai_fecha_pela_troca_e_o_do_que_fica_nao_muda(): void
    {
        $vaca = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);
        $fica = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);
        $protocoloVaca = app(ProtocoloReprodutivoService::class)->iniciar($this->usuarioId, $this->fazenda, [$vaca->id], $this->dia(8).' 08:00:00', 'protocolo-vaca')['protocolo']->id;
        $protocoloFica = app(ProtocoloReprodutivoService::class)->iniciar($this->usuarioId, $this->fazenda, [$fica->id], $this->dia(8).' 08:00:00', 'protocolo-fica')['protocolo']->id;

        $resposta = $this->trocar([$vaca->id], [$this->touro()], '6100.00', null, 'troca-protocolo');

        $resposta->assertStatus(201);
        $troca = (int) $resposta->json('troca.id');
        $fechadas = DB::table('etapas_protocolo')->where('protocolo_reprodutivo_id', $protocoloVaca)->whereNotNull('nao_feita_em')->get();
        $this->assertCount(2, $fechadas);
        $this->assertSame(['troca'], $fechadas->pluck('saida_tipo')->unique()->all());
        $this->assertSame([$troca], $fechadas->pluck('saida_id')->map(fn ($id) => (int) $id)->unique()->all());
        $this->assertNotNull(DB::table('protocolos_reprodutivos')->where('id', $protocoloVaca)->value('interrompido_em'));
        $this->assertSame(0, DB::table('etapas_protocolo')->where('protocolo_reprodutivo_id', $protocoloFica)->whereNotNull('nao_feita_em')->count());

        $this->desfazerTroca($troca)->assertStatus(201);

        $this->assertSame(0, DB::table('etapas_protocolo')->where('protocolo_reprodutivo_id', $protocoloVaca)->whereNotNull('nao_feita_em')->count(), 'reabrem (INV-012)');
        $this->assertNull(DB::table('protocolos_reprodutivos')->where('id', $protocoloVaca)->value('interrompido_em'));
    }

    // ---- as recusas, sem efeito -----------------------------------------------------------------------

    public function test_cada_recusa_nao_deixa_efeito_e_o_controle_passa(): void
    {
        [$a, $b, $c, $d] = $this->garrotes(['2310.40', '2475.10', '2590.30', '2640.80'], 'compra-recusas');
        DB::table('animais')->where('id', $d)->update(['status' => 'vendido', 'data_saida' => $this->dia(4)]);
        $deOutra = $this->animal(['sexo' => 'macho'], $this->outraFazenda());
        $foto = $this->estado();

        // as frases dessas recusas são as da FR1 e da FR2 (a do dia depois de hoje é a do desenho 4); `null` onde a frase é de outro teste
        $frases = [
            'sem animal que sai' => 'Escolha os animais que saem.',
            'sem animal que entra' => 'Informe os animais que entram.',
            'valor negativo' => 'Informe o valor combinado.',
            'sem valor' => 'Informe o valor combinado.',
            'grupo sem quantidade' => 'Informe quantos animais entram neste grupo.',
            'valor zero' => 'Informe o valor combinado.',
            'sem a contraparte' => 'Informe com quem foi a troca.',
            'contraparte longa demais' => "O campo 'Com quem' tem no máximo 120 letras e números.",
            'identificação em grupo de dois' => 'A identificação vai só no grupo de um animal.',
            'valor do grupo zerado' => 'Grupo 1: o valor de cada um tem de ser maior que zero, com até duas casas.',
        ];
        $casos = [
            'sem animal que sai' => $this->trocar([], [$this->touro()], '5000.00', null, 'r-1'),
            'sem animal que entra' => $this->trocar([$a], [], '5000.00', null, 'r-2'),
            'o mesmo animal duas vezes' => $this->trocar([$a, $a], [$this->touro()], '5000.00', null, 'r-3'),
            'animal que já saiu' => $this->trocar([$a, $d], [$this->touro()], '5000.00', null, 'r-4'),
            'valor negativo' => $this->trocar([$a], [$this->touro()], '-5000.00', null, 'r-5'),
            'sem valor' => $this->trocar([$a], [$this->touro()], '', null, 'r-6'),
            'grupo sem quantidade' => $this->trocar([$a], [['quantidade' => 0] + $this->touro()], '5000.00', null, 'r-7'),
            'sexo que não existe' => $this->trocar([$a], [['sexo' => 'touro'] + $this->touro()], '5000.00', null, 'r-8'),
            'sem a data' => $this->trocar([$a], [$this->touro()], '5000.00', null, 'r-9', ['data' => null]),
            'valor zero' => $this->trocar([$a], [$this->touro()], '0.00', null, 'r-9a'),
            'sem a contraparte' => $this->trocar([$a], [$this->touro()], '5000.00', null, 'r-9b', ['contraparte' => '']),
            'contraparte longa demais' => $this->trocar([$a], [$this->touro()], '5000.00', null, 'r-9c', ['contraparte' => str_repeat('J', 121)]),
            'fornecedor de outra fazenda' => $this->trocar([$a], [$this->touro()], '5000.00', null, 'r-9d', ['fornecedor_id' => 987654]),
            'identificação em grupo de dois' => $this->trocar([$a], [['quantidade' => 2] + $this->touro('T-400')], '5000.00', null, 'r-9e'),
            'valor do grupo zerado' => $this->trocar([$a], [['valor' => '0.00'] + $this->touro('T-500')], '5000.00', null, 'r-9f'),
        ];
        foreach ($casos as $nome => $resposta) {
            $resposta->assertStatus(422);
            if (isset($frases[$nome])) {
                $resposta->assertJsonPath('mensagem', $frases[$nome]);
            }
            $this->assertSame($foto, $this->estado(), "a recusa '{$nome}' não deixa efeito");
        }

        $depoisDeHoje = $this->trocar([$a], [$this->touro()], '5000.00', $this->dia(-1), 'r-10');
        $depoisDeHoje->assertStatus(422);
        $depoisDeHoje->assertJsonPath('mensagem', 'A data não pode ser depois de hoje.');

        $doOutro = $this->trocar([$a, $deOutra->id], [$this->touro()], '5000.00', null, 'r-11');
        $inexistente = $this->trocar([$a, 987654], [$this->touro()], '5000.00', null, 'r-12');
        $doOutro->assertStatus(422);
        $this->assertSame($inexistente->json('mensagem'), $doOutro->json('mensagem'), 'o animal de outra fazenda e o que não existe dão a mesma resposta');
        $this->assertSame($foto, $this->estado(), 'tudo ou nada: nem o animal bom saiu');

        // o controle: o pedido certo, com os animais que sobraram, passa
        $this->trocar([$a, $b, $c], [$this->touro()], '5000.00', null, 'r-controle')->assertStatus(201);
    }

    public function test_o_dia_antes_da_chegada_ou_de_um_fato_ja_lancado_e_recusado_e_no_dia_passa(): void
    {
        [$novo, $pesado] = $this->garrotes(['2310.40', '2475.10']);
        app(PesagemService::class)->registrar($this->usuarioId, $this->fazenda, $pesado, 412.6, $this->dia(4), 'pesagem-antes');

        $antesDaChegada = $this->trocar([$novo], [$this->touro()], '5000.00', $this->dia(11), 'dia-1');
        $antesDoFato = $this->trocar([$pesado], [$this->touro('T-2')], '5000.00', $this->dia(5), 'dia-2');

        $antesDaChegada->assertStatus(422);
        $antesDaChegada->assertJsonPath('mensagem', "O garrote nº {$novo} chegou à fazenda em {$this->br($this->dia(10))}. A data não pode ser antes disso.");
        $antesDoFato->assertStatus(422);
        $antesDoFato->assertJsonPath('mensagem', "O garrote nº {$pesado} foi pesado em {$this->br($this->dia(4))}. A data não pode ser antes disso.");
        $this->assertSame(0, DB::table('trocas_animais')->count());
        $this->trocar([$novo], [$this->touro()], '5000.00', $this->dia(10), 'dia-3')->assertStatus(201); // no dia da chegada passa
        $this->trocar([$pesado], [$this->touro('T-2')], '5000.00', $this->dia(4), 'dia-4')->assertStatus(201); // no dia do fato passa
    }

    public function test_o_animal_trocado_nao_se_troca_de_novo_nem_se_vende_e_o_reenvio_devolve_a_mesma(): void
    {
        $garrotes = $this->garrotes(['2310.40', '2475.10']);
        $primeira = $this->trocar([$garrotes[0]], [$this->touro()], '5000.00', null, 'troca-a');
        $primeira->assertStatus(201);
        $foto = $this->estado();

        $reenvio = $this->trocar([$garrotes[0]], [$this->touro()], '5000.00', null, 'troca-a');
        $segunda = $this->trocar([$garrotes[0]], [$this->touro('T-9')], '5000.00', null, 'troca-b');

        $reenvio->assertSuccessful();
        $reenvio->assertJsonPath('reenvio_detectado', true);
        $this->assertSame($primeira->json('troca.id'), $reenvio->json('troca.id'));
        $segunda->assertStatus(422);
        $this->assertSame($foto, $this->estado());
        $this->assertSame(1, DB::table('trocas_animais')->count());
        $this->expectException(DomainException::class);
        app(VendaService::class)->registrar($this->usuarioId, $this->fazenda, [$garrotes[0]], 2900.0, $this->dia(0).' 09:00:00', 'venda-do-trocado');
    }

    public function test_so_dono_e_gerente_trocam_e_quem_nao_opera_a_fazenda_nao(): void
    {
        $garrotes = $this->garrotes(['2310.40', '2475.10']);
        $estranha = $this->umaSegundaPessoa('carla@fora.com', []);
        $gerente = $this->umaSegundaPessoa('diego@gerente.com', [$this->fazenda => 'gerente']);
        $corpo = fn (string $chave, array $saem) => [
            'fazenda_id' => $this->fazenda, 'contraparte' => 'João Batista', 'data' => $this->dia(2), 'animal_ids' => $saem,
            'grupos' => [$this->touro()], 'valor_combinado' => '5000.00', 'chave_idempotencia' => $chave,
        ];
        $foto = $this->estado();

        $this->comoPessoa($estranha)->postJson('/api/trocas', $corpo('estranha', [$garrotes[0]]))->assertStatus(422);
        $this->assertSame($foto, $this->estado());

        $this->comoPessoa($gerente)->postJson('/api/trocas', $corpo('gerente', [$garrotes[0]]))->assertStatus(201);
    }

    // ---- desfazer a troca (molde do desenho 1) -----------------------------------------------------------

    public function test_efeitos_exatos_de_desfazer_a_troca_e_a_lista_mostra_a_desfeita(): void
    {
        $garrotes = $this->garrotes(['2310.40', '2475.10', '2590.30']);
        $ultimo = (int) DB::table('animais')->max('id');
        $resposta = $this->trocar($garrotes, [$this->touro()], '7200.00', $this->dia(3), 'troca-desfazer');
        $troca = (int) $resposta->json('troca.id');
        $touro = $this->nascidosDepoisDe($ultimo)[0];
        $linhaDaTroca = (array) DB::table('trocas_animais')->where('id', $troca)->first();
        $contas = $this->contas();
        $eventos = $this->eventos();
        $total = DB::table('animais')->count();

        $this->auth()->getJson("/api/trocas?fazenda_id={$this->fazenda}")->assertOk()->assertJsonPath('trocas.0.desfeita', null);

        $desfeita = $this->desfazerTroca($troca, 'desfaz-1');

        $desfeita->assertStatus(201);
        $desfeita->assertJsonPath('reenvio_detectado', false);
        $voltaram = DB::table('animais')->whereIn('id', $garrotes)->orderBy('id')->get();
        $this->assertSame(['2310.40', '2475.10', '2590.30'], $voltaram->pluck('custo_aquisicao')->map(fn ($v) => $this->preco($v))->all());
        foreach ($voltaram as $animal) {
            $this->assertSame('ativo', $animal->status, 'os que saíram voltam ao rebanho');
            $this->assertNull($animal->data_saida);
        }
        $entrou = DB::table('animais')->where('id', $touro)->first();
        $this->assertSame('desfeito', $entrou->status);
        $this->assertSame($this->dia(0), substr((string) $entrou->data_saida, 0, 10));
        $this->assertSame('7200.00', $this->preco($entrou->custo_aquisicao), 'o custo não muda');
        $this->assertSame($linhaDaTroca, (array) DB::table('trocas_animais')->where('id', $troca)->first(), 'a troca não muda (INV-026)');
        $desfazer = DB::table('desfazeres')->sole();
        $this->assertSame('troca', $desfazer->tipo);
        $this->assertSame($troca, (int) $desfazer->registro_id);
        $this->assertSame($this->usuarioId, (int) $desfazer->usuario_id);
        $this->assertSame($total, DB::table('animais')->count());
        $this->assertSame($contas, $this->contas());
        $this->assertGreaterThan($eventos, $this->eventos());

        $lista = $this->auth()->getJson("/api/trocas?fazenda_id={$this->fazenda}")->assertOk();
        $lista->assertJsonPath('trocas.0.desfeita.em', $this->dia(0));
        $lista->assertJsonPath('trocas.0.desfeita.por', 'Bruno Costa');
    }

    public function test_a_pesagem_do_touro_segura_o_desfazer_com_a_frase_do_molde_e_nada_muda(): void
    {
        $garrotes = $this->garrotes(['2310.40', '2475.10']);
        $ultimo = (int) DB::table('animais')->max('id');
        $troca = (int) $this->trocar($garrotes, [$this->touro()], '5000.00', $this->dia(3), 'troca-pesagem')->json('troca.id');
        $touro = $this->nascidosDepoisDe($ultimo)[0];
        $pesagem = app(PesagemService::class)->registrar($this->usuarioId, $this->fazenda, $touro, 698.4, $this->dia(1), 'pesagem-touro')['pesagem'];
        $antes = $this->retrato();

        $resposta = $this->desfazerTroca($troca, 'desfaz-recusado');

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', "Não dá para desfazer: o touro nº {$touro} foi pesado em {$this->br($this->dia(1))}. Desfaça a pesagem antes.");
        $resposta->assertJsonPath('fato.tipo', 'pesagem');
        $resposta->assertJsonPath('fato.id', $pesagem->id);
        $resposta->assertJsonPath('fato.animal_id', $touro);
        $this->assertSame($antes, $this->retrato(), 'a recusa não muda nada');
        $this->assertSame(0, DB::table('desfazeres')->count());
        $this->assertSame(2, DB::table('animais')->whereIn('id', $garrotes)->where('status', 'trocado')->count());
    }

    public function test_a_venda_do_touro_e_o_fato_no_dia_da_chegada_tambem_seguram(): void
    {
        $garrotes = $this->garrotes(['2310.40', '2475.10', '2590.30', '2640.80']);
        $ultimo = (int) DB::table('animais')->max('id');
        $primeira = (int) $this->trocar([$garrotes[0], $garrotes[1]], [$this->touro()], '5000.00', $this->dia(3), 'troca-venda')->json('troca.id');
        $touroVendido = $this->nascidosDepoisDe($ultimo)[0];
        $ultimo = (int) DB::table('animais')->max('id');
        $segunda = (int) $this->trocar([$garrotes[2], $garrotes[3]], [$this->touro('T-77')], '6100.00', $this->dia(3), 'troca-no-dia')->json('troca.id');
        $touroPesado = $this->nascidosDepoisDe($ultimo)[0];
        $venda = app(VendaService::class)->registrar($this->usuarioId, $this->fazenda, [$touroVendido], 6900.0, $this->dia(1).' 10:00:00', 'venda-touro')['venda'];
        // LC4: o fato no mesmo dia da chegada segura (`>=`), como em todo desfazer da etapa 4
        app(PesagemService::class)->registrar($this->usuarioId, $this->fazenda, $touroPesado, 701.9, $this->dia(3), 'pesagem-no-dia');

        $porVenda = $this->desfazerTroca($primeira, 'desfaz-venda');
        $porPesagemNoDia = $this->desfazerTroca($segunda, 'desfaz-no-dia');

        $porVenda->assertStatus(422);
        $porVenda->assertJsonPath('mensagem', "Não dá para desfazer: o touro nº {$touroVendido} foi vendido em {$this->br($this->dia(1))}. Anule a venda antes.");
        $porVenda->assertJsonPath('fato.tipo', 'venda');
        $porVenda->assertJsonPath('fato.id', $venda->id);
        $porPesagemNoDia->assertStatus(422);
        $porPesagemNoDia->assertJsonPath('fato.tipo', 'pesagem');
        $this->assertSame(0, DB::table('desfazeres')->count());
    }

    public function test_controle_o_fato_de_outro_animal_nao_segura_o_desfazer(): void
    {
        $garrotes = $this->garrotes(['2310.40', '2475.10']);
        $outro = $this->animal(['sexo' => 'macho', 'categoria' => 'adulto']);
        $troca = (int) $this->trocar($garrotes, [$this->touro()], '5000.00', $this->dia(3), 'troca-controle')->json('troca.id');
        app(PesagemService::class)->registrar($this->usuarioId, $this->fazenda, $outro->id, 512.3, $this->dia(1), 'pesagem-do-outro');

        $this->desfazerTroca($troca)->assertStatus(201);

        $this->assertSame('ativo', DB::table('animais')->where('id', $outro->id)->value('status'));
    }

    public function test_a_segunda_vez_e_recusada_e_o_reenvio_devolve_o_mesmo(): void
    {
        $garrotes = $this->garrotes(['2310.40', '2475.10']);
        $troca = (int) $this->trocar($garrotes, [$this->touro()], '5000.00', $this->dia(3), 'troca-duas-vezes')->json('troca.id');
        $this->desfazerTroca($troca, 'desfaz-primeira')->assertStatus(201);
        $antes = $this->retrato();

        $reenvio = $this->desfazerTroca($troca, 'desfaz-primeira');
        $outra = $this->desfazerTroca($troca, 'desfaz-segunda');

        $reenvio->assertSuccessful();
        $reenvio->assertJsonPath('reenvio_detectado', true);
        $outra->assertStatus(422);
        $outra->assertJsonPath('mensagem', "Esta troca já foi desfeita em {$this->br($this->dia(0))}.");
        $this->assertSame($antes, $this->retrato());
        $this->assertSame(1, DB::table('desfazeres')->count());
    }

    public function test_o_animal_trocado_so_volta_pelo_desfazer_da_troca(): void
    {
        $garrotes = $this->garrotes(['2310.40', '2475.10']);
        $ultimo = (int) DB::table('animais')->max('id');
        $troca = (int) $this->trocar($garrotes, [$this->touro()], '5000.00', $this->dia(3), 'troca-guarda')->json('troca.id');
        $touro = $this->nascidosDepoisDe($ultimo)[0];

        try {
            Animal::findOrFail($garrotes[0])->update(['status' => 'ativo', 'data_saida' => null]);
            $this->fail('o animal trocado não reabre por um update');
        } catch (LogicException) {
            $this->assertSame('trocado', DB::table('animais')->where('id', $garrotes[0])->value('status'));
        }

        // enquanto a troca vale ela segura a compra de quem saiu (DE5); desfeita, quem saiu vende como qualquer animal do rebanho
        $this->desfazerCompra($this->compraDe($garrotes[0]), 'compra-segura')->assertStatus(422);
        $this->desfazerTroca($troca)->assertStatus(201);
        $venda = app(VendaService::class)->registrar($this->usuarioId, $this->fazenda, [$garrotes[0]], 2900.0, $this->dia(0).' 09:00:00', 'venda-depois')['venda'];
        $this->assertSame('vendido', DB::table('animais')->where('id', $garrotes[0])->value('status'));
        $this->assertNotNull($venda->id);

        $this->expectException(LogicException::class);
        Animal::findOrFail($touro)->update(['status' => 'ativo', 'data_saida' => null]); // o que entrou fica fechado de vez
    }

    // ---- o acesso (DE13) ------------------------------------------------------------------------------

    public function test_so_quem_opera_a_fazenda_desfaz_e_a_troca_de_outra_fazenda_e_a_que_nao_existe_dao_a_mesma_recusa(): void
    {
        $garrotes = $this->garrotes(['2310.40', '2475.10']);
        $troca = (int) $this->trocar($garrotes, [$this->touro()], '5000.00', $this->dia(3), 'troca-acesso')->json('troca.id');
        $vizinha = $this->outraFazenda();
        $dono = $this->umaSegundaPessoa('felipe@vizinha.com', [$vizinha => 'dono']);
        $estranha = $this->umaSegundaPessoa('elisa@fora.com', []);
        $antes = $this->retrato();

        $inexistente = $this->comoPessoa($dono)->postJson('/api/trocas/987654/desfazer', ['fazenda_id' => $vizinha, 'chave_idempotencia' => 'd-1']);
        $dela = $this->comoPessoa($dono)->postJson("/api/trocas/{$troca}/desfazer", ['fazenda_id' => $vizinha, 'chave_idempotencia' => 'd-2']);
        $semPapel = $this->comoPessoa($estranha)->postJson("/api/trocas/{$troca}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'd-3']);
        $listaDoEstranho = $this->comoPessoa($estranha)->getJson("/api/trocas?fazenda_id={$this->fazenda}");

        $inexistente->assertStatus(422);
        $dela->assertStatus(422);
        $this->assertSame($inexistente->json('mensagem'), $dela->json('mensagem'), 'a troca de outra fazenda e a que não existe dão a mesma resposta');
        $semPapel->assertStatus(422);
        $listaDoEstranho->assertStatus(422);
        $this->assertSame($antes, $this->retrato());
        $this->auth()->getJson("/api/trocas?fazenda_id={$vizinha}")->assertStatus(422); // a lista de outra fazenda não abre
        $this->desfazerTroca($troca, 'd-controle')->assertStatus(201); // o controle: o dono da fazenda pode
    }

    public function test_o_parto_da_vaca_que_entrou_na_troca_segura_o_desfazer_e_o_nascimento_desfeito_solta(): void
    {
        $garrotes = $this->garrotes(['2310.40', '2475.10']);
        $ultimo = (int) DB::table('animais')->max('id');
        $vaca = ['quantidade' => 1, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Gir'];
        $troca = (int) $this->trocar($garrotes, [$vaca], '4700.00', $this->dia(4), 'troca-vaca')->json('troca.id');
        $entrou = $this->nascidosDepoisDe($ultimo)[0];
        $nascimento = app(NascimentoService::class)->registrar($this->usuarioId, $this->fazenda, [['sexo' => 'macho', 'mae_id' => $entrou]], $this->dia(1), 'parto-da-troca')['nascimento'];
        $bezerro = (int) $nascimento->animal_ids[0];
        $antes = $this->retrato();

        $resposta = $this->desfazerTroca($troca, 'desfaz-recusado');

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', "Não dá para desfazer: a vaca nº {$entrou} teve um parto em {$this->br($this->dia(1))}. Desfaça o nascimento antes.");
        $resposta->assertJsonPath('fato.tipo', 'nascimento');
        $resposta->assertJsonPath('fato.id', $bezerro);
        $resposta->assertJsonPath('fato.animal_id', $entrou);
        $this->assertSame($antes, $this->retrato(), 'a recusa não muda nada');
        $this->assertSame(0, DB::table('desfazeres')->count());
        $this->assertSame(2, DB::table('animais')->whereIn('id', $garrotes)->where('status', 'trocado')->count());

        // controle: com o nascimento desfeito, a troca se desfaz
        app(DesfazerNascimentoService::class)->desfazer($this->usuarioId, $this->fazenda, $nascimento->id, 'desfaz-parto-da-troca');
        $this->desfazerTroca($troca, 'desfaz-depois-do-parto')->assertStatus(201);
    }
}
