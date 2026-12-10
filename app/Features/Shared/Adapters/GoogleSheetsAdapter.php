<?php
declare(strict_types=1);

namespace App\Features\Shared\Adapters;

use App\Core\Config;
use App\Core\Logger;
use App\Features\Shared\Ports\SheetReaderPortInterface;
use App\Features\Shared\SheetSyncException;
use Firebase\JWT\JWT;

/**
 * Cliente minimo de Google Sheets por REST (sin google/apiclient).
 *
 * Autenticacion: cuenta de servicio. `firebase/php-jwt` (ya instalado) firma el
 * assertion RS256; el token se canjea en oauth2.googleapis.com y dura ~1 h.
 * Lee valores (dry-run/import) y escribe rangos (espejo WEB y siembra de pruebas).
 * Credenciales: GOOGLE_SA_KEY_FILE (JSON) o GOOGLE_SA_EMAIL + GOOGLE_SA_PRIVATE_KEY,
 * mas GOOGLE_SHEET_ID.
 */
final class GoogleSheetsAdapter implements SheetReaderPortInterface {
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const API_BASE = 'https://sheets.googleapis.com/v4/spreadsheets/';
    private const SCOPE = 'https://www.googleapis.com/auth/spreadsheets';

    private readonly string $clientEmail;
    private readonly string $privateKey;
    private readonly string $spreadsheetId;
    private ?string $accessToken = null;
    private int $tokenExpiresAt = 0;

    public function __construct(?string $clientEmail = null, ?string $privateKey = null, ?string $spreadsheetId = null, ?string $keyFile = null) {
        $fileEmail = '';
        $fileKey = '';
        if (($clientEmail ?? '') === '' || ($privateKey ?? '') === '') {
            [$fileEmail, $fileKey] = self::readKeyFile(
                $keyFile ?? (string)Config::get('GOOGLE_SA_KEY_FILE', '')
            );
        }

        $this->clientEmail = trim(($clientEmail ?? '') !== '' ? $clientEmail : $fileEmail);
        $key = ($privateKey ?? '') !== '' ? $privateKey : $fileKey;
        $this->privateKey = self::normalizePrivateKey((string)$key);
        $this->spreadsheetId = trim($spreadsheetId ?? (string)Config::get('GOOGLE_SHEET_ID', ''));

        if ($this->clientEmail === '' || $this->privateKey === '' || $this->spreadsheetId === '') {
            throw new SheetSyncException(
                'Google Sheets no configurado: faltan GOOGLE_SA_EMAIL / GOOGLE_SA_PRIVATE_KEY / GOOGLE_SHEET_ID'
            );
        }
    }

    public function readValues(string $range): array {
        $url = self::API_BASE . rawurlencode($this->spreadsheetId)
            . '/values/' . rawurlencode($range)
            . '?majorDimension=ROWS&valueRenderOption=UNFORMATTED_VALUE';

        $json = $this->request('GET', $url, null, ['Authorization: Bearer ' . $this->token()]);
        $data = json_decode($json, true);
        if (!is_array($data) || !isset($data['values']) || !is_array($data['values'])) {
            return [];
        }
        return array_values(array_map(
            static fn(mixed $row): array => is_array($row) ? array_values($row) : [],
            $data['values']
        ));
    }

    /**
     * Escribe una matriz en un rango (valores RAW).
     *
     * @param list<list<mixed>> $rows
     */
    public function updateValues(string $range, array $rows): void {
        $url = self::API_BASE . rawurlencode($this->spreadsheetId)
            . '/values/' . rawurlencode($range)
            . '?valueInputOption=RAW';
        $body = json_encode(
            ['range' => $range, 'majorDimension' => 'ROWS', 'values' => $rows],
            JSON_THROW_ON_ERROR
        );
        $this->request('PUT', $url, $body, [
            'Authorization: Bearer ' . $this->token(),
            'Content-Type: application/json',
        ]);
    }

    /**
     * Crea la pestana si no existe (batchUpdate addSheet); idempotente.
     * Devuelve su sheetId numerico, que los formatos necesitan.
     */
    public function ensureSheet(string $title): int {
        $metaUrl = self::API_BASE . rawurlencode($this->spreadsheetId) . '?fields=sheets.properties(title,sheetId)';
        foreach ($this->sheetProperties($metaUrl) as $properties) {
            if (($properties['title'] ?? '') === $title) {
                return (int)($properties['sheetId'] ?? 0);
            }
        }
        $body = json_encode(
            ['requests' => [['addSheet' => ['properties' => ['title' => $title]]]]],
            JSON_THROW_ON_ERROR
        );
        $response = $this->request('POST', self::API_BASE . rawurlencode($this->spreadsheetId) . ':batchUpdate', $body, [
            'Authorization: Bearer ' . $this->token(),
            'Content-Type: application/json',
        ]);
        $data = json_decode($response, true);
        $created = $data['replies'][0]['addSheet']['properties']['sheetId'] ?? null;
        if (is_int($created)) {
            return $created;
        }
        foreach ($this->sheetProperties($metaUrl) as $properties) {
            if (($properties['title'] ?? '') === $title) {
                return (int)($properties['sheetId'] ?? 0);
            }
        }
        throw new SheetSyncException("Google Sheets: no se pudo crear la pestana {$title}");
    }

    /**
     * Ejecuta requests del API (formatos, propiedades de hoja, dimensiones).
     *
     * @param list<array<string, mixed>> $requests
     */
    public function batchUpdate(array $requests): void {
        $body = json_encode(['requests' => $requests], JSON_THROW_ON_ERROR);
        $this->request('POST', self::API_BASE . rawurlencode($this->spreadsheetId) . ':batchUpdate', $body, [
            'Authorization: Bearer ' . $this->token(),
            'Content-Type: application/json',
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function sheetProperties(string $metaUrl): array {
        $json = $this->request('GET', $metaUrl, null, ['Authorization: Bearer ' . $this->token()]);
        $data = json_decode($json, true);
        $sheets = is_array($data) && is_array($data['sheets'] ?? null) ? $data['sheets'] : [];
        return array_values(array_map(
            static fn(mixed $sheet): array => is_array($sheet) && is_array($sheet['properties'] ?? null) ? $sheet['properties'] : [],
            $sheets
        ));
    }

    /** Limpia un rango (valores, sin formatos). Necesario antes de reescribir el espejo WEB. */
    public function clearValues(string $range): void {
        $url = self::API_BASE . rawurlencode($this->spreadsheetId)
            . '/values/' . rawurlencode($range)
            . ':clear';
        $this->request('POST', $url, '{}', [
            'Authorization: Bearer ' . $this->token(),
            'Content-Type: application/json',
        ]);
    }

    /**
     * Credenciales desde el JSON descargado de la cuenta de servicio.
     *
     * @return array{0: string, 1: string} [client_email, private_key]
     */
    private static function readKeyFile(string $path): array {
        if ($path === '') {
            return ['', ''];
        }
        $json = is_file($path) ? file_get_contents($path) : false;
        $data = $json === false ? null : json_decode($json, true);
        $email = is_array($data) ? ($data['client_email'] ?? '') : '';
        $key = is_array($data) ? ($data['private_key'] ?? '') : '';
        if (!is_string($email) || $email === '' || !is_string($key) || $key === '') {
            throw new SheetSyncException('GOOGLE_SA_KEY_FILE no existe o no es un JSON de cuenta de servicio');
        }
        return [$email, $key];
    }

    /** Acepta PEM con saltos reales, PEM con "\n" escapados o el PEM en base64. */
    public static function normalizePrivateKey(string $raw): string {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        if (str_contains($raw, 'BEGIN') && str_contains($raw, "\n")) {
            return $raw;
        }
        $unescaped = str_replace('\\n', "\n", $raw);
        if (str_contains($unescaped, 'BEGIN')) {
            return $unescaped;
        }
        $decoded = base64_decode($raw, true);
        if (is_string($decoded) && str_contains($decoded, 'BEGIN')) {
            return $decoded;
        }
        return $raw;
    }

    /** @return array{iss: string, scope: string, aud: string, iat: int, exp: int} */
    public static function buildClaims(string $email, int $now): array {
        return [
            'iss' => $email,
            'scope' => self::SCOPE,
            'aud' => self::TOKEN_URL,
            'iat' => $now,
            'exp' => $now + 3600,
        ];
    }

    private function token(): string {
        if ($this->accessToken !== null && time() < $this->tokenExpiresAt - 60) {
            return $this->accessToken;
        }

        try {
            $assertion = JWT::encode(self::buildClaims($this->clientEmail, time()), $this->privateKey, 'RS256');
        } catch (\Throwable) {
            throw new SheetSyncException('Google Sheets: GOOGLE_SA_PRIVATE_KEY invalida');
        }
        $body = http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $assertion,
        ]);
        $json = $this->request('POST', self::TOKEN_URL, $body, ['Content-Type: application/x-www-form-urlencoded']);
        $data = json_decode($json, true);
        $token = is_array($data) ? ($data['access_token'] ?? null) : null;
        if (!is_string($token) || $token === '') {
            throw new SheetSyncException('Google OAuth no devolvio access_token');
        }
        $this->accessToken = $token;
        $this->tokenExpiresAt = time() + (int)($data['expires_in'] ?? 3600);
        return $token;
    }

    /** @param list<string> $headers */
    private function request(string $method, string $url, ?string $body, array $headers): string {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => [...$headers, 'Accept: application/json'],
        ]);
        // Windows/dev sin CA del sistema: ruta opcional a un cacert.pem.
        $caBundle = (string)Config::get('CURL_CA_BUNDLE', '');
        if ($caBundle !== '' && is_file($caBundle)) {
            curl_setopt($ch, CURLOPT_CAINFO, $caBundle);
        }

        if ($method === 'POST' || $method === 'PUT') {
            if ($method === 'PUT') {
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
            } else {
                curl_setopt($ch, CURLOPT_POST, true);
            }
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body ?? '');
        }

        $response = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($error !== '') {
            Logger::error("GoogleSheetsAdapter: cURL error: {$error}");
            throw new SheetSyncException('Google Sheets: error de red (' . $error . ')');
        }
        if (!is_string($response) || $code >= 400) {
            $detail = is_string($response) ? self::errorMessage($response) : '';
            Logger::error("GoogleSheetsAdapter: HTTP {$code} {$detail}");
            throw new SheetSyncException("Google Sheets: HTTP {$code}" . ($detail !== '' ? " ({$detail})" : ''));
        }
        return $response;
    }

    /** Extrae solo error.message; nunca devuelve el cuerpo completo. */
    private static function errorMessage(string $body): string {
        $data = json_decode($body, true);
        $error = is_array($data) ? ($data['error'] ?? null) : null;
        $message = is_array($error) ? ($error['message'] ?? '') : '';
        return is_string($message) ? mb_substr($message, 0, 200) : '';
    }
}
