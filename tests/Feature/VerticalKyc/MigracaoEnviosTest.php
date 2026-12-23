<?php

namespace Tests\Feature\VerticalKyc;

use App\Models\EnvioDeVerificacao;
use App\Models\Kyc;
use App\Models\SuspensaoDeVerificacao;
use App\Models\Titular;
use App\Support\DeclaracoesDaVerificacao;
use App\Support\MotivoDaSuspensao;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\Feature\VerticalConfiguracoes\Concerns\PreparaMigracaoDaEtapa5;
use Tests\TestCase;

/** E5-A3.02: os envios e as suspensões da verificação, e a volta das verificações de antes a "não enviada" (DQ13-R). */
class MigracaoEnviosTest extends TestCase
{
    use PreparaMigracaoDaEtapa5, RefreshDatabase;

    private const MIGRACAO = '2026_12_23_530002_envios_de_verificacao';

    private function titular(string $documento = '12345678909'): int
    {
        return Titular::create(['documento' => $documento, 'tipo_documento' => strlen($documento) === 11 ? 'cpf' : 'cnpj'])->id;
    }

    private function envio(int $titular, int $usuario, string $chave = 'envio-1'): EnvioDeVerificacao
    {
        return EnvioDeVerificacao::create([
            'titular_id' => $titular, 'usuario_id' => $usuario, 'nome' => 'Ribeiro Agropecuária Ltda.', 'tipo_documento' => 'cpf',
            'documento' => '12345678909', 'declaracao_uso' => DeclaracoesDaVerificacao::USO_DO_DOCUMENTO,
            'declaracao_ibama' => DeclaracoesDaVerificacao::REGULARIDADE_IBAMA, 'enviado_em' => '2026-12-23 14:00:00', 'chave_idempotencia' => $chave,
        ]);
    }

    private function suspensao(EnvioDeVerificacao $envio, string $motivo = MotivoDaSuspensao::EMBARGO_IBAMA): SuspensaoDeVerificacao
    {
        return SuspensaoDeVerificacao::create([
            'titular_id' => $envio->titular_id, 'envio_id' => $envio->id, 'motivo' => $motivo,
            'suspensa_em' => '2026-12-28 09:00:00', 'suspensa_por_usuario_id' => $envio->usuario_id,
        ]);
    }

    /** @return array<int, array{0: string, 1: ?string}> */
    private function kycs(): array
    {
        return Kyc::orderBy('id')->get()->map(fn (Kyc $k) => [$k->status, $k->motivo_reprovacao])->all();
    }

    public function test_sobe_voltando_os_kycs_de_antes_a_nao_enviada_e_desce_devolvendo(): void
    {
        $this->migracao(self::MIGRACAO)->down();
        $this->assertFalse(Schema::hasTable('envios_de_verificacao'));
        $this->assertFalse(Schema::hasTable('suspensoes_de_verificacao'));

        foreach ([['12345678909', 'aprovado', null], ['11144477735', 'reprovado', 'documento_invalido'], ['11222333000181', 'reprovado', 'embargo_ibama']] as [$documento, $status, $motivo]) {
            Kyc::create(['titular_id' => $this->titular($documento), 'status' => $status, 'motivo_reprovacao' => $motivo, 'verificado_em' => '2026-10-01 10:00:00']);
        }
        $antes = $this->kycs();

        $this->migracao(self::MIGRACAO)->up();
        $this->assertSame([['nao_enviada', null], ['nao_enviada', 'documento_invalido'], ['nao_enviada', 'embargo_ibama']], $this->kycs());

        $this->migracao(self::MIGRACAO)->down();
        $this->assertSame($antes, $this->kycs());
        $this->migracao(self::MIGRACAO)->up();
        $this->assertSame(3, Kyc::count());
    }

    public function test_o_down_para_com_envio_e_com_suspensao_sem_mudar_nada(): void
    {
        $titular = $this->titular();
        Kyc::create(['titular_id' => $titular, 'status' => 'aprovado', 'verificado_em' => '2026-12-23 14:00:00']);
        $envio = $this->envio($titular, $this->usuario());

        $this->recusaDescer(self::MIGRACAO, '1 envio(s) de verificação e 0 suspensão(ões)');
        $this->assertSame([['aprovado', null]], $this->kycs());

        $this->suspensao($envio);
        $this->recusaDescer(self::MIGRACAO, '1 suspensão(ões)');
        $this->assertSame([['aprovado', null]], $this->kycs());
        $this->assertSame(1, SuspensaoDeVerificacao::count());
    }

    public function test_a_chave_e_unica_por_titular_no_banco(): void
    {
        $usuario = $this->usuario();
        $um = $this->titular();
        $outro = $this->titular('11222333000181');
        $this->envio($um, $usuario, 'chave-igual');
        $this->envio($outro, $usuario, 'chave-igual');
        $this->assertSame(2, EnvioDeVerificacao::count());

        $this->expectException(QueryException::class);
        $this->envio($um, $usuario, 'chave-igual');
    }

    public function test_o_envio_nao_se_altera_nem_se_apaga(): void
    {
        $envio = $this->envio($this->titular(), $this->usuario());

        $this->assertRecusado(fn () => $envio->update(['nome' => 'Outro nome']));
        $this->assertRecusado(fn () => $envio->delete());
        $this->assertSame('Ribeiro Agropecuária Ltda.', EnvioDeVerificacao::sole()->nome);
    }

    public function test_a_suspensao_so_aceita_os_tres_motivos(): void
    {
        $envio = $this->envio($this->titular(), $this->usuario());

        foreach (array_keys(MotivoDaSuspensao::TEXTOS) as $motivo) {
            $this->assertSame($motivo, $this->suspensao($envio, $motivo)->motivo);
        }
        $this->assertRecusado(fn () => $this->suspensao($envio, 'porque_sim'));
        $this->assertSame(3, SuspensaoDeVerificacao::count());
    }

    public function test_da_suspensao_so_mudam_as_colunas_da_reativacao_uma_vez(): void
    {
        $usuario = $this->usuario();
        $suspensao = $this->suspensao($this->envio($this->titular(), $usuario));

        $this->assertRecusado(fn () => $suspensao->fresh()->update(['motivo' => MotivoDaSuspensao::INFORMACAO_FALSA]));
        $this->assertRecusado(fn () => $suspensao->fresh()->update(['reativada_em' => '2026-12-29 08:00:00', 'suspensa_em' => '2026-12-27 09:00:00']));

        $suspensao->fresh()->update(['reativada_em' => '2026-12-29 08:00:00', 'reativada_por_usuario_id' => $usuario]);
        $this->assertSame('2026-12-29 08:00:00', $suspensao->fresh()->reativada_em->format('Y-m-d H:i:s'));

        $this->assertRecusado(fn () => $suspensao->fresh()->update(['reativada_em' => '2026-12-30 08:00:00']));
        $this->assertRecusado(fn () => $suspensao->fresh()->delete());
    }

    private function assertRecusado(callable $acao): void
    {
        try {
            $acao();
            $this->fail('o modelo devia recusar');
        } catch (LogicException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
    }
}
