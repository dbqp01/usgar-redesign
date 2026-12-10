<?php
declare(strict_types=1);

/**
 * Dry-run del import de reservas desde la hoja del dueno (pestana IMPORT).
 * No escribe en BD, QloApps ni Google: solo valida y propone acciones.
 *
 * Uso:
 *   php scripts/excel-import-dryrun.php hoja.xlsx --rooms=101,102,...,211
 *   php scripts/excel-import-dryrun.php --google --rooms=... [--range="IMPORT!A1:L"] [--sheet-id=ID]
 *   php scripts/excel-import-dryrun.php hoja.xlsx --rooms=... --current=estado.json
 *
 * `--google` lee por API con GOOGLE_SA_EMAIL / GOOGLE_SA_PRIVATE_KEY /
 * GOOGLE_SHEET_ID (ver docs/specs/excel-sync.spec.md).
 * `--current` es un JSON {reservation_id: {updated_at, status}} exportado de BD;
 * sin el, todas las filas validas se reportan como CREATE.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Features\Panel\Domain\ReservationSheetImport;
use App\Features\Shared\Adapters\GoogleSheetsAdapter;
use App\Features\Shared\SheetSyncException;
use PhpOffice\PhpSpreadsheet\IOFactory;

$args = $argv;
array_shift($args);
$file = null;
$rooms = null;
$currentFile = null;
$sheetName = 'IMPORT';
$useGoogle = false;
$range = 'IMPORT!A1:L';
$sheetId = null;

foreach ($args as $arg) {
    if ($arg === '--google') {
        $useGoogle = true;
    } elseif (str_starts_with($arg, '--rooms=')) {
        $rooms = array_values(array_filter(array_map('trim', explode(',', substr($arg, 8)))));
    } elseif (str_starts_with($arg, '--current=')) {
        $currentFile = substr($arg, 10);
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

if ($rooms === null || $rooms === [] || (!$useGoogle && $file === null)) {
    fwrite(STDERR, "Uso: php scripts/excel-import-dryrun.php <archivo.xlsx | --google> --rooms=101,102,... [--current=estado.json]\n");
    exit(1);
}
if (!$useGoogle && !is_file((string)$file)) {
    fwrite(STDERR, "No existe el archivo: {$file}\n");
    exit(1);
}

$current = [];
if ($currentFile !== null) {
    $json = is_file($currentFile) ? file_get_contents($currentFile) : false;
    $decoded = $json === false ? null : json_decode($json, true);
    if (!is_array($decoded)) {
        fwrite(STDERR, "Estado actual invalido: {$currentFile}\n");
        exit(1);
    }
    $current = $decoded;
}

if ($useGoogle) {
    try {
        $raw = (new GoogleSheetsAdapter(null, null, $sheetId))->readValues($range);
    } catch (SheetSyncException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
    $sourceLabel = "Google Sheets [{$range}]";
    $raw = array_values($raw);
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
if ($header !== ReservationSheetImport::COLUMNS) {
    fwrite(STDERR, "Cabecera invalida.\nEsperada: " . implode(', ', ReservationSheetImport::COLUMNS) . "\n");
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

$import = new ReservationSheetImport($rooms);
$report = $import->analyze($rows, $current);

echo "Dry-run: {$sourceLabel}\n" . str_repeat('=', 66) . "\n";
echo 'Filas: ' . count($rows) . " | aceptadas: {$report['accepted']}\n";
echo 'Errores: ' . count($report['errors']) . "\n";
foreach ($report['errors'] as $e) {
    echo "  x {$e}\n";
}
echo 'Avisos: ' . count($report['warnings']) . "\n";
foreach ($report['warnings'] as $w) {
    echo "  ! {$w}\n";
}
echo "Acciones propuestas:\n";
foreach ($report['actions'] as $a) {
    echo "  -> {$a['type']} {$a['id']} ({$a['room']})\n";
}
if ($report['skipped'] !== []) {
    echo "Omitidas por updated_at viejo:\n";
    foreach ($report['skipped'] as $s) {
        echo "  - {$s}\n";
    }
}

exit($report['errors'] === [] ? 0 : 2);
