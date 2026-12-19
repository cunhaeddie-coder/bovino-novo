<?php

namespace Tests\Concerns;

use App\Models\Motorista;
use App\Models\OrdemFrete;
use App\Models\Usuario;
use App\Services\MotoristaService;
use App\Services\OrdemFreteService;
use App\Services\PropostaFreteService;

/**
 * Peças dos testes do frete (pacote 6): o pedido completo, o motorista aprovado e o frete contratado pelo caminho de verdade (pedir, dar
 * o lance, contratar). A contratação direta saiu (FM1 = A): todo frete nasce de um pedido.
 */
trait MontaFrete
{
    private int $contadorDoFrete = 0;

    /** Um CPF válido por motorista (os dez primeiros dígitos mudam; o dígito verificador sai da conta). */
    protected function cpfValido(int $semente): string
    {
        $base = str_pad((string) (100000000 + $semente), 9, '0', STR_PAD_LEFT);
        $digitos = array_map('intval', str_split($base));
        foreach ([9, 10] as $tamanho) {
            $soma = 0;
            for ($i = 0; $i < $tamanho; $i++) {
                $soma += $digitos[$i] * ($tamanho + 1 - $i);
            }
            $digitos[] = ($soma * 10) % 11 % 10;
        }

        return implode('', $digitos);
    }

    /** O pedido completo (FFR1, FM3 = A) com a data daqui a 10 dias; `$troca` muda o que o teste quiser. */
    protected function pedidoDeFrete(array $troca = []): array
    {
        return $troca + [
            'origem_cidade' => 'Corguinho', 'origem_uf' => 'MS', 'destino_cidade' => 'Campo Grande', 'destino_uf' => 'MS',
            'destino_nome' => 'Frigorífico Pantanal', 'cabecas' => 38, 'sexo' => 'macho', 'categoria' => 'adulto',
            'data_desejada' => now()->addDays(10)->format('Y-m-d'), 'embarque' => 'Curral da MS-080, km 32',
            'telefone_contato' => '(67) 99812-3456', 'observacao' => 'Embarque às 5h',
        ];
    }

    /** A conta de um motorista: com o e-mail confirmado, sem fazenda. */
    protected function contaDeMotorista(?string $nome = null): Usuario
    {
        $n = ++$this->contadorDoFrete;
        $conta = Usuario::create(['nome' => $nome ?? "Motorista {$n}", 'email' => "motorista{$n}.".uniqid().'@frota.com']);
        $conta->forceFill(['email_confirmado_em' => now()])->save();

        return $conta;
    }

    /** O cadastro "Sou motorista" completo, pendente. */
    protected function motoristaPendente(?string $nome = null): Motorista
    {
        $n = ++$this->contadorDoFrete;
        $conta = $this->contaDeMotorista($nome);

        return app(MotoristaService::class)->cadastrar($conta->id, [
            'documento' => $this->cpfValido($n), 'cnh' => str_pad((string) (12345678900 + $n), 11, '0', STR_PAD_LEFT),
            'placa' => 'ABC1D'.str_pad((string) ($n % 100), 2, '0', STR_PAD_LEFT), 'telefone' => '(67) 9912'.str_pad((string) (3000 + $n), 4, '0', STR_PAD_LEFT),
            'cidade' => 'Campo Grande', 'uf' => 'MS',
        ]);
    }

    protected function motoristaAprovado(?string $nome = null): Motorista
    {
        return app(MotoristaService::class)->aprovar($this->motoristaPendente($nome)->id);
    }

    /** O pedido aberto da fazenda. */
    protected function pedirFrete(int $usuarioId, int $fazendaId, string $chave, array $troca = []): OrdemFrete
    {
        return app(OrdemFreteService::class)->solicitar($usuarioId, $fazendaId, $chave, $this->pedidoDeFrete($troca))['ordem_frete'];
    }

    /** O pedido contratado com o motorista, pelo valor e vencimento dados (o lance e a contratação de verdade). */
    protected function freteContratado(int $usuarioId, int $fazendaId, Motorista $motorista, float $valor, string $chave, string $vencimento = '2026-12-31', array $troca = []): OrdemFrete
    {
        $ordem = $this->pedirFrete($usuarioId, $fazendaId, $chave, $troca);
        $lance = app(PropostaFreteService::class)->darLance($motorista->usuario_id, $ordem->id, $valor, "lance-{$chave}")['proposta'];

        return app(PropostaFreteService::class)->aceitarProposta($usuarioId, $ordem->id, $lance->id, $vencimento)['ordem_frete'];
    }
}
