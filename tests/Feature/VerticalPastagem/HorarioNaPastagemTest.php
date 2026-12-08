<?php

namespace Tests\Feature\VerticalPastagem;

use App\Models\Fazenda;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\TresHorarios;
use Tests\Concerns\VigiaOHorarioForaDaTransacao;
use Tests\Feature\VerticalMovimentoPastagem\Concerns\PreparaMovimento;
use Tests\TestCase;

/**
 * DAr13 (FZ3): a Pastagem e o lote falam do dia da fazenda, no horário do estado dela
 * (Goiás, Mato Grosso do Sul e Acre no mesmo teste), nos quatro relógios da DAr13.
 * Animais, piquetes e prazos em quantidades diferentes em cada fazenda (R3).
 */
class HorarioNaPastagemTest extends TestCase
{
    use PreparaMovimento;
    use RefreshDatabase;
    use TresHorarios;
    use VigiaOHorarioForaDaTransacao;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array{goias: Fazenda, ms: Fazenda, acre: Fazenda, donos: array<string, Usuario>}  $tres
     * @return array<string, array{int, string, int, int}> a fazenda, o token, quantos animais e o prazo do piquete
     */
    private function fazendasDoTeste(array $tres): array
    {
        $saida = [];
        foreach (['goias' => [2, 21], 'ms' => [3, 34], 'acre' => [5, 47]] as $chave => [$animais, $prazo]) {
            $saida[$chave] = [
                'fazenda' => $tres[$chave]->id,
                'token' => $tres['donos'][$chave]->createToken('teste')->plainTextToken,
                'animais' => $animais,
                'prazo' => $prazo,
            ];
        }

        return $saida;
    }

    private function relogio(string $utc): void
    {
        Carbon::setTestNow(Carbon::parse($utc, 'UTC'));
    }

    private function diaSeguinte(string $dia): string
    {
        return Carbon::parse($dia, 'UTC')->addDay()->toDateString();
    }

    #[DataProvider('osQuatroRelogios')]
    public function test_mover_recusa_o_dia_seguinte_ao_da_fazenda_e_aceita_o_dia_dela(string $utc, string $goias, string $ms, string $acre): void
    {
        $this->relogio($utc);
        $dias = ['goias' => $goias, 'ms' => $ms, 'acre' => $acre];

        foreach ($this->fazendasDoTeste($this->tresFazendas()) as $chave => $f) {
            [$lote] = $this->loteCom($f['animais'], "Lote {$chave}", [], $f['fazenda']);
            $destino = $this->piquete("Piquete {$chave}", $f['prazo'], $f['fazenda']);

            $recusa = $this->mover($this->selecaoLote($lote), [['piquete_id' => $destino]], $this->diaSeguinte($dias[$chave]), "mov-amanha-{$chave}", [], $f['token'], $f['fazenda']);
            $this->assertRecusa($recusa, 'A data não pode ser depois de hoje.');

            $this->mover($this->selecaoLote($lote), [['piquete_id' => $destino]], $dias[$chave], "mov-hoje-{$chave}", [], $f['token'], $f['fazenda'])->assertCreated();
        }
    }

    #[DataProvider('osQuatroRelogios')]
    public function test_a_previa_recusa_o_dia_seguinte_ao_da_fazenda(string $utc, string $goias, string $ms, string $acre): void
    {
        $this->relogio($utc);
        $dias = ['goias' => $goias, 'ms' => $ms, 'acre' => $acre];

        foreach ($this->fazendasDoTeste($this->tresFazendas()) as $chave => $f) {
            [$lote] = $this->loteCom($f['animais'], "Lote {$chave}", [], $f['fazenda']);
            $destino = $this->piquete("Piquete {$chave}", $f['prazo'], $f['fazenda']);

            $this->assertRecusa($this->previa($this->selecaoLote($lote), [['piquete_id' => $destino]], $this->diaSeguinte($dias[$chave]), null, [], $f['token'], $f['fazenda']), 'A data não pode ser depois de hoje.');
            $this->previa($this->selecaoLote($lote), [['piquete_id' => $destino]], $dias[$chave], null, [], $f['token'], $f['fazenda'])->assertOk();
        }
    }

    #[DataProvider('osQuatroRelogios')]
    public function test_a_situacao_a_mao_recusa_desde_no_dia_seguinte_ao_da_fazenda(string $utc, string $goias, string $ms, string $acre): void
    {
        $this->relogio($utc);
        $dias = ['goias' => $goias, 'ms' => $ms, 'acre' => $acre];

        foreach ($this->fazendasDoTeste($this->tresFazendas()) as $chave => $f) {
            $piquete = $this->piquete("Grota {$chave}", $f['prazo'], $f['fazenda']);
            $corpo = fn (string $data, string $chaveIdem) => [
                'fazenda_id' => $f['fazenda'], 'situacao' => 'reforma', 'data' => $data, 'chave_idempotencia' => $chaveIdem,
            ];

            $r = $this->como($f['token'])->postJson("/api/piquetes/{$piquete}/situacao", $corpo($this->diaSeguinte($dias[$chave]), "sit-amanha-{$chave}"));
            $this->assertRecusa($r, 'A data não pode ser depois de hoje.');
            $this->como($f['token'])->postJson("/api/piquetes/{$piquete}/situacao", $corpo($dias[$chave], "sit-hoje-{$chave}"))->assertSuccessful();
        }
    }

    #[DataProvider('osQuatroRelogios')]
    public function test_colocar_no_lote_levando_grava_o_movimento_no_dia_da_fazenda(string $utc, string $goias, string $ms, string $acre): void
    {
        $this->relogio($utc);
        $dias = ['goias' => $goias, 'ms' => $ms, 'acre' => $acre];

        foreach ($this->fazendasDoTeste($this->tresFazendas()) as $chave => $f) {
            [$lote, $doLote] = $this->loteCom(1, "Lote {$chave}", [], $f['fazenda']);
            $acude = $this->piquete("Açude {$chave}", $f['prazo'], $f['fazenda']);
            $this->noPiquete($doLote, $acude);
            $livres = $this->animais($f['animais'], ['categoria' => 'jovem'], $f['fazenda']);

            $this->como($f['token'])->postJson("/api/lotes/{$lote}/colocar", [
                'fazenda_id' => $f['fazenda'], 'animal_ids' => $livres, 'chave_idempotencia' => "colocar-{$chave}",
                'levar_para_piquete_id' => $acude,
            ])->assertOk();

            $movimento = DB::table('movimentos_pastagem')->where('fazenda_id', $f['fazenda'])->first();
            $this->assertSame($dias[$chave], $this->dia($movimento->data));
        }
    }

    #[DataProvider('osQuatroRelogios')]
    public function test_o_piquete_com_movimento_no_dia_da_fazenda_mostra_zero_dias(string $utc, string $goias, string $ms, string $acre): void
    {
        $this->relogio($utc);
        $dias = ['goias' => $goias, 'ms' => $ms, 'acre' => $acre];

        foreach ($this->fazendasDoTeste($this->tresFazendas()) as $chave => $f) {
            [$lote] = $this->loteCom($f['animais'], "Lote {$chave}", [], $f['fazenda']);
            $acude = $this->piquete("Açude {$chave}", $f['prazo'], $f['fazenda']);
            $this->mover($this->selecaoLote($lote), [['piquete_id' => $acude]], $dias[$chave], "mov-{$chave}", [], $f['token'], $f['fazenda'])->assertCreated();

            $r = $this->como($f['token'])->getJson("/api/piquetes?fazenda_id={$f['fazenda']}")->assertOk();
            $item = collect($r->json('piquetes'))->firstWhere('id', $acude);
            $this->assertSame('em_uso', $item['situacao']['codigo']);
            $this->assertSame(0, $item['situacao']['dias']);
        }
    }

    public function test_o_mes_da_capacidade_da_previa_e_o_da_fazenda(): void
    {
        $this->relogio('2027-01-01 03:30:00');
        // Dezembro é mês de seca nas três; janeiro, das águas. Goiás já está em janeiro; o Sul e o Acre, em dezembro.
        $esperado = ['goias' => 20, 'ms' => 10, 'acre' => 10];

        foreach ($this->fazendasDoTeste($this->tresFazendas()) as $chave => $f) {
            DB::table('configuracoes_fazenda')->insert([
                'fazenda_id' => $f['fazenda'], 'capacidade_estacao' => 'aguas_seca', 'meses_seca' => json_encode([12]),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            [$lote] = $this->loteCom($f['animais'], "Lote {$chave}", [], $f['fazenda']);
            $destino = $this->piquete("Piquete {$chave}", $f['prazo'], $f['fazenda']);
            DB::table('piquetes')->where('id', $destino)->update(['capacidade_aguas' => 20, 'capacidade_seca' => 10]);

            $r = $this->previa($this->selecaoLote($lote), [['piquete_id' => $destino]], '2026-12-31', null, [], $f['token'], $f['fazenda'])->assertOk();
            $this->assertSame($esperado[$chave], $r->json('destinos.0.capacidade_hoje'));
        }
    }

    #[DataProvider('osQuatroRelogios')]
    public function test_a_linha_alterado_do_historico_traz_o_dia_da_fazenda(string $utc, string $goias, string $ms, string $acre): void
    {
        $this->relogio($utc);
        $dias = ['goias' => $goias, 'ms' => $ms, 'acre' => $acre];

        foreach ($this->fazendasDoTeste($this->tresFazendas()) as $chave => $f) {
            $piquete = $this->piquete("Curral {$chave}", $f['prazo'], $f['fazenda']);

            $this->como($f['token'])->putJson("/api/piquetes/{$piquete}", [
                'fazenda_id' => $f['fazenda'], 'nome' => "Curral {$chave}", 'dias_descanso' => $f['prazo'] + 9, 'chave_idempotencia' => "alt-{$chave}",
            ])->assertOk();

            $detalhe = $this->como($f['token'])->getJson("/api/piquetes/{$piquete}?fazenda_id={$f['fazenda']}")->assertOk();
            $linha = collect($detalhe->json('piquete.historico'))->firstWhere('tipo', 'alterado');
            $this->assertSame($dias[$chave], $linha['data']);
        }
    }
}
