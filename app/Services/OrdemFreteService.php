<?php

namespace App\Services;

use App\Models\ComissaoPlataforma;
use App\Models\FormaPagamento;
use App\Models\ObrigacaoFinanceira;
use App\Models\OrdemFrete;
use App\Models\PropostaFrete;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\HojeDaFazenda;
use App\Support\HorarioDaFazenda;
use App\Support\ResumoDoFrete;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * VERTICAL-FRETE-LOGISTICA.md / SCHEMA-CONTRATO-FRETE-LOGISTICA.md, pacote 6 da etapa 4 (FR1, DE15, FM1 = A): todo frete nasce de um
 * pedido completo (solicitar), recebe lances dos motoristas aprovados (PropostaFreteService) e se contrata um deles. O contratar
 * grava os efeitos em `registrarEfeitosDeAceite`. Cada ação deixa o evento com quem fez (LFR2) e é idempotente pelo estado (LFR3).
 *
 * Ordem das travas (LFR11, DA13): o pedido, o lance, o motorista e, por último, as parcelas; a trava da fazenda vem no primeiro
 * evento, e nenhuma trava nova depois dele.
 */
class OrdemFreteService
{
    use RegistraEventoDominio;

    public function __construct(private readonly EmailsDoFrete $emails) {}

    /**
     * @param  array<string, mixed>  $pedido  origem_cidade, origem_uf, destino_cidade, destino_uf, destino_nome?, cabecas, sexo?, categoria?,
     *                                        data_desejada (AAAA-MM-DD), embarque, telefone_contato, observacao?
     * @return array{reenvio_detectado: bool, ordem_frete: OrdemFrete}
     */
    public function solicitar(int $usuarioId, int $fazendaId, string $chaveIdempotencia, array $pedido): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->pelaChave($fazendaId, $chaveIdempotencia)) {
            return ['reenvio_detectado' => true, 'ordem_frete' => $existente];
        }

        $hoje = HojeDaFazenda::de($fazendaId);
        $dados = $this->conferirPedido($pedido, $hoje);

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $chaveIdempotencia, $dados) {
                $ordem = OrdemFrete::create(['fazenda_id' => $fazendaId, 'status' => 'aguardando_lance', 'chave_idempotencia' => $chaveIdempotencia] + $dados);

                $this->registrarEvento('ordem_frete_solicitada', $fazendaId, $chaveIdempotencia, [
                    'ordem_frete_id' => $ordem->id, 'cabecas' => $dados['cabecas'], 'data_desejada' => $dados['data_desejada'],
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'ordem_frete' => $ordem];
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e) && ($existente = $this->pelaChave($fazendaId, $chaveIdempotencia))) {
                return ['reenvio_detectado' => true, 'ordem_frete' => $existente];
            }
            throw $e;
        }
    }

    /**
     * Cancelar só antes da contratação (INV-044). Os lances pendentes ficam recusados e cada motorista recebe o e-mail depois do commit.
     *
     * @return array{reenvio_detectado: bool, ordem_frete: OrdemFrete}
     */
    public function cancelar(int $usuarioId, int $ordemFreteId): array
    {
        $ordem = OrdemFrete::find($ordemFreteId);
        app(Acesso::class)->garantirOperarRegistro($usuarioId, $ordem?->fazenda_id);

        $resultado = DB::transaction(function () use ($usuarioId, $ordemFreteId) {
            // INV-044 — lockForUpdate contra um aceite concorrente do mesmo pedido.
            $ordem = OrdemFrete::lockForUpdate()->findOrFail($ordemFreteId);

            if ($ordem->status === 'cancelada' && $ordem->motorista_id === null) {
                return ['reenvio_detectado' => true, 'ordem_frete' => $ordem, 'recusados' => []];
            }
            if ($ordem->status !== 'aguardando_lance') {
                throw new DomainException($ordem->status === 'cancelada'
                    ? 'A contratação deste pedido já foi desfeita.'
                    : 'Este pedido já tem motorista contratado e não se cancela. Se o frete não vai acontecer, use "Desfazer a contratação".');
            }

            $recusados = PropostaFrete::where('ordem_frete_id', $ordemFreteId)->where('status', 'pendente')->orderBy('id')->lockForUpdate()->get();
            $ordem->update(['status' => 'cancelada', 'cancelada_em' => now()]);
            foreach ($recusados as $lance) {
                $lance->update(['status' => 'recusada']);
            }

            $this->registrarEvento('ordem_frete_cancelada', $ordem->fazenda_id, "ordem-frete-{$ordem->id}:cancelamento", [
                'ordem_frete_id' => $ordem->id, 'lances_recusados' => $recusados->pluck('id')->all(),
            ], $usuarioId);

            return ['reenvio_detectado' => false, 'ordem_frete' => $ordem->fresh(), 'recusados' => $recusados];
        });

        $this->emails->pedidoCancelado($resultado['ordem_frete'], $resultado['recusados']);

        return ['reenvio_detectado' => $resultado['reenvio_detectado'], 'ordem_frete' => $resultado['ordem_frete']];
    }

    /**
     * Concluir: o dia em que o frete foi feito ("Feito em"), sem ser depois de hoje da fazenda nem antes da contratação (LFR7).
     * Sem `data`, vale hoje da fazenda (o site de antes do deploy do novo continua funcionando).
     *
     * @return array{reenvio_detectado: bool, ordem_frete: OrdemFrete}
     */
    public function concluir(int $usuarioId, int $ordemFreteId, ?string $data = null): array
    {
        $previa = OrdemFrete::find($ordemFreteId);
        app(Acesso::class)->garantirOperarRegistro($usuarioId, $previa?->fazenda_id);

        $hoje = HojeDaFazenda::de($previa->fazenda_id);
        $dia = $data ?? $hoje->data();
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dia) !== 1 || ! $this->diaValido($dia)) {
            throw new DomainException('Informe o dia em que o frete foi feito.');
        }

        return DB::transaction(function () use ($usuarioId, $ordemFreteId, $dia, $hoje) {
            $ordem = OrdemFrete::lockForUpdate()->findOrFail($ordemFreteId);

            if ($ordem->status === 'concluida') {
                return ['reenvio_detectado' => true, 'ordem_frete' => $ordem];
            }
            if ($ordem->status !== 'aceita') {
                throw new DomainException('Este pedido não está contratado.');
            }
            if ($dia > $hoje->data()) {
                throw new DomainException('A data não pode ser depois de hoje.');
            }
            $diaDaContratacao = $hoje->diaDe($ordem->aceita_em);
            if ($dia < $diaDaContratacao) {
                throw new DomainException('O frete não pode ter sido feito antes da contratação ('.ResumoDoFrete::dia($diaDaContratacao).').');
            }

            $ordem->update(['status' => 'concluida', 'concluida_em' => now(), 'feito_em' => $dia]);

            $this->registrarEvento('ordem_frete_concluida', $ordem->fazenda_id, "ordem-frete-{$ordem->id}:conclusao", [
                'ordem_frete_id' => $ordem->id, 'feito_em' => $dia,
            ], $usuarioId);

            return ['reenvio_detectado' => false, 'ordem_frete' => $ordem->fresh()];
        });
    }

    /**
     * SCHEMA-CONTRATO-FRETE-LOGISTICA.md §4: o efeito financeiro da contratação (PropostaFreteService::aceitarProposta):
     * ObrigacaoFinanceira (a_pagar) + FormaPagamento (a conta do frete, com o vencimento) + ComissaoPlataforma (percentual congelado,
     * INV-043) + o evento `ordem_frete_aceita`. Chamado com o pedido já gravado como aceito, dentro da mesma transação.
     */
    public function registrarEfeitosDeAceite(int $usuarioId, OrdemFrete $ordem, string $vencimento, HojeDaFazenda $hoje): void
    {
        $obrigacao = ObrigacaoFinanceira::create([
            'fazenda_id' => $ordem->fazenda_id,
            'ordem_frete_id' => $ordem->id,
            'direcao' => 'a_pagar',
            'valor' => $ordem->valor_frete,
        ]);

        // A4 (decisão de 30/11/2026): a conta a pagar do frete nasce no aceite, com o vencimento que o produtor informou.
        FormaPagamento::create([
            'obrigacao_financeira_id' => $obrigacao->id,
            'nome' => "Frete #{$ordem->id}",
            'unidade' => 'dinheiro',
            'valor' => $ordem->valor_frete,
            'data' => $hoje->dia(),
            'vencimento' => $vencimento,
            'pago_em' => null,
        ]);

        $percentual = app(ConfiguracaoPlataformaService::class)->percentualComissaoFrete();
        ComissaoPlataforma::create([
            'ordem_frete_id' => $ordem->id,
            'valor_comissao' => round((float) $ordem->valor_frete * $percentual / 100, 2),
            'percentual_aplicado' => $percentual,
        ]);

        $this->registrarEvento('ordem_frete_aceita', $ordem->fazenda_id, "ordem-frete-{$ordem->id}:contratacao", [
            'ordem_frete_id' => $ordem->id,
            'motorista_id' => $ordem->motorista_id,
            'valor_frete' => (float) $ordem->valor_frete,
        ], $usuarioId);
    }

    /**
     * O pedido completo (FFR1, FM3 = A) conferido, pronto para gravar. As frases são as aprovadas; as que o produtor ainda não viu vão
     * no relatório da E4-A6.
     *
     * @param  array<string, mixed>  $pedido
     * @return array<string, mixed>
     */
    private function conferirPedido(array $pedido, HojeDaFazenda $hoje): array
    {
        $texto = fn (string $campo): string => trim((string) ($pedido[$campo] ?? ''));
        $opcional = fn (string $campo): ?string => ($v = trim((string) ($pedido[$campo] ?? ''))) === '' ? null : $v;
        $ufs = [...array_keys(HorarioDaFazenda::POR_ESTADO), 'AM'];

        $origemUf = mb_strtoupper($texto('origem_uf'));
        $destinoUf = mb_strtoupper($texto('destino_uf'));
        if ($texto('origem_cidade') === '' || $texto('destino_cidade') === '' || ! in_array($origemUf, $ufs, true) || ! in_array($destinoUf, $ufs, true)) {
            throw new DomainException('Informe a cidade de saída e a de destino.');
        }

        $cabecas = $pedido['cabecas'] ?? null;
        if (! is_numeric($cabecas) || (int) $cabecas != $cabecas || (int) $cabecas < 1 || (int) $cabecas > 65535) {
            throw new DomainException('Informe quantos animais vão.');
        }

        $sexo = $opcional('sexo');
        $categoria = $opcional('categoria');
        $combinacoes = [
            'bezerro' => ['macho', 'femea'], 'jovem' => ['macho', 'femea'], 'adulto' => ['macho', 'femea'], 'reprodutor' => ['macho'],
        ];
        if (($sexo === null) !== ($categoria === null) || ($categoria !== null && ! in_array($sexo, $combinacoes[$categoria] ?? [], true))) {
            throw new DomainException('Escolha o tipo de animal que vai no frete.');
        }

        $dia = $texto('data_desejada');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dia) !== 1 || ! $this->diaValido($dia)) {
            throw new DomainException('Informe a data em que o frete deve acontecer.');
        }
        if ($dia < $hoje->data()) {
            throw new DomainException('A data não pode ser antes de hoje.');
        }

        if ($texto('embarque') === '') {
            throw new DomainException('Informe onde embarcar.');
        }
        $telefone = preg_replace('/\D/', '', $texto('telefone_contato')) ?? '';
        if (strlen($telefone) < 10 || strlen($telefone) > 11) {
            throw new DomainException('O telefone precisa ter o DDD e o número.');
        }

        return [
            'origem_cidade' => $texto('origem_cidade'), 'origem_uf' => $origemUf,
            'destino_cidade' => $texto('destino_cidade'), 'destino_uf' => $destinoUf, 'destino_nome' => $opcional('destino_nome'),
            'cabecas' => (int) $cabecas, 'sexo' => $sexo, 'categoria' => $categoria, 'data_desejada' => $dia,
            'observacao' => $opcional('observacao'), 'embarque' => $texto('embarque'), 'telefone_contato' => $telefone,
        ];
    }

    private function diaValido(string $dia): bool
    {
        [$a, $m, $d] = array_map('intval', explode('-', $dia));

        return checkdate($m, $d, $a);
    }

    private function pelaChave(int $fazendaId, string $chave): ?OrdemFrete
    {
        return OrdemFrete::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
