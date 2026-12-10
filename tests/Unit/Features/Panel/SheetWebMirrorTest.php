<?php
declare(strict_types=1);

namespace App\Test\Unit\Features\Panel;

use App\Features\Panel\Domain\SheetWebMirror;
use PHPUnit\Framework\TestCase;

class SheetWebMirrorTest extends TestCase {

    private static function booking(array $overrides = []): array {
        return $overrides + [
            'cart_id' => '900',
            'checkin' => '2027-02-01',
            'checkout' => '2027-02-03',
            'price_snapshot' => 240.0,
            'created_at' => '2026-12-10 10:00:00',
            'guest_data' => ['name' => 'Ana Quispe', 'guests' => 2],
            'room_data' => [[
                'room_name' => 'Habitación Doble Superior',
                'guests' => 2,
                'room_total' => 240.0,
            ]],
        ];
    }

    public function testCabeceraYContratoDeDoceColumnas(): void {
        $rows = SheetWebMirror::buildRows([]);

        $this->assertSame([SheetWebMirror::COLUMNS], $rows);
        $this->assertCount(12, SheetWebMirror::COLUMNS);
        $this->assertSame('room_type', SheetWebMirror::COLUMNS[1]);
    }

    public function testReservaDeUnaHabitacionSeMapea(): void {
        $rows = SheetWebMirror::buildRows([self::booking()]);

        $this->assertCount(2, $rows);
        $this->assertSame([
            'WEB-900',
            'Habitación Doble Superior',
            '2027-02-01',
            '2027-02-03',
            'Ana Quispe',
            2,
            'web',
            'confirmed',
            240.0,
            1,
            '2026-12-10 10:00:00',
            '',
        ], $rows[1]);
    }

    public function testMultiHabitacionSufijaElIdPorLinea(): void {
        $booking = self::booking(['room_data' => [
            ['room_name' => 'Doble', 'guests' => 2, 'room_total' => 180.0],
            ['room_name' => 'Matrimonial', 'guests' => 1, 'room_total' => 90.0],
        ]]);

        $rows = SheetWebMirror::buildRows([$booking]);

        $this->assertCount(3, $rows);
        $this->assertSame('WEB-900-1', $rows[1][0]);
        $this->assertSame('WEB-900-2', $rows[2][0]);
        $this->assertSame(90.0, $rows[2][8]);
    }

    public function testRoomDataLegacyYFallbackAlTotalDeLaReserva(): void {
        $booking = self::booking([
            'room_data' => ['room_name' => 'Doble', 'guests' => 2],
        ]);

        $rows = SheetWebMirror::buildRows([$booking]);

        $this->assertCount(2, $rows);
        $this->assertSame('WEB-900', $rows[1][0]);
        $this->assertSame(240.0, $rows[1][8]);
    }
}
