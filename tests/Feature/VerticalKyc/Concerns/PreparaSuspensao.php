<?php

namespace Tests\Feature\VerticalKyc\Concerns;

use App\Models\Animal;
use App\Models\Anuncio;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Negociacao;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\AnuncioService;
use App\Services\AuthService;
use App\Services\KycService;
use App\Services\NegociacaoService;

/** A gente e as fazendas dos testes da suspensão (E5-A3.13): a Ribeiro Agropecuária, com a Cachoeira e a Barreiro. */
trait PreparaSuspensao
{
    private int $admin;

    private int $ana;

    private int $joao;

    private int $paulo;

    private Titular $ribeiro;

    private int $cachoeira;

    private int $barreiro;

    private int $chaves = 0;

    private function pessoa(string $nome, string $email): int
    {
        return app(AuthService::class)->registrar($nome, $email, null, 'senha123')->id;
    }

    /** @param  array<int, string>  $papeis  usuário => papel */
    private function fazendaDe(string $nome, int $titularId, array $papeis): int
    {
        $fazenda = Fazenda::create(['nome' => $nome, 'estado' => 'MT', 'titular_id' => $titularId])->id;
        foreach ($papeis as $usuario => $papel) {
            Papel::create(['usuario_id' => $usuario, 'fazenda_id' => $fazenda, 'papel' => $papel]);
        }

        return $fazenda;
    }

    private function prepararRibeiro(): void
    {
        $this->admin = $this->pessoa('Equipe Bovino', 'equipe@bovino.agr.br');
        Usuario::whereKey($this->admin)->update(['eh_administrador' => true]);
        $this->ana = $this->pessoa('Ana Ribeiro', 'ana@ribeiro.com');
        $this->joao = $this->pessoa('João Gerente', 'joao@ribeiro.com');
        $this->paulo = $this->pessoa('Paulo Ribeiro', 'paulo@ribeiro.com');

        $this->ribeiro = Titular::create(['documento' => '11222333000181', 'tipo_documento' => 'cnpj']);
        $this->cachoeira = $this->fazendaDe('Fazenda Cachoeira', $this->ribeiro->id, [$this->ana => 'dono', $this->joao => 'gerente']);
        $this->barreiro = $this->fazendaDe('Fazenda Barreiro', $this->ribeiro->id, [$this->ana => 'dono', $this->paulo => 'dono']);
        app(KycService::class)->enviar($this->ana, $this->ribeiro->id, 'Ribeiro Agropecuária Ltda.', true, true, 'envio-ribeiro');
    }

    /** Outra fazenda, com titular verificado. @return array{0:int,1:int} fazenda, dono */
    private function vizinha(string $nome, string $documento, string $email): array
    {
        $dono = $this->pessoa("Dono da {$nome}", $email);
        $titular = Titular::create(['documento' => $documento, 'tipo_documento' => 'cpf']);
        Kyc::create(['titular_id' => $titular->id, 'status' => 'aprovado', 'verificado_em' => now()]);

        return [$this->fazendaDe($nome, $titular->id, [$dono => 'dono']), $dono];
    }

    private function anunciar(int $fazenda, int $usuario, float $preco): Anuncio
    {
        $animal = Animal::create(['fazenda_id' => $fazenda, 'custo_aquisicao' => 1234.56, 'status' => 'ativo', 'sexo' => 'macho']);

        return app(AnuncioService::class)->publicar($usuario, $fazenda, $preco, [$animal->id], 'anuncio-'.++$this->chaves)['anuncio'];
    }

    private function proporEm(Anuncio $anuncio, int $fazenda, int $usuario, float $preco): Negociacao
    {
        return app(NegociacaoService::class)->propor($usuario, $anuncio->id, $fazenda, $preco, 'proposta-'.++$this->chaves)['negociacao'];
    }

    private function fechar(Negociacao $negociacao, int $vendedor, int $comprador): void
    {
        $servico = app(NegociacaoService::class);
        $servico->aceitar($vendedor, $negociacao->id);
        $servico->confirmarVendedor($vendedor, $negociacao->id);
        $servico->confirmarComprador($comprador, $negociacao->id);
    }
}
