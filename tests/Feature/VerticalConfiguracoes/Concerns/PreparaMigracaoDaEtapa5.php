<?php

namespace Tests\Feature\VerticalConfiguracoes\Concerns;

use App\Models\Fazenda;
use App\Services\AuthService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Apoio dos testes das migrações do pacote 2 da etapa 5: a migração pelo nome, linhas já gravadas e o down() que para. */
trait PreparaMigracaoDaEtapa5
{
    private function migracao(string $nome): Migration
    {
        return require database_path("migrations/{$nome}.php");
    }

    private function fazenda(string $nome = 'Fazenda Boa Esperança'): int
    {
        return Fazenda::create(['nome' => $nome, 'estado' => 'MT'])->id;
    }

    private function usuario(): int
    {
        return app(AuthService::class)->registrar('Ana Ribeiro', 'ana@boaesperanca.com', null, 'senha123')->id;
    }

    /** @param  array<string, mixed>  $extra */
    private function configuracao(int $fazenda, array $extra = []): int
    {
        return DB::table('configuracoes_fazenda')->insertGetId($extra + ['fazenda_id' => $fazenda, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function linha(int $id, string $tabela = 'configuracoes_fazenda'): object
    {
        return DB::table($tabela)->where('id', $id)->sole();
    }

    private function recusaDescer(string $nome, string $trecho): void
    {
        try {
            $this->migracao($nome)->down();
            $this->fail('o down() devia parar');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($trecho, $e->getMessage());
            $this->assertStringContainsString('Nada foi apagado.', $e->getMessage());
        }
    }
}
