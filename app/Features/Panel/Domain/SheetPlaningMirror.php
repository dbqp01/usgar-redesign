<?php
declare(strict_types=1);

namespace App\Features\Panel\Domain;

use DateTimeImmutable;

/**
 * Construye la pared de planificacion `PLANING` con el mismo lenguaje visual
 * que la Hoja1 del dueno: habitaciones en las filas, dias en las columnas y
 * cada reserva como una banda de color sobre sus noches.
 *
 * Funcion pura: sin BD ni red. El cron reescribe la pestana entera y vuelve a
 * aplicar los formatos, asi que es idempotente y nunca duplica.
 */
final class SheetPlaningMirror {
    private const DAY_NAMES = ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb'];
    private const MONTH_NAMES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sept', 'oct', 'nov', 'dic'];

    private const CHANNEL_LABELS = [
        'web' => 'Web',
        'booking' => 'Booking',
        'expedia' => 'Expedia',
        'direct' => 'Directo',
        'other' => 'OTA',
    ];

    /** Colores por canal, en el espiritu de la Hoja1 (tonos pastel por fuente). */
    public const CHANNEL_COLORS = [
        'web' => ['red' => 0.81, 'green' => 0.89, 'blue' => 0.95],
        'booking' => ['red' => 0.62, 'green' => 0.77, 'blue' => 0.91],
        'expedia' => ['red' => 1.0, 'green' => 0.90, 'blue' => 0.60],
        'direct' => ['red' => 0.85, 'green' => 0.82, 'blue' => 0.91],
        'other' => ['red' => 0.96, 'green' => 0.80, 'blue' => 0.80],
    ];

    /**
     * @param list<array{room_num: string, room_name: string}> $rooms filas de listRooms()
     * @param list<array<string, mixed>> $bookings filas de listActiveBookings(includeSiteOrders: true)
     * @return array{rows: list<list<string>>, spans: list<array{row: int, col: int, length: int, channel: string}>, days: int}
     */
    public static function build(array $rooms, array $bookings, string $startDate, int $days): array {
        $start = new DateTimeImmutable($startDate);
        $header = ['ROOMS'];
        for ($i = 0; $i < $days; $i++) {
            $header[] = self::dateLabel($start->modify("+{$i} days"));
        }

        $rows = [$header];
        /** @var array<string, int> $rowByRoom room_num (minusculas) => fila 1-based */
        $rowByRoom = [];
        foreach ($rooms as $room) {
            $num = trim($room['room_num']);
            if ($num === '') {
                continue;
            }
            $name = trim($room['room_name']);
            $roomRow = array_fill(0, $days + 1, '');
            $roomRow[0] = $name === '' ? $num : "{$num} · {$name}";
            $rows[] = $roomRow;
            $rowByRoom[mb_strtolower($num)] = count($rows);
        }

        $spans = [];
        foreach ($bookings as $booking) {
            $num = mb_strtolower(trim((string)($booking['room_num'] ?? '')));
            $row = $rowByRoom[$num] ?? null;
            if ($row === null) {
                continue; // sin habitacion fisica no hay donde pintarla
            }
            $checkin = self::offset($start, (string)($booking['checkin'] ?? ''));
            $checkout = self::offset($start, (string)($booking['checkout'] ?? ''));
            if ($checkin === null || $checkout === null) {
                continue;
            }
            $from = max(0, $checkin);
            $to = min($days, $checkout); // checkout no ocupa noche
            if ($to <= $from) {
                continue;
            }

            $channel = SheetPmsMirror::channel($booking);
            $guest = trim((string)($booking['guest_name'] ?? '')) ?: 'Reserva';
            $guests = (int)($booking['guests'] ?? 0);
            $rows[$row - 1][$from + 1] = $guest
                . ($guests > 0 ? " x{$guests}" : '')
                . ' · ' . (self::CHANNEL_LABELS[$channel] ?? 'OTA');
            $spans[] = ['row' => $row, 'col' => $from + 1, 'length' => $to - $from, 'channel' => $channel];
        }

        // array_values devuelve las filas como listas contiguas (PHPStan no
        // puede probar que las posiciones escritas cubren todo el rango).
        return ['rows' => array_map('array_values', $rows), 'spans' => $spans, 'days' => $days];
    }

    /**
     * Requests de formato para batchUpdate: cabecera congelada, columnas
     * anchas, bordes, fila de habitaciones en gris y una banda de color por
     * reserva. La primera pasada pinta toda la grilla de blanco, de modo que
     * las bandas de la corrida anterior no quedan pegadas.
     *
     * @param array{rows: list<list<string>>, spans: list<array{row: int, col: int, length: int, channel: string}>, days: int} $planing
     * @return list<array<string, mixed>>
     */
    public static function formatRequests(int $sheetId, array $planing): array {
        $lastCol = $planing['days'] + 1;
        $lastRow = count($planing['rows']);
        $border = ['style' => 'SOLID', 'width' => 1, 'color' => ['red' => 0.8, 'green' => 0.8, 'blue' => 0.8]];

        $requests = [
            ['updateSheetProperties' => [
                'properties' => ['sheetId' => $sheetId, 'gridProperties' => [
                    'frozenRowCount' => 1,
                    'frozenColumnCount' => 1,
                    'hideGridlines' => true,
                    'columnCount' => max(26, $lastCol),
                ]],
                'fields' => 'gridProperties.frozenRowCount,gridProperties.frozenColumnCount,gridProperties.hideGridlines,gridProperties.columnCount',
            ]],
            self::widthRequest($sheetId, 0, 1, 170),
            self::widthRequest($sheetId, 1, $lastCol, 120),
            ['repeatCell' => [
                'range' => ['sheetId' => $sheetId, 'startRowIndex' => 0, 'endRowIndex' => $lastRow, 'startColumnIndex' => 0, 'endColumnIndex' => $lastCol],
                'cell' => ['userEnteredFormat' => [
                    'backgroundColor' => ['red' => 1, 'green' => 1, 'blue' => 1],
                    'horizontalAlignment' => 'CENTER',
                    'verticalAlignment' => 'MIDDLE',
                    'textFormat' => ['fontSize' => 9],
                    'borders' => ['top' => $border, 'bottom' => $border, 'left' => $border, 'right' => $border],
                ]],
                'fields' => 'userEnteredFormat.backgroundColor,userEnteredFormat.horizontalAlignment,userEnteredFormat.verticalAlignment,userEnteredFormat.textFormat.fontSize,userEnteredFormat.borders',
            ]],
            ['repeatCell' => [
                'range' => ['sheetId' => $sheetId, 'startRowIndex' => 0, 'endRowIndex' => 1, 'startColumnIndex' => 0, 'endColumnIndex' => $lastCol],
                'cell' => ['userEnteredFormat' => [
                    'backgroundColor' => ['red' => 0.85, 'green' => 0.85, 'blue' => 0.85],
                    'textFormat' => ['bold' => true, 'fontSize' => 9],
                ]],
                'fields' => 'userEnteredFormat.backgroundColor,userEnteredFormat.textFormat.bold,userEnteredFormat.textFormat.fontSize',
            ]],
            ['repeatCell' => [
                'range' => ['sheetId' => $sheetId, 'startRowIndex' => 1, 'endRowIndex' => $lastRow, 'startColumnIndex' => 0, 'endColumnIndex' => 1],
                'cell' => ['userEnteredFormat' => [
                    'backgroundColor' => ['red' => 0.94, 'green' => 0.94, 'blue' => 0.94],
                    'horizontalAlignment' => 'LEFT',
                    'textFormat' => ['bold' => true, 'fontSize' => 9],
                ]],
                'fields' => 'userEnteredFormat.backgroundColor,userEnteredFormat.horizontalAlignment,userEnteredFormat.textFormat.bold,userEnteredFormat.textFormat.fontSize',
            ]],
        ];

        foreach ($planing['spans'] as $span) {
            $requests[] = ['repeatCell' => [
                'range' => [
                    'sheetId' => $sheetId,
                    'startRowIndex' => $span['row'] - 1,
                    'endRowIndex' => $span['row'],
                    'startColumnIndex' => $span['col'] - 1,
                    'endColumnIndex' => $span['col'] - 1 + $span['length'],
                ],
                'cell' => ['userEnteredFormat' => [
                    'backgroundColor' => self::CHANNEL_COLORS[$span['channel']] ?? self::CHANNEL_COLORS['other'],
                ]],
                'fields' => 'userEnteredFormat.backgroundColor',
            ]];
        }

        return $requests;
    }

    /** @return array<string, mixed> */
    private static function widthRequest(int $sheetId, int $start, int $end, int $pixels): array {
        return ['updateDimensionProperties' => [
            'range' => ['sheetId' => $sheetId, 'dimension' => 'COLUMNS', 'startIndex' => $start, 'endIndex' => $end],
            'properties' => ['pixelSize' => $pixels],
            'fields' => 'pixelSize',
        ]];
    }

    private static function dateLabel(DateTimeImmutable $date): string {
        return self::DAY_NAMES[(int)$date->format('w')] . ' '
            . $date->format('j') . ' '
            . self::MONTH_NAMES[(int)$date->format('n') - 1];
    }

    /** Desplazamiento en dias respecto de $start; null si la fecha no es Y-m-d. */
    private static function offset(DateTimeImmutable $start, string $date): ?int {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false) {
            return null;
        }
        return (int)$start->diff($parsed)->format('%r%a');
    }
}
