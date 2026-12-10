<?php
declare(strict_types=1);

namespace App\Features\Panel\Domain;

/**
 * Construye las filas del espejo `WEB` para reservas que ya existen en QloApps
 * pero no nacieron en el sitio ni en la hoja: OTAs (cuando el Channel Manager
 * este activo) y reservas manuales del back-office. Funcion pura.
 *
 * El cron agrega estas filas a las de SheetWebMirror; ambas comparten las
 * columnas de la pestana y el cron reescribe la hoja entera.
 */
final class SheetPmsMirror {
    /**
     * @param list<array<string, mixed>> $orders filas de QloAppAdapter::listActiveBookings()
     * @return list<list<mixed>> una fila por linea de reserva (sin cabecera)
     */
    public static function buildRows(array $orders): array {
        $rows = [];
        foreach ($orders as $order) {
            $channel = self::channel($order);
            $rate = (float)($order['conversion_rate'] ?? 0);
            $roomTotalPen = (float)($order['room_total_pen'] ?? 0);
            $notes = array_values(array_filter([
                trim((string)($order['room_num'] ?? '')) === '' ? '' : 'Hab. ' . trim((string)$order['room_num']),
                trim((string)($order['reference'] ?? '')),
                $channel === 'other' ? trim((string)($order['payment'] ?? '')) : '',
            ], static fn(string $part): bool => $part !== ''));
            $rows[] = [
                'PMS-' . (int)($order['id_order'] ?? 0) . '-' . (int)($order['id_detail'] ?? 0),
                (string)($order['room_name'] ?? ''),
                (string)($order['checkin'] ?? ''),
                (string)($order['checkout'] ?? ''),
                (string)($order['guest_name'] ?? ''),
                (int)($order['guests'] ?? 0),
                $channel,
                'confirmed',
                // total_paid_amount vive en la moneda de la orden (PEN en las
                // ordenes que crea el sitio); conversion_rate la lleva a USD.
                round($rate > 0 ? $roomTotalPen / $rate : $roomTotalPen, 2),
                1,
                (string)($order['created_at'] ?? ''),
                implode(' · ', $notes),
            ];
        }
        return $rows;
    }

    /** @param array<string, mixed> $order */
    public static function channel(array $order): string {
        $module = strtolower(trim((string)($order['module'] ?? '')));
        $haystack = $module . ' ' . strtolower(trim((string)($order['payment'] ?? '')));
        if (str_contains($haystack, 'mercadopago')) {
            return 'web';
        }
        if (str_contains($haystack, 'booking')) {
            return 'booking';
        }
        if (str_contains($haystack, 'expedia')) {
            return 'expedia';
        }
        if ($module === '' || $module === 'free' || $module === 'excel') {
            return 'direct';
        }
        return 'other';
    }
}
