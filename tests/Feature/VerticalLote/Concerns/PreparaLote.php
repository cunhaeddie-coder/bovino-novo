<?php

namespace Tests\Feature\VerticalLote\Concerns;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\AuthService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Preparo comum dos testes da E4 (lote sem custo, DA10 a DA12).
 *
 * Os testes descrevem a regra de negócio (quantidade, soma e média lidas dos
 * animais ativos do lote), nunca a existência das colunas
 * lotes.qtd_animais / lotes.custo_aquisicao, que a migração da DA11 tira. Por
 * isso o lote de preparo é gravado direto, preenchendo só as colunas que o
 * banco tiver.
 */
trait PreparaLote
{
    /** @return array{0:int,1:int,2:string} fazenda, usuário, token */
    private function fazendaComDono(string $nome, string $email, bool $comKyc = false): array
    {
        $dados = ['nome' => $nome, 'estado' => 'MT'];
        if ($comKyc) {
            $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']);
            Kyc::create(['titular_id' => $titular->id, 'status' => 'aprovado', 'verificado_em' => now()]);
            $dados['titular_id'] = $titular->id;
        }
        $fazenda = Fazenda::create($dados)->id;
        $usuario = app(AuthService::class)->registrar('Dono '.$nome, $email, null, 'senha123');
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $fazenda, 'papel' => 'dono']);
        $token = Usuario::where('email', $email)->firstOrFail()->createToken('teste')->plainTextToken;

        return [$fazenda, $usuario->id, $token];
    }

    private function como(string $token): self
    {
        app('auth')->forgetGuards();

        return $this->withHeader('Authorization', "Bearer {$token}");
    }

    /** Animal ativo, sem lote, com custo próprio (vale hoje e depois da E4). */
    private function animalSemLote(int $fazenda, float $custo, array $extra = []): Animal
    {
        return Animal::create(array_merge(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo'], $extra));
    }

    /**
     * Lote com um animal para cada custo da lista, gravado direto no banco
     * (a guarda do Animal de hoje recusa lote e custo juntos; a da E4 aceita).
     *
     * @param  float[]  $custos
     * @return array{0:int,1:int[]} lote, ids dos animais na ordem dos custos
     */
    private function loteComAnimais(int $fazenda, array $custos, string $nome = 'Lote de teste'): array
    {
        $linha = ['fazenda_id' => $fazenda, 'created_at' => now(), 'updated_at' => now()];
        if (Schema::hasColumn('lotes', 'nome')) {
            $linha['nome'] = $nome;
        }
        if (Schema::hasColumn('lotes', 'qtd_animais')) {
            $linha['qtd_animais'] = count($custos);
        }
        if (Schema::hasColumn('lotes', 'custo_aquisicao')) {
            $linha['custo_aquisicao'] = array_sum($custos);
        }
        $lote = DB::table('lotes')->insertGetId($linha);

        $ids = array_map(fn (float $custo) => DB::table('animais')->insertGetId([
            'fazenda_id' => $fazenda, 'lote_id' => $lote, 'custo_aquisicao' => $custo, 'status' => 'ativo',
            'created_at' => now(), 'updated_at' => now(),
        ]), $custos);

        return [$lote, $ids];
    }

    /** Soma do custo dos animais ATIVOS do lote, lida dos animais (nunca de coluna do lote). */
    private function somaDoLote(int $lote): float
    {
        return round((float) DB::table('animais')->where('lote_id', $lote)->where('status', 'ativo')->sum('custo_aquisicao'), 2);
    }

    private function qtdDoLote(int $lote): int
    {
        return DB::table('animais')->where('lote_id', $lote)->where('status', 'ativo')->count();
    }
}
