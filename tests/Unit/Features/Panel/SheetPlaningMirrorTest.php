<?php
declare(strict_types=1);

namespace App\Test\Unit\Features\Panel;

use App\Features\Panel\Domain\SheetPlaningMirror;
use PHPUnit\Framework\TestCase;

final class SheetPlaningMirrorTest extends TestCase {
    /** @return list<array{room_num: string, room_name: string}> */
    private static function rooms(): array {
        return [
            ['room_num' => '101', 'room_name' => 'Doble'],
            ['room_num' => '102', 'room_name' => 'Doble'],
            ['room_num' => 'KILLA', 'room_name' => 'Suite'],
        ];
    }

    public function testBuildPaintsEachNightOnItsRoomRow(): void {
        $planing = SheetPlaningMirror::build(self::rooms(), [[
            'room_num' => '101', 'checkin' => '2026-12-10', 'checkout' => '2026-12-12',
            'guest_name' => 'Ana Pérez', 'guests' => 2,
            'module' => 'mercadopago', 'payment' => 'Mercado Pago (Online)',
        ]], '2026-12-10', 5);

        self::assertSame('ROOMS', $planing['rows'][0][0]);
        self::assertSame('jue 10 dic', $planing['rows'][0][1]);
        self::assertSame('sáb 12 dic', $planing['rows'][0][3]);
        self::assertSame('101 · Doble', $planing['rows'][1][0]);
        // El texto va en la primera noche y desborda sobre las demas (como en
        // la Hoja1); el dia de checkout queda libre.
        self::assertSame('Ana Pérez x2 · Web', $planing['rows'][1][1]);
        self::assertSame('', $planing['rows'][1][2]);
        self::assertSame('', $planing['rows'][1][3]);
        self::assertSame(
            [['row' => 2, 'col' => 1, 'length' => 2, 'channel' => 'web']],
            $planing['spans']
        );
    }

    public function testBookingSpanIsClippedToTheWindow(): void {
        $planing = SheetPlaningMirror::build(self::rooms(), [
            ['room_num' => '101', 'checkin' => '2026-12-08', 'checkout' => '2026-12-11',
             'guest_name' => 'Luis', 'guests' => 1, 'module' => 'qlocmconnector', 'payment' => 'Booking.com'],
            ['room_num' => '102', 'checkin' => '2026-12-12', 'checkout' => '2026-12-14',
             'guest_name' => 'Eva', 'guests' => 2, 'module' => 'free', 'payment' => ''],
        ], '2026-12-10', 3);

        // Solo la noche del 10 cae dentro de la ventana.
        self::assertSame(
            [['row' => 2, 'col' => 1, 'length' => 1, 'channel' => 'booking']],
            [$planing['spans'][0]]
        );
        self::assertSame('Luis x1 · Booking', $planing['rows'][1][1]);
        // Solo la noche del 12 cae dentro de la ventana (10, 11, 12).
        self::assertSame(
            [['row' => 3, 'col' => 3, 'length' => 1, 'channel' => 'direct']],
            [$planing['spans'][1]]
        );
        self::assertSame('Eva x2 · Directo', $planing['rows'][2][3]);
    }

    public function testRoomsWithoutBookingsStayEmptyAndUnknownRoomsAreSkipped(): void {
        $planing = SheetPlaningMirror::build(self::rooms(), [[
            'room_num' => '999', 'checkin' => '2026-12-10', 'checkout' => '2026-12-11',
            'guest_name' => 'Nadie', 'guests' => 1,
        ]], '2026-12-10', 3);

        self::assertSame([], $planing['spans']);
        self::assertSame(['KILLA · Suite', '', '', ''], $planing['rows'][3]);
    }

    public function testStayOutsideTheWindowIsIgnored(): void {
        $planing = SheetPlaningMirror::build(self::rooms(), [[
            'room_num' => '101', 'checkin' => '2026-12-01', 'checkout' => '2026-12-05',
            'guest_name' => 'Pasado', 'guests' => 1,
        ]], '2026-12-10', 3);

        self::assertSame([], $planing['spans']);
        self::assertSame(['101 · Doble', '', '', ''], $planing['rows'][1]);
    }

    public function testFormatRequestsFreezeHeaderAndPaintTheChannel(): void {
        $planing = SheetPlaningMirror::build(self::rooms(), [[
            'room_num' => '101', 'checkin' => '2026-12-10', 'checkout' => '2026-12-12',
            'guest_name' => 'Ana', 'guests' => 2, 'module' => 'mercadopago', 'payment' => '',
        ]], '2026-12-10', 5);
        $requests = SheetPlaningMirror::formatRequests(42, $planing);

        self::assertCount(6 + count($planing['spans']), $requests);
        $grid = $requests[0]['updateSheetProperties'];
        self::assertSame(42, $grid['properties']['sheetId']);
        self::assertSame(1, $grid['properties']['gridProperties']['frozenRowCount']);
        self::assertSame(1, $grid['properties']['gridProperties']['frozenColumnCount']);
        self::assertTrue($grid['properties']['gridProperties']['hideGridlines']);
        self::assertGreaterThanOrEqual($planing['days'] + 2, $grid['properties']['gridProperties']['columnCount']);

        $span = $requests[6]['repeatCell'];
        self::assertSame(
            ['sheetId' => 42, 'startRowIndex' => 1, 'endRowIndex' => 2, 'startColumnIndex' => 0, 'endColumnIndex' => 2],
            $span['range']
        );
        self::assertSame(SheetPlaningMirror::CHANNEL_COLORS['web'], $span['cell']['userEnteredFormat']['backgroundColor']);
    }
}
