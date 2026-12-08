<?php

namespace App\Services;

use App\Models\Animal;
use App\Models\Piquete;
use App\Models\PiqueteHistorico;
use App\Models\TipoPastagem;
use App\Models\Usuario;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\Pastagem\LeituraDoPiquete;
use App\Support\HojeDaFazenda;
use App\Support\PiqueteNaFrase;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Cadastro dos piquetes (DAp5): criar, alterar, arquivar, reativar, excluir e a
 * situação à mão. Cada ação grava uma linha de histórico (a chave de
 * idempotência mora nela) e o evento, na mesma transação. Gravar sem mudança
 * não cria linha nem evento. As leituras são as da DAp6 (LeituraDoPiquete).
 */
class PiqueteService
{
    use RegistraEventoDominio;

    /** Hectares por unidade das unidades fixas (DAp3). */
    private const HECTARES_POR_UNIDADE = ['alqueire_paulista' => 2.42, 'alqueire_mineiro' => 4.84, 'hectare' => 1.0];

    /** Os campos do cadastro que o histórico acompanha. */
    private const CAMPOS = [
        'nome', 'tamanho', 'tamanho_unidade', 'tipo_pastagem_id',
        'capacidade_media', 'capacidade_aguas', 'capacidade_seca', 'dias_descanso', 'dias_uso', 'observacao',
    ];

    private const FRASE_TAMANHO = 'Informe o tamanho com um número maior que zero, com até duas casas.';

    private const FRASE_CAPACIDADE = 'A capacidade é um número inteiro de cabeças, maior que zero.';

    private const FRASE_PRAZOS = 'Os prazos são em dias inteiros, maiores que zero.';

    // ------------------------------------------------------------------ leituras

    /** @return array{piquetes: array<int, array<string, mixed>>, sem_piquete: int} */
    public function listar(int $usuarioId, int $fazendaId, bool $arquivados): array
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);

        $consulta = Piquete::where('fazenda_id', $fazendaId);
        $arquivados ? $consulta->whereNotNull('arquivado_em') : $consulta->whereNull('arquivado_em');
        $piquetes = $consulta->orderBy('nome')->orderBy('id')->get();

        return [
            'piquetes' => LeituraDoPiquete::itens($fazendaId, $piquetes),
            'sem_piquete' => Animal::where('fazenda_id', $fazendaId)->where('status', 'ativo')->whereNull('piquete_id')->count(),
        ];
    }

    /** @return array<string, mixed> */
    public function detalhar(int $usuarioId, int $fazendaId, int $piqueteId): array
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);

        return LeituraDoPiquete::detalhe($fazendaId, $this->daFazenda($fazendaId, $piqueteId));
    }

    // ------------------------------------------------------------------ cadastro

    /**
     * @param  array<string, mixed>  $campos
     * @return array{reenvio_detectado: bool, piquete: array<string, mixed>}
     */
    public function criar(int $usuarioId, int $fazendaId, array $campos, string $chave): array
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);
        $this->garantirChave($chave);

        if ($h = $this->historicoDaChave($fazendaId, $chave)) {
            return $this->resposta($fazendaId, (int) $h->piquete_id, true);
        }

        $novos = $this->normalizar($fazendaId, $campos, null);

        try {
            $piquete = DB::transaction(function () use ($usuarioId, $fazendaId, $chave, $novos) {
                $this->garantirNomeLivre($fazendaId, $novos['nome'], null);
                $piquete = Piquete::create(['fazenda_id' => $fazendaId] + $novos['colunas']);

                $alteracoes = [];
                foreach (self::CAMPOS as $campo) {
                    if (($novos['colunas'][$campo] ?? null) !== null) {
                        $alteracoes[$campo] = [null, $novos['colunas'][$campo]];
                    }
                }
                $this->gravar($usuarioId, $fazendaId, $piquete->id, 'cadastrado', $alteracoes, $chave);
                $this->registrarEvento('piquete_cadastrado', $fazendaId, $chave, [
                    'tipo' => 'piquete_cadastrado', 'fazenda_id' => $fazendaId, 'usuario_id' => $usuarioId,
                    'piquete_id' => $piquete->id, 'nome' => $piquete->nome,
                ]);

                return $piquete;
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                if ($h = $this->historicoDaChave($fazendaId, $chave)) {
                    return $this->resposta($fazendaId, (int) $h->piquete_id, true);
                }
                throw new DomainException('Já existe um piquete com este nome.');
            }
            throw $e;
        }

        return $this->resposta($fazendaId, $piquete->id, false);
    }

    /**
     * O PUT manda o cadastro inteiro: o campo que não vem fica em branco.
     *
     * @param  array<string, mixed>  $campos
     * @return array{reenvio_detectado: bool, piquete: array<string, mixed>}
     */
    public function atualizar(int $usuarioId, int $fazendaId, int $piqueteId, array $campos, string $chave): array
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);
        $this->garantirChave($chave);
        $this->daFazenda($fazendaId, $piqueteId);

        if ($this->historicoDaChave($fazendaId, $chave)) {
            return $this->resposta($fazendaId, $piqueteId, true);
        }

        try {
            DB::transaction(function () use ($usuarioId, $fazendaId, $piqueteId, $campos, $chave) {
                $piquete = $this->travar($fazendaId, $piqueteId);
                $novos = $this->normalizar($fazendaId, $campos, $piquete);
                $this->garantirNomeLivre($fazendaId, $novos['nome'], $piquete->id);

                $antes = $this->valores($piquete);
                $alteracoes = [];
                foreach (self::CAMPOS as $campo) {
                    $depois = $novos['colunas'][$campo];
                    if (! $this->iguais($antes[$campo], $depois)) {
                        $alteracoes[$campo] = [$antes[$campo], $depois];
                    }
                }
                if ($alteracoes === []) {
                    return;
                }

                $piquete->forceFill($novos['colunas'])->save();
                $this->gravar($usuarioId, $fazendaId, $piquete->id, 'alterado', $alteracoes, $chave);
                $this->registrarEvento('piquete_alterado', $fazendaId, $chave, [
                    'tipo' => 'piquete_alterado', 'fazenda_id' => $fazendaId, 'usuario_id' => $usuarioId,
                    'piquete_id' => $piquete->id, 'alteracoes' => $alteracoes,
                ]);
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                if ($this->historicoDaChave($fazendaId, $chave)) {
                    return $this->resposta($fazendaId, $piqueteId, true);
                }
                throw new DomainException('Já existe um piquete com este nome.');
            }
            throw $e;
        }

        return $this->resposta($fazendaId, $piqueteId, false);
    }

    /** @return array{reenvio_detectado: bool, piquete: array<string, mixed>} */
    public function arquivar(int $usuarioId, int $fazendaId, int $piqueteId, string $chave): array
    {
        return $this->mudarArquivamento($usuarioId, $fazendaId, $piqueteId, $chave, true);
    }

    /** @return array{reenvio_detectado: bool, piquete: array<string, mixed>} */
    public function reativar(int $usuarioId, int $fazendaId, int $piqueteId, string $chave): array
    {
        return $this->mudarArquivamento($usuarioId, $fazendaId, $piqueteId, $chave, false);
    }

    private function mudarArquivamento(int $usuarioId, int $fazendaId, int $piqueteId, string $chave, bool $arquivar): array
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);
        $this->garantirChave($chave);
        $this->daFazenda($fazendaId, $piqueteId);

        if ($this->historicoDaChave($fazendaId, $chave)) {
            return $this->resposta($fazendaId, $piqueteId, true);
        }

        try {
            DB::transaction(function () use ($usuarioId, $fazendaId, $piqueteId, $chave, $arquivar) {
                $piquete = $this->travar($fazendaId, $piqueteId);

                if ($arquivar) {
                    if ($piquete->arquivado_em !== null) {
                        throw new DomainException('Este piquete já está arquivado.');
                    }
                    // DAp15, regra 4: contar é leitura comum, depois da trava do piquete. Toda entrada num
                    // piquete trava o piquete (mover, levar, desfazer, correção da venda), então não se travam animais.
                    $dentro = Animal::where('fazenda_id', $fazendaId)->where('piquete_id', $piquete->id)->where('status', 'ativo')
                        ->count();
                    if ($dentro > 0) {
                        throw new DomainException('Tire os animais do '.PiqueteNaFrase::de($piquete->nome).' antes de arquivar.');
                    }
                } elseif ($piquete->arquivado_em === null) {
                    throw new DomainException('Este piquete não está arquivado.');
                }

                $piquete->forceFill(['arquivado_em' => $arquivar ? now() : null])->save();

                $tipo = $arquivar ? 'arquivado' : 'reativado';
                $this->gravar($usuarioId, $fazendaId, $piquete->id, $tipo, ['arquivado' => [! $arquivar, $arquivar]], $chave);
                $this->registrarEvento("piquete_{$tipo}", $fazendaId, $chave, [
                    'tipo' => "piquete_{$tipo}", 'fazenda_id' => $fazendaId, 'usuario_id' => $usuarioId, 'piquete_id' => $piquete->id,
                ]);
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e) && $this->historicoDaChave($fazendaId, $chave)) {
                return $this->resposta($fazendaId, $piqueteId, true);
            }
            throw $e;
        }

        return $this->resposta($fazendaId, $piqueteId, false);
    }

    /** Só sem movimento (origem ou destino), troca nem incêndio. */
    public function excluir(int $usuarioId, int $fazendaId, int $piqueteId, string $chave): void
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);
        $this->garantirChave($chave);

        // Reenvio de uma exclusão já feita: o piquete não existe mais, só a linha do histórico.
        if ($this->historicoDaChave($fazendaId, $chave)) {
            return;
        }

        try {
            DB::transaction(function () use ($usuarioId, $fazendaId, $piqueteId, $chave) {
                // Trava o piquete e confere o uso: o movimento trava o piquete de destino, então os dois não se cruzam.
                $piquete = $this->travar($fazendaId, $piqueteId);

                if ($motivo = LeituraDoPiquete::motivoDeNaoExcluir($piquete->id)) {
                    throw new DomainException($motivo);
                }

                $dados = [];
                foreach ($this->valores($piquete) as $campo => $valor) {
                    if ($valor !== null) {
                        $dados[$campo] = [$valor, null];
                    }
                }
                // A linha do excluído fica sem o piquete: o nome mora nos dados.
                $this->gravar($usuarioId, $fazendaId, null, 'excluido', $dados, $chave);
                $this->registrarEvento('piquete_excluido', $fazendaId, $chave, [
                    'tipo' => 'piquete_excluido', 'fazenda_id' => $fazendaId, 'usuario_id' => $usuarioId,
                    'piquete_id' => $piquete->id, 'nome' => $piquete->nome,
                ]);

                $piquete->delete();
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e) && $this->historicoDaChave($fazendaId, $chave)) {
                return;
            }
            throw $e;
        }
    }

    /**
     * A situação à mão (INV-069). `null` volta ao cálculo e ignora a data.
     *
     * @return array{reenvio_detectado: bool, piquete: array<string, mixed>}
     */
    public function situacao(int $usuarioId, int $fazendaId, int $piqueteId, mixed $situacao, mixed $data, string $chave): array
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);
        $this->garantirChave($chave);
        $this->daFazenda($fazendaId, $piqueteId);

        if ($this->historicoDaChave($fazendaId, $chave)) {
            return $this->resposta($fazendaId, $piqueteId, true);
        }

        if ($situacao === '') {
            $situacao = null;
        }
        if ($situacao !== null && (! is_string($situacao) || ! in_array($situacao, Piquete::SITUACOES_MANUAIS, true))) {
            throw new DomainException('Escolha reforma, vedado ou queimado.');
        }
        $desde = null;
        if ($situacao !== null) {
            $hoje = HojeDaFazenda::de($fazendaId);
            $desde = $this->dia($data);
            if ($desde > $hoje->data()) {
                throw new DomainException('A data não pode ser depois de hoje.');
            }
        }

        try {
            DB::transaction(function () use ($usuarioId, $fazendaId, $piqueteId, $chave, $situacao, $desde) {
                $piquete = $this->travar($fazendaId, $piqueteId);
                $antesSituacao = $piquete->situacao_manual;
                $antesDesde = $piquete->situacao_manual_desde === null ? null : substr((string) $piquete->situacao_manual_desde, 0, 10);

                $alteracoes = [];
                if ($antesSituacao !== $situacao) {
                    $alteracoes['situacao_manual'] = [$antesSituacao, $situacao];
                }
                if ($antesDesde !== $desde) {
                    $alteracoes['situacao_manual_desde'] = [$antesDesde, $desde];
                }
                if ($alteracoes === []) {
                    return;
                }

                $piquete->forceFill(['situacao_manual' => $situacao, 'situacao_manual_desde' => $desde])->save();
                $this->gravar($usuarioId, $fazendaId, $piquete->id, 'situacao', $alteracoes, $chave);
                $this->registrarEvento('piquete_situacao_alterada', $fazendaId, $chave, [
                    'tipo' => 'piquete_situacao_alterada', 'fazenda_id' => $fazendaId, 'usuario_id' => $usuarioId,
                    'piquete_id' => $piquete->id, 'alteracoes' => $alteracoes,
                ]);
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e) && $this->historicoDaChave($fazendaId, $chave)) {
                return $this->resposta($fazendaId, $piqueteId, true);
            }
            throw $e;
        }

        return $this->resposta($fazendaId, $piqueteId, false);
    }

    // ----------------------------------------------------------------- validação

    /**
     * Valida o cadastro inteiro e devolve as colunas como serão gravadas.
     *
     * @param  array<string, mixed>  $campos
     * @return array{nome: string, colunas: array<string, mixed>}
     */
    private function normalizar(int $fazendaId, array $campos, ?Piquete $atual): array
    {
        $nome = $this->nome($campos['nome'] ?? null);
        $colunas = ['nome' => $nome] + $this->tamanho($fazendaId, $campos['tamanho'] ?? null, $atual);
        $colunas['tipo_pastagem_id'] = $this->tipo($fazendaId, $campos['tipo_pastagem_id'] ?? null, $atual);
        $colunas += $this->capacidade($fazendaId, $campos);
        $colunas['dias_descanso'] = $this->inteiroPositivo($campos['dias_descanso'] ?? null, self::FRASE_PRAZOS);
        $colunas['dias_uso'] = $this->inteiroPositivo($campos['dias_uso'] ?? null, self::FRASE_PRAZOS);
        $colunas['observacao'] = $this->observacao($campos['observacao'] ?? null);

        return ['nome' => $nome, 'colunas' => $colunas];
    }

    private function nome(mixed $nome): string
    {
        $nome = is_string($nome) ? trim($nome) : '';
        if ($nome === '') {
            throw new DomainException('Informe o nome.');
        }
        if (mb_strlen($nome) > 60) {
            throw new DomainException('Use até 60 letras no nome.');
        }

        return $nome;
    }

    /** @return array<string, mixed> */
    private function tamanho(int $fazendaId, mixed $valor, ?Piquete $atual): array
    {
        if ($valor === null || $valor === '') {
            return ['tamanho' => null, 'tamanho_unidade' => null, 'tamanho_hectares_por_unidade' => null, 'tamanho_unidade_nome' => null];
        }
        if (! is_numeric($valor) || is_bool($valor)) {
            throw new DomainException(self::FRASE_TAMANHO);
        }
        $tamanho = (float) $valor;
        if ($tamanho <= 0 || $tamanho > 99999999.99 || abs($tamanho * 100 - round($tamanho * 100)) > 1e-6) {
            throw new DomainException(self::FRASE_TAMANHO);
        }
        $tamanho = round($tamanho, 2);

        // O mesmo número continua na unidade em que foi digitado.
        if ($atual && $atual->tamanho !== null && abs((float) $atual->tamanho - $tamanho) < 1e-9) {
            return [
                'tamanho' => $tamanho, 'tamanho_unidade' => $atual->tamanho_unidade,
                'tamanho_hectares_por_unidade' => $atual->tamanho_hectares_por_unidade, 'tamanho_unidade_nome' => $atual->tamanho_unidade_nome,
            ];
        }

        $config = DB::table('configuracoes_fazenda')->where('fazenda_id', $fazendaId)->first();
        $unidade = $config->unidade_area ?? null;
        if ($unidade === null) {
            throw new DomainException('Escolha antes a unidade de área da fazenda.');
        }

        return [
            'tamanho' => $tamanho, 'tamanho_unidade' => $unidade,
            'tamanho_hectares_por_unidade' => $unidade === 'outra' ? (float) $config->unidade_area_hectares : self::HECTARES_POR_UNIDADE[$unidade],
            'tamanho_unidade_nome' => $unidade === 'outra' ? $config->unidade_area_nome : null,
        ];
    }

    private function tipo(int $fazendaId, mixed $valor, ?Piquete $atual): ?int
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        $mensagem = 'Escolha um tipo de pastagem da lista.';
        if (is_string($valor) && ctype_digit($valor)) {
            $valor = (int) $valor;
        }
        if (! is_int($valor)) {
            throw new DomainException($mensagem);
        }
        $tipo = TipoPastagem::where('id', $valor)->where('fazenda_id', $fazendaId)->first();
        if (! $tipo || ($tipo->arquivado_em !== null && (int) $atual?->tipo_pastagem_id !== $tipo->id)) {
            throw new DomainException($mensagem);
        }

        return $tipo->id;
    }

    /** @return array<string, ?int> */
    private function capacidade(int $fazendaId, array $campos): array
    {
        $bruto = fn (string $campo) => ($campos[$campo] ?? null) === '' ? null : ($campos[$campo] ?? null);
        $media = $bruto('capacidade_media');
        $aguas = $bruto('capacidade_aguas');
        $seca = $bruto('capacidade_seca');

        if ($media !== null || $aguas !== null || $seca !== null) {
            $estacao = DB::table('configuracoes_fazenda')->where('fazenda_id', $fazendaId)->value('capacidade_estacao');
            if ($estacao === null) {
                throw new DomainException('Escolha antes se a fazenda trabalha com a média do ano ou com águas e seca.');
            }
            if ($estacao === 'media_ano' && ($aguas !== null || $seca !== null)) {
                throw new DomainException('A fazenda trabalha com a média do ano: informe só a capacidade média.');
            }
            if ($estacao === 'aguas_seca' && $media !== null) {
                throw new DomainException('A fazenda trabalha com águas e seca: informe a capacidade das águas e a da seca.');
            }
        }

        return [
            'capacidade_media' => $this->inteiroPositivo($media, self::FRASE_CAPACIDADE),
            'capacidade_aguas' => $this->inteiroPositivo($aguas, self::FRASE_CAPACIDADE),
            'capacidade_seca' => $this->inteiroPositivo($seca, self::FRASE_CAPACIDADE),
        ];
    }

    private function inteiroPositivo(mixed $valor, string $mensagem): ?int
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        if (is_string($valor) && ctype_digit($valor)) {
            $valor = (int) $valor;
        }
        if (is_float($valor) && floor($valor) === $valor && abs($valor) < 2147483648) {
            $valor = (int) $valor;
        }
        if (! is_int($valor) || $valor < 1 || $valor > 2147483647) {
            throw new DomainException($mensagem);
        }

        return $valor;
    }

    private function observacao(mixed $valor): ?string
    {
        if ($valor === null) {
            return null;
        }
        $valor = is_string($valor) ? trim($valor) : '';
        if ($valor === '') {
            return null;
        }
        if (mb_strlen($valor) > 1000) {
            throw new DomainException('Use até 1000 letras na observação.');
        }

        return $valor;
    }

    private function dia(mixed $data): string
    {
        if (! is_string($data) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $data) || Carbon::createFromFormat('Y-m-d', $data)->format('Y-m-d') !== $data) {
            throw new DomainException('Informe a data.');
        }

        return $data;
    }

    // ----------------------------------------------------------------- por dentro

    /** @return array<string, mixed> o que o histórico acompanha, como está gravado */
    private function valores(Piquete $p): array
    {
        $inteiro = fn ($v) => $v === null ? null : (int) $v;

        return [
            'nome' => $p->nome,
            'tamanho' => $p->tamanho === null ? null : (float) $p->tamanho,
            'tamanho_unidade' => $p->tamanho_unidade,
            'tipo_pastagem_id' => $inteiro($p->tipo_pastagem_id),
            'capacidade_media' => $inteiro($p->capacidade_media),
            'capacidade_aguas' => $inteiro($p->capacidade_aguas),
            'capacidade_seca' => $inteiro($p->capacidade_seca),
            'dias_descanso' => $inteiro($p->dias_descanso),
            'dias_uso' => $inteiro($p->dias_uso),
            'observacao' => $p->observacao,
        ];
    }

    private function iguais(mixed $a, mixed $b): bool
    {
        if (is_float($a) || is_float($b)) {
            return $a !== null && $b !== null && abs((float) $a - (float) $b) < 1e-9;
        }

        return $a === $b;
    }

    private function gravar(int $usuarioId, int $fazendaId, ?int $piqueteId, string $tipo, array $alteracoes, string $chave): void
    {
        PiqueteHistorico::create([
            'fazenda_id' => $fazendaId, 'piquete_id' => $piqueteId, 'usuario_id' => $usuarioId,
            'tipo' => $tipo, 'alteracoes' => $alteracoes, 'chave_idempotencia' => $chave,
        ]);
    }

    private function historicoDaChave(int $fazendaId, string $chave): ?PiqueteHistorico
    {
        return PiqueteHistorico::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
    }

    /** @return array{reenvio_detectado: bool, piquete: array<string, mixed>} */
    private function resposta(int $fazendaId, int $piqueteId, bool $reenvio): array
    {
        return ['reenvio_detectado' => $reenvio, 'piquete' => LeituraDoPiquete::item($fazendaId, $this->daFazenda($fazendaId, $piqueteId))];
    }

    private function daFazenda(int $fazendaId, int $piqueteId): Piquete
    {
        $piquete = Piquete::where('id', $piqueteId)->where('fazenda_id', $fazendaId)->first();
        if (! $piquete) {
            throw new DomainException('Piquete não encontrado.');
        }

        return $piquete;
    }

    private function travar(int $fazendaId, int $piqueteId): Piquete
    {
        // DAp15: trava só pela chave; a fazenda se confere em PHP, na linha travada.
        $piquete = app(Travas::class)->piquetes([$piqueteId])->first();
        if (! $piquete || (int) $piquete->fazenda_id !== $fazendaId) {
            throw new DomainException('Piquete não encontrado.');
        }

        return $piquete;
    }

    private function garantirNomeLivre(int $fazendaId, string $nome, ?int $ignorarId): void
    {
        $consulta = Piquete::where('fazenda_id', $fazendaId)->where('nome', $nome);
        if ($ignorarId !== null) {
            $consulta->where('id', '!=', $ignorarId);
        }
        if ($consulta->exists()) {
            throw new DomainException('Já existe um piquete com este nome.');
        }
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
