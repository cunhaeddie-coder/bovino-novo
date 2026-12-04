<?php

namespace Tests\Feature\VerticalPastagem;

use App\Models\Incendio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalPastagem\Concerns\PreparaPiquetes;
use Tests\TestCase;

/**
 * O histórico do detalhe do piquete (DAp6, contrato fechado em 04/12/2026):
 * as linhas entrada, saida, saida_da_fazenda, incendio, cadastrado, alterado,
 * arquivado, reativado, situacao e reaberto, do mais novo, e o movimento lido
 * dentro das linhas de entrada e saída. O estado é montado direto no banco
 * (molde PreparaPiquetes), para a leitura (PG10) passar sem o serviço do
 * movimento (PG11). Hoje fixo em 10/12/2026.
 */
class HistoricoDoPiqueteTest extends TestCase
{
    use PreparaPiquetes;
    use RefreshDatabase;

    private const ISO = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/';

    private int $fazenda;

    private int $dono;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 10:00:00');
        [$this->fazenda, $this->dono, $this->token] = $this->fazendaComDono('Pedra Branca', 'pedra@pedrabranca.com');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function historico(int $piquete): array
    {
        return $this->detalheDoPiquete($this->token, $this->fazenda, $piquete)['historico'];
    }

    /** @return array<int,array> as linhas de um tipo, na ordem em que vêm */
    private function linhas(int $piquete, string $tipo): array
    {
        return array_values(array_filter($this->historico($piquete), fn (array $l) => $l['tipo'] === $tipo));
    }

    private function nomeDo(string $tabela, int $id): string
    {
        return (string) DB::table($tabela)->where('id', $id)->value('nome');
    }

    private function garrotes(int $quantidade, ?int $piquete = null, array $extra = []): array
    {
        return $this->animaisEm($this->fazenda, $piquete, $quantidade, ['sexo' => 'macho', 'categoria' => 'jovem'] + $extra);
    }

    // ----------------------------------------------------------------- entrada

    public function test_a_entrada_traz_a_quantidade_o_descanso_conferido_e_o_movimento(): void
    {
        $acude = $this->piquete($this->fazenda, 'Açude', ['dias_descanso' => 20]);
        $lote = $this->lote($this->fazenda, 'Garrotes Nelore');
        $animais = $this->garrotes(3);
        $movimento = $this->moverVarios($this->fazenda, $this->dono, '2026-11-01', [$acude => $animais], null, [
            'lote' => $lote, 'criado_em' => '2026-11-01 14:30:00',
            'descanso' => [$acude => ['descanso' => 'cumprido', 'dias_vazio' => 24, 'prazo_descanso' => 20]],
        ]);

        $entradas = $this->linhas($acude, 'entrada');

        $this->assertCount(1, $entradas);
        $e = $entradas[0];
        $this->assertSame('2026-11-01', $e['data']);
        $this->assertMatchesRegularExpression(self::ISO, $e['em']);
        $this->assertSame(3, $e['quantidade']);
        $this->assertSame('cumprido', $e['descanso']);
        $this->assertSame(24, $e['dias_vazio']);
        $this->assertSame(20, $e['prazo_descanso']);
        $this->assertSame($movimento, $e['movimento']['id']);
        $this->assertSame('2026-11-01', $e['movimento']['data']);
        $this->assertSame(['id' => $lote, 'nome' => 'Garrotes Nelore'], $e['movimento']['lote']);
        $this->assertSame('Dono Pedra Branca', $e['movimento']['usuario']);
        $this->assertNull($e['movimento']['carga']);
        $this->assertSame(3, $e['movimento']['quantidade']);
        $this->assertSame(
            [['piquete_id' => $acude, 'nome' => 'Açude', 'quantidade' => 3, 'descanso' => 'cumprido', 'dias_vazio' => 24, 'prazo_descanso' => 20]],
            $e['movimento']['destinos']
        );
        $this->assertSame([['piquete_id' => null, 'nome' => null, 'quantidade' => 3]], $e['movimento']['origens'], 'sem piquete de origem: piquete_id e nome nulos');
        $this->assertNull($e['movimento']['desfeito']);
    }

    public function test_cada_descanso_do_inv_040_chega_na_linha_de_entrada_e_sem_dias_vazio_quando_nao_houve_conta(): void
    {
        $grota = $this->piquete($this->fazenda, 'Grota');
        $casos = [
            ['2026-10-01', 'interrompido', 6, 30],
            ['2026-10-10', 'ja_ocupado', null, null],
            ['2026-10-20', 'sem_prazo', 12, null],
            ['2026-11-01', 'primeira_entrada', null, null],
        ];
        foreach ($casos as [$data, $descanso, $vazio, $prazo]) {
            $this->moverVarios($this->fazenda, $this->dono, $data, [$grota => $this->garrotes(1)], null, [
                'descanso' => [$grota => ['descanso' => $descanso, 'dias_vazio' => $vazio, 'prazo_descanso' => $prazo]],
            ]);
        }

        $entradas = $this->linhas($grota, 'entrada');

        $this->assertSame(['2026-11-01', '2026-10-20', '2026-10-10', '2026-10-01'], array_column($entradas, 'data'));
        $this->assertSame(['primeira_entrada', 'sem_prazo', 'ja_ocupado', 'interrompido'], array_column($entradas, 'descanso'));
        $this->assertSame([null, 12, null, 6], array_column($entradas, 'dias_vazio'));
        $this->assertSame([null, null, null, 30], array_column($entradas, 'prazo_descanso'));
    }

    // ------------------------------------------------------------------ saída

    public function test_a_saida_traz_a_quantidade_que_saiu_daqui_e_para_onde_foi_com_a_parte_de_cada_destino(): void
    {
        $origem = $this->piquete($this->fazenda, 'Cerrado');
        $brejo = $this->piquete($this->fazenda, 'Brejo');
        $mata = $this->piquete($this->fazenda, 'Mata');
        $paraBrejo = $this->garrotes(3, $origem);
        $paraMata = $this->garrotes(2, $origem);
        $outro = $this->garrotes(1, null);
        $movimento = $this->moverVarios($this->fazenda, $this->dono, '2026-11-18', [$brejo => array_merge($paraBrejo, $outro), $mata => $paraMata], $origem, ['origens' => [$outro[0] => null]]);

        $saidas = $this->linhas($origem, 'saida');

        $this->assertCount(1, $saidas);
        $s = $saidas[0];
        $this->assertSame('2026-11-18', $s['data']);
        $this->assertSame(5, $s['quantidade'], 'só os que saíram do Cerrado');
        $para = collect($s['para'])->sortBy('piquete_id')->values()->all();
        $this->assertSame(
            collect([['piquete_id' => $brejo, 'nome' => 'Brejo', 'quantidade' => 3], ['piquete_id' => $mata, 'nome' => 'Mata', 'quantidade' => 2]])->sortBy('piquete_id')->values()->all(),
            $para,
            'o que veio de fora do Cerrado não conta na parte do Brejo'
        );
        $this->assertSame($movimento, $s['movimento']['id']);
        $this->assertSame(6, $s['movimento']['quantidade'], 'o movimento lido traz todos os animais dele');
        $this->assertSame([], $this->linhas($origem, 'entrada'), 'o Cerrado só cedeu gado');

        $entradaBrejo = $this->linhas($brejo, 'entrada');
        $this->assertCount(1, $entradaBrejo);
        $this->assertSame(4, $entradaBrejo[0]['quantidade'], 'a entrada conta os que entraram aqui');
        $this->assertSame($movimento, $entradaBrejo[0]['movimento']['id']);
        $this->assertSame([], $this->linhas($brejo, 'saida'));
        $this->assertSame(2, $this->linhas($mata, 'entrada')[0]['quantidade']);
    }

    public function test_o_movimento_lido_traz_destinos_origens_e_grupos_do_movimento_inteiro(): void
    {
        $cerrado = $this->piquete($this->fazenda, 'Cerrado Dois');
        $baixada = $this->piquete($this->fazenda, 'Baixada');
        $lote = $this->lote($this->fazenda, 'Matrizes');
        $garrotes = $this->garrotes(2, $cerrado);
        $novilha = $this->animaisEm($this->fazenda, $cerrado, 1, ['sexo' => 'femea', 'categoria' => 'jovem']);
        $boi = $this->animaisEm($this->fazenda, null, 1, ['sexo' => 'macho', 'categoria' => 'adulto']);
        $this->moverVarios($this->fazenda, $this->dono, '2026-11-20', [$baixada => array_merge($garrotes, $novilha, $boi)], $cerrado, [
            'lote' => $lote, 'origens' => [$boi[0] => null],
            'descanso' => [$baixada => ['descanso' => 'sem_prazo', 'dias_vazio' => 9, 'prazo_descanso' => null]],
        ]);

        $m = $this->linhas($baixada, 'entrada')[0]['movimento'];

        $this->assertSame(4, $m['quantidade']);
        $this->assertSame(
            [['piquete_id' => $baixada, 'nome' => 'Baixada', 'quantidade' => 4, 'descanso' => 'sem_prazo', 'dias_vazio' => 9, 'prazo_descanso' => null]],
            $m['destinos']
        );
        $origens = collect($m['origens'])->sortBy(fn ($o) => $o['piquete_id'] ?? 0)->values()->all();
        $this->assertSame([['piquete_id' => null, 'nome' => null, 'quantidade' => 1], ['piquete_id' => $cerrado, 'nome' => 'Cerrado Dois', 'quantidade' => 3]], $origens);
        $grupos = collect($m['grupos'])->sortBy(fn ($g) => $g['sexo'].$g['categoria'])->values()->all();
        $this->assertSame(
            [['sexo' => 'femea', 'categoria' => 'jovem', 'quantidade' => 1], ['sexo' => 'macho', 'categoria' => 'adulto', 'quantidade' => 1], ['sexo' => 'macho', 'categoria' => 'jovem', 'quantidade' => 2]],
            $grupos,
            'para o site escrever "Os 2 garrotes voltam para a Grota"'
        );
        $this->assertSame([], $m['reabertos']);
    }

    public function test_os_reabertos_do_movimento_vem_das_linhas_reaberto_do_historico(): void
    {
        $origem = $this->piquete($this->fazenda, 'Pasto Origem');
        $queimado = $this->piquete($this->fazenda, 'Brejo Queimado', ['situacao_manual' => 'queimado', 'situacao_manual_desde' => '2026-10-02']);
        $movimento = $this->moverVarios($this->fazenda, $this->dono, '2026-11-25', [$queimado => $this->garrotes(2, $origem)], $origem);
        $this->linhaDoHistorico($this->fazenda, $queimado, $this->dono, 'reaberto', [
            'situacao_manual' => ['queimado', null], 'situacao_manual_desde' => ['2026-10-02', null], 'movimento_id' => $movimento,
        ], '2026-11-25 09:15:00');

        $saida = $this->linhas($origem, 'saida')[0];
        $entrada = $this->linhas($queimado, 'entrada')[0];

        $this->assertSame([['piquete_id' => $queimado, 'nome' => 'Brejo Queimado']], $saida['movimento']['reabertos']);
        $this->assertSame($saida['movimento']['reabertos'], $entrada['movimento']['reabertos']);
        $reaberto = $this->linhas($queimado, 'reaberto')[0];
        $this->assertSame('2026-11-25', $reaberto['data']);
        $this->assertSame('Dono Pedra Branca', $reaberto['usuario']);
        $this->assertSame($movimento, $reaberto['alteracoes']['movimento_id']);
        $this->assertSame(['queimado', null], $reaberto['alteracoes']['situacao_manual']);
    }

    // ------------------------------------------------------- saída da fazenda

    public function test_a_saida_da_fazenda_agrupa_por_dia_e_motivo_com_os_grupos_e_sem_a_hora(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Pasto das Vendas');
        $outro = $this->piquete($this->fazenda, 'Pasto Vizinho');
        $this->garrotes(3, $piquete, ['status' => 'vendido', 'data_saida' => '2026-11-25']);
        $this->animaisEm($this->fazenda, $piquete, 1, ['sexo' => 'femea', 'categoria' => 'jovem', 'status' => 'vendido', 'data_saida' => '2026-11-25']);
        $this->animaisEm($this->fazenda, $piquete, 1, ['sexo' => 'macho', 'categoria' => 'adulto', 'status' => 'morto', 'data_saida' => '2026-11-25']);
        $this->animaisEm($this->fazenda, $piquete, 1, ['sexo' => 'macho', 'categoria' => 'adulto', 'status' => 'vendido', 'data_saida' => '2026-12-02']);
        $this->animaisEm($this->fazenda, $outro, 2, ['status' => 'vendido', 'data_saida' => '2026-11-25']);
        $this->garrotes(1, null, ['status' => 'vendido', 'data_saida' => '2026-11-25']);

        $linhas = $this->linhas($piquete, 'saida_da_fazenda');

        $this->assertCount(3, $linhas, 'uma linha por dia e motivo');
        $this->assertSame('2026-12-02', $linhas[0]['data']);
        $this->assertSame('vendido', $linhas[0]['motivo']);
        $this->assertSame(1, $linhas[0]['quantidade']);
        $this->assertSame([['sexo' => 'macho', 'categoria' => 'adulto', 'quantidade' => 1]], $linhas[0]['grupos']);
        $porMotivo = collect(array_slice($linhas, 1))->keyBy('motivo');
        $this->assertSame('2026-11-25', $porMotivo['vendido']['data']);
        $this->assertSame(4, $porMotivo['vendido']['quantidade']);
        $this->assertSame(
            [['sexo' => 'femea', 'categoria' => 'jovem', 'quantidade' => 1], ['sexo' => 'macho', 'categoria' => 'jovem', 'quantidade' => 3]],
            collect($porMotivo['vendido']['grupos'])->sortBy('sexo')->values()->all()
        );
        $this->assertSame('2026-11-25', $porMotivo['morto']['data']);
        $this->assertSame(1, $porMotivo['morto']['quantidade']);
        $this->assertSame([['sexo' => 'macho', 'categoria' => 'adulto', 'quantidade' => 1]], $porMotivo['morto']['grupos']);
        foreach ($linhas as $linha) {
            $this->assertArrayHasKey('em', $linha);
            $this->assertNull($linha['em'], 'a saída da fazenda não tem hora');
        }
        $this->assertSame([], $this->linhas($outro, 'entrada'));
    }

    public function test_o_transferido_aparece_com_o_motivo_transferido(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Pasto da Transferência');
        $this->garrotes(2, $piquete, ['status' => 'transferido', 'data_saida' => '2026-11-12']);

        $linha = $this->linhas($piquete, 'saida_da_fazenda')[0];

        $this->assertSame('transferido', $linha['motivo']);
        $this->assertSame(2, $linha['quantidade']);
    }

    public function test_o_animal_que_foi_vendido_e_voltou_por_correcao_nao_deixa_linha_de_saida_da_fazenda(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Pasto da Correção');
        $animais = $this->garrotes(2, $piquete, ['status' => 'vendido', 'data_saida' => '2026-12-01']);
        $this->assertCount(1, $this->linhas($piquete, 'saida_da_fazenda'));

        $this->devolverAoAtivo($animais);

        $this->assertSame([], $this->linhas($piquete, 'saida_da_fazenda'), 'a saída some sozinha');
    }

    public function test_so_conta_na_saida_da_fazenda_o_animal_cujo_ultimo_lugar_era_este_piquete(): void
    {
        $a = $this->piquete($this->fazenda, 'Primeiro Lugar');
        $b = $this->piquete($this->fazenda, 'Último Lugar');
        $animais = $this->garrotes(2, null);
        $this->moverVarios($this->fazenda, $this->dono, '2026-11-01', [$a => $animais]);
        $this->moverVarios($this->fazenda, $this->dono, '2026-11-10', [$b => $animais], $a);
        $this->sairDaFazenda($animais, '2026-11-30');

        $this->assertSame([], $this->linhas($a, 'saida_da_fazenda'));
        $this->assertSame(2, $this->linhas($b, 'saida_da_fazenda')[0]['quantidade']);
    }

    // --------------------------------------------------------------- incêndio

    public function test_o_incendio_entra_no_historico_sem_usuario(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Pasto que Queimou');
        Incendio::create(['fazenda_id' => $this->fazenda, 'piquete_id' => $piquete, 'data_incendio' => '2026-09-20 15:00:00', 'chave_idempotencia' => 'inc-hist']);
        $outro = $this->piquete($this->fazenda, 'Pasto Ileso');

        $linhas = $this->linhas($piquete, 'incendio');

        $this->assertCount(1, $linhas);
        $this->assertSame('2026-09-20', $linhas[0]['data']);
        $this->assertArrayHasKey('usuario', $linhas[0]);
        $this->assertNull($linhas[0]['usuario'], 'o incêndio não grava a pessoa');
        $this->assertMatchesRegularExpression(self::ISO, $linhas[0]['em']);
        $this->assertSame([], $this->linhas($outro, 'incendio'));
    }

    // -------------------------------------------- as linhas do cadastro, com quem fez

    public function test_cadastrado_alterado_situacao_arquivado_e_reativado_trazem_quem_fez_e_as_alteracoes(): void
    {
        $beatriz = $this->usuarioDaFazenda($this->fazenda, 'Beatriz Lima', 'beatriz@pedrabranca.com');
        $piquete = $this->piquete($this->fazenda, 'Pasto do Cadastro');
        $this->linhaDoHistorico($this->fazenda, $piquete, $this->dono, 'cadastrado', ['nome' => [null, 'Pasto do Cadastro'], 'dias_descanso' => [null, 25]], '2026-10-01 08:00:00');
        $this->linhaDoHistorico($this->fazenda, $piquete, $beatriz, 'alterado', ['dias_descanso' => [25, 30]], '2026-10-15 16:45:00');
        $this->linhaDoHistorico($this->fazenda, $piquete, $beatriz, 'situacao', ['situacao_manual' => [null, 'vedado'], 'situacao_manual_desde' => [null, '2026-10-20']], '2026-10-20 07:10:00');
        $this->linhaDoHistorico($this->fazenda, $piquete, $this->dono, 'arquivado', ['arquivado' => [false, true]], '2026-11-02 12:00:00');
        $this->linhaDoHistorico($this->fazenda, $piquete, $beatriz, 'reativado', ['arquivado' => [true, false]], '2026-11-09 18:30:00');

        $historico = $this->historico($piquete);

        $this->assertSame(['reativado', 'arquivado', 'situacao', 'alterado', 'cadastrado'], array_column($historico, 'tipo'));
        $this->assertSame(['2026-11-09', '2026-11-02', '2026-10-20', '2026-10-15', '2026-10-01'], array_column($historico, 'data'));
        $this->assertSame(['Beatriz Lima', 'Dono Pedra Branca', 'Beatriz Lima', 'Beatriz Lima', 'Dono Pedra Branca'], array_column($historico, 'usuario'));
        $this->assertSame('2026-11-09T18:30:00Z', $historico[0]['em']);
        $this->assertSame('2026-10-15T16:45:00Z', $historico[3]['em']);
        $this->assertSame(['arquivado' => [true, false]], $historico[0]['alteracoes']);
        $this->assertSame(['dias_descanso' => [25, 30]], $historico[3]['alteracoes']);
        $this->assertSame(['nome' => [null, 'Pasto do Cadastro'], 'dias_descanso' => [null, 25]], $historico[4]['alteracoes']);
        $this->assertSame([null, 'vedado'], $historico[2]['alteracoes']['situacao_manual']);
        $this->assertSame([null, '2026-10-20'], $historico[2]['alteracoes']['situacao_manual_desde']);
    }

    public function test_o_historico_de_um_piquete_nao_traz_as_linhas_do_outro(): void
    {
        $um = $this->piquete($this->fazenda, 'Pasto Um');
        $dois = $this->piquete($this->fazenda, 'Pasto Dois');
        $this->linhaDoHistorico($this->fazenda, $um, $this->dono, 'cadastrado', ['nome' => [null, 'Pasto Um']], '2026-10-01 08:00:00');
        $this->linhaDoHistorico($this->fazenda, $dois, $this->dono, 'cadastrado', ['nome' => [null, 'Pasto Dois']], '2026-10-02 08:00:00');

        $this->assertCount(1, $this->historico($um));
        $this->assertSame(['nome' => [null, 'Pasto Um']], $this->historico($um)[0]['alteracoes']);
    }

    // ------------------------------------------------------------------ ordem

    public function test_o_historico_vem_do_mais_novo_por_data_e_depois_pela_hora(): void
    {
        $beatriz = $this->usuarioDaFazenda($this->fazenda, 'Beatriz Lima', 'beatriz@pedrabranca.com');
        $piquete = $this->piquete($this->fazenda, 'Pasto da Ordem');
        $destino = $this->piquete($this->fazenda, 'Pasto Destino da Ordem');
        Incendio::create(['fazenda_id' => $this->fazenda, 'piquete_id' => $piquete, 'data_incendio' => '2026-09-20 15:00:00', 'chave_idempotencia' => 'inc-ordem']);
        $this->linhaDoHistorico($this->fazenda, $piquete, $this->dono, 'cadastrado', ['nome' => [null, 'Pasto da Ordem']], '2026-10-01 08:00:00');
        $animais = $this->garrotes(3);
        $this->moverVarios($this->fazenda, $this->dono, '2026-11-01', [$piquete => $animais]);
        $this->linhaDoHistorico($this->fazenda, $piquete, $beatriz, 'situacao', ['situacao_manual' => [null, 'reforma'], 'situacao_manual_desde' => [null, '2026-11-15']], '2026-11-15 09:00:00');
        $this->moverVarios($this->fazenda, $this->dono, '2026-11-18', [$destino => [$animais[0], $animais[1]]], $piquete);
        $this->linhaDoHistorico($this->fazenda, $piquete, $this->dono, 'alterado', ['observacao' => [null, 'manhã']], '2026-11-20 08:00:00');
        $this->linhaDoHistorico($this->fazenda, $piquete, $beatriz, 'alterado', ['observacao' => ['manhã', 'tarde']], '2026-11-20 14:00:00');
        $this->sairDaFazenda([$animais[2]], '2026-12-01');

        $historico = $this->historico($piquete);

        $this->assertSame(
            ['saida_da_fazenda', 'alterado', 'alterado', 'saida', 'situacao', 'entrada', 'cadastrado', 'incendio'],
            array_column($historico, 'tipo')
        );
        $this->assertSame(['tarde', 'manhã'], [$historico[1]['alteracoes']['observacao'][1], $historico[2]['alteracoes']['observacao'][1]], 'no mesmo dia, a hora mais nova primeiro');
        $datas = array_column($historico, 'data');
        $ordenadas = $datas;
        rsort($ordenadas);
        $this->assertSame($ordenadas, $datas);
    }

    // ---------------------------------------------------------------- desfeito

    public function test_o_movimento_desfeito_continua_no_historico_com_quem_desfez_e_nao_pode_ser_desfeito_de_novo(): void
    {
        $beatriz = $this->usuarioDaFazenda($this->fazenda, 'Beatriz Lima', 'beatriz@pedrabranca.com');
        $origem = $this->piquete($this->fazenda, 'Pasto de Volta');
        $destino = $this->piquete($this->fazenda, 'Pasto do Engano');
        $animais = $this->garrotes(2, $origem);
        $movimento = $this->moverVarios($this->fazenda, $this->dono, '2026-12-02', [$destino => $animais], $origem, [
            'desfeito' => true, 'desfeito_por' => $beatriz, 'desfeito_em' => '2026-12-03 11:20:00',
        ]);

        $entrada = $this->linhas($destino, 'entrada');
        $saida = $this->linhas($origem, 'saida');

        $this->assertCount(1, $entrada);
        $this->assertCount(1, $saida);
        foreach ([$entrada[0], $saida[0]] as $linha) {
            $this->assertSame($movimento, $linha['movimento']['id']);
            $this->assertSame(['em' => '2026-12-03T11:20:00Z', 'usuario' => 'Beatriz Lima'], $linha['movimento']['desfeito']);
            $this->assertFalse($linha['movimento']['pode_desfazer']);
            $this->assertNull($linha['movimento']['motivo_nao_desfaz'], 'já desfeito: sem frase de recusa');
        }
    }

    // -------------------------------------------------- pode desfazer e a frase

    public function test_o_ultimo_movimento_com_todos_os_animais_no_rebanho_pode_ser_desfeito(): void
    {
        $origem = $this->piquete($this->fazenda, 'Pasto A do Desfazer');
        $destino = $this->piquete($this->fazenda, 'Pasto B do Desfazer');
        $this->moverVarios($this->fazenda, $this->dono, '2026-12-01', [$destino => $this->garrotes(2, $origem)], $origem);

        $m = $this->linhas($destino, 'entrada')[0]['movimento'];

        $this->assertTrue($m['pode_desfazer']);
        $this->assertNull($m['motivo_nao_desfaz']);
    }

    public function test_animal_que_saiu_da_fazenda_impede_o_desfazer_com_a_frase_do_rotulo(): void
    {
        $origem = $this->piquete($this->fazenda, 'Pasto de Saída');
        $destino = $this->piquete($this->fazenda, 'Pasto de Chegada');
        $animais = $this->garrotes(2, $origem);
        $this->moverVarios($this->fazenda, $this->dono, '2026-12-01', [$destino => $animais], $origem);
        $this->sairDaFazenda([$animais[1]], '2026-12-05');

        $m = $this->linhas($destino, 'entrada')[0]['movimento'];

        $this->assertFalse($m['pode_desfazer']);
        $this->assertSame("Este movimento não se desfaz: o garrote nº {$animais[1]} já saiu da fazenda.", $m['motivo_nao_desfaz']);
    }

    public function test_animal_movido_de_novo_impede_o_desfazer_do_movimento_antigo_mas_nao_o_do_novo(): void
    {
        $a = $this->piquete($this->fazenda, 'Pasto Primeiro');
        $b = $this->piquete($this->fazenda, 'Pasto Segundo');
        $animais = $this->animaisEm($this->fazenda, null, 2, ['sexo' => 'macho', 'categoria' => 'adulto']);
        $primeiro = $this->moverVarios($this->fazenda, $this->dono, '2026-11-20', [$a => $animais]);
        $segundo = $this->moverVarios($this->fazenda, $this->dono, '2026-12-02', [$b => [$animais[0]]], $a);

        $antigo = collect($this->linhas($a, 'entrada'))->firstWhere('movimento.id', $primeiro)['movimento'];
        $novo = $this->linhas($b, 'entrada')[0]['movimento'];

        $this->assertSame($segundo, $novo['id']);
        $this->assertFalse($antigo['pode_desfazer']);
        $this->assertSame("Este movimento não se desfaz: o boi nº {$animais[0]} já foi movido de novo.", $antigo['motivo_nao_desfaz']);
        $this->assertTrue($novo['pode_desfazer']);
        $this->assertNull($novo['motivo_nao_desfaz']);
    }

    public function test_o_movimento_posterior_desfeito_nao_trava_o_desfazer_do_anterior(): void
    {
        $a = $this->piquete($this->fazenda, 'Pasto Origem do Desfeito');
        $b = $this->piquete($this->fazenda, 'Pasto Meio do Desfeito');
        $animais = $this->garrotes(1);
        $primeiro = $this->moverVarios($this->fazenda, $this->dono, '2026-11-20', [$a => $animais]);
        $this->moverVarios($this->fazenda, $this->dono, '2026-12-02', [$b => $animais], $a, ['desfeito' => true]);

        $m = collect($this->linhas($a, 'entrada'))->firstWhere('movimento.id', $primeiro)['movimento'];

        $this->assertTrue($m['pode_desfazer']);
        $this->assertNull($m['motivo_nao_desfaz']);
    }

    // ------------------------------------------------------------------ cercas

    public function test_o_historico_de_piquete_de_outra_fazenda_e_recusado(): void
    {
        [$outraFazenda, $outroDono] = $this->fazendaComDono('Chácara do Vale', 'vale@chacara.com');
        $alheio = $this->piquete($outraFazenda, 'Pasto Alheio');
        $this->mover($outraFazenda, $outroDono, '2026-11-01', $alheio, $this->animaisEm($outraFazenda, null, 2));

        $r = $this->como($this->token)->getJson("/api/piquetes/{$alheio}?fazenda_id={$this->fazenda}");

        $r->assertStatus(422);
        $this->assertSame('Piquete não encontrado.', $r->json('mensagem'));
    }

    public function test_piquete_sem_historico_algum_traz_a_lista_vazia(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Pasto Sem Passado');

        $this->assertSame([], $this->historico($piquete));
    }
}
