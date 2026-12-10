<?php
declare(strict_types=1);

namespace App\Features\Panel\Domain;

use App\Core\BookingStatus;
use App\Features\Shared\Ports\PmsPortInterface;
use App\Features\Shared\SheetSyncException;
use Throwable;

/**
 * Aplica el diff de la hoja IMPORT contra MySQL + QloApps.
 *
 * Reglas de seguridad (docs/specs/excel-sync.spec.md):
 *  - Solo corre con EXCEL_SYNC_ENABLED=1 (inyectado, no leido aqui).
 *  - Toda reserva confirmada bloquea inventario en QloApps: si `paid=1` se
 *    crea una orden pagada; si no, queda un hold a la espera de pago.
 *  - Una reserva ya aplicada NO se edita ni se borra: se marca `manual`.
 *  - Cancelar un hold lo libera via el cron existente; una orden pagada
 *    requiere cancelacion manual en QloApps.
 */
final class SheetReservationApplier {

    /**
     * @param list<string> $knownRooms
     */
    public function __construct(
        private readonly SheetReservationStoreInterface $store,
        private readonly PmsPortInterface $pms,
        private readonly ManualHoldStoreInterface $holds,
        private readonly array $knownRooms,
        private readonly bool $enabled,
        private readonly int $hotelId = 1,
        private readonly string $defaultEmail = 'reserva@usgarhoteles.com',
        private readonly string $defaultPhone = '000000000'
    ) {
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array{
     *   errors: list<string>,
     *   warnings: list<string>,
     *   results: list<array{id: string, action: string, result: string, message: string}>
     * }
     */
    public function apply(array $rows): array {
        if (!$this->enabled) {
            throw new SheetSyncException('EXCEL_SYNC_ENABLED=0: el apply esta apagado');
        }

        $current = $this->store->currentState();
        $report = (new ReservationSheetImport($this->knownRooms))->analyze($rows, $current);
        $results = [];

        foreach ($report['actions'] as $action) {
            $id = (string)$action['id'];
            $row = $report['rows'][$id] ?? null;
            if ($row === null) {
                continue;
            }
            try {
                $results[] = match ($action['type']) {
                    'create' => $this->applyCreate($row),
                    'update' => $this->applyUpdate($row, $current[$id] ?? []),
                    'cancel' => $this->applyCancel($row, $current[$id] ?? []),
                    default => ['id' => $id, 'action' => (string)$action['type'], 'result' => 'skipped', 'message' => 'accion desconocida'],
                };
            } catch (Throwable $e) {
                $this->safeMark($id, 'blocked', null, null, $e->getMessage());
                $results[] = ['id' => $id, 'action' => (string)$action['type'], 'result' => 'blocked', 'message' => $e->getMessage()];
            }
        }

        return [
            'errors' => $report['errors'],
            'warnings' => $report['warnings'],
            'results' => $results,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: string, action: string, result: string, message: string}
     */
    private function applyCreate(array $row): array {
        $id = (string)$row['id'];
        $this->store->upsert($row);

        if (($row['status'] ?? '') === 'cancelled') {
            $this->store->mark($id, 'cancelled');
            return $this->result($row, 'create', 'cancelled', 'cancelada en la hoja');
        }

        $prepared = $this->prepare($row);
        if (isset($prepared['error'])) {
            $this->store->mark($id, 'blocked', null, null, $prepared['error']);
            return $this->result($row, 'create', 'blocked', $prepared['error']);
        }

        $cartId = $this->pms->createCartMulti(
            $this->hotelId,
            [[
                'id_product' => (int)$prepared['id_product'],
                'guests' => (int)$prepared['guests'],
                'price' => (float)$prepared['total_pen'],
            ]],
            (string)$prepared['checkin'],
            (string)$prepared['checkout'],
            (string)$prepared['guest_name'],
            (string)$prepared['email'],
            $this->defaultPhone,
            (float)$prepared['total_pen']
        );

        if (str_starts_with($cartId, 'USGAR-')) {
            $this->store->mark($id, 'blocked', null, null, 'PMS no disponible: no se creo la reserva');
            return $this->result($row, 'create', 'blocked', 'PMS no disponible');
        }

        $holdCreated = $this->holds->create([
            'cart_id' => $cartId,
            'id_hotel' => $this->hotelId,
            'id_room_type' => (int)$prepared['id_product'],
            'guest_data' => ['name' => $prepared['guest_name'], 'email' => $prepared['email'], 'phone' => $this->defaultPhone, 'guests' => (int)$prepared['guests']],
            'room_data' => [$this->roomLine($prepared)],
            'price_snapshot' => (float)$prepared['total_usd'],
            'price_snapshot_pen' => (float)$prepared['total_pen'],
            'exchange_rate_snapshot' => (float)$prepared['rate'],
            'checkin' => (string)$prepared['checkin'],
            'checkout' => (string)$prepared['checkout'],
            'status' => BookingStatus::Pending->value,
            'expires_at' => (string)$prepared['checkout'] . ' 23:59:59',
        ]);

        if (!$holdCreated) {
            $this->store->mark($id, 'blocked', $cartId, null, 'hold local no registrado; revisar QloApps');
            return $this->result($row, 'create', 'blocked', 'hold local no registrado');
        }

        // Idempotencia: el cart id queda en el ledger ANTES de confirmar; si el
        // UPDATE posterior falla, el proximo run no crea un segundo hold.
        $this->store->mark($id, 'held', $cartId);

        if ((bool)$prepared['should_confirm']) {
            return $this->confirm($row, $cartId, $prepared, 'create');
        }

        return $this->result($row, 'create', 'held', 'hold creado; pendiente de pago');
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $current
     * @return array{id: string, action: string, result: string, message: string}
     */
    private function applyUpdate(array $row, array $current): array {
        $id = (string)$row['id'];
        $orderId = isset($current['qlo_order_id']) ? (string)$current['qlo_order_id'] : null;
        $cartId = isset($current['qlo_cart_id']) ? (string)$current['qlo_cart_id'] : null;

        if ($orderId !== null) {
            $this->store->upsert($row);
            $this->store->mark($id, 'manual', null, null, "orden QloApps {$orderId}: editar manualmente");
            return $this->result($row, 'update', 'manual', "orden QloApps {$orderId}: editar manualmente");
        }
        if ($cartId === null) {
            return $this->applyCreate($row);
        }

        $prepared = $this->prepare($row);
        if (isset($prepared['error'])) {
            $this->store->upsert($row);
            $this->store->mark($id, 'blocked', null, null, $prepared['error']);
            return $this->result($row, 'update', 'blocked', $prepared['error']);
        }

        $changed = ($current['room_code'] ?? null) !== $row['room']
            || ($current['checkin'] ?? null) !== $row['in']
            || ($current['checkout'] ?? null) !== $row['out']
            || (int)($current['guests'] ?? 0) !== $prepared['guests'];
        if ($changed) {
            $this->store->upsert($row);
            $this->store->mark($id, 'manual', null, null, 'hold existente con otras fechas/habitacion');
            return $this->result($row, 'update', 'manual', 'hold existente: cambiar fechas/habitacion requiere QloApps');
        }

        $this->store->upsert($row);
        if ((bool)$prepared['should_confirm']) {
            return $this->confirm($row, $cartId, $prepared, 'update');
        }
        $this->store->mark($id, 'held', $cartId);
        return $this->result($row, 'update', 'held', 'hold actualizado; pendiente de pago');
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $current
     * @return array{id: string, action: string, result: string, message: string}
     */
    private function applyCancel(array $row, array $current): array {
        $id = (string)$row['id'];
        $this->store->upsert($row);
        $orderId = isset($current['qlo_order_id']) ? (string)$current['qlo_order_id'] : null;
        $cartId = isset($current['qlo_cart_id']) ? (string)$current['qlo_cart_id'] : null;

        if ($orderId !== null) {
            $this->store->mark($id, 'manual', null, null, "orden QloApps {$orderId}: cancelar manualmente");
            return ['id' => $id, 'action' => 'cancel', 'result' => 'manual', 'message' => "orden QloApps {$orderId}: cancelar manualmente (no se toca qlo_*)"];
        }
        $this->store->mark($id, 'cancelled');
        if ($cartId !== null) {
            $this->holds->release($cartId);
            return ['id' => $id, 'action' => 'cancel', 'result' => 'cancelled', 'message' => 'hold liberado; el cron lo quita de QloApps'];
        }
        return ['id' => $id, 'action' => 'cancel', 'result' => 'cancelled', 'message' => 'cancelada en el ledger'];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $prepared
     * @return array{id: string, action: string, result: string, message: string}
     */
    private function confirm(array $row, string $cartId, array $prepared, string $action): array {
        $id = (string)$row['id'];
        $orderId = $this->pms->confirmOrder(
            $cartId,
            (float)$prepared['total_pen'],
            (string)$prepared['guest_name'],
            (string)$prepared['email'],
            (int)$prepared['id_room'],
            'excel',
            'Cobro directo (Excel)',
            [$this->roomLine($prepared)]
        );

        if ($orderId === null) {
            $this->store->mark($id, 'blocked', $cartId, null, 'QloApps no confirmo la orden; el hold sigue activo');
            return $this->result($row, $action, 'blocked', 'QloApps no confirmo la orden; hold activo');
        }

        $this->holds->markPaid($cartId);
        $this->store->mark($id, 'applied', $cartId, $orderId);
        return $this->result($row, $action, 'applied', "orden QloApps {$orderId}");
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function prepare(array $row): array {
        $total = (float)($row['total'] ?? 0);
        if ($total <= 0) {
            return ['error' => 'total_usd requerido para aplicar'];
        }
        $room = $this->store->resolveRoom((string)$row['room']);
        if ($room === null) {
            return ['error' => 'habitacion no existe en QloApps (room_num)'];
        }
        $rate = $this->pms->getExchangeRatePEN();
        if ($rate <= 0) {
            return ['error' => 'tipo de cambio PEN invalido'];
        }
        $guests = max(1, (int)($row['guests'] ?? 1));
        return [
            'checkin' => (string)$row['in'],
            'checkout' => (string)$row['out'],
            'guest_name' => (string)($row['guest'] ?? 'Huesped'),
            'guests' => $guests,
            'id_room' => $room['id_room'],
            'id_product' => $room['id_product'],
            'room_name' => $room['room_name'],
            'total_usd' => $total,
            'total_pen' => round($total * $rate, 2),
            'rate' => $rate,
            'email' => $this->guestEmail($row),
            'should_confirm' => ($row['status'] ?? '') === 'confirmed' && (int)($row['paid'] ?? 0) === 1,
        ];
    }

    /**
     * @param array<string, mixed> $prepared
     * @return array<string, mixed>
     */
    private function roomLine(array $prepared): array {
        return [
            'id_product' => (int)$prepared['id_product'],
            'id_room_type' => (int)$prepared['id_product'],
            'room_name' => (string)$prepared['room_name'],
            'guests' => (int)$prepared['guests'],
            'room_total' => (float)$prepared['total_pen'],
            'id_room' => (int)$prepared['id_room'],
            'quantity' => 1,
        ];
    }

    /** @param array<string, mixed> $row */
    private function guestEmail(array $row): string {
        $domain = str_contains($this->defaultEmail, '@') ? substr($this->defaultEmail, (int)strpos($this->defaultEmail, '@') + 1) : '';
        $slug = preg_replace('/[^a-z0-9]/', '', strtolower((string)$row['id'])) ?: 'reserva';
        return $domain !== '' ? "reservas+{$slug}@{$domain}" : $this->defaultEmail;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: string, action: string, result: string, message: string}
     */
    private function result(array $row, string $action, string $result, string $message): array {
        return ['id' => (string)$row['id'], 'action' => $action, 'result' => $result, 'message' => $message];
    }

    private function safeMark(string $id, string $state, ?string $cartId, ?string $orderId, string $error): void {
        try {
            $this->store->mark($id, $state, $cartId, $orderId, $error);
        } catch (Throwable) {
            // el reporte ya lleva el error; no enmascararlo con uno de ledger
        }
    }
}
