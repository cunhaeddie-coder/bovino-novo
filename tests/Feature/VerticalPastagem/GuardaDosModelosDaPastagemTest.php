<?php

namespace Tests\Feature\VerticalPastagem;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\MovimentoPastagem;
use App\Models\MovimentoPastagemAnimal;
use App\Models\MovimentoPastagemDestino;
use App\Models\Piquete;
use App\Models\PiqueteHistorico;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/**
 * PG06b, DAp3 (migração D, "Fechado em 04/12/2026"): as guardas dos modelos
 * da pastagem. Cada recusa lança LogicException e nada é gravado. Os modelos e
 * as colunas nascem na PG07; as linhas de partida entram direto no banco e os
 * testes gravam com forceCreate e forceFill, sem depender dos campos
 * preenchíveis.
 */
class GuardaDosModelosDaPastagemTest extends TestCase
{
    use RefreshDatabase;

    private int $fazenda;

    private int $outraFazenda;

    private int $usuario;

    private int $outroUsuario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Pedra Branca', 'estado' => 'GO'])->id;
        $this->outraFazenda = Fazenda::create(['nome' => 'Sítio Três Barras', 'estado' => 'MG'])->id;
        $this->usuario = app(AuthService::class)->registrar('Helena Prado', 'helena@pedrabranca.com', null, 'senha123')->id;
        $this->outroUsuario = app(AuthService::class)->registrar('Otávio Lemos', 'otavio@tresbarras.com', null, 'senha123')->id;
    }

    private function piqueteNoBanco(int $fazenda, string $nome, array $extra = []): int
    {
        return DB::table('piquetes')->insertGetId($extra + [
            'fazenda_id' => $fazenda, 'nome' => $nome, 'dias_descanso' => 30, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function loteNoBanco(string $nome): int
    {
        return DB::table('lotes')->insertGetId(['fazenda_id' => $this->fazenda, 'nome' => $nome, 'created_at' => now(), 'updated_at' => now()]);
    }

    // ---------------------------------------------------------------- Piquete

    private function recusaPiqueteNaCriacao(array $campos): void
    {
        try {
            Piquete::forceCreate($campos + ['fazenda_id' => $this->fazenda, 'nome' => 'Capim Alto', 'dias_descanso' => 28]);
            $this->fail('a criação devia ser recusada: '.json_encode($campos));
        } catch (LogicException) {
            $this->assertSame(0, DB::table('piquetes')->count());
        }
    }

    private function recusaPiqueteNaAtualizacao(array $campos): void
    {
        $id = $this->piqueteNoBanco($this->fazenda, 'Brejo Novo');
        $antes = (array) DB::table('piquetes')->where('id', $id)->first();

        try {
            Piquete::findOrFail($id)->forceFill($campos)->save();
            $this->fail('a atualização devia ser recusada: '.json_encode($campos));
        } catch (LogicException) {
            $this->assertEquals($antes, (array) DB::table('piquetes')->where('id', $id)->first());
        } finally {
            DB::table('piquetes')->where('id', $id)->delete();
        }
    }

    public function test_situacao_manual_calculada_ou_desconhecida_e_recusada(): void
    {
        $data = '2026-11-20';
        foreach (['ocupado', 'em_descanso', 'pousio', ''] as $valor) {
            $this->recusaPiqueteNaCriacao(['situacao_manual' => $valor, 'situacao_manual_desde' => $data]);
            $this->recusaPiqueteNaAtualizacao(['situacao_manual' => $valor, 'situacao_manual_desde' => $data]);
        }
    }

    public function test_situacao_sem_a_data_e_a_data_sem_a_situacao_sao_recusadas(): void
    {
        $this->recusaPiqueteNaCriacao(['situacao_manual' => 'reforma']);
        $this->recusaPiqueteNaCriacao(['situacao_manual_desde' => '2026-11-02']);
        $this->recusaPiqueteNaAtualizacao(['situacao_manual' => 'vedado']);
        $this->recusaPiqueteNaAtualizacao(['situacao_manual_desde' => '2026-11-02']);
    }

    public function test_as_tres_situacoes_a_mao_gravam_com_a_data(): void
    {
        foreach (['reforma' => '2026-10-05', 'vedado' => '2026-11-11', 'queimado' => '2026-12-01'] as $situacao => $data) {
            Piquete::forceCreate([
                'fazenda_id' => $this->fazenda, 'nome' => "Piquete {$situacao}", 'dias_descanso' => 30,
                'situacao_manual' => $situacao, 'situacao_manual_desde' => $data,
            ]);
            $this->assertSame($data, substr((string) DB::table('piquetes')->where('nome', "Piquete {$situacao}")->value('situacao_manual_desde'), 0, 10));
        }
        Piquete::forceCreate(['fazenda_id' => $this->fazenda, 'nome' => 'Sem situação', 'dias_descanso' => 30]);
        $this->assertSame(4, DB::table('piquetes')->count());
    }

    public function test_tamanho_sem_a_unidade_ou_sem_os_hectares_por_unidade_e_recusado(): void
    {
        $this->recusaPiqueteNaCriacao(['tamanho' => 12.5]);
        $this->recusaPiqueteNaCriacao(['tamanho' => 8, 'tamanho_unidade' => 'alqueire_paulista']);
        $this->recusaPiqueteNaCriacao(['tamanho' => 6.25, 'tamanho_hectares_por_unidade' => 2.42]);
        $this->recusaPiqueteNaCriacao(['tamanho_unidade' => 'hectare', 'tamanho_hectares_por_unidade' => 1]);
        $this->recusaPiqueteNaCriacao(['tamanho_unidade' => 'alqueire_mineiro']);
        $this->recusaPiqueteNaCriacao(['tamanho_hectares_por_unidade' => 4.84]);

        $this->recusaPiqueteNaAtualizacao(['tamanho' => 9.5]);
        $this->recusaPiqueteNaAtualizacao(['tamanho' => 3, 'tamanho_unidade' => 'hectare']);
        $this->recusaPiqueteNaAtualizacao(['tamanho' => 7, 'tamanho_hectares_por_unidade' => 1]);
        $this->recusaPiqueteNaAtualizacao(['tamanho_unidade' => 'alqueire_paulista', 'tamanho_hectares_por_unidade' => 2.42]);
    }

    public function test_tamanho_completo_grava(): void
    {
        Piquete::forceCreate([
            'fazenda_id' => $this->fazenda, 'nome' => 'Capim Alto', 'dias_descanso' => 28,
            'tamanho' => 12.5, 'tamanho_unidade' => 'alqueire_paulista', 'tamanho_hectares_por_unidade' => 2.42,
        ]);
        Piquete::forceCreate([
            'fazenda_id' => $this->fazenda, 'nome' => 'Quadra Velha', 'dias_descanso' => 28,
            'tamanho' => 3.75, 'tamanho_unidade' => 'outra', 'tamanho_unidade_nome' => 'Quadra goiana', 'tamanho_hectares_por_unidade' => 3.5,
        ]);

        $this->assertSame('Quadra goiana', DB::table('piquetes')->where('nome', 'Quadra Velha')->value('tamanho_unidade_nome'));
        $this->assertSame(2, DB::table('piquetes')->count());
    }

    public function test_nome_da_unidade_do_tamanho_numa_unidade_fixa_e_recusado(): void
    {
        $this->recusaPiqueteNaCriacao([
            'tamanho' => 5, 'tamanho_unidade' => 'hectare', 'tamanho_hectares_por_unidade' => 1, 'tamanho_unidade_nome' => 'Ha do vizinho',
        ]);
        $this->recusaPiqueteNaCriacao([
            'tamanho' => 5, 'tamanho_unidade' => 'alqueire_mineiro', 'tamanho_hectares_por_unidade' => 4.84, 'tamanho_unidade_nome' => 'Alqueire',
        ]);
        $this->recusaPiqueteNaAtualizacao([
            'tamanho' => 2, 'tamanho_unidade' => 'alqueire_paulista', 'tamanho_hectares_por_unidade' => 2.42, 'tamanho_unidade_nome' => 'Paulista',
        ]);
    }

    // -------------------------------------------------------- PiqueteHistorico

    private function historicoDoPiquete(): PiqueteHistorico
    {
        $id = DB::table('piquete_historico')->insertGetId([
            'fazenda_id' => $this->fazenda, 'piquete_id' => $this->piqueteNoBanco($this->fazenda, 'Curral Velho'),
            'usuario_id' => $this->usuario, 'tipo' => 'cadastrado', 'alteracoes' => json_encode(['nome' => [null, 'Curral Velho']]),
            'chave_idempotencia' => 'hist-piq-1', 'created_at' => now(),
        ]);

        return PiqueteHistorico::findOrFail($id);
    }

    public function test_historico_do_piquete_recusa_alterar(): void
    {
        $linha = $this->historicoDoPiquete();

        try {
            $linha->forceFill(['tipo' => 'excluido'])->save();
            $this->fail('alterar devia ser recusado');
        } catch (LogicException) {
            $this->assertSame('cadastrado', DB::table('piquete_historico')->value('tipo'));
        }
    }

    public function test_historico_do_piquete_recusa_apagar(): void
    {
        $linha = $this->historicoDoPiquete();

        try {
            $linha->delete();
            $this->fail('apagar devia ser recusado');
        } catch (LogicException) {
            $this->assertSame(1, DB::table('piquete_historico')->count());
        }
    }

    // -------------------------------------------------------- MovimentoPastagem

    private function movimentoNoBanco(array $extra = []): MovimentoPastagem
    {
        $id = DB::table('movimentos_pastagem')->insertGetId($extra + [
            'fazenda_id' => $this->fazenda, 'usuario_id' => $this->usuario, 'data' => '2026-11-15',
            'lote_id' => null, 'chave_idempotencia' => 'mov-'.uniqid(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return MovimentoPastagem::findOrFail($id);
    }

    private function recusaMovimento(MovimentoPastagem $movimento, array $campos, string $motivo): void
    {
        $antes = (array) DB::table('movimentos_pastagem')->where('id', $movimento->id)->first();

        try {
            $movimento->forceFill($campos)->save();
            $this->fail("devia ser recusado: {$motivo}");
        } catch (LogicException) {
            $this->assertEquals($antes, (array) DB::table('movimentos_pastagem')->where('id', $movimento->id)->first(), $motivo);
        }
    }

    public function test_movimento_recusa_apagar(): void
    {
        $movimento = $this->movimentoNoBanco();

        try {
            $movimento->delete();
            $this->fail('apagar devia ser recusado');
        } catch (LogicException) {
            $this->assertSame(1, DB::table('movimentos_pastagem')->count());
        }
    }

    public function test_movimento_recusa_mudar_a_data_ou_o_lote(): void
    {
        $lote = $this->loteNoBanco('Lote das Novilhas');
        $outroLote = $this->loteNoBanco('Lote dos Garrotes');
        $movimento = $this->movimentoNoBanco(['lote_id' => $lote]);

        $this->recusaMovimento($movimento, ['data' => '2026-11-16'], 'mudar a data');
        $this->recusaMovimento($movimento->fresh(), ['lote_id' => $outroLote], 'mudar o lote');
        $this->recusaMovimento($movimento->fresh(), ['lote_id' => null], 'tirar o lote');
        $this->recusaMovimento($movimento->fresh(), ['usuario_id' => $this->outroUsuario], 'mudar a pessoa');
    }

    public function test_movimento_recusa_o_desfeito_em_sem_o_desfeito_por_e_o_contrario(): void
    {
        $movimento = $this->movimentoNoBanco();

        $this->recusaMovimento($movimento, ['desfeito_em' => now()], 'desfeito_em sozinho');
        $this->recusaMovimento($movimento->fresh(), ['desfeito_por' => $this->outroUsuario], 'desfeito_por sozinho');
    }

    public function test_movimento_recusa_desfazer_junto_com_a_mudanca_de_outro_campo(): void
    {
        $movimento = $this->movimentoNoBanco(['data' => '2026-10-30']);

        $this->recusaMovimento($movimento, [
            'desfeito_em' => now(), 'desfeito_por' => $this->usuario, 'data' => '2026-10-31',
        ], 'desfazer e mudar a data');
    }

    public function test_movimento_marca_o_desfeito_uma_vez_e_recusa_a_segunda(): void
    {
        $movimento = $this->movimentoNoBanco(['data' => '2026-11-03']);

        $movimento->forceFill(['desfeito_em' => '2026-11-04 09:30:00', 'desfeito_por' => $this->outroUsuario])->save();

        $gravado = (array) DB::table('movimentos_pastagem')->where('id', $movimento->id)->first();
        $this->assertSame($this->outroUsuario, (int) $gravado['desfeito_por']);
        $this->assertSame('2026-11-04 09:30:00', substr((string) $gravado['desfeito_em'], 0, 19));

        $this->recusaMovimento($movimento->fresh(), ['desfeito_em' => '2026-11-05 18:00:00', 'desfeito_por' => $this->usuario], 'desfazer outra vez');
        $this->recusaMovimento($movimento->fresh(), ['desfeito_em' => null, 'desfeito_por' => null], 'reabrir o desfeito');
    }

    // ------------------------------------------- Destino e animal do movimento

    /** @return array{0:int,1:int} destino, animal-do-movimento */
    private function destinoEAnimal(): array
    {
        $movimento = $this->movimentoNoBanco();
        $piquete = $this->piqueteNoBanco($this->fazenda, 'Baixada');
        $origem = $this->piqueteNoBanco($this->fazenda, 'Morro Seco');
        $animal = DB::table('animais')->insertGetId([
            'fazenda_id' => $this->fazenda, 'custo_aquisicao' => 1800, 'status' => 'ativo', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $destino = DB::table('movimento_pastagem_destinos')->insertGetId([
            'movimento_id' => $movimento->id, 'piquete_id' => $piquete, 'descanso' => 'cumprido', 'dias_vazio' => 41, 'prazo_descanso' => 30,
        ]);
        $linha = DB::table('movimento_pastagem_animais')->insertGetId([
            'movimento_id' => $movimento->id, 'destino_id' => $destino, 'animal_id' => $animal, 'piquete_origem_id' => $origem,
        ]);

        return [$destino, $linha];
    }

    public function test_destino_do_movimento_recusa_alterar(): void
    {
        [$destino] = $this->destinoEAnimal();

        try {
            MovimentoPastagemDestino::findOrFail($destino)->forceFill(['descanso' => 'interrompido', 'dias_vazio' => 7])->save();
            $this->fail('alterar devia ser recusado');
        } catch (LogicException) {
            $gravado = DB::table('movimento_pastagem_destinos')->where('id', $destino)->first();
            $this->assertSame('cumprido', $gravado->descanso);
            $this->assertSame(41, (int) $gravado->dias_vazio);
        }
    }

    public function test_destino_do_movimento_recusa_apagar(): void
    {
        [$destino] = $this->destinoEAnimal();

        try {
            MovimentoPastagemDestino::findOrFail($destino)->delete();
            $this->fail('apagar devia ser recusado');
        } catch (LogicException) {
            $this->assertSame(1, DB::table('movimento_pastagem_destinos')->count());
        }
    }

    public function test_animal_do_movimento_recusa_alterar(): void
    {
        [, $linha] = $this->destinoEAnimal();
        $outraOrigem = $this->piqueteNoBanco($this->fazenda, 'Lagoa');
        $antes = DB::table('movimento_pastagem_animais')->where('id', $linha)->value('piquete_origem_id');

        try {
            MovimentoPastagemAnimal::findOrFail($linha)->forceFill(['piquete_origem_id' => $outraOrigem])->save();
            $this->fail('alterar devia ser recusado');
        } catch (LogicException) {
            $this->assertSame($antes, DB::table('movimento_pastagem_animais')->where('id', $linha)->value('piquete_origem_id'));
        }
    }

    public function test_animal_do_movimento_recusa_apagar(): void
    {
        [, $linha] = $this->destinoEAnimal();

        try {
            MovimentoPastagemAnimal::findOrFail($linha)->delete();
            $this->fail('apagar devia ser recusado');
        } catch (LogicException) {
            $this->assertSame(1, DB::table('movimento_pastagem_animais')->count());
        }
    }

    // ------------------------------------------------------------------ Animal

    public function test_animal_com_piquete_de_outra_fazenda_e_recusado_na_criacao(): void
    {
        $alheio = $this->piqueteNoBanco($this->outraFazenda, 'Pasto do Vizinho');

        try {
            Animal::forceCreate(['fazenda_id' => $this->fazenda, 'custo_aquisicao' => 2100, 'status' => 'ativo', 'piquete_id' => $alheio]);
            $this->fail('o piquete de outra fazenda devia ser recusado');
        } catch (LogicException) {
            $this->assertSame(0, DB::table('animais')->count());
        }
    }

    public function test_animal_com_piquete_de_outra_fazenda_e_recusado_na_atualizacao(): void
    {
        $proprio = $this->piqueteNoBanco($this->fazenda, 'Pasto da Sede');
        $alheio = $this->piqueteNoBanco($this->outraFazenda, 'Pasto do Vizinho');
        $animal = Animal::forceCreate(['fazenda_id' => $this->fazenda, 'custo_aquisicao' => 1950, 'status' => 'ativo', 'piquete_id' => $proprio]);
        $this->assertSame($proprio, (int) DB::table('animais')->where('id', $animal->id)->value('piquete_id'));

        try {
            $animal->forceFill(['piquete_id' => $alheio])->save();
            $this->fail('o piquete de outra fazenda devia ser recusado');
        } catch (LogicException) {
            $this->assertSame($proprio, (int) DB::table('animais')->where('id', $animal->id)->value('piquete_id'));
        }
    }
}
