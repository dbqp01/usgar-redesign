<?php
declare(strict_types=1);

namespace App\Test\Unit\Features\Panel;

use App\Features\Panel\Domain\ReservationSheetImport;
use PHPUnit\Framework\TestCase;

class ReservationSheetImportTest extends TestCase {

    private const ROOMS = ['101', '102', '103', '211', 'KILLA', 'INTY'];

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
            'paid' => '1',
            'updated_at' => '2026-12-09 10:00:00',
            'notes' => '',
        ];
    }

    public function testFilaValidaSeProponeComoCreate(): void {
        $report = (new ReservationSheetImport(self::ROOMS))->analyze([self::row()]);

        $this->assertSame([], $report['errors']);
        $this->assertSame(1, $report['accepted']);
        $this->assertSame([['type' => 'create', 'id' => 'WEB-1001', 'room' => '101']], $report['actions']);
    }

    public function testRoomCodeAceptaEtiquetaDeLaHoja(): void {
        $this->assertSame('101', ReservationSheetImport::normalizeRoomCode('101 DWB/TWB', self::ROOMS));
        $this->assertSame('211', ReservationSheetImport::normalizeRoomCode('Dto NINA 211', self::ROOMS));
        $this->assertSame('KILLA', ReservationSheetImport::normalizeRoomCode('killa dwb', self::ROOMS));
        $this->assertNull(ReservationSheetImport::normalizeRoomCode('999', self::ROOMS));
    }

    public function testHabitacionDesconocidaRechazaLaFila(): void {
        $report = (new ReservationSheetImport(self::ROOMS))->analyze([self::row(['room_code' => '999'])]);

        $this->assertCount(1, $report['errors']);
        $this->assertStringContainsString("room_code '999' no existe", $report['errors'][0]);
        $this->assertSame([], $report['actions']);
    }

    public function testCheckoutInvertidoRechazaLaFila(): void {
        $report = (new ReservationSheetImport(self::ROOMS))->analyze([
            self::row(['checkin' => '2026-12-25', 'checkout' => '2026-12-20']),
        ]);

        $this->assertStringContainsString('checkout <= checkin', $report['errors'][0]);
        $this->assertSame(0, $report['accepted']);
    }

    public function testIdRepetidoRechazaLaSegundaFila(): void {
        $report = (new ReservationSheetImport(self::ROOMS))->analyze([
            self::row(),
            self::row(['room_code' => '102']),
        ]);

        $this->assertStringContainsString('reservation_id repetido', $report['errors'][0]);
        $this->assertCount(1, $report['actions']);
    }

    public function testSolapeBloqueaAmbasReservas(): void {
        $report = (new ReservationSheetImport(self::ROOMS))->analyze([
            self::row(),
            self::row(['reservation_id' => 'MAN-2001', 'checkin' => '2026-12-19', 'checkout' => '2026-12-21']),
        ]);

        $this->assertStringContainsString('Solape 101', $report['errors'][0]);
        $this->assertSame([], $report['actions'], 'Ninguna de las dos se aplica');
        $this->assertSame(0, $report['accepted']);
    }

    public function testUpdatedAtMasNuevoActualizaYMasViejoSeOmite(): void {
        $import = new ReservationSheetImport(self::ROOMS);

        $fresh = $import->analyze(
            [self::row(['updated_at' => '2026-12-09 11:00:00'])],
            ['WEB-1001' => ['updated_at' => '2026-12-09 10:00:00', 'status' => 'confirmed']]
        );
        $this->assertSame('update', $fresh['actions'][0]['type']);

        $stale = $import->analyze(
            [self::row(['updated_at' => '2026-12-09 09:00:00'])],
            ['WEB-1001' => ['updated_at' => '2026-12-09 10:00:00', 'status' => 'confirmed']]
        );
        $this->assertSame([], $stale['actions']);
        $this->assertCount(1, $stale['skipped']);
    }

    public function testCanceladaProponeCancelYNoSolapa(): void {
        $report = (new ReservationSheetImport(self::ROOMS))->analyze(
            [
                self::row(),
                self::row(['reservation_id' => 'CAN-1', 'checkin' => '2026-12-19', 'checkout' => '2026-12-21', 'status' => 'cancelled']),
            ],
            ['CAN-1' => ['updated_at' => '2026-12-01 10:00:00', 'status' => 'confirmed']]
        );

        $this->assertSame([], $report['errors']);
        $this->assertContains(['type' => 'cancel', 'id' => 'CAN-1', 'room' => '101'], $report['actions']);
    }

    public function testNormalizaFechasTipoFechaYPaidBooleano(): void {
        // 45658 = 2025-01-01 y 45660 = 2025-01-03 en la epoca de Excel/Sheets.
        $report = (new ReservationSheetImport(self::ROOMS))->analyze([
            self::row([
                'checkin' => 45658,
                'checkout' => '45660',
                'paid' => true,
                'updated_at' => 45658.5,
            ]),
        ]);

        $this->assertSame([], $report['errors']);
        $this->assertSame(1, $report['accepted']);
    }

    public function testCanceladaSinRegistroPrevioNoSeAplica(): void {
        $report = (new ReservationSheetImport(self::ROOMS))->analyze(
            [self::row(['status' => 'cancelled'])]
        );

        $this->assertSame([], $report['actions']);
        $this->assertStringContainsString('Cancelada sin registro previo', $report['warnings'][0]);
    }

    public function testReservaDeBdAusenteEnLaHojaSoloAvisa(): void {
        $report = (new ReservationSheetImport(self::ROOMS))->analyze(
            [],
            ['GONE-9' => ['updated_at' => '2026-12-01 10:00:00', 'status' => 'confirmed']]
        );

        $this->assertStringContainsString('En BD y no en la hoja: GONE-9', $report['warnings'][0]);
        $this->assertStringContainsString('no se borra', $report['warnings'][0]);
        $this->assertSame([], $report['actions']);
    }

    public function testPaidCeroYUpdatedAtVacio(): void {
        $import = new ReservationSheetImport(self::ROOMS);

        $ok = $import->analyze([self::row(['paid' => 0])]);
        $this->assertSame([], $ok['errors']);

        $bad = $import->analyze([self::row(['updated_at' => '']), self::row(['reservation_id' => 'WEB-2'])]);
        $this->assertStringContainsString('updated_at invalido', $bad['errors'][0]);
    }
}
