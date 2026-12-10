<?php
declare(strict_types=1);

namespace App\Features\Shared\Ports;

/**
 * Puerto de abstraccion para la interaccion con el sistema PMS (QloApps).
 */
interface PmsPortInterface {
    /** @return array<int, array<string, mixed>> */
    public function getAvailableRooms(string $checkIn, string $checkOut, int $idHotel = 1, ?int $idLang = null): array;

    /** @return array<string, array<int, int>> */
    public function getAvailabilityCalendar(string $from, string $to, int $idHotel = 1): array;

    /**
     * Reservas activas (no canceladas ni reembolsadas) con salida a partir de
     * $fromDate, una fila por linea de reserva. Por defecto excluye las
     * ordenes creadas por el sitio (source USGAR-*) y las aplicadas desde la
     * hoja (module excel): esas ya llegan al espejo WEB desde sus propias
     * fuentes. Con $includeSiteOrders = true las incluye (lo usa la pared de
     * planificacion, que necesita la habitacion fisica de cada reserva). Es
     * FAIL-LOUD: un PMS caido debe lanzar y no reescribir la hoja con un
     * espejo incompleto.
     *
     * @return list<array<string, mixed>>
     */
    public function listActiveBookings(string $fromDate, bool $includeSiteOrders = false): array;

    /**
     * Habitaciones fisicas del hotel (room_num + nombre del tipo), ordenadas
     * por numero. Es la fila izquierda de la pared de planificacion.
     *
     * @return list<array{room_num: string, room_name: string}>
     */
    public function listRooms(int $idHotel = 1): array;

    /**
     * Tasa de conversion USD -> PEN del propio PMS (qlo_currency), la unica
     * fuente coherente con el back-office: la tasa
     * fija de Config (3.80) diferia de la del CMS (3.388) y los montos PEN
     * del sitio no cuadraban con los reportes de QloApps. FAIL-SAFE: si la
     * consulta falla (PMS caido), devuelve la tasa de Config (EXCHANGE_RATE_USD_PEN)
     * para no romper la cotizacion.
     */
    public function getExchangeRatePEN(): float;
    public function createCart(int $idHotel, int $idProduct, string $checkIn, string $checkOut, int $guests = 1, float $totalPrice = 0, string $guestName = '', string $guestEmail = '', string $guestPhone = ''): string;

    /**
     * Crea un cart/booking con UNA o VARIAS habitaciones (multi-room).
     * $rooms = list<array{id_product:int, guests:int, price:float}>; $totalPrice = Σ.
     *
     * @param list<array{id_product:int, guests:int, price:float}> $rooms
     */
    public function createCartMulti(int $idHotel, array $rooms, string $checkIn, string $checkOut, string $guestName = '', string $guestEmail = '', string $guestPhone = '', float $totalPrice = 0): string;
    public function extendCartSession(string $cartId): bool;
    /** @param array<int|string,mixed>|null $roomLines */
    public function confirmOrder(
        string $cartId,
        float $totalPrice,
        string $guestName,
        string $guestEmail,
        ?int $idRoom = 1,
        string $module = 'mercadopago',
        string $paymentLabel = 'Mercado Pago (Online)',
        ?array $roomLines = null
    ): ?string;

    /**
     * Dedup del consumidor: indica si la orden con la referencia
     * externa dada (USGAR-{cartId}) YA esta confirmada en el PMS.
     * FAIL-CLOSED: si el PMS esta caido/no responde, DEBE lanzar (nunca
     * devolver false por error — el caller reintenta via outbox).
     */
    public function isOrderConfirmed(string $externalReference): bool;

    /**
     * Libera en el PMS los holds (reservas del webservice) cuyas reservas
     * locales ya no estan activas (expiradas/canceladas/fallidas): la
     * habitacion vuelve a estar disponible en el calendario del PMS.
     * Idempotente. @return int reservas liberadas
     */
    public function releaseStaleWebserviceHolds(): int;
}
