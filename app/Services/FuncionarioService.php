<?php

namespace App\Services;

use App\Models\AcertoRescisao;
use App\Models\FormaPagamento;
use App\Models\Funcionario;
use App\Models\ItemAcertoRescisao;
use App\Models\ObrigacaoFinanceira;
use App\Models\Papel;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\HojeDaFazenda;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * O núcleo do cadastro do Vertical 10 (Folha de Pagamento), nascido de
 * VERTICAL-FOLHA-PAGAMENTO.md, traduzindo SCHEMA-CONTRATO-FOLHA-PAGAMENTO.md
 * pra código real. Funcionario é entidade mutável (cadastro com lifecycle),
 * não um evento imutável. O contratar não trava nada (o UNIQUE da chave
 * segura o reenvio); o desligar trava a linha do funcionário (DS1).
 *
 * Estendido pelo Vertical 32 (Acerto de Rescisão, VERTICAL-ACERTO-
 * RESCISAO.md/SCHEMA-CONTRATO-ACERTO-RESCISAO.md): registrarCustoDesligamento()
 * — reformulação de escopo do produtor, o sistema nunca calcula verba
 * rescisória (CLT fica com a contabilidade), só registra os custos que o
 * produtor já apurou por fora. Mesmo formato de TransferenciaFazendaService/
 * GtaService: 1 AcertoRescisao-pai com 1 chave_idempotencia real, tudo-ou-
 * nada sobre a lista de itens.
 */
class FuncionarioService
{
    use RegistraEventoDominio;

    public function buscar(int $usuarioId, int $funcionarioId): ?Funcionario
    {
        $funcionario = Funcionario::find($funcionarioId);
        if (! $funcionario) {
            return null;
        }

        if (! app(Acesso::class)->temPapel($usuarioId, $funcionario->fazenda_id, Papel::QUEM_OPERA)) {
            return null;
        }

        return $funcionario;
    }

    public function contratar(int $usuarioId, int $fazendaId, string $nome, ?string $cargo, float $salario, string $dataContratacao, string $chaveIdempotencia): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = Funcionario::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
            return ['reenvio_detectado' => true, 'funcionario' => $existente];
        }

        if (trim($nome) === '') {
            throw new DomainException('Funcionario exige nome.');
        }

        // INV-008 (LFR8): o dia da contratação, sem a hora, e nunca depois de hoje (no horário da fazenda).
        $dia = Carbon::parse($dataContratacao)->format('Y-m-d');
        if ($dia > HojeDaFazenda::de($fazendaId)->data()) {
            throw new DomainException('A data não pode ser depois de hoje.');
        }
        $dataContratacao = $dia.' 00:00:00';

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $nome, $cargo, $salario, $dataContratacao, $chaveIdempotencia) {
                $funcionario = Funcionario::create([
                    'fazenda_id' => $fazendaId,
                    'nome' => $nome,
                    'cargo' => $cargo,
                    'salario' => $salario,
                    'status' => 'ativo',
                    'data_contratacao' => $dataContratacao,
                    'chave_idempotencia' => $chaveIdempotencia,
                ]);

                $this->registrarEvento('funcionario_contratado', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'funcionario_contratado', 'funcionario_id' => $funcionario->id,
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'funcionario' => $funcionario];
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                return ['reenvio_detectado' => true, 'funcionario' => Funcionario::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->firstOrFail()];
            }
            throw $e;
        }
    }

    public function desligar(int $usuarioId, int $funcionarioId, string $dataDesligamento): Funcionario
    {
        $funcionario = Funcionario::find($funcionarioId);
        app(Acesso::class)->garantirOperarRegistro($usuarioId, $funcionario?->fazenda_id);

        return DB::transaction(function () use ($usuarioId, $funcionarioId, $dataDesligamento) {
            // DS1: o status se lê de novo com a linha travada. O segundo pedido ao mesmo tempo espera, vê "desligado" e recebe o
            // desligamento que já valeu, em vez do erro do UNIQUE do evento.
            $funcionario = Funcionario::lockForUpdate()->findOrFail($funcionarioId);

            if ($funcionario->status === 'desligado') {
                return $funcionario;
            }

            // INV-008 (DE8): o dia escolhido, gravado como "dia 00:00:00" (a hora que vier é descartada, LC22). Nem depois de hoje
            // (no horário da fazenda), nem antes da contratação.
            $dia = Carbon::parse($dataDesligamento)->format('Y-m-d');
            if ($dia > HojeDaFazenda::de($funcionario->fazenda_id)->data()) {
                throw new DomainException('A data não pode ser depois de hoje.');
            }
            $contratacao = Carbon::parse($funcionario->data_contratacao)->format('Y-m-d');
            if ($dia < $contratacao) {
                throw new DomainException('A data não pode ser antes da contratação ('.Carbon::createFromFormat('!Y-m-d', $contratacao)->format('d/m/Y').').');
            }

            $funcionario->update(['status' => 'desligado', 'data_desligamento' => $dia.' 00:00:00']);

            $this->registrarEvento('funcionario_desligado', $funcionario->fazenda_id, $funcionario->chave_idempotencia.':desligamento', [
                'tipo' => 'funcionario_desligado', 'funcionario_id' => $funcionario->id,
            ], $usuarioId);

            return $funcionario->fresh();
        });
    }

    /**
     * @param  array<int, array{nome: string, valor: float, vencimento: string}>  $itens
     */
    public function registrarCustoDesligamento(int $usuarioId, int $funcionarioId, array $itens, string $chaveIdempotencia): array
    {
        $funcionario = Funcionario::find($funcionarioId);
        app(Acesso::class)->garantirOperarRegistro($usuarioId, $funcionario?->fazenda_id);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = AcertoRescisao::where('funcionario_id', $funcionarioId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
            return ['reenvio_detectado' => true, 'acerto' => $existente, 'itens' => $existente->itens()->orderBy('id')->get()->all()];
        }

        // VERTICAL-ACERTO-RESCISAO.md §2/§3 — guard de aplicação: registrar
        // custo de acerto pra alguém ainda ativo não corresponde a nenhum
        // fato real do domínio (o acerto é consequência do desligamento).
        if ($funcionario->status !== 'desligado') {
            throw new DomainException("Funcionario #{$funcionarioId} precisa estar desligado antes de registrar custo de acerto.");
        }

        if (empty($itens)) {
            throw new DomainException('Acerto de rescisão precisa de pelo menos um item.');
        }

        foreach ($itens as $item) {
            if (trim($item['nome'] ?? '') === '') {
                throw new DomainException('Todo item do acerto exige nome.');
            }
            if (($item['valor'] ?? 0) <= 0) {
                throw new DomainException("Item \"{$item['nome']}\" precisa ter valor positivo.");
            }
        }

        $hoje = HojeDaFazenda::de($funcionario->fazenda_id);

        try {
            return DB::transaction(function () use ($usuarioId, $funcionario, $itens, $chaveIdempotencia, $hoje) {
                $acerto = AcertoRescisao::create([
                    'fazenda_id' => $funcionario->fazenda_id,
                    'funcionario_id' => $funcionario->id,
                    'chave_idempotencia' => $chaveIdempotencia,
                ]);

                $itensCriados = [];
                foreach ($itens as $item) {
                    $itemCriado = ItemAcertoRescisao::create([
                        'fazenda_id' => $funcionario->fazenda_id,
                        'acerto_rescisao_id' => $acerto->id,
                        'nome' => $item['nome'],
                        'valor' => $item['valor'],
                        'vencimento' => $item['vencimento'],
                    ]);

                    $obrigacao = ObrigacaoFinanceira::create([
                        'fazenda_id' => $funcionario->fazenda_id,
                        'item_acerto_rescisao_id' => $itemCriado->id,
                        'direcao' => 'a_pagar',
                        'valor' => $item['valor'],
                    ]);

                    FormaPagamento::create([
                        'obrigacao_financeira_id' => $obrigacao->id,
                        'nome' => $item['nome'],
                        'unidade' => 'dinheiro',
                        'valor' => $item['valor'],
                        'data' => $hoje->dia(),
                        'vencimento' => $item['vencimento'],
                        'pago_em' => null,
                    ]);

                    $itensCriados[] = $itemCriado;
                }

                $this->registrarEvento('custo_desligamento_registrado', $funcionario->fazenda_id, $chaveIdempotencia, [
                    'tipo' => 'custo_desligamento_registrado', 'funcionario_id' => $funcionario->id,
                    'acerto_rescisao_id' => $acerto->id,
                    'itens' => array_map(fn (ItemAcertoRescisao $i) => ['nome' => $i->nome, 'valor' => (string) $i->valor], $itensCriados),
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'acerto' => $acerto, 'itens' => $itensCriados];
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                $existente = AcertoRescisao::where('funcionario_id', $funcionarioId)->where('chave_idempotencia', $chaveIdempotencia)->firstOrFail();

                return ['reenvio_detectado' => true, 'acerto' => $existente, 'itens' => $existente->itens()->orderBy('id')->get()->all()];
            }
            throw $e;
        }
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
