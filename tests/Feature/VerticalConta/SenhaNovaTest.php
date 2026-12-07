<?php

namespace Tests\Feature\VerticalConta;

use App\Rules\SenhaNova;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * Regra SenhaNova (DA5 do PLAN.md da etapa 3): mínimo de 8 caracteres e
 * conferência de senha vazada pela faixa de 5 letras do hash, ligada por
 * config('bovino.senha.conferir_vazamento') (desligada no phpunit.xml).
 */
class SenhaNovaTest extends TestCase
{
    private function passa(string $senha): bool
    {
        return Validator::make(['senha' => $senha], ['senha' => [new SenhaNova]])->passes();
    }

    private function ligarConferencia(): void
    {
        config(['bovino.senha.conferir_vazamento' => true]);
    }

    private function faixaDe(string $senha, int $vezes): array
    {
        $hash = strtoupper(sha1($senha));

        return [substr($hash, 0, 5), substr($hash, 5).':'.$vezes."\r\nAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA:2"];
    }

    public function test_menos_de_oito_caracteres_recusa(): void
    {
        $this->assertFalse($this->passa('curta7!'));
        $this->assertTrue($this->passa('oito-ok!'));
    }

    public function test_senha_vazada_recusa_consultando_so_a_faixa_do_hash(): void
    {
        $this->ligarConferencia();
        [$faixa, $corpo] = $this->faixaDe('Cavalo-Azul-77', 4321);
        Http::fake(['api.pwnedpasswords.com/range/*' => Http::response($corpo, 200)]);

        $this->assertFalse($this->passa('Cavalo-Azul-77'));

        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/range/'.$faixa)
            && ! str_contains($req->url(), 'Cavalo'));
    }

    public function test_senha_fora_da_lista_de_vazadas_passa(): void
    {
        $this->ligarConferencia();
        [$faixa] = $this->faixaDe('Girassol-Raro-93', 1);
        Http::fake(['api.pwnedpasswords.com/range/*' => Http::response("BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB:9\r\nCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCC:3", 200)]);

        $this->assertTrue($this->passa('Girassol-Raro-93'));
        Http::assertSentCount(1);
        $this->assertNotEmpty($faixa);
    }

    public function test_servico_fora_do_ar_deixa_passar(): void
    {
        $this->ligarConferencia();
        Http::fake(['api.pwnedpasswords.com/range/*' => Http::response('erro', 503)]);
        $this->assertTrue($this->passa('Tucano-Verde-58'));

        Http::fake(['api.pwnedpasswords.com/range/*' => fn () => throw new ConnectionException('sem rede')]);
        $this->assertTrue($this->passa('Tucano-Verde-58'));
    }

    public function test_desligada_pela_configuracao_nao_consulta(): void
    {
        config(['bovino.senha.conferir_vazamento' => false]);
        [, $corpo] = $this->faixaDe('Lobo-Guara-2024', 999);
        Http::fake(['*' => Http::response($corpo, 200)]);

        $this->assertTrue($this->passa('Lobo-Guara-2024'));
        Http::assertNothingSent();
    }

    public function test_o_phpunit_xml_deixa_a_conferencia_desligada(): void
    {
        $this->assertFalse((bool) config('bovino.senha.conferir_vazamento'));
    }
}
