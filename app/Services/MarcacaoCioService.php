<?php

namespace App\Services;

use App\Models\Animal;
use App\Models\MarcacaoCio;
use App\Models\Usuario;
use App\Services\Concerns\RegistraEventoDominio;
use DomainException;
use Illuminate\Database\QueryException;

/**
 * O núcleo do Vertical 17 (Marcação de Cio + Confirmação de Prenhez —
 * metade Marcação de Cio), nascido de
 * VERTICAL-MARCACAO-CIO-PRENHEZ.md, traduzindo
 * SCHEMA-CONTRATO-MARCACAO-CIO-PRENHEZ.md pra código real. Primeiro dos 2
 * pontos de ancoragem que faltavam no Histórico Reprodutivo (os outros 3 já
 * existem: Protocolo Reprodutivo, Confirmação de Prenhez — este mesmo
 * vertical —, Nascimento). INSERT puro, sem lockForUpdate() (mesma
 * categoria de risco de Nascimento/Produção Leiteira/Reclassificação,
 * hipótese a confirmar no spike).
 */
class MarcacaoCioService
{
    use RegistraEventoDominio;

    public function buscar(int $usuarioId, int $marcacaoId): ?MarcacaoCio
    {
        $marcacao = MarcacaoCio::find($marcacaoId);
        if (! $marcacao) {
            return null;
        }

        $usuario = Usuario::findOrFail($usuarioId);
        if (! $usuario->temRelacaoComFazenda($marcacao->fazenda_id)) {
            return null;
        }

        return $marcacao;
    }

    public function registrar(int $usuarioId, int $fazendaId, int $vacaId, int $rufiaoId, string $dataMarcacao, string $chaveIdempotencia): array
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = MarcacaoCio::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
            return ['reenvio_detectado' => true, 'marcacao' => $existente];
        }

        $vaca = Animal::where('fazenda_id', $fazendaId)->where('id', $vacaId)->first();
        if (! $vaca) {
            throw new DomainException("Vaca #{$vacaId} não encontrada ou não pertence a esta Fazenda.");
        }
        if ($vaca->status !== 'ativo') {
            throw new DomainException("A vaca nº {$vaca->id} não está no rebanho.");
        }
        $this->exigirSexo($vaca, Animal::SEXO_FEMEA, 'Vaca');

        $rufiao = Animal::where('fazenda_id', $fazendaId)->where('id', $rufiaoId)->first();
        if (! $rufiao) {
            throw new DomainException("Rufião #{$rufiaoId} não encontrado ou não pertence a esta Fazenda.");
        }
        if ($rufiao->status !== 'ativo') {
            throw new DomainException("O nº {$rufiao->id} não está no rebanho.");
        }
        $this->exigirSexo($rufiao, Animal::SEXO_MACHO, 'Rufião');
        $this->exigirQuemMonta($rufiao);

        try {
            $marcacao = MarcacaoCio::create([
                'fazenda_id' => $fazendaId,
                'vaca_id' => $vacaId,
                'rufiao_id' => $rufiaoId,
                'data_marcacao' => $dataMarcacao,
                'chave_idempotencia' => $chaveIdempotencia,
            ]);

            $this->registrarEvento('marcacao_cio_registrada', $fazendaId, $chaveIdempotencia, [
                'tipo' => 'marcacao_cio_registrada', 'marcacao_id' => $marcacao->id,
                'vaca_id' => $vacaId, 'rufiao_id' => $rufiaoId,
            ]);

            return ['reenvio_detectado' => false, 'marcacao' => $marcacao];
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                return ['reenvio_detectado' => true, 'marcacao' => MarcacaoCio::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->firstOrFail()];
            }
            throw $e;
        }
    }

    /** DAc5 (P3 (a)): touro (categoria reprodutor) ou rufião adulto marcado; o garrote marcado só quando virar adulto. */
    private function exigirQuemMonta(Animal $animal): void
    {
        $marca = $animal->funcao_reprodutiva;
        if ($animal->categoria === 'reprodutor') {
            return;
        }
        if ($marca === Animal::FUNCAO_RUFIAO && $animal->categoria === 'adulto') {
            return;
        }
        if ($animal->categoria === 'jovem' && $marca !== null) {
            $futuro = $marca === Animal::FUNCAO_TOURO ? 'touro' : 'rufião';
            throw new DomainException("O garrote nº {$animal->id} é futuro {$futuro}: ele entra em 'Quem montou' quando virar adulto.");
        }

        $rotulo = ['bezerro' => 'Bezerro', 'jovem' => 'Garrote', 'adulto' => 'Boi'][$animal->categoria] ?? ucfirst((string) $animal->categoria);
        $quem = $rotulo === '' ? "O nº {$animal->id}" : "O nº {$animal->id} ({$rotulo})";
        throw new DomainException("{$quem} não é rufião nem touro. Marque o rufião na ficha do animal.");
    }

    private function exigirSexo(Animal $animal, string $esperado, string $papel): void
    {
        if ($animal->sexo === Animal::SEXO_A_SEXAR) {
            throw new DomainException("{$papel} #{$animal->id} está sem sexo definido: informe o sexo em Animais antes de usar na Reprodução.");
        }
        if ($animal->sexo !== $esperado) {
            $quer = $esperado === Animal::SEXO_FEMEA ? 'fêmea' : 'macho';
            throw new DomainException("{$papel} #{$animal->id} não é {$quer}.");
        }
    }

    private function garantirRelacaoComFazenda(int $usuarioId, int $fazendaId): void
    {
        $usuario = Usuario::findOrFail($usuarioId);
        if (! $usuario->temRelacaoComFazenda($fazendaId)) {
            throw new DomainException("Operação recusada: usuário {$usuarioId} sem relação com a Fazenda {$fazendaId}.");
        }
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
