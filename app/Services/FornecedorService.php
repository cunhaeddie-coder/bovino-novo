<?php

namespace App\Services;

use App\Models\EventoDominio;
use App\Models\Fornecedor;
use App\Models\Usuario;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\DocumentoBrasileiro;
use Closure;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Fornecedor da fazenda (DA2 e DA4 do PLAN.md da etapa 2): cada fazenda
 * cadastra, edita, arquiva, reativa e exclui os seus. Só mexe em fornecedor
 * cujo dono (fazenda_dona_id) é a fazenda do pedido; o de outra fazenda, do
 * sistema, ponte do Marketplace ou geral antigo responde sempre "não
 * encontrado". Idempotência: cadastrar pela chave do próprio fornecedor; as
 * outras quatro pela chave do evento (<chave>:evento).
 */
class FornecedorService
{
    use RegistraEventoDominio;

    /**
     * @return array{reenvio_detectado: bool, fornecedor: Fornecedor}
     */
    public function cadastrar(int $usuarioId, int $fazendaId, string $nome, ?string $telefone, ?string $documento, string $chaveIdempotencia): array
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);
        $this->garantirChave($chaveIdempotencia);

        if ($existente = $this->porChave($fazendaId, $chaveIdempotencia)) {
            return ['reenvio_detectado' => true, 'fornecedor' => $existente];
        }

        [$nome, $telefone, $documento] = $this->normalizar($nome, $telefone, $documento);

        try {
            return DB::transaction(function () use ($fazendaId, $nome, $telefone, $documento, $chaveIdempotencia) {
                $fornecedor = new Fornecedor(['nome' => $nome, 'telefone' => $telefone, 'documento' => $documento, 'fazenda_dona_id' => $fazendaId]);
                $fornecedor->forceFill(['chave_idempotencia' => $chaveIdempotencia])->save();

                $this->registrarEvento('fornecedor_cadastrado', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'fornecedor_cadastrado', 'fornecedor_id' => $fornecedor->id, 'fazenda_id' => $fazendaId,
                    'nome' => $nome, 'telefone' => $telefone, 'documento' => $documento,
                ]);

                return ['reenvio_detectado' => false, 'fornecedor' => $fornecedor];
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e) && ($existente = $this->porChave($fazendaId, $chaveIdempotencia))) {
                return ['reenvio_detectado' => true, 'fornecedor' => $existente];
            }
            throw $e;
        }
    }

    public function editar(int $usuarioId, int $fazendaId, int $fornecedorId, string $nome, ?string $telefone, ?string $documento, string $chaveIdempotencia): Fornecedor
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);
        $this->garantirChave($chaveIdempotencia);

        // Reenvio com a mesma chave não valida de novo os valores: o evento já existe.
        if ($this->eventoExiste($fazendaId, $chaveIdempotencia)) {
            return $this->estadoAtual($fazendaId, $fornecedorId);
        }

        [$nome, $telefone, $documento] = $this->normalizar($nome, $telefone, $documento);

        return $this->agir($fazendaId, $fornecedorId, $chaveIdempotencia, function (Fornecedor $fornecedor) use ($fazendaId, $nome, $telefone, $documento, $chaveIdempotencia) {
            if ($fornecedor->arquivado_em !== null) {
                throw new DomainException('Fornecedor arquivado não pode ser editado: reative antes.');
            }

            $antes = ['nome' => $fornecedor->nome, 'telefone' => $fornecedor->telefone, 'documento' => $fornecedor->documento];
            $depois = ['nome' => $nome, 'telefone' => $telefone, 'documento' => $documento];
            $fornecedor->forceFill($depois)->save();

            $this->registrarEvento('fornecedor_editado', $fazendaId, $chaveIdempotencia, [
                'tipo' => 'fornecedor_editado', 'fornecedor_id' => $fornecedor->id, 'fazenda_id' => $fazendaId,
                'antes' => $antes, 'depois' => $depois,
            ]);

            return $fornecedor;
        });
    }

    public function arquivar(int $usuarioId, int $fazendaId, int $fornecedorId, string $chaveIdempotencia): Fornecedor
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);
        $this->garantirChave($chaveIdempotencia);

        return $this->agir($fazendaId, $fornecedorId, $chaveIdempotencia, function (Fornecedor $fornecedor) use ($fazendaId, $chaveIdempotencia) {
            if ($fornecedor->arquivado_em !== null) {
                throw new DomainException('Fornecedor já está arquivado.');
            }

            $fornecedor->forceFill(['arquivado_em' => now()])->save();

            $this->registrarEvento('fornecedor_arquivado', $fazendaId, $chaveIdempotencia, [
                'tipo' => 'fornecedor_arquivado', 'fornecedor_id' => $fornecedor->id, 'fazenda_id' => $fazendaId,
            ]);

            return $fornecedor;
        });
    }

    public function reativar(int $usuarioId, int $fazendaId, int $fornecedorId, string $chaveIdempotencia): Fornecedor
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);
        $this->garantirChave($chaveIdempotencia);

        return $this->agir($fazendaId, $fornecedorId, $chaveIdempotencia, function (Fornecedor $fornecedor) use ($fazendaId, $chaveIdempotencia) {
            if ($fornecedor->arquivado_em === null) {
                throw new DomainException('Fornecedor não está arquivado: só o arquivado pode ser reativado.');
            }

            $fornecedor->forceFill(['arquivado_em' => null])->save();

            $this->registrarEvento('fornecedor_reativado', $fazendaId, $chaveIdempotencia, [
                'tipo' => 'fornecedor_reativado', 'fornecedor_id' => $fornecedor->id, 'fazenda_id' => $fazendaId,
            ]);

            return $fornecedor;
        });
    }

    public function excluir(int $usuarioId, int $fazendaId, int $fornecedorId, string $chaveIdempotencia): void
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);
        $this->garantirChave($chaveIdempotencia);

        // Reenvio de uma exclusão já feita: o fornecedor não existe mais, só o evento.
        if ($this->eventoExiste($fazendaId, $chaveIdempotencia)) {
            return;
        }

        try {
            DB::transaction(function () use ($fazendaId, $fornecedorId, $chaveIdempotencia) {
                // DA3: trava o fornecedor e confere o uso com leitura travada, para
                // uma compra concorrente não terminar em erro de chave estrangeira.
                $fornecedor = $this->travar($fazendaId, $fornecedorId);

                if ($this->eventoExiste($fazendaId, $chaveIdempotencia)) {
                    return;
                }

                $compras = $fornecedor->compras()->lockForUpdate()->count()
                    + $fornecedor->comprasInsumo()->lockForUpdate()->count();
                $arrendamentos = $fornecedor->arrendamentos()->lockForUpdate()->count();

                if ($compras > 0 || $arrendamentos > 0) {
                    $partes = [];
                    if ($compras > 0) {
                        $partes[] = $compras.($compras === 1 ? ' compra' : ' compras');
                    }
                    if ($arrendamentos > 0) {
                        $partes[] = $arrendamentos.($arrendamentos === 1 ? ' arrendamento' : ' arrendamentos');
                    }
                    throw new DomainException('Fornecedor tem '.implode(' e ', $partes).': arquive em vez de excluir.');
                }

                $this->registrarEvento('fornecedor_excluido', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'fornecedor_excluido', 'fornecedor_id' => $fornecedor->id, 'fazenda_id' => $fazendaId,
                    'nome' => $fornecedor->nome,
                ]);

                $fornecedor->delete();
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e) && $this->eventoExiste($fazendaId, $chaveIdempotencia)) {
                return;
            }
            throw $e;
        }
    }

    /**
     * Roda a ação sobre o fornecedor travado, na transação. Se o evento da
     * chave já existe (antes ou numa colisão), devolve o estado atual sem efeito novo.
     *
     * @param  Closure(Fornecedor): Fornecedor  $acao
     */
    private function agir(int $fazendaId, int $fornecedorId, string $chave, Closure $acao): Fornecedor
    {
        if ($this->eventoExiste($fazendaId, $chave)) {
            return $this->estadoAtual($fazendaId, $fornecedorId);
        }

        try {
            return DB::transaction(function () use ($fazendaId, $fornecedorId, $chave, $acao) {
                $fornecedor = $this->travar($fazendaId, $fornecedorId);

                if ($this->eventoExiste($fazendaId, $chave)) {
                    return $fornecedor;
                }

                return $acao($fornecedor);
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e) && $this->eventoExiste($fazendaId, $chave)) {
                return $this->estadoAtual($fazendaId, $fornecedorId);
            }
            throw $e;
        }
    }

    private function travar(int $fazendaId, int $fornecedorId): Fornecedor
    {
        $fornecedor = Fornecedor::where('id', $fornecedorId)->where('fazenda_dona_id', $fazendaId)->lockForUpdate()->first();
        if (! $fornecedor) {
            throw new DomainException('Fornecedor não encontrado nesta fazenda.');
        }

        return $fornecedor;
    }

    private function estadoAtual(int $fazendaId, int $fornecedorId): Fornecedor
    {
        $fornecedor = Fornecedor::where('id', $fornecedorId)->where('fazenda_dona_id', $fazendaId)->first();
        if (! $fornecedor) {
            throw new DomainException('Fornecedor não encontrado nesta fazenda.');
        }

        return $fornecedor;
    }

    private function porChave(int $fazendaId, string $chave): ?Fornecedor
    {
        return Fornecedor::where('fazenda_dona_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
    }

    private function eventoExiste(int $fazendaId, string $chave): bool
    {
        return EventoDominio::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave.':evento')->exists();
    }

    /**
     * @return array{0: string, 1: ?string, 2: ?string}
     */
    private function normalizar(string $nome, ?string $telefone, ?string $documento): array
    {
        $nome = trim($nome);
        if ($nome === '' || mb_strlen($nome) > 120) {
            throw new DomainException('Nome do fornecedor é obrigatório e vai até 120 caracteres.');
        }

        $telefone = $telefone === null ? null : trim($telefone);
        if ($telefone === '') {
            $telefone = null;
        }
        if ($telefone !== null && mb_strlen($telefone) > 30) {
            throw new DomainException('Telefone do fornecedor vai até 30 caracteres.');
        }

        $documento = $documento === null ? null : trim($documento);
        if ($documento === '') {
            $documento = null;
        }
        if ($documento !== null) {
            // Só dígitos e a pontuação comum; letras e outros símbolos recusam.
            if (preg_match('/^[\d.\-\/\s]+$/', $documento) !== 1) {
                throw new DomainException('Documento inválido: informe um CPF ou CNPJ válido.');
            }
            $documento = preg_replace('/\D/', '', $documento);
            $valido = match (strlen($documento)) {
                11 => DocumentoBrasileiro::cpfValido($documento),
                14 => DocumentoBrasileiro::cnpjValido($documento),
                default => false,
            };
            if (! $valido) {
                throw new DomainException('Documento inválido: informe um CPF ou CNPJ válido.');
            }
        }

        return [$nome, $telefone, $documento];
    }

    private function garantirChave(string $chave): void
    {
        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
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
