<?php
declare(strict_types=1);

/**
 * Aplica la hoja IMPORT a MySQL + QloApps y reescribe el espejo WEB.
 * APAGADO por defecto: exige EXCEL_SYNC_ENABLED=1 y el flag --apply.
 *
 * Uso:
 *   php cron/excel-sync.php --google --apply [--rooms=101,...] [--sheet-id=ID]
 *   php cron/excel-sync.php hoja.xlsx --apply --rooms=101,...
 *
 * Sin --rooms usa EXCEL_ROOM_CODES del entorno (cron de produccion).
 * Reglas: docs/specs/excel-sync.spec.md. No cancela ordenes pagadas ni edita
 * reservas ya aplicadas: esas filas se reportan como `manual`.
 */

// Solo CLI (cron): nunca ejecucion via web (dist publicado expone cron/).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\Config;
use App\Core\Database;
use App\Features\Booking\Domain\ProvisionalBookingRepository;
use App\Features\Panel\Domain\ProvisionalManualHoldStore;
use App\Features\Panel\Domain\SheetPlaningMirror;
use App\Features\Panel\Domain\SheetPmsMirror;
use App\Features\Panel\Domain\SheetReservationApplier;
use App\Features\Panel\Domain\SheetReservationRepository;
use App\Features\Panel\Domain\SheetWebMirror;
use App\Features\Shared\Adapters\GoogleSheetsAdapter;
use App\Features\Shared\Adapters\QloAppAdapter;
use App\Features\Shared\SheetSyncException;
use PhpOffice\PhpSpreadsheet\IOFactory;

$args = $argv;
array_shift($args);
$file = null;
$rooms = null;
$sheetName = 'IMPORT';
$useGoogle = false;
$range = 'IMPORT!A1:L';
$sheetId = null;
$doApply = false;

foreach ($args as $arg) {
    if ($arg === '--google') {
        $useGoogle = true;
    } elseif ($arg === '--apply') {
        $doApply = true;
    } elseif (str_starts_with($arg, '--rooms=')) {
        $rooms = array_values(array_filter(array_map('trim', explode(',', substr($arg, 8)))));
    } elseif (str_starts_with($arg, '--sheet=')) {
        $sheetName = substr($arg, 8);
    } elseif (str_starts_with($arg, '--range=')) {
        $range = substr($arg, 8);
    } elseif (str_starts_with($arg, '--sheet-id=')) {
        $sheetId = trim(substr($arg, 11));
    } elseif (!str_starts_with($arg, '--') && $file === null) {
        $file = $arg;
    }
}

if ($rooms === null || $rooms === []) {
    $rooms = array_values(array_filter(array_map(
        'trim',
        explode(',', (string)Config::get('EXCEL_ROOM_CODES', ''))
    )));
}

if (!$doApply) {
    fwrite(STDERR, "Falta --apply. Para solo validar usa scripts/excel-import-dryrun.php\n");
    exit(1);
}
if ($rooms === [] || (!$useGoogle && $file === null)) {
    fwrite(STDERR, "Uso: php cron/excel-sync.php <archivo.xlsx | --google> --apply [--rooms=101,102,...]\n");
    exit(1);
}
if (Config::get('EXCEL_SYNC_ENABLED', '0') !== '1') {
    fwrite(STDERR, "EXCEL_SYNC_ENABLED=0: el apply esta apagado.\n");
    exit(1);
}

$sheets = null;
if ($useGoogle) {
    try {
        $sheets = new GoogleSheetsAdapter(null, null, $sheetId);
        $raw = $sheets->readValues($range);
    } catch (SheetSyncException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
    $sourceLabel = "Google Sheets [{$range}]";
} else {
    $book = IOFactory::createReader('Xlsx')->load((string)$file);
    $sheet = $book->getSheetByName($sheetName);
    if ($sheet === null) {
        fwrite(STDERR, "Falta la pestana {$sheetName}\n");
        exit(1);
    }
    $raw = $sheet->toArray(null, true, false, false);
    $sourceLabel = "{$file} [{$sheetName}]";
}

$header = array_map(static fn($v): string => trim((string)$v), array_shift($raw) ?? []);
if ($header !== \App\Features\Panel\Domain\ReservationSheetImport::COLUMNS) {
    fwrite(STDERR, "Cabecera invalida.\nEsperada: " . implode(', ', \App\Features\Panel\Domain\ReservationSheetImport::COLUMNS) . "\n");
    fwrite(STDERR, 'Encontrada: ' . implode(', ', $header) . "\n");
    exit(1);
}

$rows = [];
foreach ($raw as $r) {
    if (!is_array($r)) {
        continue;
    }
    $r = array_pad($r, count($header), null);
    $assoc = array_combine($header, $r);
    if ($assoc === false || implode('', array_map('strval', $assoc)) === '') {
        continue;
    }
    $rows[] = $assoc;
}

try {
    $pdo = Database::getInstance()->getConnection();
    $today = (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
    $qlo = new QloAppAdapter($pdo);
    $applier = new SheetReservationApplier(
        new SheetReservationRepository($pdo),
        $qlo,
        new ProvisionalManualHoldStore(new ProvisionalBookingRepository($pdo)),
        $rooms,
        true,
        (int)Config::get('DEFAULT_HOTEL_ID', '1'),
        (string)Config::get('DEFAULT_REPLY_EMAIL', 'reserva@usgarhoteles.com'),
        (string)Config::get('OTA_DEFAULT_PHONE', '000000000')
    );
    $report = $applier->apply($rows);
} catch (Throwable $e) {
    fwrite(STDERR, 'Apply abortado: ' . $e->getMessage() . "\n");
    exit(1);
}

echo "Apply: {$sourceLabel}\n" . str_repeat('=', 66) . "\n";
echo 'Filas: ' . count($rows) . "\n";
echo 'Errores de validacion: ' . count($report['errors']) . "\n";
foreach ($report['errors'] as $e) {
    echo "  x {$e}\n";
}
echo 'Avisos: ' . count($report['warnings']) . "\n";
foreach ($report['warnings'] as $w) {
    echo "  ! {$w}\n";
}
echo "Resultados:\n";
$blocked = 0;
foreach ($report['results'] as $r) {
    echo "  [{$r['result']}] {$r['id']} ({$r['action']}): {$r['message']}\n";
    if ($r['result'] === 'blocked') {
        $blocked++;
    }
}
echo str_repeat('-', 66) . "\n";
echo 'Aplicadas: ' . count(array_filter($report['results'], static fn($r) => $r['result'] === 'applied')) . "\n";
echo "Bloqueadas: {$blocked}\n";

// Espejo WEB: reservas pagadas del sitio + reservas que viven solo en el PMS
// (OTAs y altas manuales), una fila por habitacion. Se reescribe entero
// (idempotente, sin duplicados). Un fallo de la hoja o del PMS NUNCA afecta al
// apply ni a la reserva (RF-08).
$mirrorFailed = false;
if ($sheets !== null) {
    try {
        $stmt = $pdo->query(
            "SELECT cart_id, checkin, checkout, guest_data, room_data, price_snapshot, created_at
             FROM provisional_bookings
             WHERE status = 'paid' AND checkout >= CURDATE()
             ORDER BY checkin ASC, cart_id ASC
             LIMIT 500"
        );
        /** @var list<array<string, mixed>> $bookings */
        $bookings = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($bookings as $i => $booking) {
            $guest = is_string($booking['guest_data'] ?? null) ? json_decode($booking['guest_data'], true) : null;
            $roomLines = is_string($booking['room_data'] ?? null) ? json_decode($booking['room_data'], true) : null;
            $bookings[$i]['guest_data'] = is_array($guest) ? $guest : [];
            $bookings[$i]['room_data'] = is_array($roomLines) ? $roomLines : [];
        }
        $webRows = SheetWebMirror::buildRows($bookings);
        // Reservas que viven solo en el PMS (OTAs y altas manuales): una fila
        // por linea de reserva. Si el PMS falla, la excepcion cae en el catch
        // y la hoja no se reescribe a medias.
        $pmsRows = SheetPmsMirror::buildRows($qlo->listActiveBookings($today));
        $mirrorRows = array_merge($webRows, $pmsRows);
        $sheets->ensureSheet('WEB');
        $sheets->clearValues('WEB!A2:L');
        $sheets->updateValues('WEB!A1', $mirrorRows);
        echo 'Espejo WEB: ' . (count($webRows) - 1) . ' web + ' . count($pmsRows) . " PMS.\n";
    } catch (Throwable $e) {
        $mirrorFailed = true;
        fwrite(STDERR, 'Espejo WEB fallo (no afecta a las reservas): ' . $e->getMessage() . "\n");
    }

    // Planificacion: la pared del dueno (habitaciones x dias) con todas las
    // reservas pagadas del PMS, incluidas las del sitio (necesita la
    // habitacion fisica). Se reescribe entera: idempotente.
    try {
        $planing = SheetPlaningMirror::build(
            $qlo->listRooms(),
            $qlo->listActiveBookings($today, true),
            $today,
            60
        );
        $planingSheetId = $sheets->ensureSheet('PLANING');
        $sheets->clearValues('PLANING');
        $sheets->updateValues('PLANING!A1', $planing['rows']);
        $sheets->batchUpdate(SheetPlaningMirror::formatRequests($planingSheetId, $planing));
        echo 'Planificación: ' . (count($planing['rows']) - 1) . " habitaciones x {$planing['days']} días.\n";
    } catch (Throwable $e) {
        $mirrorFailed = true;
        fwrite(STDERR, 'Planificación fallo (no afecta a las reservas): ' . $e->getMessage() . "\n");
    }
}

exit($mirrorFailed ? 1 : (($report['errors'] === [] && $blocked === 0) ? 0 : 2));
