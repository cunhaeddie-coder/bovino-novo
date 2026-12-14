<?php

namespace App\Services;

use App\Models\ConfiguracaoFazenda;
use App\Models\ConfiguracaoFazendaHistorico;
use App\Models\Piquete;
use App\Models\TipoPastagem;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\HojeDaFazenda;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Configurações da fazenda (DAp4): a unidade de área, a capacidade, como cada
 * categoria conta e os tipos de pastagem. Cada gravação muda um assunto só e
 * grava uma linha de histórico (a chave de idempotência mora nela) e um
 * evento, na mesma transação. Gravar sem mudança não cria linha nem evento.
 */
class ConfiguracaoFazendaService
{
    use RegistraEventoDominio;

    private const CAMPOS_UNIDADE = ['unidade_area', 'unidade_area_nome', 'unidade_area_hectares'];

    private const CAMPOS_CAPACIDADE = ['capacidade_estacao', 'meses_seca'];

    private const CAMPOS_CATEGORIAS = ['conta_bezerro', 'conta_jovem'];

    private const CAMPOS_DESMAMA = ['valor_desmama_macho', 'valor_desmama_femea'];

    /** @return array{pastagem: array<string, mixed>, tipos_pastagem: array<int, array<string, mixed>>, faltam: array<int, string>} */
    public function ler(int $usuarioId, int $fazendaId): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        $tipos = TipoPastagem::where('fazenda_id', $fazendaId)->orderBy('nome')->orderBy('id')->get()
            ->map(fn (TipoPastagem $t) => $this->apresentarTipo($t))->values()->all();

        return $this->estado($fazendaId) + ['tipos_pastagem' => $tipos];
    }

    /** @return array<int, array<string, mixed>> */
    public function historico(int $usuarioId, int $fazendaId): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        $linhas = ConfiguracaoFazendaHistorico::with('usuario:id,nome')
            ->where('fazenda_id', $fazendaId)->orderByDesc('id')->get();

        $ids = $linhas->where('assunto', 'tipo_pastagem')
            ->map(fn ($h) => $h->alteracoes['tipo_pastagem_id'] ?? null)->filter()->unique()->all();
        $tipos = TipoPastagem::where('fazenda_id', $fazendaId)->whereIn('id', $ids)->get()->keyBy('id');

        return $linhas->map(function (ConfiguracaoFazendaHistorico $h) use ($tipos) {
            $tipo = $h->assunto === 'tipo_pastagem' ? $tipos->get($h->alteracoes['tipo_pastagem_id'] ?? 0) : null;

            return [
                'id' => $h->id,
                'assunto' => $h->assunto,
                'alteracoes' => $h->alteracoes,
                'usuario' => $h->usuario?->nome,
                'em' => $this->iso($h->created_at),
                'tipo_pastagem' => $tipo ? ['id' => $tipo->id, 'nome' => $tipo->nome] : null,
            ];
        })->values()->all();
    }

    /**
     * @param  array<string, mixed>  $campos
     * @return array{reenvio_detectado: bool, pastagem: array<string, mixed>, faltam: array<int, string>}
     */
    public function gravarPastagem(int $usuarioId, int $fazendaId, array $campos, string $chave): array
    {
        return $this->gravar($usuarioId, $fazendaId, $campos, $chave, false);
    }

    /**
     * O valor de desmama (RB2, LC2.11): `valor_desmama_macho` e `valor_desmama_femea`, positivos ou nulos, com duas casas.
     * Um assunto por pedido, no molde da pastagem; o assunto do histórico e do evento é `desmama`.
     *
     * @param  array<string, mixed>  $campos
     * @return array{reenvio_detectado: bool, pastagem: array<string, mixed>, faltam: array<int, string>, desmama: array<string, mixed>}
     */
    public function gravarDesmama(int $usuarioId, int $fazendaId, array $campos, string $chave): array
    {
        return $this->gravar($usuarioId, $fazendaId, $campos, $chave, true);
    }

    private function gravar(int $usuarioId, int $fazendaId, array $campos, string $chave, bool $desmama): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        $this->garantirChave($chave);

        if ($this->historicoDaChave($fazendaId, $chave)) {
            return ['reenvio_detectado' => true] + $this->estado($fazendaId, $desmama);
        }

        [$assunto, $novos] = $this->interpretar($campos);
        if (($assunto === 'desmama') !== $desmama) {
            throw new DomainException('Informe o que mudar.');
        }

        try {
            DB::transaction(function () use ($usuarioId, $fazendaId, $chave, $assunto, $novos) {
                $linha = ConfiguracaoFazenda::where('fazenda_id', $fazendaId)->lockForUpdate()->first();
                $antes = $this->valores($linha);

                $alteracoes = [];
                foreach ($novos as $campo => $depois) {
                    if (! $this->iguais($antes[$campo], $depois)) {
                        $alteracoes[$campo] = [$antes[$campo], $depois];
                    }
                }
                if ($alteracoes === []) {
                    return;
                }

                $linha ??= new ConfiguracaoFazenda(['fazenda_id' => $fazendaId]);
                $linha->fill(array_map(fn ($par) => $par[1], $alteracoes))->save();

                ConfiguracaoFazendaHistorico::create([
                    'fazenda_id' => $fazendaId, 'usuario_id' => $usuarioId, 'assunto' => $assunto,
                    'alteracoes' => $alteracoes, 'chave_idempotencia' => $chave,
                ]);
                $this->registrarEvento('configuracao_fazenda_alterada', $fazendaId, $chave, [
                    'tipo' => 'configuracao_fazenda_alterada', 'fazenda_id' => $fazendaId,
                    'assunto' => $assunto, 'alteracoes' => $alteracoes,
                ], $usuarioId);
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e) && $this->historicoDaChave($fazendaId, $chave)) {
                return ['reenvio_detectado' => true] + $this->estado($fazendaId, $desmama);
            }
            throw $e;
        }

        return ['reenvio_detectado' => false] + $this->estado($fazendaId, $desmama);
    }

    /** @return array{reenvio_detectado: bool, tipo: array<string, mixed>} */
    public function criarTipo(int $usuarioId, int $fazendaId, string $nome, string $chave): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        $this->garantirChave($chave);

        if ($h = $this->historicoDaChave($fazendaId, $chave)) {
            return ['reenvio_detectado' => true, 'tipo' => $this->apresentarTipo($this->tipoDaFazenda($fazendaId, (int) ($h->alteracoes['tipo_pastagem_id'] ?? 0)))];
        }

        $nome = $this->normalizarNome($nome);

        try {
            $tipo = DB::transaction(function () use ($usuarioId, $fazendaId, $chave, $nome) {
                $this->garantirNomeLivre($fazendaId, $nome, null);
                $tipo = TipoPastagem::create(['fazenda_id' => $fazendaId, 'nome' => $nome]);

                $this->gravarHistoricoDoTipo($usuarioId, $fazendaId, $chave, ['tipo_pastagem_id' => $tipo->id, 'nome' => [null, $nome]]);
                $this->registrarEvento('tipo_pastagem_criado', $fazendaId, $chave, [
                    'tipo' => 'tipo_pastagem_criado', 'fazenda_id' => $fazendaId, 'tipo_pastagem_id' => $tipo->id, 'nome' => $nome,
                ], $usuarioId);

                return $tipo;
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                if ($h = $this->historicoDaChave($fazendaId, $chave)) {
                    return ['reenvio_detectado' => true, 'tipo' => $this->apresentarTipo($this->tipoDaFazenda($fazendaId, (int) ($h->alteracoes['tipo_pastagem_id'] ?? 0)))];
                }
                throw new DomainException('Já existe um tipo com este nome.');
            }
            throw $e;
        }

        return ['reenvio_detectado' => false, 'tipo' => $this->apresentarTipo($tipo)];
    }

    /** @return array{reenvio_detectado: bool, tipo: array<string, mixed>} */
    public function renomearTipo(int $usuarioId, int $fazendaId, int $tipoId, string $nome, string $chave): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        $this->garantirChave($chave);

        if ($this->historicoDaChave($fazendaId, $chave)) {
            return ['reenvio_detectado' => true, 'tipo' => $this->apresentarTipo($this->tipoDaFazenda($fazendaId, $tipoId))];
        }

        $nome = $this->normalizarNome($nome);

        return $this->agirNoTipo($fazendaId, $tipoId, $chave, function (TipoPastagem $tipo) use ($usuarioId, $fazendaId, $chave, $nome) {
            if ($tipo->nome === $nome) {
                return;
            }
            $this->garantirNomeLivre($fazendaId, $nome, $tipo->id);
            $antes = $tipo->nome;
            $tipo->forceFill(['nome' => $nome])->save();

            $this->gravarHistoricoDoTipo($usuarioId, $fazendaId, $chave, ['tipo_pastagem_id' => $tipo->id, 'nome' => [$antes, $nome]]);
            $this->registrarEvento('tipo_pastagem_renomeado', $fazendaId, $chave, [
                'tipo' => 'tipo_pastagem_renomeado', 'fazenda_id' => $fazendaId, 'tipo_pastagem_id' => $tipo->id, 'antes' => $antes, 'depois' => $nome,
            ], $usuarioId);
        });
    }

    /** @return array{reenvio_detectado: bool, tipo: array<string, mixed>} */
    public function arquivarTipo(int $usuarioId, int $fazendaId, int $tipoId, string $chave): array
    {
        return $this->mudarArquivamento($usuarioId, $fazendaId, $tipoId, $chave, true);
    }

    /** @return array{reenvio_detectado: bool, tipo: array<string, mixed>} */
    public function reativarTipo(int $usuarioId, int $fazendaId, int $tipoId, string $chave): array
    {
        return $this->mudarArquivamento($usuarioId, $fazendaId, $tipoId, $chave, false);
    }

    private function mudarArquivamento(int $usuarioId, int $fazendaId, int $tipoId, string $chave, bool $arquivar): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        $this->garantirChave($chave);

        if ($this->historicoDaChave($fazendaId, $chave)) {
            return ['reenvio_detectado' => true, 'tipo' => $this->apresentarTipo($this->tipoDaFazenda($fazendaId, $tipoId))];
        }

        return $this->agirNoTipo($fazendaId, $tipoId, $chave, function (TipoPastagem $tipo) use ($usuarioId, $fazendaId, $chave, $arquivar) {
            if ($arquivar && $tipo->arquivado_em !== null) {
                throw new DomainException('Este tipo já está arquivado.');
            }
            if (! $arquivar && $tipo->arquivado_em === null) {
                throw new DomainException('Este tipo não está arquivado.');
            }
            $tipo->forceFill(['arquivado_em' => $arquivar ? now() : null])->save();

            $this->gravarHistoricoDoTipo($usuarioId, $fazendaId, $chave, ['tipo_pastagem_id' => $tipo->id, 'arquivado' => [! $arquivar, $arquivar]]);
            $evento = $arquivar ? 'tipo_pastagem_arquivado' : 'tipo_pastagem_reativado';
            $this->registrarEvento($evento, $fazendaId, $chave, [
                'tipo' => $evento, 'fazenda_id' => $fazendaId, 'tipo_pastagem_id' => $tipo->id,
            ], $usuarioId);
        });
    }

    /**
     * Roda a ação sobre o tipo travado, na transação.
     *
     * @param  callable(TipoPastagem): void  $acao
     * @return array{reenvio_detectado: bool, tipo: array<string, mixed>}
     */
    private function agirNoTipo(int $fazendaId, int $tipoId, string $chave, callable $acao): array
    {
        try {
            DB::transaction(function () use ($fazendaId, $tipoId, $acao) {
                $tipo = TipoPastagem::where('id', $tipoId)->where('fazenda_id', $fazendaId)->lockForUpdate()->first();
                if (! $tipo) {
                    throw new DomainException('Tipo de pastagem não encontrado.');
                }
                $acao($tipo);
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                if ($this->historicoDaChave($fazendaId, $chave)) {
                    return ['reenvio_detectado' => true, 'tipo' => $this->apresentarTipo($this->tipoDaFazenda($fazendaId, $tipoId))];
                }
                throw new DomainException('Já existe um tipo com este nome.');
            }
            throw $e;
        }

        return ['reenvio_detectado' => false, 'tipo' => $this->apresentarTipo($this->tipoDaFazenda($fazendaId, $tipoId))];
    }

    /**
     * Descobre o assunto e valida os campos dele. Devolve os valores novos como
     * serão gravados.
     *
     * @param  array<string, mixed>  $campos
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function interpretar(array $campos): array
    {
        $assuntos = [];
        foreach (['unidade_area' => self::CAMPOS_UNIDADE, 'capacidade' => self::CAMPOS_CAPACIDADE, 'categorias' => self::CAMPOS_CATEGORIAS, 'desmama' => self::CAMPOS_DESMAMA] as $assunto => $nomes) {
            if (array_intersect($nomes, array_keys($campos)) !== []) {
                $assuntos[] = $assunto;
            }
        }
        if (count($assuntos) > 1) {
            throw new DomainException('Mande um assunto por vez.');
        }
        if ($assuntos === []) {
            throw new DomainException('Informe o que mudar.');
        }

        return [$assuntos[0], match ($assuntos[0]) {
            'unidade_area' => $this->validarUnidade($campos),
            'capacidade' => $this->validarCapacidade($campos),
            'desmama' => $this->validarDesmama($campos),
            default => $this->validarCategorias($campos),
        }];
    }

    /** @return array<string, mixed> */
    private function validarUnidade(array $campos): array
    {
        $unidade = $campos['unidade_area'] ?? null;
        if (! is_string($unidade) || ! in_array($unidade, ConfiguracaoFazenda::UNIDADES_AREA, true)) {
            throw new DomainException('Escolha uma unidade da lista.');
        }
        if ($unidade !== 'outra') {
            return ['unidade_area' => $unidade, 'unidade_area_nome' => null, 'unidade_area_hectares' => null];
        }

        $mensagem = 'Informe o nome da unidade e quantos hectares ela tem.';
        $nome = $campos['unidade_area_nome'] ?? null;
        $nome = is_string($nome) ? trim($nome) : '';
        $hectares = $campos['unidade_area_hectares'] ?? null;
        if ($nome === '' || mb_strlen($nome) > 40 || ! is_numeric($hectares) || is_bool($hectares)) {
            throw new DomainException($mensagem);
        }
        $hectares = (float) $hectares;
        if ($hectares <= 0 || $hectares > 9999.9999 || abs($hectares * 10000 - round($hectares * 10000)) > 1e-6) {
            throw new DomainException($mensagem);
        }

        return ['unidade_area' => 'outra', 'unidade_area_nome' => $nome, 'unidade_area_hectares' => round($hectares, 4)];
    }

    /** @return array<string, mixed> */
    private function validarCapacidade(array $campos): array
    {
        $estacao = $campos['capacidade_estacao'] ?? null;
        if (! is_string($estacao) || ! in_array($estacao, ConfiguracaoFazenda::CAPACIDADES, true)) {
            throw new DomainException('Escolha a média do ano ou águas e seca.');
        }
        if ($estacao === 'media_ano') {
            return ['capacidade_estacao' => 'media_ano', 'meses_seca' => null];
        }

        $mensagem = 'Marque de 1 a 11 meses de seca.';
        $meses = $campos['meses_seca'] ?? null;
        if (! is_array($meses) || ! array_is_list($meses) || count($meses) < 1 || count($meses) > 11) {
            throw new DomainException($mensagem);
        }
        $limpos = [];
        foreach ($meses as $mes) {
            if (is_string($mes) && ctype_digit($mes)) {
                $mes = (int) $mes;
            }
            if (! is_int($mes) || $mes < 1 || $mes > 12) {
                throw new DomainException($mensagem);
            }
            $limpos[] = $mes;
        }
        if (count($limpos) !== count(array_unique($limpos))) {
            throw new DomainException($mensagem);
        }
        sort($limpos);

        return ['capacidade_estacao' => 'aguas_seca', 'meses_seca' => $limpos];
    }

    /** @return array<string, mixed> */
    private function validarDesmama(array $campos): array
    {
        $mensagem = 'Informe um valor maior que zero, com até duas casas, ou deixe vazio.';
        $novos = [];
        foreach (self::CAMPOS_DESMAMA as $campo) {
            if (! array_key_exists($campo, $campos)) {
                continue;
            }
            $valor = $campos[$campo];
            if ($valor === null || $valor === '') {
                $novos[$campo] = null;

                continue;
            }
            if (! is_numeric($valor) || is_bool($valor)) {
                throw new DomainException($mensagem);
            }
            $valor = (float) $valor;
            if ($valor <= 0 || $valor > 999999999999.99 || abs($valor * 100 - round($valor * 100)) > 1e-6) {
                throw new DomainException($mensagem);
            }
            $novos[$campo] = round($valor, 2);
        }

        return $novos;
    }

    /** @return array<string, mixed> */
    private function validarCategorias(array $campos): array
    {
        $novos = [];
        foreach (self::CAMPOS_CATEGORIAS as $campo) {
            if (! array_key_exists($campo, $campos)) {
                continue;
            }
            $valor = $campos[$campo];
            if (! is_numeric($valor) || is_bool($valor)) {
                throw new DomainException('Use um número de 0 a 1, como 0,5.');
            }
            $valor = (float) $valor;
            if ($valor < 0 || $valor > 1 || abs($valor * 100 - round($valor * 100)) > 1e-6) {
                throw new DomainException('Use um número de 0 a 1, como 0,5.');
            }
            $novos[$campo] = round($valor, 2);
        }

        return $novos;
    }

    /** @return array<string, mixed> */
    private function valores(?ConfiguracaoFazenda $linha): array
    {
        $numero = fn ($v) => $v === null ? null : (float) $v;

        return [
            'unidade_area' => $linha?->unidade_area,
            'unidade_area_nome' => $linha?->unidade_area_nome,
            'unidade_area_hectares' => $numero($linha?->unidade_area_hectares),
            'capacidade_estacao' => $linha?->capacidade_estacao,
            'meses_seca' => $linha?->meses_seca ?: null,
            'conta_bezerro' => $numero($linha?->conta_bezerro),
            'conta_jovem' => $numero($linha?->conta_jovem),
            'valor_desmama_macho' => $numero($linha?->valor_desmama_macho),
            'valor_desmama_femea' => $numero($linha?->valor_desmama_femea),
        ];
    }

    private function iguais(mixed $a, mixed $b): bool
    {
        if (is_float($a) || is_float($b)) {
            return $a !== null && $b !== null && abs((float) $a - (float) $b) < 1e-9;
        }

        return $a === $b;
    }

    /** @return array{pastagem: array<string, mixed>, faltam: array<int, string>} */
    private function estado(int $fazendaId, bool $comDesmama = true): array
    {
        $v = $this->valores(ConfiguracaoFazenda::where('fazenda_id', $fazendaId)->first());

        $faltam = [];
        if ($v['unidade_area'] === null) {
            $faltam[] = 'unidade_area';
        }
        if ($v['capacidade_estacao'] === null) {
            $faltam[] = 'capacidade';
        }
        if ($v['conta_bezerro'] === null || $v['conta_jovem'] === null) {
            $faltam[] = 'categorias';
        }

        $v['meses_seca'] = $v['meses_seca'] ?? [];
        $desmama = $comDesmama ? [
            'valor_macho' => $v['valor_desmama_macho'], 'valor_femea' => $v['valor_desmama_femea'],
        ] + $this->mediaDasVendas($fazendaId) : null;
        unset($v['valor_desmama_macho'], $v['valor_desmama_femea']);

        return ['pastagem' => $v, 'faltam' => $faltam] + ($desmama === null ? [] : ['desmama' => $desmama]);
    }

    /**
     * A média das vendas de garrotes e novilhas (LC2.11, INV-017), ao lado do valor de desmama: por sexo, a soma dos valores sobre a
     * soma das cabeças das vendas da fazenda cujos animais são todos `jovem` daquele sexo, nos últimos 12 meses até o hoje da
     * fazenda, na versão atual (fora a anulada e a desfeita). Arredondada ao centavo; nula sem venda.
     *
     * @return array{media_vendas_macho: ?float, media_vendas_femea: ?float}
     */
    private function mediaDasVendas(int $fazendaId): array
    {
        $hoje = HojeDaFazenda::de($fazendaId);
        $inicio = $hoje->dia()->subMonths(12)->format('Y-m-d').' 00:00:00';
        $fim = $hoje->dia()->addDay()->format('Y-m-d').' 00:00:00';

        $vendas = DB::table('vendas')->where('fazenda_id', $fazendaId)->where('anulacao', false)
            ->where('data_venda', '>=', $inicio)->where('data_venda', '<', $fim)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('vendas as c')->whereColumn('c.venda_original_id', 'vendas.id'))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', 'vendas.id')->where('desfazeres.tipo', 'venda'))
            ->get(['id', 'valor_bruto'])->keyBy('id');

        $soma = ['macho' => 0.0, 'femea' => 0.0];
        $cabecas = ['macho' => 0, 'femea' => 0];
        if ($vendas->isNotEmpty()) {
            $animais = DB::table('venda_animal')->join('animais', 'animais.id', '=', 'venda_animal.animal_id')
                ->whereIn('venda_animal.venda_id', $vendas->keys()->all())
                ->get(['venda_animal.venda_id as venda', 'animais.sexo', 'animais.categoria'])->groupBy('venda');
            foreach ($animais as $vendaId => $lista) {
                $sexos = $lista->map(fn ($a) => $a->categoria === 'jovem' ? $a->sexo : null)->unique()->values()->all();
                if (count($sexos) === 1 && in_array($sexos[0], ['macho', 'femea'], true)) {
                    $soma[$sexos[0]] += (float) $vendas[$vendaId]->valor_bruto;
                    $cabecas[$sexos[0]] += $lista->count();
                }
            }
        }
        $media = fn (string $sexo) => $cabecas[$sexo] > 0 ? round($soma[$sexo] / $cabecas[$sexo], 2) : null;

        return ['media_vendas_macho' => $media('macho'), 'media_vendas_femea' => $media('femea')];
    }

    /** @return array<string, mixed> */
    private function apresentarTipo(TipoPastagem $tipo): array
    {
        return [
            'id' => $tipo->id,
            'nome' => $tipo->nome,
            'arquivado' => $tipo->arquivado_em !== null,
            'piquetes' => Piquete::where('tipo_pastagem_id', $tipo->id)->whereNull('arquivado_em')->count(),
        ];
    }

    private function tipoDaFazenda(int $fazendaId, int $tipoId): TipoPastagem
    {
        $tipo = TipoPastagem::where('id', $tipoId)->where('fazenda_id', $fazendaId)->first();
        if (! $tipo) {
            throw new DomainException('Tipo de pastagem não encontrado.');
        }

        return $tipo;
    }

    private function normalizarNome(string $nome): string
    {
        $nome = trim($nome);
        if ($nome === '') {
            throw new DomainException('Informe o nome.');
        }
        if (mb_strlen($nome) > 60) {
            throw new DomainException('Use até 60 letras no nome.');
        }

        return $nome;
    }

    private function garantirNomeLivre(int $fazendaId, string $nome, ?int $ignorarId): void
    {
        $consulta = TipoPastagem::where('fazenda_id', $fazendaId)->where('nome', $nome);
        if ($ignorarId !== null) {
            $consulta->where('id', '!=', $ignorarId);
        }
        if ($consulta->exists()) {
            throw new DomainException('Já existe um tipo com este nome.');
        }
    }

    private function gravarHistoricoDoTipo(int $usuarioId, int $fazendaId, string $chave, array $alteracoes): void
    {
        ConfiguracaoFazendaHistorico::create([
            'fazenda_id' => $fazendaId, 'usuario_id' => $usuarioId, 'assunto' => 'tipo_pastagem',
            'alteracoes' => $alteracoes, 'chave_idempotencia' => $chave,
        ]);
    }

    private function historicoDaChave(int $fazendaId, string $chave): ?ConfiguracaoFazendaHistorico
    {
        return ConfiguracaoFazendaHistorico::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
    }

    private function iso(?Carbon $momento): ?string
    {
        return $momento?->copy()->utc()->format('Y-m-d\TH:i:s\Z');
    }

    private function garantirChave(string $chave): void
    {
        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
