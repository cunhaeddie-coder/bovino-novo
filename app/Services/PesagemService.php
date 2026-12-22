<?php

namespace App\Services;

use App\Models\Lote;
use App\Models\Papel;
use App\Models\Pesagem;
use App\Models\SessaoPesagem;
use App\Services\Campo\EnvioDoCampoService;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\HojeDaFazenda;
use App\Support\Rebanho\PresencaNoRebanho;
use App\Support\RotuloDoAnimal;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A pesagem em sessões (E4-A4.04, DE17, LP1 a LP5): toda pesagem nasce numa `sessoes_pesagem` (o curral, a média do lote ou a
 * chegada pela compra) e grava uma `pesagens` por animal, cada uma com o evento `pesagem_registrada`, tudo numa transação.
 * Fato individual por animal, INSERT puro; o animal é travado para a INV-072 (DE6). Reproduz o RESULTADO do Bovino Atual
 * (LAB-FA-013), nunca o mecanismo (Regra Zero).
 *
 * Travas (DAp15, nesta ordem, só pela `Travas`): o curral trava os animais em ordem de id (o lote dele é só o rótulo, sem trava); a
 * média trava o lote, depois os animais que apontam para ele, em ordem de id. A releitura da chave vem depois de todas as
 * travas; o "hoje" da fazenda nasce antes da transação. A chegada roda dentro da transação da compra, com animais recém-criados
 * (nenhuma trava nova). O desfazer é do `DesfazerPesagemService`.
 */
class PesagemService
{
    use RegistraEventoDominio;

    public const LIMITE_ANIMAIS = 2000;

    public const PESO_MAXIMO = 2000.0;

    public const FRASE_DA_FAIXA = 'O peso tem de ser maior que zero e no máximo 2.000 kg.';

    public function buscar(int $usuarioId, int $pesagemId): ?Pesagem
    {
        $pesagem = Pesagem::find($pesagemId);
        if (! $pesagem) {
            return null;
        }

        if (! app(Acesso::class)->temPapel($usuarioId, $pesagem->fazenda_id, Papel::QUEM_OPERA)) {
            return null;
        }

        return $pesagem;
    }

    /**
     * O atalho da LP1: uma sessão `curral` de um animal, sem lote, com a chave do pedido na sessão e na pesagem.
     *
     * @return array{reenvio_detectado: bool, pesagem: Pesagem}
     */
    public function registrar(int $usuarioId, int $fazendaId, int $animalId, float $peso, string $dataPesagem, string $chaveIdempotencia): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = Pesagem::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
            return ['reenvio_detectado' => true, 'pesagem' => $existente];
        }

        $resultado = $this->registrarSessaoComo($usuarioId, $fazendaId, [
            'modo' => 'curral', 'lote_id' => null, 'data' => PresencaNoRebanho::diaDoFato($dataPesagem),
            'chave_idempotencia' => $chaveIdempotencia, 'pesagens' => [['animal_id' => $animalId, 'peso' => $peso]],
        ], $dataPesagem);

        return ['reenvio_detectado' => $resultado['reenvio_detectado'], 'pesagem' => $resultado['pesagens']->first()];
    }

    /**
     * A sessão de pesagem do curral ou da média (LP2, LP3). `$dados` é o corpo do pedido sem o `fazenda_id`: `modo`, `lote_id`, `data`,
     * `chave_idempotencia` e, no curral, `pesagens: [{animal_id, peso}]`; na média, `peso_total` e `quantidade`.
     *
     * @return array{reenvio_detectado: bool, sessao: SessaoPesagem, pesagens: Collection<int, Pesagem>}
     */
    public function registrarSessao(int $usuarioId, int $fazendaId, array $dados): array
    {
        return $this->registrarSessaoComo($usuarioId, $fazendaId, $dados, null);
    }

    /**
     * A pesagem do envio do campo, validada por quem opera (E4-A7.05, DE16): uma sessão `curral` com quem pesou em `usuario_id` e quem
     * validou em `validado_por` (a sessão é imutável: vai na criação). Roda DENTRO da transação da validação, depois das travas do
     * envio e dos animais, que ela já conferiu (nenhuma trava nova). A chave é `envio-{id}:pesagem-{rodada}`, o instante é o do aparelho.
     *
     * @param  list<array{animal_id: int, peso: float}>  $pesagens
     */
    public function gravarValidada(int $quemPesou, int $validador, int $fazendaId, string $chave, ?int $loteId, string $dia, string $instante, array $pesagens): SessaoPesagem
    {
        $itens = array_map(fn (array $p) => [
            'animal_id' => $p['animal_id'], 'peso' => $p['peso'], 'media' => false, 'data_pesagem' => $instante,
            'chave' => "{$chave}:animal-{$p['animal_id']}",
        ], $pesagens);

        return $this->persistir($quemPesou, $fazendaId, $chave, 'curral', $loteId, $dia, null, null, null, $itens, $validador)['sessao'];
    }

    /**
     * A pesagem de chegada da compra (LP5): uma sessão `chegada` com `compra_id`, sem lote, no dia e na hora da compra. Roda DENTRO da
     * transação da compra, depois dos animais, que acabaram de nascer (nenhuma trava nova nem conferência de data). O peso de cada animal
     * já vem dividido e conferido (`GruposDeAnimais`); a marca de média é a do grupo.
     *
     * @param  list<array{animal_id: int, peso: float|string, media: bool}>  $linhas
     */
    public function registrarChegada(int $usuarioId, int $fazendaId, int $compraId, string $dataCompra, string $chaveDaCompra, array $linhas): SessaoPesagem
    {
        $instante = Carbon::parse($dataCompra)->format('Y-m-d H:i:s');
        $chave = $chaveDaCompra.':chegada';

        $itens = array_map(fn (array $l) => [
            'animal_id' => (int) $l['animal_id'], 'peso' => round((float) $l['peso'], 2), 'media' => (bool) $l['media'],
            'chave' => "{$chave}:animal-{$l['animal_id']}", 'data_pesagem' => $instante,
        ], $linhas);

        return $this->persistir($usuarioId, $fazendaId, $chave, 'chegada', null, substr($instante, 0, 10), null, null, $compraId, $itens)['sessao'];
    }

    private function registrarSessaoComo(int $usuarioId, int $fazendaId, array $dados, ?string $dataPesagemDoAtalho): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        $chave = (string) ($dados['chave_idempotencia'] ?? '');
        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->reenvioPelaChave($fazendaId, $chave)) {
            return $existente;
        }

        $modo = $dados['modo'] ?? null;
        if (! in_array($modo, ['curral', 'media'], true)) {
            throw new DomainException('Escolha como pesar: animal por animal ou pela média.');
        }

        // O "hoje" da fazenda é leitura comum: nasce aqui, antes de qualquer trava (DAr13).
        $hoje = HojeDaFazenda::de($fazendaId);
        $dia = $dados['data'] ?? null;
        if (! is_string($dia) || trim($dia) === '') {
            throw new DomainException('Informe a data.');
        }
        $dia = PresencaNoRebanho::diaDoFato($dia);
        if ($dia > $hoje->data()) {
            throw new DomainException('A data não pode ser depois de hoje.');
        }
        // O dia escolhido com a hora do relógio da fazenda (DAr11); o atalho guarda a hora que veio.
        // A hora do aparelho (a pesagem direta de quem opera, LVQ7): do mesmo dia; adiantada até a folga, vale o agora da fazenda.
        $doAparelho = EnvioDoCampoService::instanteDoAparelho($dados['terminado_em'] ?? null, $dia, $hoje);
        $instante = $dataPesagemDoAtalho ?? $doAparelho ?? ($dia.' '.substr($hoje->agora(), 11));
        $loteId = isset($dados['lote_id']) ? (int) $dados['lote_id'] : null;

        try {
            return $modo === 'curral'
                ? $this->curral($usuarioId, $fazendaId, $chave, $loteId, $dia, $instante, (array) ($dados['pesagens'] ?? []), $dataPesagemDoAtalho !== null, $hoje)
                : $this->media($usuarioId, $fazendaId, $chave, $loteId, $dia, $instante, $dados['peso_total'] ?? null, $dados['quantidade'] ?? null, $hoje);
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->reenvioPelaChave($fazendaId, $chave))) {
                return $existente;
            }
            throw $e;
        }
    }

    private function curral(int $usuarioId, int $fazendaId, string $chave, ?int $loteId, string $dia, string $instante, array $pesagens, bool $atalho, HojeDaFazenda $hoje): array
    {
        if ($pesagens === []) {
            throw new DomainException('Pese ao menos um animal antes de terminar.');
        }
        if (count($pesagens) > self::LIMITE_ANIMAIS) {
            throw new DomainException('Uma pesagem tem no máximo 2.000 animais.');
        }
        $itens = [];
        foreach (array_values($pesagens) as $linha) {
            $animalId = (int) ($linha['animal_id'] ?? 0);
            $peso = $this->pesoConferido($linha['peso'] ?? null);
            $itens[] = [
                'animal_id' => $animalId, 'peso' => $peso, 'media' => false, 'data_pesagem' => $instante,
                'chave' => $atalho ? $chave : "{$chave}:animal-{$animalId}",
            ];
        }

        // O lote do curral é só o rótulo da sessão: lido sem trava, antes da transação.
        if ($loteId !== null) {
            $lote = Lote::where('fazenda_id', $fazendaId)->where('id', $loteId)->first();
            if (! $lote) {
                throw new DomainException('Lote não encontrado nesta fazenda.');
            }
            $this->recusarLoteDesfeito($lote, $hoje);
        }

        return DB::transaction(function () use ($usuarioId, $fazendaId, $chave, $loteId, $dia, $itens) {
            $ids = array_column($itens, 'animal_id');
            $linhas = app(Travas::class)->animais($ids);

            // Releitura comum, depois da última trava: o pedido que perdeu a corrida vê o que o outro gravou.
            if ($existente = $this->reenvioPelaChave($fazendaId, $chave)) {
                return $existente;
            }

            $unicos = array_values(array_unique($ids));
            if ($linhas->count() !== count($unicos) || $linhas->contains(fn ($a) => (int) $a->fazenda_id !== $fazendaId)) {
                throw new DomainException('Um ou mais animais pedidos não pertencem a esta Fazenda.');
            }
            if (count($unicos) !== count($ids)) {
                $repetido = collect($ids)->countBy()->filter(fn ($n) => $n > 1)->keys()->sort()->first();
                $animal = $linhas->firstWhere('id', $repetido);
                throw new DomainException(RotuloDoAnimal::de($animal->sexo ?? null, $animal->categoria ?? null, (int) $repetido, true).' aparece duas vezes nesta pesagem.');
            }

            PresencaNoRebanho::conferir($linhas, $dia);

            return $this->persistir($usuarioId, $fazendaId, $chave, 'curral', $loteId, $dia, null, null, null, $itens);
        });
    }

    private function media(int $usuarioId, int $fazendaId, string $chave, ?int $loteId, string $dia, string $instante, mixed $pesoTotal, mixed $quantidade, HojeDaFazenda $hoje): array
    {
        if ($loteId === null) {
            throw new DomainException('Lote não encontrado nesta fazenda.');
        }
        $total = is_numeric($pesoTotal) ? round((float) $pesoTotal, 2) : 0.0;
        $quantidade = is_numeric($quantidade) ? (int) $quantidade : 0;

        return DB::transaction(function () use ($usuarioId, $fazendaId, $chave, $loteId, $dia, $instante, $total, $quantidade, $hoje) {
            // O lote primeiro, depois os animais que apontam para ele, em ordem de id (DAp15).
            $travas = app(Travas::class);
            $lote = $travas->lote($fazendaId, $loteId);
            $linhas = $lote ? $travas->animais($travas->idsDoLote($lote->id)) : collect();

            if ($existente = $this->reenvioPelaChave($fazendaId, $chave)) {
                return $existente;
            }
            if (! $lote) {
                throw new DomainException('Lote não encontrado nesta fazenda.');
            }
            $this->recusarLoteDesfeito($lote, $hoje);

            $ativos = $linhas->filter(fn ($a) => $a->status === 'ativo')->values();
            if ($ativos->isEmpty()) {
                throw new DomainException("O lote {$lote->nome} não tem nenhum animal agora.");
            }
            if ($quantidade !== $ativos->count()) {
                $n = $ativos->count();
                throw new DomainException("O lote {$lote->nome} tem {$n} ".($n === 1 ? 'animal' : 'animais').' hoje. Confira a quantidade.');
            }

            PresencaNoRebanho::conferir($ativos, $dia);

            // A faixa vale depois da conta: o peso de cada animal, já arredondado (LP37).
            $peso = $this->pesoConferido($total / $quantidade);
            $itens = $ativos->map(fn ($a) => [
                'animal_id' => (int) $a->id, 'peso' => $peso, 'media' => true, 'data_pesagem' => $instante, 'chave' => "{$chave}:animal-{$a->id}",
            ])->all();

            return $this->persistir($usuarioId, $fazendaId, $chave, 'media', $lote->id, $dia, $total, $quantidade, null, $itens);
        });
    }

    /**
     * Grava a sessão, uma pesagem por linha e o evento de cada uma. Quem chama já travou e conferiu.
     *
     * @param  list<array{animal_id: int, peso: float, media: bool, chave: string, data_pesagem: string}>  $itens
     */
    private function persistir(int $usuarioId, int $fazendaId, string $chave, string $modo, ?int $loteId, string $dia, ?float $pesoTotal, ?int $quantidade, ?int $compraId, array $itens, ?int $validadoPor = null): array
    {
        $sessao = SessaoPesagem::create([
            'fazenda_id' => $fazendaId, 'lote_id' => $loteId, 'data' => $dia, 'modo' => $modo,
            'peso_total' => $pesoTotal, 'quantidade' => $quantidade, 'compra_id' => $compraId,
            'usuario_id' => $usuarioId, 'validado_por' => $validadoPor, 'chave_idempotencia' => $chave,
        ]);

        $pesagens = collect();
        foreach ($itens as $item) {
            $pesagem = Pesagem::create([
                'fazenda_id' => $fazendaId, 'animal_id' => $item['animal_id'], 'peso' => $item['peso'], 'data_pesagem' => $item['data_pesagem'],
                'chave_idempotencia' => $item['chave'], 'sessao_pesagem_id' => $sessao->id, 'media' => $item['media'],
            ]);
            $this->registrarEvento('pesagem_registrada', $fazendaId, $item['chave'], [
                'tipo' => 'pesagem_registrada', 'pesagem_id' => $pesagem->id, 'sessao_pesagem_id' => $sessao->id,
                'animal_id' => $item['animal_id'], 'peso' => $item['peso'], 'media' => $item['media'], 'data_pesagem' => $item['data_pesagem'],
            ], $usuarioId);
            $pesagens->push($pesagem);
        }

        return ['reenvio_detectado' => false, 'sessao' => $sessao, 'pesagens' => $pesagens];
    }

    /** O peso de um animal na faixa da FPE1, com 2 casas. */
    public function pesoConferido(mixed $peso): float
    {
        $peso = is_numeric($peso) ? round((float) $peso, 2) : 0.0;
        if ($peso <= 0 || $peso > self::PESO_MAXIMO) {
            throw new DomainException(self::FRASE_DA_FAIXA);
        }

        return $peso;
    }

    private function recusarLoteDesfeito(Lote $lote, HojeDaFazenda $hoje): void
    {
        if ($lote->desfeito_em !== null) {
            $em = Carbon::createFromFormat('!Y-m-d', $hoje->diaDe($lote->desfeito_em))->format('d/m/Y');
            throw new DomainException("O lote {$lote->nome} foi desfeito em {$em}. Escolha outro lote.");
        }
    }

    /** @return array{reenvio_detectado: true, sessao: SessaoPesagem, pesagens: Collection<int, Pesagem>}|null */
    private function reenvioPelaChave(int $fazendaId, string $chave): ?array
    {
        $sessao = SessaoPesagem::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();

        return $sessao === null ? null : ['reenvio_detectado' => true, 'sessao' => $sessao, 'pesagens' => $sessao->pesagens()->orderBy('id')->get()];
    }
}
