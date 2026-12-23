<?php

namespace Tests\Feature\VerticalTitular;

use App\Models\Conta;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\TransferenciaFazenda;
use App\Services\TitularService;
use App\Services\Travas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Jornadas\Apoio\Efeitos;
use Tests\Feature\VerticalConfiguracoes\Concerns\PreparaConfiguracoes;
use Tests\Feature\VerticalMovimentoPastagem\Concerns\TravasQueAnotam;
use Tests\TestCase;

/** E5-A3.05 (TIT2; PL7 = A): o "Corrigir o documento" do titular inteiro. */
class CorrigirDocumentoTest extends TestCase
{
    use PreparaConfiguracoes {
        setUp as prepararFazendas;
    }
    use RefreshDatabase;

    private const RECUSA = ['mensagem' => 'Fazenda não encontrada.', 'codigo' => 'fazenda_nao_encontrada'];

    private const CNPJ = '11222333000181';

    private Titular $titular;

    private int $boaVista;

    protected function setUp(): void
    {
        $this->prepararFazendas();
        $this->titular = Titular::create(['documento' => '12345678909', 'tipo_documento' => 'cpf']);
        Fazenda::whereKey($this->fazenda)->update(['nome' => 'Fazenda Três Barras', 'titular_id' => $this->titular->id]);
        $this->boaVista = Fazenda::create(['nome' => 'Fazenda Boa Vista', 'estado' => 'MT', 'titular_id' => $this->titular->id])->id;
        Papel::create(['usuario_id' => $this->usuario, 'fazenda_id' => $this->boaVista, 'papel' => 'dono']);
    }

    private function corrigir(string $documento = '11.222.333/0001-81', string $chave = 'corrigir-1', ?string $token = null)
    {
        return $this->como($token ?? $this->token)->postJson('/api/titulares/'.$this->titular->id.'/corrigir-documento', [
            'documento' => $documento, 'chave_idempotencia' => $chave,
        ]);
    }

    private function recusa(string $frase, string $documento = self::CNPJ): void
    {
        $efeitos = Efeitos::de(fn () => $this->corrigir($documento));
        $efeitos->retorno->assertStatus(422)->assertExactJson(['mensagem' => $frase]);
        $efeitos->nadaNovo($frase);
        $this->assertSame('12345678909', $this->titular->fresh()->documento);
    }

    private function eventos(): Collection
    {
        return EventoDominio::where('tipo', 'titular_corrigido')->orderBy('fazenda_id')->get();
    }

    public function test_o_documento_muda_no_titular_e_as_duas_fazendas_acompanham(): void
    {
        $conta = Conta::create(['titular_id' => $this->titular->id, 'tipo' => 'externa', 'nome' => 'Banco', 'chave_idempotencia' => 'conta-1']);

        $this->corrigir()->assertOk()
            ->assertJsonPath('reenvio_detectado', false)
            ->assertJsonPath('titular.documento', '11.222.333/0001-81')
            ->assertJsonPath('titular.tipo', 'cnpj');

        $this->assertSame([self::CNPJ, 'cnpj'], [$this->titular->fresh()->documento, $this->titular->fresh()->tipo_documento]);
        $this->assertSame(1, Titular::count());
        $this->assertSame([$this->titular->id, $this->titular->id], Fazenda::whereIn('id', [$this->fazenda, $this->boaVista])->orderBy('id')->pluck('titular_id')->all());
        $this->assertSame($this->titular->id, $conta->fresh()->titular_id);

        $eventos = $this->eventos();
        $this->assertSame([$this->fazenda, $this->boaVista], $eventos->pluck('fazenda_id')->all());
        foreach ($eventos as $evento) {
            $this->assertSame($this->usuario, $evento->usuario_id);
            $this->assertSame(['documento' => '12345678909', 'tipo_documento' => 'cpf'], $evento->payload['antes']);
            $this->assertSame(['documento' => self::CNPJ, 'tipo_documento' => 'cnpj'], $evento->payload['depois']);
        }
    }

    public function test_a_mesma_chave_de_novo_nao_grava_outro_evento(): void
    {
        $this->corrigir()->assertOk();

        $efeitos = Efeitos::de(fn () => $this->corrigir());
        $efeitos->retorno->assertOk()->assertJsonPath('reenvio_detectado', true);
        $efeitos->nadaNovo('o reenvio');
        $this->assertCount(2, $this->eventos());
    }

    public function test_so_o_dono_corrige(): void
    {
        Papel::create(['usuario_id' => $this->outroUsuario, 'fazenda_id' => $this->fazenda, 'papel' => 'gerente']);

        $efeitos = Efeitos::de(fn () => $this->corrigir(token: $this->outroToken));
        $efeitos->retorno->assertStatus(422)->assertExactJson(self::RECUSA);
        $efeitos->nadaNovo('o gerente');
        $this->assertSame('12345678909', $this->titular->fresh()->documento);
    }

    public function test_suspensa_e_aprovada_nao_se_corrigem_e_vem_antes_do_digito(): void
    {
        $kyc = Kyc::create(['titular_id' => $this->titular->id, 'status' => 'suspenso', 'verificado_em' => '2026-12-23 14:00:00']);
        $this->recusa('A verificação deste titular está suspensa. Fale com o suporte.', '12.345.678/0001-90');

        $kyc->update(['status' => 'aprovado']);
        $this->recusa('Este documento já foi verificado e não se corrige mais por aqui. Fale com o suporte.', '12.345.678/0001-90');
    }

    public function test_as_recusas_do_documento_nao_dizem_de_quem_e_nem_qual_fazenda(): void
    {
        $this->recusa('CPF ou CNPJ inválido.', '12.345.678/0001-90');
        $this->recusa('Este já é o documento do titular.', '123.456.789-09');

        Titular::create(['documento' => '11144477735', 'tipo_documento' => 'cpf']);
        $this->recusa('Este CPF ou CNPJ já está em uso. Para usar este documento, fale com o suporte.', '111.444.777-35');

        Fazenda::whereKey($this->outraFazenda)->update(['titular_id' => $this->titular->id]);
        $this->recusa('Este titular tem uma fazenda de que você não é dono. Para corrigir o documento, fale com o suporte.');
        $this->assertCount(0, $this->eventos());
    }

    public function test_a_transferencia_antiga_continua_entre_fazendas_do_mesmo_titular(): void
    {
        $transferencia = TransferenciaFazenda::create([
            'fazenda_origem_id' => $this->fazenda, 'fazenda_destino_id' => $this->boaVista, 'registrado_por_usuario_id' => $this->usuario,
            'data_transferencia' => '2026-11-10', 'chave_idempotencia' => 'transf-1',
        ]);

        $this->corrigir()->assertOk();

        $origem = Fazenda::findOrFail($transferencia->fazenda_origem_id);
        $destino = Fazenda::findOrFail($transferencia->fazenda_destino_id);
        $this->assertSame($this->titular->id, $origem->titular_id);
        $this->assertSame($this->titular->id, $destino->titular_id);
    }

    public function test_a_ordem_das_travas_e_conta_titular_fazendas_e_papeis(): void
    {
        $espia = new TravasQueAnotam;
        $this->app->instance(Travas::class, $espia);
        DB::listen(function ($consulta) use ($espia) {
            if (! $espia->dentro) {
                $espia->lista[] = strtolower($consulta->sql);
            }
        });

        app(TitularService::class)->corrigir($this->usuario, $this->titular->id, self::CNPJ, 'ordem-1');

        $this->assertSame(
            ['contaCompartilhada', 'titular', 'fazendas', 'papelAtivoCompartilhado', 'papelAtivoCompartilhado'],
            array_column($espia->chamadas, 0),
        );
        $this->assertSame([$this->titular->id, false], $espia->chamadas[1][1], 'o titular é travado de forma exclusiva');
        $this->assertSame([[$this->fazenda, $this->boaVista]], $espia->chamadas[2][1]);
        // Nenhuma trava depois da primeira gravação.
        $gravou = false;
        foreach ($espia->lista as $item) {
            $gravou = $gravou || preg_match('/^(insert into|update|delete from) /', $item) === 1;
            $this->assertFalse($gravou && str_starts_with($item, 'trava:'), implode(' > ', $espia->lista));
        }
        $this->assertTrue($gravou);
    }
}
