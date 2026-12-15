<?php

namespace Tests\Feature\VerticalDesfazer\Concerns;

use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AuthService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Apoio dos testes do desfazer da reprodução e do leite (pacote 2b, DE21): o cio, o exame, o protocolo e o lançamento do leite.
 * Traz os lançamentos e os seis casos que os quatro desfazeres têm em comum (a linha em `desfazeres`, o evento, o reenvio, a outra
 * chave, a chave que falta, o campo desconhecido, a outra fazenda e quem não opera). Cada classe de teste diz a rota, o tipo, o
 * evento e a frase do "já foi desfeito" do seu registro, e cria um registro com valores só dela (R3).
 */
trait PreparaReproducaoDesfazivel
{
    use LancaReproducao;
    use PreparaCompraDesfazivel;

    /** A rota do desfazer, sem a barra e sem o id: `marcacoes-cio`. */
    abstract protected function rotaDoDesfazer(): string;

    /** O `tipo` da linha em `desfazeres`: `marcacao_cio`. */
    abstract protected function tipoDoDesfazer(): string;

    /** O `tipo` do evento de domínio: `marcacao_cio_desfeita`. */
    abstract protected function eventoDoDesfazer(): string;

    /** A chave do id do registro no payload do evento: `marcacao_id`. */
    abstract protected function chaveDoRegistroNoEvento(): string;

    /** A frase de "já foi desfeito", com o dia 08/12/2026. */
    abstract protected function fraseDeJaDesfeito(): string;

    /** A tabela do registro (que não pode mudar). */
    abstract protected function tabelaDoRegistro(): string;

    /** Um registro novo, desfazível, com valores só deste teste. */
    abstract protected function novoRegistro(): int;

    private function desfazerORegistro(int $id, string $chave, array $extra = [], ?int $fazenda = null): TestResponse
    {
        return $this->desfazerPelaRota($this->rotaDoDesfazer(), $id, $chave, $extra, $fazenda);
    }

    // ---- os casos comuns -------------------------------------------------------------------------

    public function test_comum_grava_a_linha_com_quem_quando_e_o_evento(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        $id = $this->novoRegistro();
        $registroAntes = (array) DB::table($this->tabelaDoRegistro())->where('id', $id)->first();

        $resposta = $this->desfazerORegistro($id, 'desfaz-comum-1', ['motivo' => 'Lançado por engano']);

        $resposta->assertStatus(201);
        $resposta->assertJsonPath('reenvio_detectado', false);
        $linha = DB::table('desfazeres')->sole();
        $resposta->assertJsonPath('desfazer.id', $linha->id);
        $resposta->assertJsonPath('desfazer.tipo', $this->tipoDoDesfazer());
        $this->assertSame($this->tipoDoDesfazer(), $linha->tipo);
        $this->assertSame($id, (int) $linha->registro_id);
        $this->assertSame(1, (int) $linha->ocorrencia);
        $this->assertSame($this->fazenda, (int) $linha->fazenda_id);
        $this->assertSame($this->usuarioId, (int) $linha->usuario_id);
        $this->assertSame('Lançado por engano', $linha->motivo);
        $this->assertSame('desfaz-comum-1', $linha->chave_idempotencia);
        $this->assertSame('2026-12-08 15:00:00', substr((string) $linha->created_at, 0, 19));

        $evento = DB::table('eventos_dominio')->where('tipo', $this->eventoDoDesfazer())->sole();
        $this->assertSame('desfaz-comum-1:evento', $evento->chave_idempotencia);
        $this->assertSame($this->usuarioId, (int) $evento->usuario_id);
        $payload = json_decode((string) $evento->payload, true);
        $this->assertSame($id, $payload[$this->chaveDoRegistroNoEvento()]);
        $this->assertSame((int) $linha->id, $payload['desfazer_id']);
        $this->assertSame($this->fazenda, $payload['fazenda_id']);

        $this->assertSame($registroAntes, (array) DB::table($this->tabelaDoRegistro())->where('id', $id)->first(), 'o registro não muda (INV-026)');
    }

    public function test_comum_o_motivo_e_opcional(): void
    {
        $id = $this->novoRegistro();

        $this->desfazerORegistro($id, 'desfaz-sem-motivo')->assertStatus(201);

        $this->assertNull(DB::table('desfazeres')->sole()->motivo);
    }

    public function test_comum_o_reenvio_pela_mesma_chave_devolve_200_e_nada_novo(): void
    {
        $id = $this->novoRegistro();
        $primeira = $this->desfazerORegistro($id, 'desfaz-reenvio');
        $primeira->assertStatus(201);
        $desfazeres = DB::table('desfazeres')->count();
        $eventos = DB::table('eventos_dominio')->count();

        $segunda = $this->desfazerORegistro($id, 'desfaz-reenvio');

        $segunda->assertStatus(200);
        $segunda->assertJsonPath('reenvio_detectado', true);
        $segunda->assertJsonPath('desfazer.id', $primeira->json('desfazer.id'));
        $this->assertSame($desfazeres, DB::table('desfazeres')->count());
        $this->assertSame($eventos, DB::table('eventos_dominio')->count());
    }

    public function test_comum_outra_chave_no_desfeito_diz_que_ja_foi_desfeito(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        $id = $this->novoRegistro();
        $this->desfazerORegistro($id, 'desfaz-uma-vez-1')->assertStatus(201);

        $resposta = $this->desfazerORegistro($id, 'desfaz-uma-vez-2');

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', $this->fraseDeJaDesfeito());
        $this->assertSame(1, DB::table('desfazeres')->count());
        $this->assertSame(1, DB::table('eventos_dominio')->where('tipo', $this->eventoDoDesfazer())->count());
    }

    public function test_comum_a_chave_que_falta_e_o_campo_desconhecido_sao_422_sem_efeito(): void
    {
        $id = $this->novoRegistro();

        $this->auth()->postJson("/api/{$this->rotaDoDesfazer()}/{$id}/desfazer", ['fazenda_id' => $this->fazenda])->assertStatus(422);
        $this->desfazerORegistro($id, 'desfaz-campo', ['quantidade' => 3])->assertStatus(422);

        $this->assertSame(0, DB::table('desfazeres')->count());
    }

    public function test_comum_o_registro_de_outra_fazenda_recebe_a_resposta_do_inexistente(): void
    {
        $id = $this->novoRegistro();
        $outra = $this->outraFazendaDoTitular();

        $deFora = $this->desfazerORegistro($id, 'desfaz-de-fora', [], $outra);
        $inexistente = $this->desfazerORegistro(987654, 'desfaz-inexistente');

        $deFora->assertStatus(422);
        $inexistente->assertStatus(422);
        $this->assertSame($inexistente->json('mensagem'), $deFora->json('mensagem'));
        $this->assertSame(0, DB::table('desfazeres')->count());
    }

    public function test_comum_quem_nao_opera_e_recusado_e_o_gerente_desfaz(): void
    {
        $id = $this->novoRegistro();
        $de_fora = app(AuthService::class)->registrar('Mariazinha', 'maria@outra.com', null, 'senha123');
        $token = Usuario::find($de_fora->id)->createToken('teste')->plainTextToken;
        app('auth')->forgetGuards();

        $this->withHeader('Authorization', "Bearer {$token}")->postJson("/api/{$this->rotaDoDesfazer()}/{$id}/desfazer", [
            'fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'desfaz-sem-papel',
        ])->assertStatus(422);
        $this->assertSame(0, DB::table('desfazeres')->count());

        $gerente = app(AuthService::class)->registrar('Eddie', 'eddie@fazenda.com', null, 'senha123');
        Papel::create(['usuario_id' => $gerente->id, 'fazenda_id' => $this->fazenda, 'papel' => 'gerente']);
        $tokenDoGerente = Usuario::find($gerente->id)->createToken('teste')->plainTextToken;
        app('auth')->forgetGuards();

        $this->withHeader('Authorization', "Bearer {$tokenDoGerente}")->postJson("/api/{$this->rotaDoDesfazer()}/{$id}/desfazer", [
            'fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'desfaz-gerente',
        ])->assertStatus(201);
        $this->assertSame($gerente->id, (int) DB::table('desfazeres')->sole()->usuario_id);
    }
}
