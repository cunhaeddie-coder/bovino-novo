<?php

namespace App\Services;

use App\Exceptions\FazendaNaoEncontrada;
use App\Models\Anuncio;
use App\Models\Fornecedor;
use App\Models\Negociacao;
use App\Models\Papel;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\Rebanho\PendenciasDoRebanho;
use App\Support\DivisaoIgual;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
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

        $temRelacao = app(Acesso::class)->temPapel($usuarioId, $negociacao->fazenda_compradora_id, Papel::QUEM_OPERA)
            || app(Acesso::class)->temPapel($usuarioId, $negociacao->anuncio->fazenda_id, Papel::QUEM_OPERA);

        return $temRelacao ? $negociacao : null;
    }

    public function propor(int $usuarioId, int $anuncioId, int $fazendaCompradoraId, float $precoProposto, string $chaveIdempotencia): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaCompradoraId);
        $verificacoes = app(KycService::class);
        $compradora = $verificacoes->fazendaParaOMarketplace($fazendaCompradoraId, 'propor Negociação');

        try {
            return DB::transaction(function () use ($verificacoes, $compradora, $anuncioId, $fazendaCompradoraId, $precoProposto, $chaveIdempotencia) {
                // DQ13-R e DA23: o titular de quem compra e o anúncio, as duas compartilhadas e nesta ordem, antes de qualquer
                // leitura. A verificação e a disponibilidade se conferem sob as travas, antes do insert.
                $travas = app(Travas::class);
                $travas->titular($compradora->titular_id, true);
                $travado = $travas->anuncio($anuncioId, true);
                $verificacoes->conferirNoMarketplace($compradora, 'propor Negociação');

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
                $anuncio = $travado ? Anuncio::disponiveis()->where('id', $anuncioId)->first() : null;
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

                $negociacao = Negociacao::create([
                    'anuncio_id' => $anuncioId,
                    'fazenda_compradora_id' => $fazendaCompradoraId,
                    'preco_proposto' => $precoProposto,
                    'status' => 'proposta',
                    'chave_idempotencia' => $chaveIdempotencia,
                ]);

                return ['reenvio_detectado' => false, 'negociacao' => $negociacao];
            }, 3);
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
        app(Acesso::class)->garantirOperarRegistro($usuarioId, $negociacao?->anuncio->fazenda_id);

        $anuncioId = $negociacao->anuncio_id;

        return DB::transaction(function () use ($anuncioId, $negociacaoId) {
            [$anuncio, $negociacao] = $this->travar($anuncioId, $negociacaoId);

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
        app(Acesso::class)->garantirOperarRegistro($usuarioId, $negociacao?->anuncio->fazenda_id);

        $anuncioId = $negociacao->anuncio_id;

        return DB::transaction(function () use ($usuarioId, $anuncioId, $negociacaoId) {
            [, $negociacao] = $this->travar($anuncioId, $negociacaoId);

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
            ], $usuarioId);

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
            throw new FazendaNaoEncontrada;
        }

        $fazendaVendedoraId = $negociacao->anuncio->fazenda_id;
        if (app(Acesso::class)->temPapel($usuarioId, $fazendaVendedoraId, Papel::QUEM_OPERA)) {
            $fazendaQueCancela = $fazendaVendedoraId;
            $quem = 'vendedor';
        } elseif (app(Acesso::class)->temPapel($usuarioId, $negociacao->fazenda_compradora_id, Papel::QUEM_OPERA)) {
            $fazendaQueCancela = $negociacao->fazenda_compradora_id;
            $quem = 'comprador';
        } else {
            throw new FazendaNaoEncontrada;
        }

        $motivo = ($motivo !== null && trim($motivo) !== '') ? mb_substr(trim($motivo), 0, 255) : "cancelada pelo {$quem}";

        $anuncioId = $negociacao->anuncio_id;

        return DB::transaction(function () use ($usuarioId, $anuncioId, $negociacaoId, $fazendaQueCancela, $motivo) {
            [, $negociacao] = $this->travar($anuncioId, $negociacaoId);

            if ($negociacao->status === 'cancelada') {
                return ['reenvio_detectado' => true, 'negociacao' => $negociacao];
            }

            if (! in_array($negociacao->status, ['proposta', 'aceita'], true)) {
                throw new DomainException("Negociação #{$negociacaoId} só pode ser cancelada a partir de proposta ou aceita (atual: {$negociacao->status}).");
            }

            $this->cancelarNegociacao($negociacao, $fazendaQueCancela, $motivo, $usuarioId);

            return ['reenvio_detectado' => false, 'negociacao' => $negociacao->fresh()];
        });
    }

    /**
     * SCHEMA-CONTRATO-MARKETPLACE.md §11 — "Tudo na 2ª confirmação". Cada lado
     * confirma quando quiser; a venda e a compra nascem juntas na 2ª, na mesma
     * transação, depois de reconferir os animais. Ordem (DA23, decisão 4):
     * antes da transação, a prévia, o Acesso, o horário das duas fazendas, os ids
     * dos animais do anúncio e o fornecedor-ponte; na transação, as travas (anúncio,
     * negociação, outras negociações abertas, animais, fornecedor, fazendas) e só
     * depois todas as gravações.
     */
    private function confirmar(int $usuarioId, int $negociacaoId, string $lado): array
    {
        $previa = Negociacao::with('anuncio')->find($negociacaoId);
        if (! $previa) {
            throw new FazendaNaoEncontrada;
        }

        $fazendaDoLado = $lado === 'vendedor' ? $previa->anuncio->fazenda_id : $previa->fazenda_compradora_id;
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaDoLado);

        $outro = $lado === 'vendedor' ? 'comprador' : 'vendedor';
        $anuncioId = $previa->anuncio_id;
        $vendedoraId = $previa->anuncio->fazenda_id;
        $compradoraId = $previa->fazenda_compradora_id;

        // Cada lado tem o horário da própria fazenda (DAr13, FU5), lido antes da transação.
        $horarioDoVendedor = HojeDaFazenda::de($vendedoraId);
        $horarioDoComprador = HojeDaFazenda::de($compradoraId);

        // O pivô dos animais não muda depois de publicado, e o fornecedor-ponte (um por fazenda vendedora,
        // sempre reaproveitado) é achado ou criado fora da transação: o `catch` relê sem a foto velha.
        $animalIds = $previa->anuncio->animais()->pluck('animais.id')->map(fn ($id) => (int) $id)->all();
        sort($animalIds);
        $fornecedorId = $this->buscarOuCriarFornecedorParaFazenda($vendedoraId, $previa->anuncio->fazenda->nome)->id;

        return DB::transaction(function () use ($usuarioId, $anuncioId, $negociacaoId, $lado, $outro, $animalIds, $fornecedorId, $vendedoraId, $compradoraId, $horarioDoVendedor, $horarioDoComprador) {
            [$anuncio, $negociacao] = $this->travar($anuncioId, $negociacaoId);

            if ($negociacao->{"confirmado_{$lado}_em"} !== null) {
                return ['reenvio_detectado' => true, 'negociacao' => $negociacao];
            }

            if ($negociacao->status !== 'aceita') {
                throw new DomainException("Confirmação do {$lado} exige status=aceita (atual: {$negociacao->status}).");
            }

            $conclui = $negociacao->{"confirmado_{$outro}_em"} !== null;

            // Todas as travas que faltam vêm antes da primeira gravação (DA23, decisão 4, passos 3 a 6).
            if ($conclui) {
                $travas = app(Travas::class);
                $outras = $travas->negociacoesAbertasDoAnuncio($anuncioId, $negociacaoId);
                $animais = $travas->animais($animalIds);
                $fornecedor = $travas->fornecedor($fornecedorId) ?? throw (new ModelNotFoundException)->setModel(Fornecedor::class, [$fornecedorId]);
                // DQ10: a trava da taxa da venda da vendedora, antes das fazendas e da primeira gravação (a venda a pede de novo).
                $travas->responsavelFiscal($vendedoraId);
                $travas->fazendas([$vendedoraId, $compradoraId, ...$outras->pluck('fazenda_compradora_id')->all()]);
            }

            // VP3 = A (DCV14): o vendedor que confirma primeiro não conclui, e a venda ainda pode acontecer: o animal pendente é
            // recusado com a frase da venda, antes de gravar a confirmação. Leitura comum, sem trava nova (DCV15); a ordem das
            // travas não muda. Se algum animal já não está ativo na fazenda vendedora, grava como hoje: a conclusão vai cancelar.
            if ($lado === 'vendedor' && ! $conclui) {
                $linhas = DB::table('animais')->whereIn('id', $animalIds)->orderBy('id')->get();
                $todosAtivos = $linhas->count() === count($animalIds)
                    && $linhas->every(fn (object $a) => $a->status === 'ativo' && (int) $a->fazenda_id === $vendedoraId);
                if ($todosAtivos) {
                    PendenciasDoRebanho::recusarCustoPendente($vendedoraId, $linhas, VendaService::CUSTO_PENDENTE_SEM_VALOR, VendaService::CUSTO_PENDENTE_COM_VALOR);
                }
            }

            $negociacao->update(["confirmado_{$lado}_em" => now(), "confirmado_{$lado}_por" => $usuarioId]);

            if (! $conclui) {
                return ['reenvio_detectado' => false, 'negociacao' => $negociacao->fresh()];
            }

            return $this->concluir($usuarioId, $negociacao, $anuncio, $animais, $outras, $fornecedor, $horarioDoVendedor, $horarioDoComprador, $lado === 'vendedor');
        });
    }

    // 2ª confirmação: reconfere os animais (já travados) e cria venda e compra.
    private function concluir(int $usuarioId, Negociacao $negociacao, Anuncio $anuncio, Collection $animais, Collection $outras, Fornecedor $fornecedor, HojeDaFazenda $horarioDoVendedor, HojeDaFazenda $horarioDoComprador, bool $recusaCustoPendente): array
    {
        $animalIds = $animais->pluck('id')->map(fn ($id) => (int) $id)->all();
        $esperados = $anuncio->animais()->count();
        $todosNoRebanho = $animais->count() === $esperados
            && $animais->every(fn (object $a) => $a->status === 'ativo' && (int) $a->fazenda_id === $anuncio->fazenda_id);

        if (! $todosNoRebanho) {
            $this->cancelarNegociacao($negociacao, null, 'os animais saíram do rebanho do vendedor', null);

            return ['reenvio_detectado' => false, 'cancelada' => true, 'negociacao' => $negociacao->fresh()];
        }

        $preco = (float) $negociacao->preco_proposto;
        // P12 = a (DA21): a confirmação é da fazenda; quem confirmou cada lado é o autor, mesmo que já tenha saído da equipe.
        $venda = app(VendaService::class)->registrarSemAcesso(
            $negociacao->confirmado_vendedor_por,
            $anuncio->fazenda_id,
            $animalIds,
            $preco,
            $horarioDoVendedor->agora(),
            $negociacao->chave_idempotencia.':venda',
            null,
            $animais,
            // DCV2 (VP3 = A): recusa quando o vendedor confirma por último. Se for o comprador, ele não vê o custo de outra
            // fazenda: a venda fecha marcada "custo pendente" (CV2).
            recusaCustoPendente: $recusaCustoPendente
        )['venda'];

        // PL6: quem compra herda o "quem paga" gravado na venda. Se o comprador desconta, paga o valor menos o imposto a quem
        // vendeu e fica com a parcela do imposto; os animais custam o valor do negócio. Nada se recalcula por outra taxa.
        $descontado = $venda->quem_paga_imposto === 'comprador' && (float) $venda->deducao_fiscal > 0 ? (float) $venda->deducao_fiscal : null;

        $compra = app(CompraService::class)->registrarSemAcesso(
            $negociacao->confirmado_comprador_por,
            $negociacao->fazenda_compradora_id,
            $fornecedor->id,
            $this->itensDaCompra($animais, DivisaoIgual::dividir($preco, count($animalIds))),
            $horarioDoComprador->agora(),
            $negociacao->chave_idempotencia.':compra',
            impostoDescontado: $descontado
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
        ], $usuarioId);

        $outras->each(fn (Negociacao $outra) => $this->cancelarNegociacao($outra, null, 'anúncio vendido em outra negociação', null));

        return [
            'reenvio_detectado' => false,
            'negociacao' => $negociacao->fresh(),
            'venda' => $venda,
            'compra' => $compra,
        ];
    }

    /**
     * O cancelamento que não vem de um dos lados (o anúncio tirado do ar e a suspensão), sobre a linha que quem chama já travou,
     * depois do anúncio. Sem motivo, o outro lado lê só "A negociação foi cancelada." (SQ1).
     */
    public function cancelarTravada(Negociacao $negociacao, ?string $motivo, int $usuarioId): void
    {
        $this->cancelarNegociacao($negociacao, null, $motivo, $usuarioId);
    }

    private function cancelarNegociacao(Negociacao $negociacao, ?int $fazendaQueCancelaId, ?string $motivo, ?int $usuarioId): void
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
        ], $usuarioId);
    }

    /**
     * Ordem de travas de confirmar, recusar, cancelar e aceitar: anúncio, depois
     * negociação (§11, DA23). Só vale dentro de uma transação, sem leitura comum antes.
     *
     * @return array{0: Anuncio, 1: Negociacao}
     */
    private function travar(int $anuncioId, int $negociacaoId): array
    {
        $travas = app(Travas::class);
        $anuncio = $travas->anuncio($anuncioId) ?? throw (new ModelNotFoundException)->setModel(Anuncio::class, [$anuncioId]);
        $negociacao = $travas->negociacao($negociacaoId) ?? throw (new ModelNotFoundException)->setModel(Negociacao::class, [$negociacaoId]);

        return [$anuncio, $negociacao];
    }

    /**
     * DA9 — a compradora recebe cada animal com o que ele é (sexo, categoria e
     * raça do anúncio); a origem é "comprado", gravada pela Compra.
     *
     * @param  Collection<int,object>  $animais  as linhas travadas, na ordem do id
     * @param  list<float>  $valores
     */
    private function itensDaCompra(Collection $animais, array $valores): array
    {
        return $animais->values()->map(fn (object $a, int $i) => [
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

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
