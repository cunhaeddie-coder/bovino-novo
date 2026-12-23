<?php

namespace App\Services;

use App\Models\Animal;
use App\Models\Papel;
use App\Models\Troca;
use App\Services\Concerns\ConfereFornecedorDaGravacao;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\Rebanho\InformarIdadeService;
use App\Support\DivisaoIgual;
use App\Support\GruposDeAnimais;
use App\Support\HojeDaFazenda;
use App\Support\Rebanho\Identificacao;
use App\Support\Rebanho\PresencaNoRebanho;
use App\Support\Rebanho\ReservaDeVenda;
use App\Support\Rebanho\SaidaDoRebanho;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * "Trocar animais", sem dinheiro (E4-A2.09, RB7, DE5, DE7, desenho 10, LC2.31 a LC2.34): as duas pontas num registro só.
 *
 *  - Os que saem ficam `trocado` no dia da troca, com o valor combinado repartido igual por cabeça (os centavos que sobram vão no
 *    último, pela ordem de id); guardam o lote e o piquete (a troca não mexe neles, DE4) e o custo de antes não muda.
 *  - Os que entram nascem `ativo`, sem lote, com a `data_entrada` no dia da troca e o valor como custo (QR2, A): com um grupo só,
 *    igual por cabeça (centavos no último); com mais de um, cada grupo traz `valor` por cabeça e a soma de valor x quantidade tem de
 *    dar o combinado.
 *  - Nenhuma conta muda. A saída confere o dia (INV-072, `PresencaNoRebanho::conferirSaida`) e fecha o protocolo (`saida_tipo` `troca`).
 *  - O dia não passa do hoje da fazenda (DAr13, lido antes da transação). A identificação dos que entram não pode ser de outro ativo.
 * O desfazer mora em `Desfazer\DesfazerTrocaService`.
 *
 * Ordem das travas: o fornecedor (compartilhada), os animais que saem em ordem de id; a fazenda por último, no evento.
 */
class TrocaAnimaisService
{
    use ConfereFornecedorDaGravacao;
    use RegistraEventoDominio;

    public const CONTRAPARTE_MAXIMO = 120;

    public function buscar(int $usuarioId, int $trocaId): ?Troca
    {
        $troca = Troca::find($trocaId);
        if (! $troca) {
            return null;
        }

        return app(Acesso::class)->temPapel($usuarioId, $troca->fazenda_id, Papel::QUEM_OPERA) ? $troca : null;
    }

    /**
     * @param  list<int>  $animalIds  os que saem
     * @param  list<array<string, mixed>>  $grupos  os que entram: `quantidade`, `sexo`, `categoria`, `raca`, `identificacao`, `valor`
     * @return array{reenvio_detectado: bool, troca: Troca}
     */
    public function trocar(int $usuarioId, int $fazendaId, string $contraparte, ?int $fornecedorId, array $animalIds, array $grupos, mixed $valorCombinado, string $dia, string $chaveIdempotencia): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = Troca::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
            return ['reenvio_detectado' => true, 'troca' => $existente];
        }

        $contraparte = trim($contraparte);
        if ($contraparte === '') {
            throw new DomainException('Informe com quem foi a troca.');
        }
        if (mb_strlen($contraparte) > self::CONTRAPARTE_MAXIMO) {
            throw new DomainException("O campo 'Com quem' tem no máximo ".self::CONTRAPARTE_MAXIMO.' letras e números.');
        }
        $total = $this->centavos($valorCombinado);
        if ($total === null || $total <= 0) {
            throw new DomainException('Informe o valor combinado.');
        }

        $saem = array_values(array_map('intval', $animalIds));
        if ($saem === []) {
            throw new DomainException('Escolha os animais que saem.');
        }
        if (count(array_unique($saem)) !== count($saem)) {
            throw new DomainException('A troca não aceita o mesmo animal duas vezes.');
        }
        sort($saem);
        $entram = $this->entram($grupos, $total);

        $hoje = HojeDaFazenda::de($fazendaId);
        $dia = PresencaNoRebanho::diaDoFato($dia);
        if ($dia > $hoje->data()) {
            throw new DomainException('A data não pode ser depois de hoje.');
        }

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $contraparte, $fornecedorId, $saem, $entram, $total, $dia, $chaveIdempotencia) {
                if ($fornecedorId !== null) {
                    $this->fornecedorDaGravacao($fornecedorId, $fazendaId, true);
                }

                // Os animais que saem, travados só pela chave e conferidos em PHP (fazenda e status), tudo ou nada.
                $linhas = app(Travas::class)->animais($saem);
                $animais = Animal::hydrate(
                    $linhas->filter(fn ($a) => (int) $a->fazenda_id === $fazendaId && $a->status === 'ativo')->map(fn ($a) => (array) $a)->values()->all()
                );
                if ($animais->count() !== count($saem)) {
                    // Reenvio que perdeu a corrida pela trava: reconhece, não recusa.
                    if ($concorrente = Troca::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->lockForUpdate()->first()) {
                        return ['reenvio_detectado' => true, 'troca' => $concorrente];
                    }

                    throw new DomainException('Um ou mais animais pedidos não pertencem a esta Fazenda ou já não estão ativos — nenhum efeito parcial aplicado.');
                }

                // DE18 (SV2 = A): o animal separado para venda ou na GTA emitida não sai pela troca.
                ReservaDeVenda::conferir($animais->map(fn (Animal $a) => (object) $a->getAttributes()));

                // INV-072, do lado da saída: o dia antes da chegada ou antes de um fato já lançado é recusado, sem efeito.
                PresencaNoRebanho::conferirSaida($animais->map(fn (Animal $a) => (object) $a->getAttributes()), $dia);

                // A identificação de quem entra: livre entre os ativos (os que saem agora não contam).
                foreach ($entram as $item) {
                    if ($item['identificacao'] !== null) {
                        Identificacao::conferirLivre($fazendaId, $item['identificacao'], $saem);
                    }
                }

                $partes = DivisaoIgual::dividirCentavos($total, count($saem));
                $saemGravado = [];
                foreach ($animais->sortBy('id')->values() as $i => $animal) {
                    $saemGravado[] = ['animal_id' => (int) $animal->id, 'valor' => $this->reais($partes[$i]), 'custo_antes' => $this->reais((int) round(((float) $animal->custo_aquisicao) * 100))];
                    $animal->update(['status' => 'trocado', 'data_saida' => $dia]);
                }

                $entramGravado = [];
                $idades = [];
                foreach ($entram as $item) {
                    $novo = Animal::create([
                        'fazenda_id' => $fazendaId, 'lote_id' => null, 'custo_aquisicao' => $this->reais($item['custo']), 'status' => 'ativo',
                        'tipo_origem' => 'troca', 'sexo' => $item['sexo'], 'categoria' => $item['categoria'], 'raca' => $item['raca'],
                        'identificacao' => $item['identificacao'], 'data_entrada' => $dia,
                    ]);
                    $entramGravado[] = ['animal_id' => (int) $novo->id, 'custo' => $this->reais($item['custo'])];
                    if ($item['idade_meses'] !== null) {
                        $idades[(int) $novo->id] = $item['idade_meses'];
                    }
                }

                $troca = Troca::create([
                    'fazenda_id' => $fazendaId, 'contraparte' => $contraparte, 'fornecedor_id' => $fornecedorId, 'dia' => $dia,
                    'valor_combinado' => $this->reais($total), 'saem' => $saemGravado, 'entram' => $entramGravado,
                    'usuario_id' => $usuarioId, 'chave_idempotencia' => $chaveIdempotencia,
                ]);

                // DN1: a idade informada na chegada, na mesma transação.
                app(InformarIdadeService::class)->registrarNaChegada($usuarioId, $fazendaId, 'troca', $dia, $chaveIdempotencia, $idades);

                // FD1 (DE7): as etapas abertas dos protocolos dos animais que saíram ficam "não feitas", pela troca.
                SaidaDoRebanho::fecharProtocolos($saem, $dia, 'troca', $troca->id);

                $this->registrarEvento('troca_registrada', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'troca_registrada', 'troca_id' => $troca->id, 'fazenda_id' => $fazendaId, 'dia' => $dia,
                    'valor_combinado' => $this->reais($total), 'saem' => $saem, 'entram' => array_column($entramGravado, 'animal_id'),
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'troca' => $troca];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000') {
                if ($existente = Troca::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
                    return ['reenvio_detectado' => true, 'troca' => $existente];
                }
                // O UNIQUE do brinco pegou o que a conferência não viu: a mesma frase.
                foreach ($entram as $item) {
                    if ($item['identificacao'] !== null) {
                        Identificacao::conferirLivre($fazendaId, $item['identificacao'], $saem);
                    }
                }
            }
            throw $e;
        }
    }

    /**
     * Os que entram, um item por animal, na ordem dos grupos (LC2.31, LC2.32). Só lê o pedido.
     *
     * @param  list<array<string, mixed>>  $grupos
     * @return list<array{sexo: string, categoria: string, raca: ?string, identificacao: ?string, custo: int}>
     */
    private function entram(array $grupos, int $total): array
    {
        if ($grupos === []) {
            throw new DomainException('Informe os animais que entram.');
        }

        $itens = [];
        $somaDosGrupos = 0;
        $comValor = 0;
        foreach (array_values($grupos) as $i => $grupo) {
            $n = $i + 1;
            if (! is_array($grupo)) {
                throw new DomainException("Grupo {$n}: inválido.");
            }
            $quantidade = $grupo['quantidade'] ?? null;
            if (is_string($quantidade) && preg_match('/^[0-9]+$/', $quantidade)) {
                $quantidade = (int) $quantidade;
            }
            if (! is_int($quantidade) || $quantidade < 1) {
                throw new DomainException('Informe quantos animais entram neste grupo.');
            }
            $sexo = $grupo['sexo'] ?? null;
            if (! in_array($sexo, [Animal::SEXO_MACHO, Animal::SEXO_FEMEA], true)) {
                throw new DomainException("Grupo {$n}: sexo deve ser macho ou femea.");
            }
            $categoria = $grupo['categoria'] ?? null;
            if (! is_string($categoria) || ! in_array($categoria, GruposDeAnimais::CATEGORIAS, true)) {
                throw new DomainException("Grupo {$n}: categoria é obrigatória (bezerro, jovem, adulto ou reprodutor).");
            }
            if ($categoria === 'reprodutor' && $sexo !== Animal::SEXO_MACHO) {
                throw new DomainException("Grupo {$n}: reprodutor é só macho.");
            }
            $raca = GruposDeAnimais::raca($grupo['raca'] ?? null, "Grupo {$n}: raça");
            $idade = GruposDeAnimais::idade($grupo['idade_na_chegada_meses'] ?? null, $n);
            $identificacao = Identificacao::normalizar($grupo['identificacao'] ?? null);
            if ($identificacao !== null && $quantidade > 1) {
                throw new DomainException('A identificação vai só no grupo de um animal.');
            }
            $valor = null;
            if (($grupo['valor'] ?? null) !== null) {
                $valor = $this->centavos($grupo['valor']);
                if ($valor === null || $valor <= 0) {
                    throw new DomainException("Grupo {$n}: o valor de cada um tem de ser maior que zero, com até duas casas.");
                }
                $comValor++;
                $somaDosGrupos += $valor * $quantidade;
            }
            if (count($itens) + $quantidade > GruposDeAnimais::LIMITE_ANIMAIS) {
                throw new DomainException('Limite de 1.000 animais por registro; registre o resto separado.');
            }
            for ($k = 0; $k < $quantidade; $k++) {
                $itens[] = ['sexo' => $sexo, 'categoria' => $categoria, 'raca' => $raca, 'identificacao' => $identificacao, 'idade_meses' => $idade, 'custo' => $valor ?? 0, 'grupo' => $i, 'com_valor' => $valor !== null];
            }
        }

        $identificacoes = array_filter(array_map(fn ($i) => $i['identificacao'] === null ? null : mb_strtolower($i['identificacao']), $itens));
        if (count($identificacoes) !== count(array_unique($identificacoes))) {
            throw new DomainException('A mesma identificação aparece em mais de um animal que entra.');
        }

        if (count($grupos) > 1 || $comValor > 0) {
            // QR2, A: cada grupo diz o valor por cabeça, e a soma tem de dar o combinado.
            if ($comValor !== count($grupos) && count($grupos) > 1) {
                throw new DomainException('Informe o valor de cada um em todos os grupos que entram.');
            }
            if ($comValor === count($grupos) && $somaDosGrupos !== $total) {
                throw new DomainException('A soma dos valores dos que entram, '.$this->moeda($somaDosGrupos).', não dá o valor combinado, '.$this->moeda($total).'.');
            }
        }
        if ($comValor === 0) {
            $partes = DivisaoIgual::dividirCentavos($total, count($itens));
            foreach ($itens as $i => &$item) {
                $item['custo'] = $partes[$i];
            }
            unset($item);
        }

        return array_map(fn ($i) => array_diff_key($i, ['grupo' => 0, 'com_valor' => 0]), $itens);
    }

    /** "7200.00", "7200", 7200.5 em centavos; nulo se não é dinheiro com até 2 casas. */
    private function centavos(mixed $v): ?int
    {
        $texto = match (true) {
            is_int($v) => (string) $v,
            is_float($v) => abs($v * 100 - round($v * 100)) <= 1e-6 ? number_format($v, 2, '.', '') : 'x',
            is_string($v) => trim($v),
            default => 'x',
        };
        if (! preg_match('/^(-?)([0-9]+)(?:\.([0-9]{1,2}))?$/', $texto, $m)) {
            return null;
        }
        $centavos = (int) $m[2] * 100 + (int) str_pad($m[3] ?? '0', 2, '0');

        return $m[1] === '-' ? -$centavos : $centavos;
    }

    private function reais(int $centavos): string
    {
        return intdiv($centavos, 100).'.'.str_pad((string) ($centavos % 100), 2, '0', STR_PAD_LEFT);
    }

    private function moeda(int $centavos): string
    {
        return 'R$ '.number_format($centavos / 100, 2, ',', '.');
    }
}
