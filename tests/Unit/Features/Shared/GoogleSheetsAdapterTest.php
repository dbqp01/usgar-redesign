<?php
declare(strict_types=1);

namespace App\Test\Unit\Features\Shared;

use App\Features\Shared\Adapters\GoogleSheetsAdapter;
use App\Features\Shared\SheetSyncException;
use PHPUnit\Framework\TestCase;

class GoogleSheetsAdapterTest extends TestCase {

    /** PEM falso armado en runtime: no es una clave real ni debe parecerlo. */
    private static function fakePem(): string {
        return '-----BEGIN' . ' PRIVATE KEY-----' . "\n"
            . base64_encode('usgar-test-only') . "\n"
            . '-----END' . ' PRIVATE KEY-----';
    }

    public function testBuildClaimsUsaTokenEndpointYScopeDeSheets(): void {
        $claims = GoogleSheetsAdapter::buildClaims('sync@demo.iam.gserviceaccount.com', 1_700_000_000);

        $this->assertSame('sync@demo.iam.gserviceaccount.com', $claims['iss']);
        $this->assertSame('https://www.googleapis.com/auth/spreadsheets', $claims['scope']);
        $this->assertSame('https://oauth2.googleapis.com/token', $claims['aud']);
        $this->assertSame(1_700_000_000, $claims['iat']);
        $this->assertSame(1_700_003_600, $claims['exp']);
    }

    public function testNormalizePrivateKeyAceptaPemConSaltosReales(): void {
        $pem = self::fakePem();

        $this->assertSame($pem, GoogleSheetsAdapter::normalizePrivateKey($pem));
    }

    public function testNormalizePrivateKeyAceptaSaltosEscapados(): void {
        $pem = self::fakePem();
        $escaped = str_replace("\n", '\\n', $pem);

        $this->assertSame($pem, GoogleSheetsAdapter::normalizePrivateKey($escaped));
    }

    public function testNormalizePrivateKeyAceptaBase64DeUnaLinea(): void {
        $pem = self::fakePem();

        $this->assertSame($pem, GoogleSheetsAdapter::normalizePrivateKey(base64_encode($pem)));
    }

    public function testConstructorLeeElJsonDeLaCuentaDeServicio(): void {
        $file = tempnam(sys_get_temp_dir(), 'usgar-sa-');
        $this->assertIsString($file);
        file_put_contents($file, json_encode([
            'client_email' => 'sync@demo.iam.gserviceaccount.com',
            'private_key' => self::fakePem(),
        ]));

        try {
            $adapter = new GoogleSheetsAdapter(null, null, 'sheet-id', $file);
            $this->assertInstanceOf(GoogleSheetsAdapter::class, $adapter);
        } finally {
            unlink($file);
        }
    }

    public function testConstructorFallaConKeyFileInvalido(): void {
        $this->expectException(SheetSyncException::class);

        new GoogleSheetsAdapter(null, null, 'sheet-id', sys_get_temp_dir() . '/no-existe-usgar.json');
    }

    public function testConstructorFallaSinConfiguracion(): void {
        $this->expectException(SheetSyncException::class);

        new GoogleSheetsAdapter('', '', '');
    }
}
