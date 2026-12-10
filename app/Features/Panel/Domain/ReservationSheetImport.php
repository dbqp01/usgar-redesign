<?php
declare(strict_types=1);

namespace App\Features\Panel\Domain;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Validacion y diff del import de reservas desde la hoja del dueno
 * (pestana IMPORT, una fila = una reserva — docs/specs/excel-sync.spec.md).
 *
 * Clase pura: no toca BD, red ni archivos. El comando
 * scripts/excel-import-dryrun.php la usa para el reporte previo; el apply
 * futuro reutiliza el mismo analisis.
 */
final class ReservationSheetImport {

    public const COLUMNS = [
        'reservation_id', 'room_code', 'checkin', 'checkout', 'guest_name', 'guests',
        'channel', 'status', 'total_usd', 'paid', 'updated_at', 'notes',
    ];

    public const CHANNELS = ['web', 'booking', 'expedia', 'direct', 'walkin', 'other'];
    public const STATUSES = ['confirmed', 'pending', 'cancelled'];

    /** @var array<string, true> codigos de habitacion normalizados */
    private array $rooms = [];

    /** @param list<string> $knownRooms codigos fisicos (101, 102, KILLA, 211...) */
    public function __construct(array $knownRooms) {
        foreach ($knownRooms as $room) {
            $code = mb_strtoupper(trim((string)$room));
            if ($code !== '') {
                $this->rooms[$code] = true;
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $rows filas de IMPORT ya asociadas por cabecera
     * @param array<string, array{updated_at?: string, status?: string}> $current estado actual por reservation_id
     * @return array{
     *   accepted: int,
     *   errors: list<string>,
     *   warnings: list<string>,
     *   actions: list<array{type: string, id: string, room: string}>,
     *   skipped: list<string>,
     *   rows: array<string, array<string, mixed>>
     * }
     */
    public function analyze(array $rows, array $current = []): array {
        $errors = [];
        $warnings = [];
        $valid = [];
        $seen = [];

        foreach ($rows as $index => $row) {
            $line = $index + 2; // fila 1 = cabecera
            $row = self::normalizeRow($row);
            $id = trim((string)($row['reservation_id'] ?? ''));
            if (implode('', array_map('strval', $row)) === '') {
                continue;
            }
            if (preg_match('/^[A-Za-z0-9_-]{3,40}$/', $id) !== 1) {
                $errors[] = "L{$line}: reservation_id invalido ('{$id}')";
                continue;
            }
            if (isset($seen[$id])) {
                $errors[] = "L{$line}: reservation_id repetido ({$id}, tambien en L{$seen[$id]})";
                continue;
            }
            $seen[$id] = $line;

            $room = self::normalizeRoomCode((string)($row['room_code'] ?? ''), array_keys($this->rooms));
            if ($room === null) {
                $errors[] = "L{$line}: room_code '{$row['room_code']}' no existe";
                continue;
            }

            $in = trim((string)($row['checkin'] ?? ''));
            $out = trim((string)($row['checkout'] ?? ''));
            if (!self::isDate($in) || !self::isDate($out)) {
                $errors[] = "L{$line}: fechas invalidas ({$in} -> {$out})";
                continue;
            }
            if ($out <= $in) {
                $errors[] = "L{$line}: checkout <= checkin ({$in} -> {$out})";
                continue;
            }
            if (((int)strtotime($out) - (int)strtotime($in)) / 86400 > 60) {
                $errors[] = "L{$line}: estancia mayor a 60 noches";
                continue;
            }

            $guest = trim((string)($row['guest_name'] ?? ''));
            if ($guest === '') {
                $errors[] = "L{$line}: guest_name vacio";
                continue;
            }
            $guests = (int)($row['guests'] ?? 0);
            if ($guests < 1 || $guests > 10) {
                $errors[] = "L{$line}: guests fuera de 1..10";
                continue;
            }
            $channel = trim((string)($row['channel'] ?? ''));
            if (!in_array($channel, self::CHANNELS, true)) {
                $errors[] = "L{$line}: channel '{$channel}' fuera del enum";
                continue;
            }
            $status = trim((string)($row['status'] ?? ''));
            if (!in_array($status, self::STATUSES, true)) {
                $errors[] = "L{$line}: status '{$status}' fuera del enum";
                continue;
            }
            $total = $row['total_usd'] ?? null;
            if ($total !== null && $total !== '' && (!is_numeric($total) || (float)$total < 0)) {
                $errors[] = "L{$line}: total_usd invalido ({$total})";
                continue;
            }
            if (!in_array((string)($row['paid'] ?? ''), ['0', '1'], true)) {
                $errors[] = "L{$line}: paid debe ser 0 o 1";
                continue;
            }
            $updatedAt = trim((string)($row['updated_at'] ?? ''));
            if ($updatedAt === '' || strtotime($updatedAt) === false) {
                $errors[] = "L{$line}: updated_at invalido ('{$updatedAt}')";
                continue;
            }

            $valid[] = [
                'id' => $id, 'room' => $room, 'in' => $in, 'out' => $out,
                'guest' => $guest, 'guests' => $guests, 'channel' => $channel,
                'status' => $status, 'total' => $total === null || $total === '' ? null : (float)$total,
                'paid' => (int)$row['paid'], 'updated_at' => $updatedAt,
            ];
        }

        // Solape de reservas activas: bloquea ambas hasta que el dueno lo resuelva.
        $blocked = [];
        $byRoom = [];
        foreach ($valid as $r) {
            if ($r['status'] !== 'cancelled') {
                $byRoom[$r['room']][] = $r;
            }
        }
        foreach ($byRoom as $room => $list) {
            usort($list, static fn(array $a, array $b): int => strcmp($a['in'], $b['in']));
            for ($i = 1; $i < count($list); $i++) {
                if ($list[$i]['in'] < $list[$i - 1]['out']) {
                    $errors[] = "Solape {$room}: {$list[$i - 1]['id']} y {$list[$i]['id']} ({$list[$i]['in']})";
                    $blocked[$list[$i - 1]['id']] = true;
                    $blocked[$list[$i]['id']] = true;
                }
            }
        }

        $validById = [];
        foreach ($valid as $r) {
            $validById[$r['id']] = $r;
        }

        $actions = [];
        $skipped = [];
        foreach ($valid as $r) {
            if (isset($blocked[$r['id']])) {
                continue;
            }
            $cur = $current[$r['id']] ?? null;
            if ($cur === null) {
                if ($r['status'] === 'cancelled') {
                    $warnings[] = "Cancelada sin registro previo: {$r['id']} (no se aplica)";
                    continue;
                }
                $actions[] = ['type' => 'create', 'id' => $r['id'], 'room' => $r['room']];
                continue;
            }
            if ($r['status'] === 'cancelled' && ($cur['status'] ?? '') !== 'cancelled') {
                $actions[] = ['type' => 'cancel', 'id' => $r['id'], 'room' => $r['room']];
                continue;
            }
            $curUpdated = (string)($cur['updated_at'] ?? '');
            if ($curUpdated !== '' && strtotime($r['updated_at']) <= strtotime($curUpdated)) {
                $skipped[] = "{$r['id']} (hoja {$r['updated_at']} <= bd {$curUpdated})";
                continue;
            }
            $actions[] = ['type' => 'update', 'id' => $r['id'], 'room' => $r['room']];
        }

        // Una reserva que ya no esta en la hoja no se borra: se avisa.
        foreach (array_keys($current) as $dbId) {
            if (!isset($seen[$dbId])) {
                $warnings[] = "En BD y no en la hoja: {$dbId} (no se borra)";
            }
        }

        return [
            'accepted' => count($valid) - count($blocked),
            'errors' => $errors,
            'warnings' => $warnings,
            'actions' => $actions,
            'skipped' => $skipped,
            'rows' => $validById,
        ];
    }

    /**
     * Convierte un codigo de la hoja ("101 DWB/TWB", "Dto NINA 211") al codigo
     * fisico conocido: exacto, primer token o ultimo token.
     *
     * @param list<string> $knownRooms
     */
    public static function normalizeRoomCode(string $code, array $knownRooms): ?string {
        $code = mb_strtoupper(trim($code));
        if ($code === '') {
            return null;
        }
        $known = array_fill_keys(array_map(static fn(string $r): string => mb_strtoupper(trim($r)), $knownRooms), true);
        if ($known === []) {
            return null;
        }
        if (isset($known[$code])) {
            return $code;
        }
        $parts = preg_split('/\s+/', $code) ?: [];
        foreach ([$parts[0] ?? '', $parts[count($parts) - 1] ?? ''] as $candidate) {
            if ($candidate !== '' && isset($known[$candidate])) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * Google Sheets y Excel entregan las fechas como numero de serie cuando la
     * celda tiene formato de fecha, y `paid` como booleano cuando es checkbox.
     * Se normalizan antes de validar para que el contrato siga siendo texto ISO.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function normalizeRow(array $row): array {
        foreach (['checkin', 'checkout'] as $key) {
            $row[$key] = self::normalizeDateCell($row[$key] ?? null);
        }
        $row['updated_at'] = self::normalizeDateTimeCell($row['updated_at'] ?? null);

        $paid = $row['paid'] ?? null;
        if (is_bool($paid)) {
            $row['paid'] = $paid ? '1' : '0';
        } elseif ($paid === 1 || $paid === 1.0) {
            $row['paid'] = '1';
        } elseif ($paid === 0 || $paid === 0.0) {
            $row['paid'] = '0';
        }
        return $row;
    }

    private static function normalizeDateCell(mixed $value): mixed {
        $serial = self::serialNumber($value);
        return $serial === null ? $value : self::serialToDateTime($serial)->format('Y-m-d');
    }

    private static function normalizeDateTimeCell(mixed $value): mixed {
        $serial = self::serialNumber($value);
        return $serial === null ? $value : self::serialToDateTime($serial)->format('Y-m-d H:i:s');
    }

    /** Numero de serie de hoja de calculo dentro del rango 1954..2119; null si no. */
    private static function serialNumber(mixed $value): ?float {
        if (is_string($value)) {
            $value = trim($value);
            if ($value === '' || !is_numeric($value)) {
                return null;
            }
            $value = (float)$value;
        }
        if (!is_int($value) && !is_float($value)) {
            return null;
        }
        $serial = (float)$value;
        return ($serial >= 20000 && $serial < 80000) ? $serial : null;
    }

    /** Epoca de Excel/Sheets: 1899-12-30 (sin el bug del 29-feb-1900, ya pasado). */
    private static function serialToDateTime(float $serial): DateTimeImmutable {
        $days = (int)floor($serial);
        $seconds = (int)round(($serial - $days) * 86400);
        return (new DateTimeImmutable('1899-12-30 00:00:00', new DateTimeZone('UTC')))
            ->modify("+{$days} days")
            ->modify("+{$seconds} seconds");
    }

    private static function isDate(string $value): bool {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1
            && checkdate((int)substr($value, 5, 2), (int)substr($value, 8, 2), (int)substr($value, 0, 4));
    }
}
