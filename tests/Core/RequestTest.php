<?php
declare(strict_types=1);

use App\Core\HttpError;
use App\Core\Request;

enum Niveau: string { case Bas = 'bas'; case Haut = 'haut'; }

final class RequestTest extends TestCase
{
    private function with(array $get = [], array $post = [], array $server = []): void
    {
        $_GET = $get;
        $_POST = $post;
        $_SERVER = ['REQUEST_METHOD' => $post ? 'POST' : 'GET'] + $server;
        Request::reset();
    }

    public function testRequestIdUuidV4StableParRequete(): void
    {
        $this->with();
        $id = Request::requestId();
        $this->assertTrue(preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id) === 1);
        $this->assertSame($id, Request::requestId());
        Request::reset();
        $this->assertTrue($id !== Request::requestId());
    }

    public function testBoolValeursAcceptees(): void
    {
        foreach (['1', 'true', 'ON', 'Oui', 'yes'] as $v) {
            $this->with(['f' => $v]);
            $this->assertSame(true, Request::bool('f'), $v);
        }
        foreach (['0', 'false', 'off', 'NON', 'no'] as $v) {
            $this->with(['f' => $v]);
            $this->assertSame(false, Request::bool('f', true), $v);
        }
    }

    public function testBoolDefautEtRejet(): void
    {
        $this->with();
        $this->assertSame(true, Request::bool('f', true));
        $this->with(['f' => 'peut-etre']);
        $this->assertThrows(HttpError::class, fn() => Request::bool('f'), 422);
    }

    public function testEnum(): void
    {
        $this->with(['n' => 'haut']);
        $this->assertSame(Niveau::Haut, Request::enum('n', Niveau::class));
        $this->with();
        $this->assertSame(Niveau::Bas, Request::enum('n', Niveau::class, Niveau::Bas));
        $this->assertSame(null, Request::enum('n', Niveau::class));
        $this->with(['n' => 'inconnu']);
        $this->assertThrows(HttpError::class, fn() => Request::enum('n', Niveau::class), 422);
    }

    public function testStringRejetteControlesC0EtC1(): void
    {
        $this->with(['s' => "abc\x07"]);
        $this->assertThrows(HttpError::class, fn() => Request::string('s'), 422);
        $this->with(['s' => "abc\u{0085}def"]); // NEL, contrôle C1
        $this->assertThrows(HttpError::class, fn() => Request::string('s'), 422);
        $this->with(['s' => "abc\u{009F}"]);
        $this->assertThrows(HttpError::class, fn() => Request::string('s'), 422);
    }

    public function testStringAccepteAccentsEtApostrophes(): void
    {
        $this->with(['s' => "Amoron'i Mania — Fianarantsoa é à ç"]);
        $this->assertSame("Amoron'i Mania — Fianarantsoa é à ç", Request::string('s'));
    }

    public function testStringRejetteUtf8InvalideEtTropLong(): void
    {
        $this->with(['s' => "\xC3\x28"]);
        $this->assertThrows(HttpError::class, fn() => Request::string('s'), 422);
        $this->with(['s' => str_repeat('a', 151)]);
        $this->assertThrows(HttpError::class, fn() => Request::string('s'), 422);
    }

    public function testBodyRefuseUnContenuTropGrand(): void
    {
        $this->with([], ['a' => 'b'], ['CONTENT_LENGTH' => (string) (1048576 + 1)]);
        $this->assertThrows(HttpError::class, fn() => Request::body(), 413);
    }

    public function testBodyAccepteLaLimite(): void
    {
        $this->with([], ['a' => 'b'], ['CONTENT_LENGTH' => '1048576']);
        $this->assertSame(['a' => 'b'], Request::body());
    }
}
