<?php
declare(strict_types=1);

namespace App\Test\Unit\Features\Panel;

use App\Features\Panel\Domain\ManualHoldStoreInterface;
use App\Features\Panel\Domain\SheetReservationApplier;
use App\Features\Panel\Domain\SheetReservationStoreInterface;
use App\Features\Shared\Ports\PmsPortInterface;
use App\Features\Shared\SheetSyncException;
use PHPUnit\Framework\TestCase;

class SheetReservationApplierTest extends TestCase {

    private const ROOMS = ['101', '102'];

    private static function row(array $overrides = []): array {
        return $overrides + [
            'reservation_id' => 'WEB-1001',
            'room_code' => '101',
            'checkin' => '2026-12-18',
            'checkout' => '2026-12-20',
            'guest_name' => 'Ana Quispe',
            'guests' => 2,
            'channel' => 'web',
            'status' => 'confirmed',
            'total_usd' => 190.0,
            'paid' => 1,
            'updated_at' => '2026-12-09 10:00:00',
            'notes' => '',
        ];
    }

    private static function current(array $overrides = []): array {
        return $overrides + [
            'updated_at' => '2026-12-08 09:00:00',
            'status' => 'confirmed',
            'room_code' => '101',
            'checkin' => '2026-12-18',
            'checkout' => '2026-12-20',
            'guests' => 2,
            'total_usd' => 190.0,
            'paid' => 1,
            'qlo_cart_id' => null,
            'qlo_order_id' => null,
            'sync_state' => 'held',
        ];
    }

    private function applier(FakeStore $store, FakePms $pms, FakeHolds $holds, bool $enabled = true): SheetReservationApplier {
        return new SheetReservationApplier($store, $pms, $holds, self::ROOMS, $enabled, 1, 'reserva@usgarhoteles.com', '999');
    }

    public function testConfirmadaPagadaCreaHoldYOrden(): void {
        $store = new FakeStore();
        $pms = new FakePms();
        $holds = new FakeHolds();

        $report = $this->applier($store, $pms, $holds)->apply([self::row()]);

        $this->assertSame([], $report['errors']);
        $this->assertSame('applied', $report['results'][0]['result']);
        $this->assertSame('665', (string)round($pms->confirmedTotal ?? 0)); // 190 * 3.5
        $this->assertCount(1, $holds->created);
        $this->assertSame('555', $holds->paid[0]);
        $this->assertSame('applied', $store->marks[count($store->marks) - 1]['state']);
    }

    public function testConfirmadaSinPagarQuedaEnHold(): void {
        $store = new FakeStore();
        $pms = new FakePms();
        $holds = new FakeHolds();

        $report = $this->applier($store, $pms, $holds)->apply([self::row(['paid' => 0])]);

        $this->assertSame('held', $report['results'][0]['result']);
        $this->assertNull($pms->confirmedTotal);
        $this->assertCount(1, $holds->created);
        $this->assertSame('held', $store->marks[count($store->marks) - 1]['state']);
    }

    public function testHabitacionDesconocidaBloqueaSinPms(): void {
        $store = new FakeStore();
        $pms = new FakePms();
        $holds = new FakeHolds();

        $report = $this->applier($store, $pms, $holds)->apply([self::row(['room_code' => '999'])]);

        $this->assertStringContainsString("room_code '999' no existe", $report['errors'][0]);
        $this->assertSame([], $report['results'], 'La fila se rechaza antes de tocar el PMS');
        $this->assertSame([], $pms->cartCalls);
        $this->assertSame([], $holds->created);
    }

    public function testReservaAplicadaNoSeEdita(): void {
        $store = new FakeStore();
        $store->state = ['WEB-1001' => self::current(['qlo_order_id' => '900', 'qlo_cart_id' => '555'])];
        $pms = new FakePms();
        $holds = new FakeHolds();

        $report = $this->applier($store, $pms, $holds)->apply([self::row()]);

        $this->assertSame('manual', $report['results'][0]['result']);
        $this->assertSame([], $pms->cartCalls);
        $this->assertSame([], $holds->created);
    }

    public function testCancelarHoldLoLibera(): void {
        $store = new FakeStore();
        $store->state = ['WEB-1001' => self::current(['qlo_cart_id' => '555', 'sync_state' => 'held'])];
        $pms = new FakePms();
        $holds = new FakeHolds();

        $report = $this->applier($store, $pms, $holds)->apply([self::row(['status' => 'cancelled', 'updated_at' => '2026-12-09 11:00:00'])]);

        $this->assertSame('cancelled', $report['results'][0]['result']);
        $this->assertSame(['555'], $holds->released);
    }

    public function testCancelarOrdenPagadaEsManual(): void {
        $store = new FakeStore();
        $store->state = ['WEB-1001' => self::current(['qlo_order_id' => '900', 'qlo_cart_id' => '555', 'sync_state' => 'applied'])];
        $pms = new FakePms();
        $holds = new FakeHolds();

        $report = $this->applier($store, $pms, $holds)->apply([self::row(['status' => 'cancelled', 'updated_at' => '2026-12-09 11:00:00'])]);

        $this->assertSame('manual', $report['results'][0]['result']);
        $this->assertSame([], $holds->released);
    }

    public function testPagoPosteriorConfirmaElHoldExistente(): void {
        $store = new FakeStore();
        $store->state = ['WEB-1001' => self::current(['paid' => 0, 'qlo_cart_id' => '555'])];
        $pms = new FakePms();
        $holds = new FakeHolds();

        $report = $this->applier($store, $pms, $holds)->apply([self::row(['updated_at' => '2026-12-09 11:00:00'])]);

        $this->assertSame('applied', $report['results'][0]['result']);
        $this->assertSame([], $pms->cartCalls, 'No crea un segundo hold');
        $this->assertSame('555', $pms->confirmedCart);
        $this->assertSame(['555'], $holds->paid);
    }

    public function testCambioDeFechasConHoldEsManual(): void {
        $store = new FakeStore();
        $store->state = ['WEB-1001' => self::current(['qlo_cart_id' => '555'])];
        $pms = new FakePms();
        $holds = new FakeHolds();

        $report = $this->applier($store, $pms, $holds)->apply([
            self::row(['checkin' => '2026-12-17', 'updated_at' => '2026-12-09 11:00:00']),
        ]);

        $this->assertSame('manual', $report['results'][0]['result']);
        $this->assertNull($pms->confirmedTotal);
    }

    public function testPmsCaidoConFallbackLocalBloquea(): void {
        $store = new FakeStore();
        $pms = new FakePms();
        $pms->cartId = 'USGAR-abc123';
        $holds = new FakeHolds();

        $report = $this->applier($store, $pms, $holds)->apply([self::row()]);

        $this->assertSame('blocked', $report['results'][0]['result']);
        $this->assertSame([], $holds->created);
        $this->assertNull($pms->confirmedTotal);
    }

    public function testFlagApagadoLanza(): void {
        $this->expectException(SheetSyncException::class);

        $this->applier(new FakeStore(), new FakePms(), new FakeHolds(), false)->apply([self::row()]);
    }
}

final class FakeStore implements SheetReservationStoreInterface {
    /** @var array<string, array<string, mixed>> */
    public array $state = [];
    /** @var list<array<string, mixed>> */
    public array $upserts = [];
    /** @var list<array<string, mixed>> */
    public array $marks = [];
    /** @var array<string, array{id_room: int, id_product: int, room_num: string, room_name: string}> */
    public array $rooms = [
        '101' => ['id_room' => 11, 'id_product' => 1, 'room_num' => '101', 'room_name' => 'Doble'],
        '102' => ['id_room' => 12, 'id_product' => 1, 'room_num' => '102', 'room_name' => 'Doble'],
    ];

    public function currentState(): array {
        return $this->state;
    }

    public function upsert(array $row): void {
        $this->upserts[] = $row;
    }

    public function mark(string $reservationId, string $state, ?string $cartId = null, ?string $orderId = null, ?string $error = null): void {
        $this->marks[] = ['id' => $reservationId, 'state' => $state, 'cart' => $cartId, 'order' => $orderId, 'error' => $error];
    }

    public function resolveRoom(string $roomCode): ?array {
        return $this->rooms[$roomCode] ?? null;
    }
}

final class FakeHolds implements ManualHoldStoreInterface {
    /** @var list<array<string, mixed>> */
    public array $created = [];
    /** @var list<string> */
    public array $paid = [];
    /** @var list<string> */
    public array $released = [];

    public function create(array $data): bool {
        $this->created[] = $data;
        return true;
    }

    public function markPaid(string $cartId): bool {
        $this->paid[] = $cartId;
        return true;
    }

    public function release(string $cartId): bool {
        $this->released[] = $cartId;
        return true;
    }
}

final class FakePms implements PmsPortInterface {
    /** @var list<array<string, mixed>> */
    public array $cartCalls = [];
    public string $cartId = '555';
    public ?string $orderId = '900';
    public float $rate = 3.5;
    public ?float $confirmedTotal = null;
    public ?string $confirmedCart = null;

    public function getAvailableRooms(string $checkIn, string $checkOut, int $idHotel = 1, ?int $idLang = null): array {
        return [];
    }

    public function getAvailabilityCalendar(string $from, string $to, int $idHotel = 1): array {
        return [];
    }

    public function listActiveBookings(string $fromDate, bool $includeSiteOrders = false): array {
        return [];
    }

    public function listRooms(int $idHotel = 1): array {
        return [];
    }

    public function getExchangeRatePEN(): float {
        return $this->rate;
    }

    public function createCart(int $idHotel, int $idProduct, string $checkIn, string $checkOut, int $guests = 1, float $totalPrice = 0, string $guestName = '', string $guestEmail = '', string $guestPhone = ''): string {
        return $this->cartId;
    }

    public function createCartMulti(int $idHotel, array $rooms, string $checkIn, string $checkOut, string $guestName = '', string $guestEmail = '', string $guestPhone = '', float $totalPrice = 0): string {
        $this->cartCalls[] = ['rooms' => $rooms, 'checkin' => $checkIn, 'total' => $totalPrice];
        return $this->cartId;
    }

    public function extendCartSession(string $cartId): bool {
        return true;
    }

    public function confirmOrder(string $cartId, float $totalPrice, string $guestName, string $guestEmail, ?int $idRoom = 1, string $module = 'mercadopago', string $paymentLabel = 'Mercado Pago (Online)', ?array $roomLines = null): ?string {
        $this->confirmedTotal = $totalPrice;
        $this->confirmedCart = $cartId;
        return $this->orderId;
    }

    public function isOrderConfirmed(string $externalReference): bool {
        return false;
    }

    public function releaseStaleWebserviceHolds(): int {
        return 0;
    }
}
