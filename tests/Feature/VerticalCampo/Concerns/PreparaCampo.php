<?php

namespace Tests\Feature\VerticalCampo\Concerns;

use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AuthService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\VerticalPesagem\Concerns\PreparaPesagem;

/**
 * Apoio dos testes da tela de campo (etapa 4, pacote 7, E4-A7.02). A fazenda e o dono Bruno Costa vêm do `PreparaCompraDesfazivel`; aqui
 * entram o vaqueiro José Pereira (papel `vaqueiro`), o gerente Beto Lima e os atalhos dos pedidos.
 *
 * O contrato que os testes fixam (a E4-A7.05 e a E4-A7.06 seguem):
 *  - `POST /api/campo/envios` (multipart): `fazenda_id`, `tipo` (`pesagem` ou `ocorrencia`), `chave_idempotencia` (a do aparelho), `dia`
 *    (AAAA-MM-DD), `terminado_em` (instante do aparelho, opcional) e, na pesagem, `lote_id` (rótulo, opcional) e
 *    `pesagens: [{animal_id, peso}]`; na ocorrência, `alvo_tipo` (`animal`, `lote`, `piquete`, `outro`), `alvo_id`, `texto` e `fotos[]`.
 *    Resposta 201 (200 no reenvio): `{reenvio_detectado, envio: {...}}`.
 *  - `POST /api/validar/{envio}/{validar|relato|juntar|descartar|voltar}` (dono e gerente), com `fazenda_id`; o `validar` leva `tirar`
 *    (os animais tirados), o `juntar` leva `destino_id` e o `descartar` leva `motivo`.
 */
trait PreparaCampo
{
    use PreparaPesagem;

    private int $vaqueiroId;

    private int $gerenteId;

    private string $tokenDoVaqueiro;

    private string $tokenDoGerente;

    private string $tokenDoDono;

    private function prepararCampo(): void
    {
        $this->prepararFazenda();
        Storage::fake('campo');
        $this->tokenDoDono = $this->token;
        $vaqueiro = app(AuthService::class)->registrar('José Pereira', 'jose@fazenda.com', null, 'senha123');
        Papel::create(['usuario_id' => $vaqueiro->id, 'fazenda_id' => $this->fazenda, 'papel' => 'vaqueiro']);
        $this->vaqueiroId = $vaqueiro->id;
        $this->tokenDoVaqueiro = Usuario::findOrFail($vaqueiro->id)->createToken('teste')->plainTextToken;
        $gerente = app(AuthService::class)->registrar('Beto Lima', 'beto@fazenda.com', null, 'senha123');
        Papel::create(['usuario_id' => $gerente->id, 'fazenda_id' => $this->fazenda, 'papel' => 'gerente']);
        $this->gerenteId = $gerente->id;
        $this->tokenDoGerente = Usuario::findOrFail($gerente->id)->createToken('teste')->plainTextToken;
    }

    private function como(string $quem): static
    {
        $this->token = match ($quem) {
            'vaqueiro' => $this->tokenDoVaqueiro,
            'gerente' => $this->tokenDoGerente,
            default => $this->tokenDoDono,
        };

        return $this;
    }

    private function foto(string $nome = 'cerca.jpg', int $kb = 40): UploadedFile
    {
        return UploadedFile::fake()->image($nome, 120, 90)->size($kb);
    }

    /** A ocorrência do vaqueiro (ou de quem for, pelo `como`). */
    private function contar(string $chave, array $troca = [], array $fotos = []): TestResponse
    {
        $corpo = $troca + [
            'fazenda_id' => $this->fazenda, 'tipo' => 'ocorrencia', 'chave_idempotencia' => $chave, 'dia' => $this->diaAtras(1),
            'terminado_em' => $this->diaAtras(1).' 17:05:00', 'alvo_tipo' => 'outro', 'texto' => 'A bomba do poço parou.',
        ];
        if ($fotos !== []) {
            $corpo['fotos'] = $fotos;
        }
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer {$this->token}", 'Accept' => 'application/json'])->post('/api/campo/envios', $corpo);
    }

    /** @param  array<int, float|int|string>  $pesos  `[animal_id => peso]` */
    private function enviarPesagem(array $pesos, string $chave, array $troca = []): TestResponse
    {
        $linhas = [];
        foreach ($pesos as $animal => $peso) {
            $linhas[] = ['animal_id' => $animal, 'peso' => $peso];
        }
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer {$this->token}", 'Accept' => 'application/json'])->postJson('/api/campo/envios', $troca + [
            'fazenda_id' => $this->fazenda, 'tipo' => 'pesagem', 'chave_idempotencia' => $chave, 'dia' => $this->diaAtras(1),
            'terminado_em' => $this->diaAtras(1).' 07:15:00', 'pesagens' => $linhas,
        ]);
    }

    /** A ação da validação sobre o envio, feita por quem está em `como`. */
    private function validar(int $envio, string $acao, array $corpo = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer {$this->token}", 'Accept' => 'application/json'])
            ->postJson("/api/validar/{$envio}/{$acao}", $corpo + ['fazenda_id' => $this->fazenda]);
    }

    private function envioAberto(string $chave): int
    {
        return (int) DB::table('envios_campo')->where('chave_idempotencia', $chave)->value('id');
    }

    /** @return array<string, mixed> o que a recusa não pode mexer */
    private function retratoDoCampo(): array
    {
        $retrato = $this->retratoDaPesagem();
        foreach (['envios_campo', 'envio_fotos', 'eventos_saude', 'mortes', 'nascimentos', 'consumos_insumo'] as $tabela) {
            $retrato[$tabela] = DB::table($tabela)->count();
        }
        $retrato['_envios'] = DB::table('envios_campo')->orderBy('id')->get(['id', 'situacao', 'rodada', 'resolvido_por', 'fato_tipo', 'fato_id', 'juntado_a_id'])->map(fn ($e) => (array) $e)->all();

        return $retrato;
    }
}
