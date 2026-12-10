<?php
declare(strict_types=1);

namespace App\Test\Unit\Features\Panel;

use App\Features\Panel\Domain\SheetPmsMirror;
use PHPUnit\Framework\TestCase;

class SheetPmsMirrorTest extends TestCase {

    private static function order(array $overrides = []): array {
        return $overrides + [
            'id_order' => 512,
            'id_detail' => 74,
            'reference' => 'ABC123XYZ',
            'module' => 'qlocmconnector',
            'payment' => 'Booking.com',
            'room_name' => 'Habitación Doble Superior',
            'room_num' => '102',
            'checkin' => '2027-03-01',
            'checkout' => '2027-03-04',
            'guest_name' => 'Lucía Torres',
            'guests' => 2,
            'room_total_pen' => 1120.0,
            'conversion_rate' => 3.5,
            'created_at' => '2026-12-10 09:00:00',
        ];
    }

    public function testMapeaUnaReservaOtaConTotalConvertidoAUsd(): void {
        $rows = SheetPmsMirror::buildRows([self::order()]);

        $this->assertCount(1, $rows);
        $this->assertSame([
            'PMS-512-74',
            'Habitación Doble Superior',
            '2027-03-01',
            '2027-03-04',
            'Lucía Torres',
            2,
            'booking',
            'confirmed',
            320.0,
            1,
            '2026-12-10 09:00:00',
            'Hab. 102 · ABC123XYZ',
        ], $rows[0]);
    }

    public function testSinOrdenesNoHayFilas(): void {
        $this->assertSame([], SheetPmsMirror::buildRows([]));
    }

    public function testCanalExpediaYOtroConPagoEnLasNotas(): void {
        $rows = SheetPmsMirror::buildRows([
            self::order(['module' => 'qlocmconnector', 'payment' => 'Expedia Collect']),
            self::order(['module' => 'qlocmconnector', 'payment' => 'Airbnb']),
        ]);

        $this->assertSame('expedia', $rows[0][6]);
        $this->assertSame('other', $rows[1][6]);
        $this->assertSame('Hab. 102 · ABC123XYZ · Airbnb', $rows[1][11]);
    }

    public function testReservaManualDelBackOfficeEsDirecta(): void {
        $rows = SheetPmsMirror::buildRows([self::order(['module' => '', 'payment' => 'Cash'])]);

        $this->assertSame('direct', $rows[0][6]);
    }

    public function testSinTasaElTotalNoSeDivide(): void {
        $rows = SheetPmsMirror::buildRows([self::order(['conversion_rate' => 0])]);

        $this->assertSame(1120.0, $rows[0][8]);
    }
}
