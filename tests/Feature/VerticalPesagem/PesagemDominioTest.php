<?php

namespace Tests\Feature\VerticalPesagem;

use App\Models\Animal;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Pesagem;
use App\Models\SessaoPesagem;
use App\Models\Usuario;
use App\Services\PesagemService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Teste de domínio do Vertical 19 (Pesagem) — nasce de VERTICAL-PESAGEM.md
 * e SCHEMA-CONTRATO-PESAGEM.md. Reproduz LAB-FA-013 (pesagem em lote real,
 * 160 animais, GMD correto — aqui só a escrita, GMD é consulta fora de
 * escopo).
 */
class PesagemDominioTest extends TestCase
{
    use RefreshDatabase;

    private PesagemService $pesagens;

    private int $fazenda;

    private int $jose;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pesagens = app(PesagemService::class);
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $this->jose = Usuario::create(['nome' => 'José'])->id;
        Papel::create(['usuario_id' => $this->jose, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
    }

    private function criarAnimais(int $quantidade): array
    {
        return collect(range(1, $quantidade))
            ->map(fn () => Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => 0, 'status' => 'ativo'])->id)
            ->all();
    }

    public function test_registro_individual_grava_o_peso_do_animal(): void
    {
        [$vaca] = $this->criarAnimais(1);
        $registro = $this->pesagens->registrar($this->jose, $this->fazenda, $vaca, 280.0, '2026-01-01 08:00:00', 'pesagem-1');

        $this->assertFalse($registro['reenvio_detectado']);
        $this->assertEqualsWithDelta(280.0, (float) $registro['pesagem']->peso, 0.01);

        $evento = EventoDominio::where('fazenda_id', $this->fazenda)->where('tipo', 'pesagem_registrada')->first();
        $this->assertNotNull($evento);
    }

    public function test_reenvio_do_registro_individual_e_idempotente(): void
    {
        [$vaca] = $this->criarAnimais(1);
        $primeiro = $this->pesagens->registrar($this->jose, $this->fazenda, $vaca, 280.0, '2026-01-01 08:00:00', 'mesma-chave');
        $segundo = $this->pesagens->registrar($this->jose, $this->fazenda, $vaca, 280.0, '2026-01-01 08:00:00', 'mesma-chave');

        $this->assertTrue($segundo['reenvio_detectado']);
        $this->assertSame($primeiro['pesagem']->id, $segundo['pesagem']->id);
        $this->assertSame(1, Pesagem::where('fazenda_id', $this->fazenda)->count());
    }

    /** @return array<string, mixed> o corpo da sessão do curral (LP2) para o serviço */
    private function curral(array $pesos, string $chave, string $dia = '2026-01-01'): array
    {
        return [
            'modo' => 'curral', 'lote_id' => null, 'data' => $dia, 'chave_idempotencia' => $chave,
            'pesagens' => array_map(fn (int $animal, float $peso) => ['animal_id' => $animal, 'peso' => $peso], array_keys($pesos), array_values($pesos)),
        ];
    }

    /** LAB-FA-013 — lote real: os animais numa sessão só, cada um com seu próprio peso (LP1: o `registrarLote` virou a sessão). */
    public function test_a_sessao_grava_um_peso_diferente_por_animal(): void
    {
        $animais = $this->criarAnimais(3);

        $resultado = $this->pesagens->registrarSessao($this->jose, $this->fazenda, $this->curral([$animais[0] => 195.0, $animais[1] => 201.5, $animais[2] => 188.2], 'lote-1'));

        $this->assertFalse($resultado['reenvio_detectado']);
        $this->assertCount(3, $resultado['pesagens']);
        $this->assertSame(1, SessaoPesagem::where('fazenda_id', $this->fazenda)->count());
        $this->assertSame(3, Pesagem::where('fazenda_id', $this->fazenda)->count());
        $this->assertEqualsWithDelta(195.0, (float) Pesagem::where('animal_id', $animais[0])->first()->peso, 0.01);
        $this->assertEqualsWithDelta(201.5, (float) Pesagem::where('animal_id', $animais[1])->first()->peso, 0.01);
        $this->assertEqualsWithDelta(188.2, (float) Pesagem::where('animal_id', $animais[2])->first()->peso, 0.01);
        $this->assertSame("lote-1:animal-{$animais[1]}", Pesagem::where('animal_id', $animais[1])->value('chave_idempotencia'));
    }

    /** Validação-antes-de-criar (mesma disciplina de Nascimento): nenhuma pesagem nem sessão se um animal for inválido. */
    public function test_sessao_com_um_animal_invalido_nao_cria_nenhuma_pesagem(): void
    {
        [$valido] = $this->criarAnimais(1);
        $outraFazenda = Fazenda::create(['nome' => 'B'])->id;
        $invalido = Animal::create(['fazenda_id' => $outraFazenda, 'lote_id' => null, 'custo_aquisicao' => 0, 'status' => 'ativo'])->id;

        $this->assertThrows(
            fn () => $this->pesagens->registrarSessao($this->jose, $this->fazenda, $this->curral([$valido => 195.0, $invalido => 200.0], 'lote-2')),
            DomainException::class
        );
        $this->assertSame(0, Pesagem::where('fazenda_id', $this->fazenda)->count());
        $this->assertSame(0, SessaoPesagem::where('fazenda_id', $this->fazenda)->count());
    }

    /** O reenvio da sessão inteira é idempotente pela chave da sessão: uma sessão só, as mesmas pesagens. */
    public function test_reenvio_da_sessao_inteira_e_idempotente(): void
    {
        $animais = $this->criarAnimais(2);
        $corpo = $this->curral([$animais[0] => 195.0, $animais[1] => 201.5], 'lote-3');

        $primeiro = $this->pesagens->registrarSessao($this->jose, $this->fazenda, $corpo);
        $reenvio = $this->pesagens->registrarSessao($this->jose, $this->fazenda, $corpo);

        $this->assertTrue($reenvio['reenvio_detectado']);
        $this->assertSame($primeiro['sessao']->id, $reenvio['sessao']->id);
        $this->assertCount(2, $reenvio['pesagens']);
        $this->assertSame(1, SessaoPesagem::where('fazenda_id', $this->fazenda)->count());
        $this->assertSame(2, Pesagem::where('fazenda_id', $this->fazenda)->count());
    }

    /** O mesmo animal numa chave de sessão nova é outra pesagem: só a chave da sessão decide o reenvio. */
    public function test_outra_chave_com_os_mesmos_animais_e_outra_sessao(): void
    {
        [$vaca] = $this->criarAnimais(1);

        $this->pesagens->registrarSessao($this->jose, $this->fazenda, $this->curral([$vaca => 280.5], 'sessao-a'));
        $segunda = $this->pesagens->registrarSessao($this->jose, $this->fazenda, $this->curral([$vaca => 283.25], 'sessao-b'));

        $this->assertFalse($segunda['reenvio_detectado']);
        $this->assertSame(2, SessaoPesagem::where('fazenda_id', $this->fazenda)->count());
        $this->assertSame(2, Pesagem::where('animal_id', $vaca)->count());
    }
}
