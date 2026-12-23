<?php

namespace Tests\Feature\VerticalSuporteSugestoesAdmin;

use App\Models\ConversaSuporte;
use App\Models\Notificacao;
use App\Models\Sugestao;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\Feature\VerticalConfiguracoes\Concerns\PreparaMigracaoDaEtapa5;
use Tests\TestCase;

/** E5-A3.04: o aviso no app (fazenda, link, chave) e o aviso sem sugestão e sem conversa. */
class MigracaoAvisosTest extends TestCase
{
    use PreparaMigracaoDaEtapa5, RefreshDatabase;

    private const MIGRACAO = '2026_12_23_530003_avisos_no_app';

    private int $usuarioId;

    private int $fazendaId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazendaId = $this->fazenda();
        $this->usuarioId = $this->usuario();
    }

    private function sugestao(): int
    {
        return Sugestao::create(['fazenda_id' => $this->fazendaId, 'usuario_id' => $this->usuarioId, 'mensagem' => 'x', 'chave_idempotencia' => 'sug-1'])->id;
    }

    /** @param  array<string, mixed>  $extra */
    private function aviso(array $extra = []): Notificacao
    {
        return Notificacao::create($extra + ['usuario_id' => $this->usuarioId, 'para_administrador' => false, 'tipo' => 'aviso', 'mensagem' => 'Aviso']);
    }

    public function test_sobe_desce_e_sobe_com_um_aviso_antigo_de_sugestao_igual(): void
    {
        $sugestao = $this->sugestao();
        $this->migracao(self::MIGRACAO)->down();
        foreach (['fazenda_id', 'link', 'chave_do_aviso'] as $coluna) {
            $this->assertFalse(Schema::hasColumn('notificacoes', $coluna), $coluna);
        }
        $id = DB::table('notificacoes')->insertGetId([
            'usuario_id' => $this->usuarioId, 'para_administrador' => false, 'tipo' => 'sugestao_respondida', 'mensagem' => 'Respondida',
            'sugestao_id' => $sugestao, 'created_at' => '2026-10-01 10:00:00', 'updated_at' => '2026-10-01 10:00:00',
        ]);
        $antes = (array) $this->linha($id, 'notificacoes');

        $this->migracao(self::MIGRACAO)->up();

        $depois = (array) $this->linha($id, 'notificacoes');
        $this->assertSame($antes, array_intersect_key($depois, $antes));
        $this->assertNull($depois['fazenda_id']);
        $this->assertNull($depois['link']);
        $this->assertNull($depois['chave_do_aviso']);

        $this->migracao(self::MIGRACAO)->down();
        $this->assertSame($antes, (array) $this->linha($id, 'notificacoes'));
        $this->migracao(self::MIGRACAO)->up();
        $this->assertTrue(Schema::hasIndex('notificacoes', ['usuario_id', 'lida_em']));
    }

    public function test_o_down_para_com_aviso_sem_sugestao_e_sem_conversa(): void
    {
        $this->aviso(['chave_do_aviso' => 'suspensao-1-usuario-1', 'fazenda_id' => $this->fazendaId, 'link' => '/titular?titular=1']);

        $this->recusaDescer(self::MIGRACAO, '1 aviso(s)');
        $this->assertSame('/titular?titular=1', Notificacao::sole()->link);
    }

    public function test_o_aviso_sem_origem_e_sem_chave_continua_recusado(): void
    {
        $this->expectException(LogicException::class);
        $this->aviso();
    }

    public function test_o_aviso_de_duas_origens_continua_recusado_mesmo_com_chave(): void
    {
        $conversa = ConversaSuporte::create(['fazenda_id' => $this->fazendaId, 'usuario_id' => $this->usuarioId, 'mensagem' => 'x', 'chave_idempotencia' => 'conv-1'])->id;

        $this->expectException(LogicException::class);
        $this->aviso(['sugestao_id' => $this->sugestao(), 'conversa_suporte_id' => $conversa, 'chave_do_aviso' => 'duas-origens']);
    }

    public function test_a_chave_do_aviso_e_unica_no_banco(): void
    {
        $this->aviso(['chave_do_aviso' => 'suspensao-7-usuario-3']);
        $this->aviso(['chave_do_aviso' => 'suspensao-7-usuario-4']);

        $this->expectException(QueryException::class);
        $this->aviso(['chave_do_aviso' => 'suspensao-7-usuario-3']);
    }
}
