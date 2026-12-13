<?php

namespace Tests\Feature\VerticalMorte;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Services\Desfazer\DesfazerMorteService;
use App\Services\FichaDoAnimal;
use App\Services\LoteService;
use App\Services\MorteService;
use App\Services\ProtocoloReprodutivoService;
use App\Services\ReclassificacaoCategoriaService;
use App\Services\ReclassificacaoFinalidadeService;
use App\Services\VoltaAoRebanhoService;
use App\Support\Rebanho\FraseDoFato;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\PreparaRebanhoDoPacote2;
use Tests\TestCase;

/**
 * Etapa 4, pacote 2 (RB3, desenho 7, INV-012, INV-038, INV-072, DE4, DE7): morte ou sumiço, a volta do animal que sumiu e o
 * desfazer da morte. Escrito antes do código (E4-A2.02), tem de falhar no código de hoje.
 *
 * Contrato escolhido (a E4-A2.07 segue):
 *  - `MorteService::registrar($usuarioId, $fazendaId, array $animalIds, string $causa, string $dia, string $chave,
 *    string $tipo = 'morte', ?string $observacao = null, ?string $causaOutra = null)`: o que já existe continua valendo e o
 *    `tipo` (`morte` ou `sumico`), a observação e o texto da causa "outra" entram no fim. Morreu: a causa é uma da lista
 *    (doença, acidente, parto, picada de cobra, raio, desconhecida) ou `outra` com o texto em `causaOutra` (que é o que se grava
 *    em `causa`); sumiu: `desaparecido` ou `roubado`. O animal vira `morto` ou `sumido`, com `data_saida` no dia, e fica no lote
 *    e no piquete.
 *  - `VoltaAoRebanhoService::voltar($usuarioId, $fazendaId, $animalId, string $dia, string $chave)`: devolve `reenvio_detectado`
 *    e `volta` (a linha de `voltas_ao_rebanho`). Só vale para o animal `sumido`.
 *  - `DesfazerMorteService::desfazer($usuarioId, $fazendaId, $morteId, $chave, ?$motivo)`: desfaz o registro de morte inteiro
 *    (todos os animais dele), tipo `morte` em `desfazeres`.
 */
class MorteOuSumicoTest extends TestCase
{
    use PreparaRebanhoDoPacote2;
    use RefreshDatabase;

    private MorteService $mortes;

    private int $acude;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
        $this->mortes = app(MorteService::class);
        $this->acude = $this->piquete('Açude');
    }

    private function vaca(float $custo, array $extra = []): int
    {
        return $this->animal($extra + ['custo_aquisicao' => $custo, 'piquete_id' => $this->acude])->id;
    }

    /** @param list<int> $ids */
    private function sair(array $ids, string $causa, ?string $dia = null, string $chave = 'saida-1', string $tipo = 'morte', ?string $observacao = null, ?string $causaOutra = null): array
    {
        return $this->mortes->registrar($this->bruno, $this->fazenda, $ids, $causa, $dia ?? $this->hoje(), $chave, $tipo, $observacao, $causaOutra);
    }

    private function animalDb(int $id): object
    {
        return DB::table('animais')->where('id', $id)->first();
    }

    // ---- morreu ----------------------------------------------------------------------------

    public function test_tres_vacas_morrem_de_raio_no_mesmo_dia(): void
    {
        $lote = app(LoteService::class);
        $ids = [$this->vaca(3120.0), $this->vaca(2875.5), $this->vaca(4410.0)];
        $loteId = $lote->criar($this->bruno, $this->fazenda, 'Vacas do Açude', $ids, 'lote-1')['lote']->id;
        $dia = $this->dia(-4);
        $antes = $this->retrato();

        $r = $this->sair($ids, 'raio', $dia, 'raio-1', 'morte', 'Na cerca do piquete Açude');

        $this->assertFalse($r['reenvio_detectado']);
        foreach ($ids as $id) {
            $a = $this->animalDb($id);
            $this->assertSame('morto', $a->status);
            $this->assertSame($dia, $this->diaDe($a->data_saida));
            $this->assertSame($this->acude, (int) $a->piquete_id, 'guarda o piquete');
            $this->assertSame($loteId, (int) $a->lote_id, 'guarda o lote');
        }
        $this->assertEquals([3120.0, 2875.5, 4410.0], DB::table('animais')->whereIn('id', $ids)->orderBy('id')->pluck('custo_aquisicao')->map(fn ($c) => (float) $c)->all(), 'o custo não muda');
        $linha = DB::table('mortes')->sole();
        $this->assertSame('morte', $linha->tipo);
        $this->assertSame('raio', $linha->causa);
        $this->assertSame('Na cerca do piquete Açude', $linha->observacao);
        $this->assertSame($ids, array_map('intval', json_decode($linha->animal_ids, true)));
        $this->assertSame($this->bruno, (int) $this->eventos('morte_registrada')->sole()->usuario_id);
        $this->assertSame(0, DB::table('animais')->where('lote_id', $loteId)->where('status', 'ativo')->count(), 'o lote só conta os ativos');
        $this->assertSame($antes['mortes'] + 1, $this->retrato()['mortes']);
    }

    /** @return array<string, array{string}> */
    public static function asCausasDaLista(): array
    {
        return array_combine(
            ['doença', 'acidente', 'parto', 'picada de cobra', 'raio', 'desconhecida'],
            array_map(fn ($c) => [$c], ['doença', 'acidente', 'parto', 'picada de cobra', 'raio', 'desconhecida'])
        );
    }

    #[DataProvider('asCausasDaLista')]
    public function test_cada_causa_da_lista_vale(string $causa): void
    {
        $id = $this->vaca(2500.0);

        $this->sair([$id], $causa, null, 'causa-'.md5($causa));

        $this->assertSame($causa, DB::table('mortes')->sole()->causa);
        $this->assertSame('morto', $this->animalDb($id)->status);
    }

    /** LC2.16: "outra" grava em `causa` o texto digitado (sem espaços nas pontas); sem texto, recusa. */
    public function test_a_causa_outra_grava_o_texto_e_sem_texto_e_recusada(): void
    {
        $id = $this->vaca(2500.0);
        $antes = $this->retrato();

        $this->recusado(fn () => $this->sair([$id], 'outra', null, 'outra-vazia'), 'Escreva a causa.');
        $this->recusado(fn () => $this->sair([$id], 'outra', null, 'outra-espacos', causaOutra: '   '), 'Escreva a causa.');
        $this->recusado(fn () => $this->sair([$id], 'outra', null, 'outra-longa', causaOutra: str_repeat('a', 121)), 'A causa tem no máximo 120 letras e números.');
        $this->assertSame($antes, $this->retrato());

        $this->sair([$id], 'outra', null, 'outra-ok', causaOutra: 'Intoxicação por planta');
        $this->assertSame('Intoxicação por planta', DB::table('mortes')->sole()->causa);
    }

    /** LC2.16: a causa fora da lista (RB3) e a do outro tipo são recusadas, com as frases da FR1. */
    public function test_causa_fora_da_lista_e_causa_do_outro_tipo_sao_recusadas(): void
    {
        $id = $this->vaca(2500.0);
        $antes = $this->retrato();

        $this->recusado(fn () => $this->sair([$id], 'abate', null, 'c-1'), "Escolha a causa da lista ou 'Outra'.");
        $this->recusado(fn () => $this->sair([$id], '', null, 'c-2'), "Escolha a causa da lista ou 'Outra'.");
        $this->recusado(fn () => $this->sair([$id], 'desaparecido', null, 'c-3', 'morte'), "Escolha a causa da lista ou 'Outra'.");
        $this->recusado(fn () => $this->sair([$id], 'raio', null, 'c-4', 'sumico'), 'Escolha se o animal desapareceu ou foi roubado.');

        $this->assertSame($antes, $this->retrato());
    }

    // ---- sumiu -----------------------------------------------------------------------------

    public function test_o_garrote_que_sumiu_fica_sumido_e_o_roubado_tambem(): void
    {
        $desaparecido = $this->vaca(2210.0, ['sexo' => 'macho', 'categoria' => 'jovem']);
        $roubado = $this->vaca(2330.0, ['sexo' => 'macho', 'categoria' => 'jovem']);
        $dia = $this->dia(-7);

        $this->sair([$desaparecido], 'desaparecido', $dia, 'sumiu-1', 'sumico');
        $this->sair([$roubado], 'roubado', $this->dia(-5), 'sumiu-2', 'sumico');

        $a = $this->animalDb($desaparecido);
        $this->assertSame('sumido', $a->status);
        $this->assertSame($dia, $this->diaDe($a->data_saida));
        $this->assertSame($this->acude, (int) $a->piquete_id);
        $this->assertSame('sumido', $this->animalDb($roubado)->status);
        $this->assertSame(['sumico', 'sumico'], DB::table('mortes')->orderBy('id')->pluck('tipo')->all());
        $this->assertSame(['desaparecido', 'roubado'], DB::table('mortes')->orderBy('id')->pluck('causa')->all());
    }

    // ---- as recusas da saída ---------------------------------------------------------------

    public function test_um_animal_que_nao_esta_ativo_recusa_e_ninguem_sai(): void
    {
        $bom = $this->vaca(3000.0);
        $vendido = $this->vaca(2900.0, ['status' => 'vendido', 'data_saida' => $this->dia(-9)]);
        $antes = $this->retrato();

        $this->recusado(fn () => $this->sair([$bom, $vendido], 'raio'));

        $this->assertSame($antes, $this->retrato());
    }

    public function test_o_dia_antes_da_chegada_e_o_de_amanha_recusam_com_a_frase(): void
    {
        $nova = $this->vaca(3000.0, ['data_entrada' => $this->dia(-3)]);
        $antes = $this->retrato();

        $this->recusado(fn () => $this->sair([$nova], 'raio', $this->dia(-5), 'ant'), "A vaca nº {$nova} chegou à fazenda em {$this->br($this->dia(-3))}. A data não pode ser antes disso.");
        $this->recusado(fn () => $this->sair([$nova], 'raio', $this->dia(1), 'fut'), 'A data não pode ser depois de hoje.');

        $this->assertSame($antes, $this->retrato());
    }

    public function test_a_saida_de_outra_fazenda_e_recusada(): void
    {
        $outra = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        $alheia = Animal::create(['fazenda_id' => $outra, 'custo_aquisicao' => 1500, 'status' => 'ativo', 'sexo' => 'femea', 'categoria' => 'adulto']);
        $antes = $this->retrato();

        $this->recusado(fn () => $this->sair([$alheia->id], 'raio'));

        $this->assertSame($antes, $this->retrato());
    }

    // ---- o protocolo (FD1) e a ficha -------------------------------------------------------

    private function protocolo(int $vaca): int
    {
        return app(ProtocoloReprodutivoService::class)->iniciar($this->bruno, $this->fazenda, [$vaca], $this->dia(-8).' 08:00:00', 'prot-'.$vaca)['protocolo']->id;
    }

    private function etapasFechadas(int $protocolo): int
    {
        return DB::table('etapas_protocolo')->where('protocolo_reprodutivo_id', $protocolo)->whereNotNull('nao_feita_em')->count();
    }

    public function test_o_sumico_fecha_o_protocolo_e_a_volta_reabre(): void
    {
        $vaca = $this->vaca(3000.0);
        $protocolo = $this->protocolo($vaca);
        $this->sair([$vaca], 'desaparecido', $this->dia(-3), 'sumiu-p', 'sumico');
        $this->assertSame(2, $this->etapasFechadas($protocolo), 'prostaglandina e retirada_ia ficam não feitas');
        $this->assertNotNull(DB::table('protocolos_reprodutivos')->where('id', $protocolo)->value('interrompido_em'));

        app(VoltaAoRebanhoService::class)->voltar($this->bruno, $this->fazenda, $vaca, $this->dia(-1), 'volta-p');

        $this->assertSame(0, $this->etapasFechadas($protocolo));
        $this->assertNull(DB::table('protocolos_reprodutivos')->where('id', $protocolo)->value('interrompido_em'));
        $this->assertSame(0, DB::table('etapas_protocolo')->where('protocolo_reprodutivo_id', $protocolo)->whereNotNull('saida_tipo')->count());
    }

    // ---- a volta ---------------------------------------------------------------------------

    private function sumir(int $id, int $dias = -6, string $chave = 'sumiu'): int
    {
        return (int) $this->sair([$id], 'desaparecido', $this->dia($dias), $chave, 'sumico')['morte']->id;
    }

    private function voltar(int $id, ?string $dia = null, string $chave = 'volta-1'): array
    {
        return app(VoltaAoRebanhoService::class)->voltar($this->bruno, $this->fazenda, $id, $dia ?? $this->hoje(), $chave);
    }

    public function test_o_animal_voltou_ao_rebanho_ao_ultimo_piquete_sem_a_data_de_saida(): void
    {
        $garrote = $this->vaca(2460.0, ['sexo' => 'macho', 'categoria' => 'jovem']);
        $lote = app(LoteService::class)->criar($this->bruno, $this->fazenda, 'Garrotes', [$garrote], 'lote-g')['lote']->id;
        $morte = $this->sumir($garrote, -9);
        $linhaAntes = (array) DB::table('mortes')->where('id', $morte)->first();
        $this->assertSame(0, DB::table('animais')->where('lote_id', $lote)->where('status', 'ativo')->count());
        $dia = $this->dia(-2);

        $r = $this->voltar($garrote, $dia, 'volta-g');

        $this->assertFalse($r['reenvio_detectado']);
        $a = $this->animalDb($garrote);
        $this->assertSame('ativo', $a->status);
        $this->assertNull($a->data_saida, 'sem a data de saída (INV-012)');
        $this->assertSame($this->acude, (int) $a->piquete_id, 'ao último piquete');
        $this->assertSame($lote, (int) $a->lote_id);
        $this->assertEquals(2460, $a->custo_aquisicao);
        $this->assertSame(1, DB::table('animais')->where('lote_id', $lote)->where('status', 'ativo')->count());

        $volta = DB::table('voltas_ao_rebanho')->sole();
        $this->assertSame($garrote, (int) $volta->animal_id);
        $this->assertSame($morte, (int) $volta->morte_id);
        $this->assertSame($dia, $this->diaDe($volta->dia));
        $this->assertSame($this->bruno, (int) $volta->usuario_id);
        $this->assertSame($this->bruno, (int) $this->eventos('animal_voltou')->sole()->usuario_id);
        $this->assertSame($linhaAntes, (array) DB::table('mortes')->where('id', $morte)->first(), 'o sumiço não muda: é fato (INV-026)');
    }

    /** LC2.1: os itens da ficha `sumiu` e `voltou` (LC2.2). */
    public function test_o_historico_guarda_os_dois_fatos_o_sumico_e_a_volta(): void
    {
        $garrote = $this->vaca(2460.0, ['sexo' => 'macho', 'categoria' => 'jovem']);
        $this->sumir($garrote, -9);
        $this->voltar($garrote, $this->dia(-2), 'volta-h');

        $historico = collect(app(FichaDoAnimal::class)->de($this->bruno, $this->fazenda, $garrote)['historico']);

        $this->assertSame($this->dia(-9), $historico->firstWhere('tipo', 'sumiu')['data']);
        $this->assertSame($this->dia(-2), $historico->firstWhere('tipo', 'voltou')['data']);
    }

    public function test_so_volta_o_que_sumiu_um_de_tres_e_o_resto_continua_sumido(): void
    {
        $ids = [$this->vaca(2100.0), $this->vaca(2200.0), $this->vaca(2300.0)];
        $this->sair($ids, 'roubado', $this->dia(-6), 'tres-sumiram', 'sumico');

        $this->voltar($ids[1]);

        $this->assertSame(['sumido', 'ativo', 'sumido'], array_map(fn ($id) => $this->animalDb($id)->status, $ids));
    }

    /** LC2.17: as frases das recusas da volta são as da FR1 (o morto com o dia da morte; o ativo; o dia antes do sumiço). */
    public function test_a_volta_recusa_o_morto_o_ativo_o_dia_antes_do_sumico_e_o_de_amanha(): void
    {
        $morto = $this->vaca(2000.0);
        $this->sair([$morto], 'raio', $this->dia(-5), 'morreu');
        $ativo = $this->vaca(2010.0);
        $sumido = $this->vaca(2020.0);
        $this->sumir($sumido, -5, 'sumiu-r');
        $antes = $this->retrato();

        $this->recusado(fn () => $this->voltar($morto, null, 'v-morto'), "A vaca nº {$morto} morreu em {$this->br($this->dia(-5))}. Se foi engano, use 'Desfazer: foi engano'.");
        $this->recusado(fn () => $this->voltar($ativo, null, 'v-ativo'), "A vaca nº {$ativo} está no rebanho.");
        $this->recusado(fn () => $this->voltar($sumido, $this->dia(-7), 'v-antes'), "A vaca nº {$sumido} sumiu em {$this->br($this->dia(-5))}. A data não pode ser antes disso.");
        $this->recusado(fn () => $this->voltar($sumido, $this->dia(1), 'v-amanha'), 'A data não pode ser depois de hoje.');

        $this->assertSame($antes, $this->retrato());
        $this->voltar($sumido, $this->dia(-5), 'v-no-dia'); // controle: o dia do sumiço passa
        $this->assertSame('ativo', $this->animalDb($sumido)->status);
    }

    // ---- o intervalo do sumiço (INV-072, LC2.17) --------------------------------------------

    public function test_depois_da_volta_o_fato_com_dia_entre_o_sumico_e_a_volta_e_recusado(): void
    {
        $garrote = $this->vaca(2460.0, ['sexo' => 'macho', 'categoria' => 'jovem', 'finalidade' => 'engorda']);
        $this->sumir($garrote, -9, 'sumiu-i');
        $this->voltar($garrote, $this->dia(-2), 'volta-i');
        $antes = $this->retrato();
        $categorias = app(ReclassificacaoCategoriaService::class);
        $finalidades = app(ReclassificacaoFinalidadeService::class);

        // a frase da FR1, com o dia do sumiço e o da volta
        $frase = "O garrote nº {$garrote} estava sumido de {$this->br($this->dia(-9))} a {$this->br($this->dia(-2))}. A data não pode ser nesse intervalo.";
        $this->recusado(fn () => $categorias->registrar($this->bruno, $this->fazenda, [$garrote], 'adulto', 'int-1', $this->dia(-5)), $frase);
        $this->recusado(fn () => $finalidades->registrar($this->bruno, $this->fazenda, [$garrote], 'cria', 'int-2', $this->dia(-8)), $frase);
        $this->recusado(fn () => $categorias->registrar($this->bruno, $this->fazenda, [$garrote], 'adulto', 'int-3', $this->dia(-3)), $frase);
        $this->assertSame($antes, $this->retrato());
        $this->assertSame('jovem', $this->animalDb($garrote)->categoria);

        // controles: o dia do sumiço, o da volta e o depois passam
        $categorias->registrar($this->bruno, $this->fazenda, [$garrote], 'adulto', 'int-ok-1', $this->dia(-9));
        $finalidades->registrar($this->bruno, $this->fazenda, [$garrote], 'cria', 'int-ok-2', $this->dia(-2));
        $this->assertSame('adulto', $this->animalDb($garrote)->categoria);
        $this->assertSame('cria', $this->animalDb($garrote)->finalidade);
    }

    /** FR1 no feminino: "sumida" e "Registre a volta dela antes."; o macho, "sumido" e "dele" (o controle). */
    public function test_as_frases_do_sumico_concordam_com_o_sexo_do_animal(): void
    {
        $novilha = $this->vaca(2470.0, ['sexo' => 'femea', 'categoria' => 'jovem']);
        $garrote = $this->vaca(2480.0, ['sexo' => 'macho', 'categoria' => 'jovem']);
        foreach ([$novilha, $garrote] as $i => $id) {
            $this->sumir($id, -9, "sumiu-g-{$i}");
            $this->voltar($id, $this->dia(-2), "volta-g-{$i}");
        }
        $categorias = app(ReclassificacaoCategoriaService::class);

        $this->recusado(fn () => $categorias->registrar($this->bruno, $this->fazenda, [$novilha], 'adulto', 'g-1', $this->dia(-5)), "A novilha nº {$novilha} estava sumida de {$this->br($this->dia(-9))} a {$this->br($this->dia(-2))}. A data não pode ser nesse intervalo.");
        $this->recusado(fn () => $categorias->registrar($this->bruno, $this->fazenda, [$garrote], 'adulto', 'g-2', $this->dia(-5)), "O garrote nº {$garrote} estava sumido de {$this->br($this->dia(-9))} a {$this->br($this->dia(-2))}. A data não pode ser nesse intervalo.");

        $sumico = fn (int $id) => ['tipo' => 'sumico', 'id' => 1, 'animal_id' => $id, 'data' => $this->dia(-1)];
        $this->assertSame("A novilha nº {$novilha} sumiu em {$this->br($this->dia(-1))}. Registre a volta dela antes.", $this->semOComecoDaSaida(FraseDoFato::de($sumico($novilha))));
        $this->assertSame("O garrote nº {$garrote} sumiu em {$this->br($this->dia(-1))}. Registre a volta dele antes.", $this->semOComecoDaSaida(FraseDoFato::de($sumico($garrote))));
    }

    private function semOComecoDaSaida(string $frase): string
    {
        return ucfirst(str_replace('Não dá para desfazer: ', '', $frase));
    }

    public function test_depois_da_volta_a_saida_com_dia_antes_da_volta_e_recusada_e_o_dia_da_volta_passa(): void
    {
        $garrote = $this->vaca(2460.0, ['sexo' => 'macho', 'categoria' => 'jovem']);
        $this->sumir($garrote, -9, 'sumiu-s');
        $this->voltar($garrote, $this->dia(-2), 'volta-s');
        $antes = $this->retrato();

        $mensagem = $this->recusado(fn () => $this->sair([$garrote], 'raio', $this->dia(-4), 'saida-antes'));
        $this->assertStringContainsString("voltou ao rebanho em {$this->br($this->dia(-2))}", $mensagem);
        $this->recusado(fn () => $this->sair([$garrote], 'desaparecido', $this->dia(-5), 'sumico-antes', 'sumico'));
        $this->assertSame($antes, $this->retrato());
        $this->assertSame('ativo', $this->animalDb($garrote)->status);

        $this->sair([$garrote], 'raio', $this->dia(-2), 'saida-no-dia-da-volta'); // controle
        $this->assertSame('morto', $this->animalDb($garrote)->status);
    }

    // ---- o brinco na volta (RB6, LC2.6) ------------------------------------------------------

    public function test_a_volta_do_sumido_recusa_o_brinco_que_ja_e_de_outro_ativo_e_sem_o_brinco_volta(): void
    {
        $sumido = $this->vaca(2460.0, ['identificacao' => '4471']);
        $this->sumir($sumido, -9, 'sumiu-b');
        // o brinco do sumido ficou livre (só ativo ocupa), e outro animal o tomou
        $outro = $this->vaca(2310.0, ['identificacao' => '4471']);
        $antes = $this->retrato();

        $this->recusado(fn () => $this->voltar($sumido, $this->dia(-2), 'volta-b'), "A vaca nº {$sumido} volta com o brinco 4471, que já é da vaca nº {$outro}. Corrija o brinco de uma delas antes.");

        $this->assertSame($antes, $this->retrato());
        $this->assertSame('sumido', $this->animalDb($sumido)->status);
        $this->assertSame('4471', $this->animalDb($sumido)->identificacao, 'voltar sem o brinco apagaria um dado');
        $this->assertSame('ativo', $this->animalDb($outro)->status);

        // controle: libera o brinco (o outro sai) e o sumido volta com ele
        DB::table('animais')->where('id', $outro)->update(['status' => 'vendido', 'data_saida' => $this->dia(-1)]);
        $this->voltar($sumido, $this->dia(-2), 'volta-b-ok');
        $this->assertSame('ativo', $this->animalDb($sumido)->status);
        $this->assertSame('4471', $this->animalDb($sumido)->identificacao);
    }

    public function test_desfazer_a_morte_recusa_o_brinco_que_ja_e_de_outro_ativo_e_sem_o_brinco_desfaz(): void
    {
        $morto = $this->vaca(2460.0, ['identificacao' => '5532']);
        $morte = (int) $this->sair([$morto], 'raio', $this->dia(-4), 'm-b')['morte']->id;
        $outro = $this->vaca(2310.0, ['identificacao' => '5532']);
        $antes = $this->retrato();

        $this->recusado(fn () => $this->desfazer($morte, 'desfaz-b'));

        $this->assertSame($antes, $this->retrato());
        $this->assertSame('morto', $this->animalDb($morto)->status);
        $this->assertSame('5532', $this->animalDb($morto)->identificacao);

        DB::table('animais')->where('id', $outro)->update(['status' => 'vendido', 'data_saida' => $this->dia(-1)]);
        $this->desfazer($morte, 'desfaz-b-ok'); // controle
        $this->assertSame('ativo', $this->animalDb($morto)->status);
    }

    public function test_voltar_duas_vezes_com_chaves_diferentes_da_uma_volta_so_e_o_reenvio_devolve_a_mesma(): void
    {
        $id = $this->vaca(2020.0);
        $this->sumir($id);
        $primeira = $this->voltar($id, null, 'mesma');
        $antes = $this->retrato();

        $reenvio = $this->voltar($id, null, 'mesma');
        $this->recusado(fn () => $this->voltar($id, null, 'outra'));

        $this->assertTrue($reenvio['reenvio_detectado']);
        $this->assertSame($primeira['volta']->id, $reenvio['volta']->id);
        $this->assertSame($antes, $this->retrato());
        $this->assertSame(1, DB::table('voltas_ao_rebanho')->count());
    }

    /** LC2.4: o piquete arquivado, com o verbo trocado ("... que está arquivado: reative o ... antes de confirmar a volta."). */
    public function test_a_volta_a_um_piquete_arquivado_recusa_sem_efeito(): void
    {
        $id = $this->vaca(2020.0);
        $this->sumir($id);
        DB::table('piquetes')->where('id', $this->acude)->update(['arquivado_em' => now()]);
        $antes = $this->retrato();

        $mensagem = $this->recusado(fn () => $this->voltar($id));

        $this->assertStringContainsString('arquivado', $mensagem);
        $this->assertSame($antes, $this->retrato());
    }

    public function test_o_animal_pode_sumir_de_novo_depois_de_voltar(): void
    {
        $id = $this->vaca(2020.0);
        $this->sumir($id, -8, 'sumiu-1');
        $this->voltar($id, $this->dia(-6), 'volta-1');

        $this->sair([$id], 'roubado', $this->dia(-3), 'sumiu-2', 'sumico');

        $this->assertSame('sumido', $this->animalDb($id)->status);
        $this->assertSame(2, DB::table('mortes')->count());
        $this->assertSame(1, DB::table('voltas_ao_rebanho')->count());
    }

    // ---- desfazer: foi engano --------------------------------------------------------------

    private function desfazer(int $morte, string $chave = 'desfaz-1', ?string $motivo = null): array
    {
        return app(DesfazerMorteService::class)->desfazer($this->bruno, $this->fazenda, $morte, $chave, $motivo);
    }

    public function test_desfazer_a_morte_devolve_as_tres_vacas_ao_rebanho_e_ao_piquete(): void
    {
        $ids = [$this->vaca(3120.0), $this->vaca(2875.5), $this->vaca(4410.0)];
        $protocolo = $this->protocolo($ids[0]);
        $r = $this->sair($ids, 'raio', $this->dia(-4), 'raio-d');
        $morte = (int) $r['morte']->id;
        $linhaAntes = (array) DB::table('mortes')->where('id', $morte)->first();
        $this->assertSame(2, $this->etapasFechadas($protocolo));
        $antes = $this->retrato();

        $resposta = $this->desfazer($morte, 'desfaz-morte', 'foi engano');

        $this->assertFalse($resposta['reenvio_detectado']);
        foreach ($ids as $id) {
            $a = $this->animalDb($id);
            $this->assertSame('ativo', $a->status);
            $this->assertNull($a->data_saida);
            $this->assertSame($this->acude, (int) $a->piquete_id);
        }
        $this->assertEquals([3120.0, 2875.5, 4410.0], DB::table('animais')->whereIn('id', $ids)->orderBy('id')->pluck('custo_aquisicao')->map(fn ($c) => (float) $c)->all());
        $linha = DB::table('desfazeres')->sole();
        $this->assertSame('morte', $linha->tipo);
        $this->assertSame($morte, (int) $linha->registro_id);
        $this->assertSame(1, (int) $linha->ocorrencia);
        $this->assertSame('foi engano', $linha->motivo);
        $this->assertSame($this->bruno, (int) $this->eventos('morte_desfeita')->sole()->usuario_id);
        $this->assertSame($linhaAntes, (array) DB::table('mortes')->where('id', $morte)->first(), 'a morte não muda (INV-026)');
        $this->assertSame(0, $this->etapasFechadas($protocolo), 'o desfazer da saída reabre o protocolo (DE7)');
        $this->assertSame($antes['mortes'], $this->retrato()['mortes']);
        $this->assertSame($antes['desfazeres'] + 1, $this->retrato()['desfazeres']);
    }

    /** LC2.2: a morte fica no histórico com `morreu` e `morte_desfeita` (RB3: o histórico guarda os dois fatos). */
    public function test_o_historico_guarda_a_morte_e_o_desfazer(): void
    {
        $id = $this->vaca(3000.0);
        $morte = (int) $this->sair([$id], 'acidente', $this->dia(-4), 'm-h')['morte']->id;
        $this->desfazer($morte);

        $historico = collect(app(FichaDoAnimal::class)->de($this->bruno, $this->fazenda, $id)['historico']);

        $this->assertSame($this->dia(-4), $historico->firstWhere('tipo', 'morreu')['data']);
        $this->assertSame($this->hoje(), $historico->firstWhere('tipo', 'morte_desfeita')['data']);
    }

    public function test_depois_do_desfazer_a_vaca_pode_morrer_de_novo_com_outro_registro(): void
    {
        $id = $this->vaca(3000.0);
        $morte = (int) $this->sair([$id], 'raio', $this->dia(-4), 'm-1')['morte']->id;
        $this->desfazer($morte);

        $this->sair([$id], 'doença', $this->dia(-1), 'm-2');

        $this->assertSame('morto', $this->animalDb($id)->status);
        $this->assertSame(2, DB::table('mortes')->count());
        $this->assertSame(1, DB::table('desfazeres')->count());
    }

    /** LC2.18: o sumiço não se desfaz por "foi engano": o sumido volta pelo "O animal voltou" (a frase da FR1). */
    public function test_desfazer_a_morte_recusa_o_sumico(): void
    {
        $id = $this->vaca(3000.0);
        $morte = $this->sumir($id);
        $antes = $this->retrato();

        $this->recusado(fn () => $this->desfazer($morte), "O sumiço não se desfaz: quando o animal aparecer, use 'O animal voltou'.");

        $this->assertSame($antes, $this->retrato());
    }

    public function test_desfazer_duas_vezes_e_recusado_e_o_reenvio_devolve_o_mesmo(): void
    {
        $id = $this->vaca(3000.0);
        $morte = (int) $this->sair([$id], 'raio', null, 'm-d2')['morte']->id;
        $primeiro = $this->desfazer($morte, 'mesma');
        $antes = $this->retrato();

        $reenvio = $this->desfazer($morte, 'mesma');
        $mensagem = $this->recusado(fn () => $this->desfazer($morte, 'outra'));

        $this->assertTrue($reenvio['reenvio_detectado']);
        $this->assertSame($primeiro['desfazer']->id, $reenvio['desfazer']->id);
        $this->assertStringContainsString('já foi desfeita', $mensagem);
        $this->assertSame($antes, $this->retrato());
    }

    /** LC2.4: o piquete arquivado no desfazer da morte ("... antes de desfazer a morte."). */
    public function test_desfazer_a_morte_com_o_piquete_arquivado_recusa_sem_efeito(): void
    {
        $id = $this->vaca(3000.0);
        $morte = (int) $this->sair([$id], 'raio')['morte']->id;
        DB::table('piquetes')->where('id', $this->acude)->update(['arquivado_em' => now()]);
        $antes = $this->retrato();

        $mensagem = $this->recusado(fn () => $this->desfazer($morte));

        $this->assertStringContainsString('arquivado', $mensagem);
        $this->assertSame($antes, $this->retrato());
    }

    public function test_a_morte_de_outra_fazenda_e_a_que_nao_existe_dao_a_mesma_recusa(): void
    {
        $id = $this->vaca(3000.0);
        $morte = (int) $this->sair([$id], 'raio')['morte']->id;
        $outra = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        $antes = $this->retrato();

        $daOutra = $this->recusado(fn () => app(DesfazerMorteService::class)->desfazer($this->bruno, $outra, $morte, 'x-1'));
        $inexistente = $this->recusado(fn () => $this->desfazer(987654, 'x-2'));

        $this->assertSame($inexistente, $daOutra);
        $this->assertSame($antes, $this->retrato());
    }
}
