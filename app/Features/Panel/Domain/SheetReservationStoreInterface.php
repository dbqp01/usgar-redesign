<?php
declare(strict_types=1);

namespace App\Features\Panel\Domain;

/**
 * Persistencia del ledger de reservas importadas desde la hoja.
 * El ledger es la fuente de idempotencia: reservation_id + estado + ids PMS.
 */
interface SheetReservationStoreInterface {

    /**
     * Estado actual por reservation_id, en el formato que consume
     * ReservationSheetImport::analyze().
     *
     * @return array<string, array{updated_at: string, status: string, room_code: string, checkin: string, checkout: string, guests: int, total_usd: float|null, paid: int, qlo_cart_id?: string|null, qlo_order_id?: string|null, sync_state?: string}>
     */
    public function currentState(): array;

    /**
     * Inserta o actualiza los datos de la hoja sin tocar los ids de PMS.
     *
     * @param array<string, mixed> $row fila validada del import
     */
    public function upsert(array $row): void;

    /**
     * Cambia el estado de sincronizacion y, opcionalmente, los ids de PMS.
     *
     * @param string $state pending|held|applied|cancelled|manual|blocked
     */
    public function mark(string $reservationId, string $state, ?string $cartId = null, ?string $orderId = null, ?string $error = null): void;

    /**
     * Resuelve la habitacion fisica de la hoja contra QloApps.
     *
     * @return array{id_room: int, id_product: int, room_num: string, room_name: string}|null
     */
    public function resolveRoom(string $roomCode): ?array;
}
