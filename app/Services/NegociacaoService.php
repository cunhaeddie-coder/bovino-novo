<?php

namespace App\Services;

use App\Models\Animal;
use App\Models\Anuncio;
use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Kyc;
use App\Models\Negociacao;
use App\Models\Usuario;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\DivisaoIgual;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * O núcleo do Vertical 4 (Marketplace), nascido de VERTICAL-MARKETPLACE.md,
 * traduzindo SCHEMA-CONTRATO-MARKETPLACE.md pra código real. A ponte é
 * literal (decisão do produtor): concluir uma Negociação reaproveita
 * VendaService::registrar()/CompraService::registrar() reais — nenhuma
 * lógica de venda/compra nova aqui.
 *
 * Conclusão na 2ª confirmação (§11, decisão do produtor de 30/11/2026): cada
 * lado confirma quando quiser, só gravando a confirmação e quem a fez; na 2ª,
 * venda e compra nascem juntas numa transação só, cada uma autorizada pelo
 * usuário que confirmou o lado (§5: nenhum usuário tem relação com as duas
 * fazendas). Se os animais já não estão na fazenda vendedora, a negociação é
 * cancelada.
 */
class NegociacaoService
{
    use RegistraEventoDominio;

    public function buscar(int $usuarioId, int $negociacaoId): ?Negociacao
    {
        $negociacao = Negociacao::with('anuncio')->find($negociacaoId);
        if (! $negociacao) {
            return null;
        }

        $usuario = Usuario::findOrFail($usuarioId);
        $temRelacao = $usuario->temRelacaoComFazenda($negociacao->fazenda_compradora_id)
            || $usuario->temRelacaoComFazenda($negociacao->anuncio->fazenda_id);

        return $temRelacao ? $negociacao : null;
    }

    public function propor(int $usuarioId, int $anuncioId, int $fazendaCompradoraId, float $precoProposto, string $chaveIdempotencia): array
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaCompradoraId);
        $this->garantirKycAprovado($fazendaCompradoraId);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = Negociacao::where('fazenda_compradora_id', $fazendaCompradoraId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
            return ['reenvio_detectado' => true, 'negociacao' => $existente];
        }

        // SCHEMA-CONTRATO-MARKETPLACE.md §5 (INV-023) — a checagem correta é
        // contra o estado real, sempre vivo: o status do Anúncio E o dos
        // animais dele (um animal vendido por outro canal tira o Anúncio do
        // mercado — conferência das invariantes, 27/10/2026).
        $anuncio = Anuncio::disponiveis()->where('id', $anuncioId)->first();
        if (! $anuncio) {
            throw new DomainException("Anúncio #{$anuncioId} não encontrado ou não está mais disponível.");
        }

        // R14 (§11) — a fazenda não negocia o próprio anúncio.
        if ($anuncio->fazenda_id === $fazendaCompradoraId) {
            throw new DomainException('Operação recusada: a Fazenda não pode negociar o próprio anúncio.');
        }

        if ($precoProposto <= 0) {
            throw new DomainException("Negociação exige preco_proposto positivo (recebido: {$precoProposto}).");
        }

        try {
            $negociacao = Negociacao::create([
                'anuncio_id' => $anuncioId,
                'fazenda_compradora_id' => $fazendaCompradoraId,
                'preco_proposto' => $precoProposto,
                'status' => 'proposta',
                'chave_idempotencia' => $chaveIdempotencia,
            ]);

            return ['reenvio_detectado' => false, 'negociacao' => $negociacao];
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                return ['reenvio_detectado' => true, 'negociacao' => Negociacao::where('fazenda_compradora_id', $fazendaCompradoraId)->where('chave_idempotencia', $chaveIdempotencia)->firstOrFail()];
            }
            throw $e;
        }
    }

    public function aceitar(int $usuarioId, int $negociacaoId): array
    {
        $negociacao = Negociacao::with('anuncio')->find($negociacaoId);
        if (! $negociacao) {
            throw new DomainException("Negociação #{$negociacaoId} não encontrada.");
        }

        $this->garantirRelacaoComFazenda($usuarioId, $negociacao->anuncio->fazenda_id);

        return DB::transaction(function () use ($negociacaoId) {
            [$anuncio, $negociacao] = $this->travar($negociacaoId);

            if ($negociacao->status !== 'proposta') {
                throw new DomainException("Negociação #{$negociacaoId} só pode ser aceita a partir de status=proposta (atual: {$negociacao->status}).");
            }

            // §11 — aceitar não pode valer para um anúncio que já saiu do mercado
            // (vendido em outra negociação ou com animal fora do rebanho).
            if (! Anuncio::disponiveis()->where('id', $anuncio->id)->exists()) {
                throw new DomainException("Anúncio #{$anuncio->id} não está mais disponível — a negociação não pode ser aceita.");
            }

            $negociacao->update(['status' => 'aceita']);

            return ['negociacao' => $negociacao];
        });
    }

    public function confirmarVendedor(int $usuarioId, int $negociacaoId): array
    {
        return $this->confirmar($usuarioId, $negociacaoId, 'vendedor');
    }

    public function confirmarComprador(int $usuarioId, int $negociacaoId): array
    {
        return $this->confirmar($usuarioId, $negociacaoId, 'comprador');
    }

    /**
     * Vendedor recusa uma proposta (só a partir de proposta). Idempotente
     * pelo próprio status.
     */
    public function recusar(int $usuarioId, int $negociacaoId): array
    {
        $negociacao = Negociacao::with('anuncio')->find($negociacaoId);
        if (! $negociacao) {
            throw new DomainException("Negociação #{$negociacaoId} não encontrada.");
        }

        $this->garantirRelacaoComFazenda($usuarioId, $negociacao->anuncio->fazenda_id);

        return DB::transaction(function () use ($negociacaoId) {
            [, $negociacao] = $this->travar($negociacaoId);

            if ($negociacao->status === 'recusada') {
                return ['reenvio_detectado' => true, 'negociacao' => $negociacao];
            }

            if ($negociacao->status !== 'proposta') {
                throw new DomainException("Negociação #{$negociacaoId} só pode ser recusada a partir de status=proposta (atual: {$negociacao->status}).");
            }

            $negociacao->update(['status' => 'recusada', 'recusada_em' => now()]);

            $this->registrarEvento('negociacao_recusada', $negociacao->fazenda_compradora_id, $negociacao->chave_idempotencia.':recusada', [
                'tipo' => 'negociacao_recusada',
                'negociacao_id' => $negociacao->id,
            ]);

            return ['reenvio_detectado' => false, 'negociacao' => $negociacao->fresh()];
        });
    }

    /**
     * Qualquer dos dois lados cancela, a partir de proposta ou aceita.
     * Idempotente pelo próprio status.
     */
    public function cancelar(int $usuarioId, int $negociacaoId, ?string $motivo = null): array
    {
        $negociacao = Negociacao::with('anuncio')->find($negociacaoId);
        if (! $negociacao) {
            throw new DomainException("Negociação #{$negociacaoId} não encontrada.");
        }

        $usuario = Usuario::findOrFail($usuarioId);
        $fazendaVendedoraId = $negociacao->anuncio->fazenda_id;
        if ($usuario->temRelacaoComFazenda($fazendaVendedoraId)) {
            $fazendaQueCancela = $fazendaVendedoraId;
            $quem = 'vendedor';
        } elseif ($usuario->temRelacaoComFazenda($negociacao->fazenda_compradora_id)) {
            $fazendaQueCancela = $negociacao->fazenda_compradora_id;
            $quem = 'comprador';
        } else {
            throw new DomainException("Operação recusada: usuário {$usuarioId} sem relação com nenhuma das Fazendas da Negociação.");
        }

        $motivo = ($motivo !== null && trim($motivo) !== '') ? mb_substr(trim($motivo), 0, 255) : "cancelada pelo {$quem}";

        return DB::transaction(function () use ($negociacaoId, $fazendaQueCancela, $motivo) {
            [, $negociacao] = $this->travar($negociacaoId);

            if ($negociacao->status === 'cancelada') {
                return ['reenvio_detectado' => true, 'negociacao' => $negociacao];
            }

            if (! in_array($negociacao->status, ['proposta', 'aceita'], true)) {
                throw new DomainException("Negociação #{$negociacaoId} só pode ser cancelada a partir de proposta ou aceita (atual: {$negociacao->status}).");
            }

            $this->cancelarNegociacao($negociacao, $fazendaQueCancela, $motivo);

            return ['reenvio_detectado' => false, 'negociacao' => $negociacao->fresh()];
        });
    }

    /**
     * SCHEMA-CONTRATO-MARKETPLACE.md §11 — "Tudo na 2ª confirmação". Cada lado
     * confirma quando quiser; a venda e a compra nascem juntas na 2ª, na mesma
     * transação, depois de reconferir os animais. Ordem das travas: anúncio,
     * negociação, animais (lotes dentro de VendaService).
     */
    private function confirmar(int $usuarioId, int $negociacaoId, string $lado): array
    {
        $previa = Negociacao::with('anuncio')->find($negociacaoId);
        if (! $previa) {
            throw new DomainException("Negociação #{$negociacaoId} não encontrada.");
        }

        $fazendaDoLado = $lado === 'vendedor' ? $previa->anuncio->fazenda_id : $previa->fazenda_compradora_id;
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaDoLado);

        $outro = $lado === 'vendedor' ? 'comprador' : 'vendedor';

        // Cada lado tem o horário da própria fazenda (DAr13, FU5), lido antes da transação.
        $horarioDoVendedor = HojeDaFazenda::de($previa->anuncio->fazenda_id);
        $horarioDoComprador = HojeDaFazenda::de($previa->fazenda_compradora_id);

        return DB::transaction(function () use ($usuarioId, $negociacaoId, $lado, $outro, $horarioDoVendedor, $horarioDoComprador) {
            [$anuncio, $negociacao] = $this->travar($negociacaoId);

            if ($negociacao->{"confirmado_{$lado}_em"} !== null) {
                return ['reenvio_detectado' => true, 'negociacao' => $negociacao];
            }

            if ($negociacao->status !== 'aceita') {
                throw new DomainException("Confirmação do {$lado} exige status=aceita (atual: {$negociacao->status}).");
            }

            $negociacao->update(["confirmado_{$lado}_em" => now(), "confirmado_{$lado}_por" => $usuarioId]);

            if ($negociacao->{"confirmado_{$outro}_em"} === null) {
                return ['reenvio_detectado' => false, 'negociacao' => $negociacao->fresh()];
            }

            return $this->concluir($negociacao, $anuncio, $horarioDoVendedor, $horarioDoComprador);
        });
    }

    // 2ª confirmação: reconfere os animais (travados) e cria venda e compra.
    private function concluir(Negociacao $negociacao, Anuncio $anuncio, HojeDaFazenda $horarioDoVendedor, HojeDaFazenda $horarioDoComprador): array
    {
        $animalIds = $anuncio->animais()->pluck('animais.id')->all();
        sort($animalIds);

        $animais = Animal::whereIn('id', $animalIds)->orderBy('id')->lockForUpdate()->get();
        $todosNoRebanho = $animais->count() === count($animalIds)
            && $animais->every(fn (Animal $a) => $a->status === 'ativo' && $a->fazenda_id === $anuncio->fazenda_id);

        if (! $todosNoRebanho) {
            $this->cancelarNegociacao($negociacao, null, 'os animais saíram do rebanho do vendedor');

            return ['reenvio_detectado' => false, 'cancelada' => true, 'negociacao' => $negociacao->fresh()];
        }

        $preco = (float) $negociacao->preco_proposto;
        $venda = app(VendaService::class)->registrar(
            $negociacao->confirmado_vendedor_por,
            $anuncio->fazenda_id,
            $animalIds,
            $preco,
            $horarioDoVendedor->agora(),
            $negociacao->chave_idempotencia.':venda'
        )['venda'];

        $fornecedor = $this->buscarOuCriarFornecedorParaFazenda($anuncio->fazenda_id, $anuncio->fazenda->nome);

        $compra = app(CompraService::class)->registrar(
            $negociacao->confirmado_comprador_por,
            $negociacao->fazenda_compradora_id,
            $fornecedor->id,
            $this->itensDaCompra($animais, DivisaoIgual::dividir($preco, count($animalIds))),
            $horarioDoComprador->agora(),
            $negociacao->chave_idempotencia.':compra'
        )['compra'];

        $negociacao->update([
            'venda_id' => $venda->id,
            'compra_id' => $compra->id,
            'status' => 'concluida',
            'concluida_em' => now(),
        ]);

        // INV-023 — o anúncio nunca continua ativo depois que o item foi vendido.
        $anuncio->update(['status' => 'vendido', 'encerrado_em' => now()]);

        $this->registrarEvento('negociacao_concluida', $negociacao->fazenda_compradora_id, $negociacao->chave_idempotencia, [
            'tipo' => 'negociacao_concluida',
            'negociacao_id' => $negociacao->id,
            'venda_id' => $venda->id,
            'compra_id' => $compra->id,
        ]);

        Negociacao::where('anuncio_id', $anuncio->id)
            ->where('id', '!=', $negociacao->id)
            ->whereIn('status', ['proposta', 'aceita'])
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->each(fn (Negociacao $outra) => $this->cancelarNegociacao($outra, null, 'anúncio vendido em outra negociação'));

        return [
            'reenvio_detectado' => false,
            'negociacao' => $negociacao->fresh(),
            'venda' => $venda,
            'compra' => $compra,
        ];
    }

    private function cancelarNegociacao(Negociacao $negociacao, ?int $fazendaQueCancelaId, string $motivo): void
    {
        $negociacao->update([
            'status' => 'cancelada',
            'cancelada_em' => now(),
            'cancelada_por_fazenda_id' => $fazendaQueCancelaId,
            'motivo_cancelamento' => $motivo,
        ]);

        $this->registrarEvento('negociacao_cancelada', $negociacao->fazenda_compradora_id, $negociacao->chave_idempotencia.':cancelada', [
            'tipo' => 'negociacao_cancelada',
            'negociacao_id' => $negociacao->id,
            'cancelada_por_fazenda_id' => $fazendaQueCancelaId,
            'motivo' => $motivo,
        ]);
    }

    /**
     * Ordem de travas de confirmar, recusar, cancelar e aceitar: anúncio, depois
     * negociação (§11). Só vale dentro de uma transação.
     *
     * @return array{0: Anuncio, 1: Negociacao}
     */
    private function travar(int $negociacaoId): array
    {
        $anuncioId = Negociacao::findOrFail($negociacaoId)->anuncio_id;
        $anuncio = Anuncio::with('fazenda')->lockForUpdate()->findOrFail($anuncioId);
        $negociacao = Negociacao::lockForUpdate()->findOrFail($negociacaoId);

        return [$anuncio, $negociacao];
    }

    /**
     * DA9 — a compradora recebe cada animal com o que ele é (sexo, categoria e
     * raça do anúncio); a origem é "comprado", gravada pela Compra.
     *
     * @param  Collection<int,Animal>  $animais  na ordem do id
     * @param  list<float>  $valores
     */
    private function itensDaCompra($animais, array $valores): array
    {
        return $animais->values()->map(fn (Animal $a, int $i) => [
            'valor' => $valores[$i],
            'sexo' => $a->sexo,
            'categoria' => $a->categoria,
            'raca' => $a->raca,
            'mae_indice' => null,
        ])->all();
    }

    // SCHEMA-CONTRATO-MARKETPLACE.md §5 — a divisão igual do preço é a DivisaoIgual::dividir (último absorve os centavos).
    // SCHEMA-CONTRATO-MARKETPLACE.md §1 — Fornecedor representando a Fazenda
    // vendedora, sempre reaproveitado (nunca duplicado por Fazenda).
    private function buscarOuCriarFornecedorParaFazenda(int $fazendaId, string $nomeFazenda): Fornecedor
    {
        try {
            return Fornecedor::firstOrCreate(['fazenda_id' => $fazendaId], ['nome' => $nomeFazenda]);
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                return Fornecedor::where('fazenda_id', $fazendaId)->firstOrFail();
            }
            throw $e;
        }
    }

    private function garantirRelacaoComFazenda(int $usuarioId, int $fazendaId): void
    {
        $usuario = Usuario::findOrFail($usuarioId);
        if (! $usuario->temRelacaoComFazenda($fazendaId)) {
            throw new DomainException("Operação recusada: usuário {$usuarioId} sem relação com a Fazenda {$fazendaId}.");
        }
    }

    // INV-047 — SCHEMA-CONTRATO-KYC.md §10 (reabertura). Só checado em
    // propor() — aceitar()/confirmarVendedor()/confirmarComprador() não
    // mudam, o lado vendedor já foi checado na publicação do Anúncio
    // (AnuncioService::publicar(), INV-046).
    private function garantirKycAprovado(int $fazendaId): void
    {
        $fazenda = Fazenda::findOrFail($fazendaId);
        if ($fazenda->titular_id === null) {
            throw new DomainException("Operação recusada: Fazenda {$fazendaId} sem Titular vinculado — não pode propor Negociação.");
        }

        $aprovado = Kyc::where('titular_id', $fazenda->titular_id)->where('status', 'aprovado')->exists();
        if (! $aprovado) {
            throw new DomainException("Operação recusada: Fazenda {$fazendaId} não tem KYC aprovado — não pode propor Negociação.");
        }
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
