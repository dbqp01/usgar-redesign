<?php
declare(strict_types=1);

namespace App\Features\Panel\Domain;

/**
 * Construye las filas del espejo `WEB` (reservas pagadas del sitio, una fila
 * por habitacion). Funcion pura: sin BD ni red. El cron reescribe la pestana
 * entera, asi que el espejo es idempotente y nunca duplica.
 */
final class SheetWebMirror {
    public const COLUMNS = [
        'reservation_id', 'room_type', 'checkin', 'checkout', 'guest_name',
        'guests', 'channel', 'status', 'total_usd', 'paid', 'updated_at', 'notes',
    ];

    /**
     * @param list<array<string, mixed>> $bookings filas de provisional_bookings
     * @return list<list<mixed>> cabecera + una fila por habitacion
     */
    public static function buildRows(array $bookings): array {
        $rows = [self::COLUMNS];
        foreach ($bookings as $booking) {
            $guest = is_array($booking['guest_data'] ?? null) ? $booking['guest_data'] : [];
            $rooms = is_array($booking['room_data'] ?? null) ? $booking['room_data'] : [];
            if (isset($rooms['room_name'])) {
                $rooms = [$rooms]; // room_data legacy de una sola habitacion
            }
            if ($rooms === []) {
                $rooms = [[]];
            }
            $cartId = (string)($booking['cart_id'] ?? '');
            $multi = count($rooms) > 1;
            foreach ($rooms as $i => $room) {
                $room = is_array($room) ? $room : [];
                $guestCount = (int)($room['guests'] ?? ($guest['guests'] ?? 0));
                $roomTotal = (float)($room['room_total'] ?? 0);
                if ($roomTotal === 0.0 && !$multi) {
                    $roomTotal = (float)($booking['price_snapshot'] ?? 0);
                }
                $rows[] = [
                    'WEB-' . $cartId . ($multi ? '-' . ($i + 1) : ''),
                    (string)($room['room_name'] ?? ''),
                    (string)($booking['checkin'] ?? ''),
                    (string)($booking['checkout'] ?? ''),
                    (string)($guest['name'] ?? ''),
                    $guestCount,
                    'web',
                    'confirmed',
                    round($roomTotal, 2),
                    1,
                    (string)($booking['created_at'] ?? ''),
                    '',
                ];
            }
        }
        return $rows;
    }
}
