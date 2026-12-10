<?php
declare(strict_types=1);

namespace App\Features\Panel\Domain;

use App\Core\Config;
use App\Core\Database;
use App\Core\Logger;
use PDO;
use Throwable;

/**
 * Ledger propio de reservas importadas desde la hoja del dueno.
 * Escribe SOLO `sheet_reservations`; de QloApps solo lee room_information.
 */
final class SheetReservationRepository implements SheetReservationStoreInterface {
    private ?PDO $pdo;
    private bool $ready = false;

    public function __construct(?PDO $pdo = null) {
        $this->pdo = $pdo ?? Database::getInstance()->getConnection();
    }

    public function currentState(): array {
        $this->ensureTable();
        $stmt = $this->pdo?->query(
            'SELECT reservation_id, sheet_updated_at, status, room_code, checkin, checkout, guests, total_usd, paid,
                    qlo_cart_id, qlo_order_id, sync_state
             FROM sheet_reservations'
        );
        if ($stmt === false || $stmt === null) {
            return [];
        }
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $state = [];
        foreach ($rows as $r) {
            $state[(string)$r['reservation_id']] = [
                'updated_at' => (string)$r['sheet_updated_at'],
                'status' => (string)$r['status'],
                'room_code' => (string)$r['room_code'],
                'checkin' => (string)$r['checkin'],
                'checkout' => (string)$r['checkout'],
                'guests' => (int)$r['guests'],
                'total_usd' => $r['total_usd'] !== null ? (float)$r['total_usd'] : null,
                'paid' => (int)$r['paid'],
                'qlo_cart_id' => $r['qlo_cart_id'] !== null ? (string)$r['qlo_cart_id'] : null,
                'qlo_order_id' => $r['qlo_order_id'] !== null ? (string)$r['qlo_order_id'] : null,
                'sync_state' => (string)$r['sync_state'],
            ];
        }
        return $state;
    }

    public function upsert(array $row): void {
        $this->ensureTable();
        $stmt = $this->pdo?->prepare(
            'INSERT INTO sheet_reservations
                (reservation_id, room_code, checkin, checkout, guest_name, guests, channel, status, total_usd, paid, sheet_updated_at, sync_state)
             VALUES
                (:id, :room, :checkin, :checkout, :guest, :guests, :channel, :status, :total, :paid, :updated_at, \'pending\')
             ON DUPLICATE KEY UPDATE
                room_code = VALUES(room_code), checkin = VALUES(checkin), checkout = VALUES(checkout),
                guest_name = VALUES(guest_name), guests = VALUES(guests), channel = VALUES(channel),
                status = VALUES(status), total_usd = VALUES(total_usd), paid = VALUES(paid),
                sheet_updated_at = VALUES(sheet_updated_at), last_error = NULL'
        );
        if ($stmt === false || $stmt === null) {
            throw new \RuntimeException('sheet_reservations: no se pudo preparar el upsert');
        }
        $stmt->execute([
            ':id' => $row['id'],
            ':room' => $row['room'],
            ':checkin' => $row['in'],
            ':checkout' => $row['out'],
            ':guest' => $row['guest'] ?? '',
            ':guests' => (int)($row['guests'] ?? 1),
            ':channel' => $row['channel'] ?? 'other',
            ':status' => $row['status'] ?? 'pending',
            ':total' => $row['total'] ?? null,
            ':paid' => (int)($row['paid'] ?? 0),
            ':updated_at' => $row['updated_at'] ?? date('Y-m-d H:i:s'),
        ]);
    }

    public function mark(string $reservationId, string $state, ?string $cartId = null, ?string $orderId = null, ?string $error = null): void {
        $this->ensureTable();
        $sql = 'UPDATE sheet_reservations SET sync_state = :state, last_error = :error';
        $params = [':state' => $state, ':error' => $error, ':id' => $reservationId];
        if ($cartId !== null) {
            $sql .= ', qlo_cart_id = :cart';
            $params[':cart'] = $cartId;
        }
        if ($orderId !== null) {
            $sql .= ', qlo_order_id = :order';
            $params[':order'] = $orderId;
        }
        if ($state === 'applied') {
            $sql .= ', applied_at = NOW()';
        }
        $sql .= ' WHERE reservation_id = :id';
        $stmt = $this->pdo?->prepare($sql);
        if ($stmt === false || $stmt === null) {
            throw new \RuntimeException('sheet_reservations: no se pudo preparar el update');
        }
        $stmt->execute($params);
    }

    public function resolveRoom(string $roomCode): ?array {
        $this->ensureTable();
        $hotelId = (int)Config::get('DEFAULT_HOTEL_ID', '1');
        $langId = (int)Config::get('QLOAPPS_DEFAULT_LANG_ID', '1');
        try {
            $stmt = $this->pdo?->prepare(
                "SELECT ri.id AS id_room, ri.id_product, ri.room_num,
                        COALESCE(pl.name, 'Habitacion USGAR') AS room_name
                 FROM qlo_htl_room_information ri
                 LEFT JOIN qlo_product_lang pl ON pl.id_product = ri.id_product AND pl.id_lang = :lang
                 WHERE UPPER(ri.room_num) = UPPER(:room_num) AND ri.id_hotel = :hotel
                 LIMIT 1"
            );
            if ($stmt === false || $stmt === null) {
                return null;
            }
            $stmt->execute([':lang' => $langId, ':room_num' => $roomCode, ':hotel' => $hotelId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return null;
            }
            return [
                'id_room' => (int)$row['id_room'],
                'id_product' => (int)$row['id_product'],
                'room_num' => (string)$row['room_num'],
                'room_name' => (string)$row['room_name'],
            ];
        } catch (Throwable $e) {
            Logger::error('SheetReservationRepository::resolveRoom: ' . $e->getMessage());
            return null;
        }
    }

    private function ensureTable(): void {
        if ($this->ready || $this->pdo === null) {
            return;
        }
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS sheet_reservations (
                reservation_id VARCHAR(40) NOT NULL PRIMARY KEY,
                room_code VARCHAR(20) NOT NULL,
                checkin DATE NOT NULL,
                checkout DATE NOT NULL,
                guest_name VARCHAR(190) NOT NULL,
                guests TINYINT UNSIGNED NOT NULL DEFAULT 1,
                channel VARCHAR(20) NOT NULL,
                status VARCHAR(20) NOT NULL,
                total_usd DECIMAL(10,2) NULL,
                paid TINYINT(1) NOT NULL DEFAULT 0,
                sheet_updated_at DATETIME NOT NULL,
                qlo_cart_id VARCHAR(64) NULL,
                qlo_order_id VARCHAR(64) NULL,
                sync_state VARCHAR(20) NOT NULL DEFAULT 'pending',
                last_error VARCHAR(255) NULL,
                applied_at DATETIME NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        $this->ready = true;
    }
}
