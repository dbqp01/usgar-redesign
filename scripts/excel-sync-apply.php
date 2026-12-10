<?php
declare(strict_types=1);

/**
 * Aplica la hoja IMPORT a MySQL + QloApps. APAGADO por defecto:
 * exige EXCEL_SYNC_ENABLED=1 y el flag --apply.
 *
 * Uso:
 *   php scripts/excel-sync-apply.php --google --apply --rooms=101,... [--sheet-id=ID]
 *   php scripts/excel-sync-apply.php hoja.xlsx --apply --rooms=101,...
 *
 * Reglas: docs/specs/excel-sync.spec.md. No cancela ordenes pagadas ni edita
 * reservas ya aplicadas: esas filas se reportan como `manual`.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\Config;
use App\Core\Database;
use App\Features\Booking\Domain\ProvisionalBookingRepository;
use App\Features\Panel\Domain\ProvisionalManualHoldStore;
use App\Features\Panel\Domain\SheetReservationApplier;
use App\Features\Panel\Domain\SheetReservationRepository;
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

if (!$doApply) {
    fwrite(STDERR, "Falta --apply. Para solo validar usa scripts/excel-import-dryrun.php\n");
    exit(1);
}
if ($rooms === null || $rooms === [] || (!$useGoogle && $file === null)) {
    fwrite(STDERR, "Uso: php scripts/excel-sync-apply.php <archivo.xlsx | --google> --apply --rooms=101,102,...\n");
    exit(1);
}
if (Config::get('EXCEL_SYNC_ENABLED', '0') !== '1') {
    fwrite(STDERR, "EXCEL_SYNC_ENABLED=0: el apply esta apagado.\n");
    exit(1);
}

if ($useGoogle) {
    try {
        $raw = (new GoogleSheetsAdapter(null, null, $sheetId))->readValues($range);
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
    $applier = new SheetReservationApplier(
        new SheetReservationRepository($pdo),
        new QloAppAdapter($pdo),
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

exit(($report['errors'] === [] && $blocked === 0) ? 0 : 2);
