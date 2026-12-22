<?php

namespace App\Services\Campo;

use App\Exceptions\FazendaNaoEncontrada;
use App\Models\Animal;
use App\Models\EnvioCampo;
use App\Models\EnvioFoto;
use App\Models\Lote;
use App\Models\Papel;
use App\Models\Piquete;
use App\Services\Acesso;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\PesagemService;
use App\Services\Travas;
use App\Support\HojeDaFazenda;
use App\Support\Rebanho\PresencaNoRebanho;
use App\Support\RotuloDoAnimal;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * O envio da tela de campo (DE16, LVQ4 a LVQ6): uma pesagem ou uma ocorrência, mandada pelo vaqueiro, pelo gerente ou pelo dono, com a
 * chave que o aparelho criou. Nasce `a_validar` e passa pela validação (`ValidacaoService`).
 *
 * Travas (nesta ordem): a fazenda, compartilhada; o papel de quem envia, compartilhado (o `tirar` e o `sair` gravam a mesma linha, V4);
 * só então a releitura da chave e as leituras comuns. O "hoje" da fazenda nasce antes da transação (DAr13). As fotos vão para o disco
 * `campo` DEPOIS do commit, e o reenvio da mesma chave grava as que faltam. O reenvio com a mesma chave e outro conteúdo recusa.
 *
 * Esta classe guarda também o que o "Lançar como…" usa dentro da transação do fato (`travarParaLancar`, `marcarLancado`).
 */
class EnvioDoCampoService
{
    use RegistraEventoDominio;

    public const MAXIMO_DE_FOTOS = 3;

    public const MAXIMO_DE_BYTES = 2 * 1024 * 1024;

    public const MAXIMO_DO_TEXTO = 500;

    /** O relógio do aparelho adiantado até isto não recusa: vale o agora da fazenda (LVQ7, produtor, 22/12/2026). */
    public const FOLGA_DO_RELOGIO_EM_MINUTOS = 5;

    public const FRASE_DO_ALVO = 'Escolha sobre o quê: um animal, um lote, um piquete ou outra coisa.';

    public const FRASE_DA_CHAVE = 'A chave de reenvio já pertence a outro envio: nenhum efeito aplicado.';

    private const TIPOS_DE_FOTO = ['image/jpeg' => ['jpeg', 'jpg'], 'image/png' => ['png', 'png'], 'image/webp' => ['webp', 'webp']];

    /**
     * @param  array<string, mixed>  $dados  `tipo`, `chave_idempotencia`, `dia`, `terminado_em`, e a pesagem (`pesagens`, `lote_id`) ou a ocorrência (`alvo_tipo`, `alvo_id`, `texto`)
     * @param  list<UploadedFile>  $fotos
     * @return array{reenvio_detectado: bool, envio: EnvioCampo}
     */
    public function receber(int $usuarioId, int $fazendaId, array $dados, array $fotos = []): array
    {
        app(Acesso::class)->garantirCampo($usuarioId, $fazendaId);

        $chave = trim((string) ($dados['chave_idempotencia'] ?? ''));
        if ($chave === '' || mb_strlen($chave) > 80 || str_contains($chave, ':')) {
            throw new DomainException('chave_idempotencia inválida: use até 80 caracteres, sem ":".');
        }

        $hoje = HojeDaFazenda::de($fazendaId);
        $f = $this->forma($dados, $fotos, $hoje);

        if ($existente = $this->pelaChave($fazendaId, $chave)) {
            return $this->reenvio($usuarioId, $existente, $f, $fotos);
        }

        try {
            $resultado = DB::transaction(function () use ($usuarioId, $fazendaId, $chave, $f) {
                $travas = app(Travas::class);
                $fazenda = $travas->fazendaCompartilhada($fazendaId);
                if ($fazenda === null || $fazenda->apagada_em !== null || ! $travas->papelAtivoCompartilhado($usuarioId, $fazendaId, Papel::NO_CAMPO)) {
                    throw new FazendaNaoEncontrada;
                }

                if ($existente = $this->pelaChave($fazendaId, $chave)) {
                    return ['existente' => $existente];
                }

                $this->conferirOAlvo($fazendaId, $f);

                $envio = EnvioCampo::create([
                    'fazenda_id' => $fazendaId, 'usuario_id' => $usuarioId, 'tipo' => $f['tipo'], 'chave_idempotencia' => $chave,
                    'dia' => $f['dia'], 'conteudo' => $f['conteudo'], 'alvo_tipo' => $f['alvo_tipo'], 'alvo_id' => $f['alvo_id'],
                    'terminado_em' => $f['terminado_em'], 'situacao' => 'a_validar', 'rodada' => 1, 'texto' => $f['texto'],
                ]);

                $this->registrarEvento('envio_recebido', $fazendaId, $chave, [
                    'tipo' => 'envio_recebido', 'envio_id' => $envio->id, 'envio_tipo' => $f['tipo'], 'dia' => $f['dia'],
                    'alvo_tipo' => $f['alvo_tipo'], 'alvo_id' => $f['alvo_id'], 'fotos' => count($f['fotos']),
                ], $usuarioId);

                return ['envio' => $envio];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->pelaChave($fazendaId, $chave))) {
                return $this->reenvio($usuarioId, $existente, $f, $fotos);
            }
            throw $e;
        }

        if (isset($resultado['existente'])) {
            return $this->reenvio($usuarioId, $resultado['existente'], $f, $fotos);
        }

        $this->gravarAsFotos($resultado['envio'], $f['fotos']);

        return ['reenvio_detectado' => false, 'envio' => $resultado['envio']->fresh(['fotos'])];
    }

    /**
     * Dentro da transação do fato ("Lançar como…"), a PRIMEIRA trava: o envio, que se trava antes dos animais (LVQ12). Tem de ser da
     * fazenda, uma ocorrência e estar `a_validar`; o que outra pessoa resolveu antes recusa o fato inteiro, nunca nasce fato sem a ligação.
     * Com a pessoa e o tipo do fato, o mesmo pedido que perdeu a corrida lança `EnvioJaLancadoPeloMesmoPedido` (LA1).
     */
    public function travarParaLancar(int $fazendaId, int $envioId, HojeDaFazenda $hoje, ?int $usuarioId = null, ?string $fatoTipo = null): EnvioCampo
    {
        $envio = app(Travas::class)->envio($envioId);
        if ($envio === null || (int) $envio->fazenda_id !== $fazendaId || $envio->tipo !== 'ocorrencia') {
            throw new DomainException('Envio não encontrado.');
        }
        try {
            ValidacaoService::conferirAValidar($envio, $hoje);
        } catch (DomainException $e) {
            // LA1: o mesmo pedido que perdeu a corrida (a mesma pessoa, o mesmo tipo de fato) é reconhecido pela chave, por quem chama.
            if ($usuarioId !== null && $envio->situacao === 'lancado' && (int) $envio->resolvido_por === $usuarioId && $envio->fato_tipo === $fatoTipo && $envio->fato_id !== null) {
                throw new EnvioJaLancadoPeloMesmoPedido($e->getMessage(), (int) $envio->fato_id);
            }
            throw $e;
        }

        return $envio;
    }

    /**
     * O envio que deu origem a um fato (`sessao_pesagem`, `evento_saude`, `nascimento`, `morte`), lido FORA da transação do desfazer, para
     * travá-lo antes dos animais (LVQ12). Nulo se o fato não veio de um envio.
     */
    public static function envioDoFato(int $fazendaId, string $fatoTipo, int $fatoId): ?int
    {
        $id = DB::table('envios_campo')->where('fazenda_id', $fazendaId)->where('fato_tipo', $fatoTipo)->where('fato_id', $fatoId)->value('id');

        return $id === null ? null : (int) $id;
    }

    /** Dentro da transação do desfazer, a primeira trava: o envio do fato, conferido na linha travada (a ligação ainda é com este fato). */
    public function travarDoFato(?int $envioId, string $fatoTipo, int $fatoId): ?EnvioCampo
    {
        if ($envioId === null) {
            return null;
        }
        $envio = app(Travas::class)->envio($envioId);

        return $envio !== null && $envio->fato_tipo === $fatoTipo && (int) $envio->fato_id === $fatoId ? $envio : null;
    }

    /** O envio passa a `lancado`, com o fato, na mesma transação do fato; o evento leva a rodada na chave. */
    public function marcarLancado(EnvioCampo $envio, string $fatoTipo, int $fatoId, int $usuarioId): void
    {
        $envio->update(['situacao' => 'lancado', 'fato_tipo' => $fatoTipo, 'fato_id' => $fatoId, 'resolvido_por' => $usuarioId, 'resolvido_em' => now()]);

        $this->registrarEvento('envio_lancado', (int) $envio->fazenda_id, "envio-{$envio->id}:lancado-{$envio->rodada}", [
            'tipo' => 'envio_lancado', 'envio_id' => $envio->id, 'fato_tipo' => $fatoTipo, 'fato_id' => $fatoId, 'rodada' => $envio->rodada,
        ], $usuarioId);
    }

    /**
     * A leitura da foto (LVQ5): quem opera lê toda foto da fazenda; o vaqueiro, só as do envio dele. A que não existe, a de outro e a de
     * outra fazenda têm a mesma frase.
     */
    public function foto(int $usuarioId, int $fazendaId, int $envioId, int $ordem): array
    {
        app(Acesso::class)->garantirCampo($usuarioId, $fazendaId);

        $envio = EnvioCampo::where('fazenda_id', $fazendaId)->where('id', $envioId)->first();
        $opera = app(Acesso::class)->temPapel($usuarioId, $fazendaId, Papel::QUEM_OPERA);
        $foto = $envio === null || (! $opera && (int) $envio->usuario_id !== $usuarioId) ? null : EnvioFoto::where('envio_id', $envio->id)->where('ordem', $ordem)->first();
        if ($foto === null || ! Storage::disk('campo')->exists($foto->caminho)) {
            throw new DomainException('Foto não encontrada.');
        }

        return ['caminho' => $foto->caminho, 'tipo' => $foto->tipo];
    }

    // ---- a forma do pedido ----------------------------------------------------------------------

    /**
     * @param  list<UploadedFile>  $fotos
     * @return array<string, mixed> o pedido já conferido na forma
     */
    private function forma(array $dados, array $fotos, HojeDaFazenda $hoje): array
    {
        $tipo = $dados['tipo'] ?? null;
        if (! in_array($tipo, EnvioCampo::TIPOS, true)) {
            throw new DomainException('Escolha o que enviar: uma pesagem ou uma ocorrência.');
        }

        $dia = $dados['dia'] ?? null;
        if (! is_string($dia) || trim($dia) === '') {
            throw new DomainException('Informe a data.');
        }
        $dia = PresencaNoRebanho::diaDoFato($dia);
        if ($dia > $hoje->data()) {
            throw new DomainException('A data não pode ser depois de hoje.');
        }

        $f = [
            'tipo' => $tipo, 'dia' => $dia, 'terminado_em' => self::instanteDoAparelho($dados['terminado_em'] ?? null, $dia, $hoje),
            'alvo_tipo' => null, 'alvo_id' => null, 'texto' => null, 'fotos' => [], 'conteudo' => [], 'animais' => [],
        ];

        if ($tipo === 'pesagem') {
            return $this->formaDaPesagem($f, $dados, $fotos);
        }

        $alvo = $dados['alvo_tipo'] ?? null;
        $alvoId = $dados['alvo_id'] ?? null;
        if (! in_array($alvo, EnvioCampo::ALVOS, true) || ($alvo !== 'outro' && (! is_numeric($alvoId) || (int) $alvoId <= 0))) {
            throw new DomainException(self::FRASE_DO_ALVO);
        }
        $texto = trim((string) ($dados['texto'] ?? ''));
        if ($texto === '') {
            throw new DomainException('Escreva o que você viu.');
        }
        if (mb_strlen($texto) > self::MAXIMO_DO_TEXTO) {
            throw new DomainException('O texto tem até 500 letras.');
        }

        return [...$f, 'alvo_tipo' => $alvo, 'alvo_id' => $alvo === 'outro' ? null : (int) $alvoId, 'texto' => $texto, 'conteudo' => ['texto' => $texto], 'fotos' => $this->fotosConferidas($fotos)];
    }

    /** @return array<string, mixed> */
    private function formaDaPesagem(array $f, array $dados, array $fotos): array
    {
        if ($fotos !== []) {
            throw new DomainException('A pesagem não leva foto.');
        }
        $linhas = (array) ($dados['pesagens'] ?? []);
        if ($linhas === []) {
            throw new DomainException('Pese ao menos um animal antes de terminar.');
        }
        if (count($linhas) > PesagemService::LIMITE_ANIMAIS) {
            throw new DomainException('Uma pesagem tem no máximo 2.000 animais.');
        }
        $pesagens = [];
        foreach (array_values($linhas) as $linha) {
            $pesagens[] = ['animal_id' => (int) ($linha['animal_id'] ?? 0), 'peso' => app(PesagemService::class)->pesoConferido($linha['peso'] ?? null)];
        }
        $loteId = isset($dados['lote_id']) && $dados['lote_id'] !== '' ? (int) $dados['lote_id'] : null;

        return [...$f, 'animais' => array_column($pesagens, 'animal_id'), 'conteudo' => ['pesagens' => $pesagens, 'lote_id' => $loteId]];
    }

    /**
     * O instante do aparelho, do mesmo dia do fato (LVQ7). Sem ele, nulo. O relógio do celular anda alguns segundos na frente do servidor, e
     * o envio com sinal chega na hora: adiantado até a folga, grava o agora da fazenda (nunca uma hora futura); acima dela, recusa.
     */
    public static function instanteDoAparelho(mixed $instante, string $dia, HojeDaFazenda $hoje): ?string
    {
        if ($instante === null || $instante === '') {
            return null;
        }
        try {
            $texto = Carbon::parse((string) $instante)->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            throw new DomainException('A hora do aparelho não confere com o dia do envio.');
        }
        $agora = $hoje->agora();
        $limite = Carbon::parse($agora)->addMinutes(self::FOLGA_DO_RELOGIO_EM_MINUTOS)->format('Y-m-d H:i:s');
        if (substr($texto, 0, 10) !== $dia || $texto > $limite) {
            throw new DomainException('A hora do aparelho não confere com o dia do envio.');
        }

        return min($texto, $agora);
    }

    /**
     * As fotos conferidas: até 3, até 2 MB, o tipo pelo conteúdo (LVQ5).
     *
     * @param  list<UploadedFile>  $fotos
     * @return list<array{arquivo: UploadedFile, ordem: int, tipo: string, extensao: string}>
     */
    private function fotosConferidas(array $fotos): array
    {
        if (count($fotos) > self::MAXIMO_DE_FOTOS) {
            throw new DomainException('São no máximo 3 fotos.');
        }
        $conferidas = [];
        foreach (array_values($fotos) as $i => $foto) {
            if (! $foto->isValid() || ($foto->getSize() ?: 0) > self::MAXIMO_DE_BYTES) {
                throw new DomainException('Cada foto tem até 2 MB.');
            }
            $mime = (string) (finfo_file(finfo_open(FILEINFO_MIME_TYPE), $foto->getRealPath()) ?: '');
            if (! isset(self::TIPOS_DE_FOTO[$mime])) {
                throw new DomainException('A foto tem de ser uma imagem (JPEG, PNG ou WebP).');
            }
            $conferidas[] = ['arquivo' => $foto, 'ordem' => $i + 1, 'tipo' => self::TIPOS_DE_FOTO[$mime][0], 'extensao' => self::TIPOS_DE_FOTO[$mime][1]];
        }

        return $conferidas;
    }

    /** Dentro da transação, depois das travas: o alvo é da fazenda (em qualquer situação) e os animais da pesagem também. */
    private function conferirOAlvo(int $fazendaId, array $f): void
    {
        if ($f['tipo'] === 'ocorrencia') {
            $existe = match ($f['alvo_tipo']) {
                'animal' => Animal::where('fazenda_id', $fazendaId)->where('id', $f['alvo_id'])->exists(),
                'lote' => Lote::where('fazenda_id', $fazendaId)->where('id', $f['alvo_id'])->exists(),
                'piquete' => Piquete::where('fazenda_id', $fazendaId)->where('id', $f['alvo_id'])->exists(),
                default => true,
            };
            if (! $existe) {
                throw new DomainException(match ($f['alvo_tipo']) {
                    'animal' => 'Animal não encontrado nesta fazenda.',
                    'lote' => 'Lote não encontrado nesta fazenda.',
                    default => 'Piquete não encontrado nesta fazenda.',
                });
            }

            return;
        }

        $ids = $f['animais'];
        $unicos = array_values(array_unique($ids));
        $animais = Animal::where('fazenda_id', $fazendaId)->whereIn('id', $unicos)->get(['id', 'sexo', 'categoria'])->keyBy('id');
        if ($animais->count() !== count($unicos)) {
            throw new DomainException('Um ou mais animais pedidos não pertencem a esta Fazenda.');
        }
        if (count($unicos) !== count($ids)) {
            $repetido = collect($ids)->countBy()->filter(fn ($n) => $n > 1)->keys()->sort()->first();
            $animal = $animais->get($repetido);
            throw new DomainException(RotuloDoAnimal::de($animal->sexo ?? null, $animal->categoria ?? null, (int) $repetido, true).' aparece duas vezes nesta pesagem.');
        }
        $loteId = $f['conteudo']['lote_id'] ?? null;
        if ($loteId !== null && ! Lote::where('fazenda_id', $fazendaId)->where('id', $loteId)->exists()) {
            throw new DomainException('Lote não encontrado nesta fazenda.');
        }
    }

    // ---- o reenvio e as fotos -------------------------------------------------------------------

    private function pelaChave(int $fazendaId, string $chave): ?EnvioCampo
    {
        return EnvioCampo::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
    }

    /**
     * A mesma chave: o mesmo conteúdo, da mesma pessoa, vale uma só vez (e grava as fotos que faltarem); outro conteúdo, ou a chave de
     * um envio de outra pessoa da fazenda, recusa sem efeito. Sem a conferência da pessoa, quem soubesse a chave de outro receberia o
     * envio dele de volta e poderia pôr fotos nele (LVQ5: cada um só vê o seu; revisão do PR #140).
     *
     * @param  list<UploadedFile>  $fotos
     * @return array{reenvio_detectado: true, envio: EnvioCampo}
     */
    private function reenvio(int $usuarioId, EnvioCampo $existente, array $f, array $fotos): array
    {
        if ((int) $existente->usuario_id !== $usuarioId) {
            throw new DomainException(self::FRASE_DA_CHAVE);
        }

        $mesmo = $existente->tipo === $f['tipo'] && $existente->dia->format('Y-m-d') === $f['dia']
            && $existente->alvo_tipo === $f['alvo_tipo'] && ($existente->alvo_id === null ? null : (int) $existente->alvo_id) === $f['alvo_id']
            && $existente->conteudo == $f['conteudo'];
        if (! $mesmo) {
            throw new DomainException(self::FRASE_DA_CHAVE);
        }

        $this->gravarAsFotos($existente, $f['fotos']);

        return ['reenvio_detectado' => true, 'envio' => $existente->fresh(['fotos'])];
    }

    /**
     * Grava no disco `campo` (privado) a foto que ainda não está lá e a linha dela; a que já está não se grava de novo.
     *
     * @param  list<array{arquivo: UploadedFile, ordem: int, tipo: string, extensao: string}>  $fotos
     */
    private function gravarAsFotos(EnvioCampo $envio, array $fotos): void
    {
        foreach ($fotos as $foto) {
            if (EnvioFoto::where('envio_id', $envio->id)->where('ordem', $foto['ordem'])->exists()) {
                continue;
            }
            $caminho = "{$envio->fazenda_id}/{$envio->id}/{$foto['ordem']}.{$foto['extensao']}";
            $conteudo = (string) file_get_contents($foto['arquivo']->getRealPath());
            Storage::disk('campo')->put($caminho, $conteudo);
            EnvioFoto::create(['envio_id' => $envio->id, 'ordem' => $foto['ordem'], 'caminho' => $caminho, 'bytes' => strlen($conteudo), 'tipo' => $foto['tipo']]);
        }
    }
}
