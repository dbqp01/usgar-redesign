<?php
declare(strict_types=1);

namespace App\Features\Panel\Domain;

/** Hold local que QloAppAdapter::confirmOrder exige para crear la orden. */
interface ManualHoldStoreInterface {

    /** @param array<string, mixed> $data */
    public function create(array $data): bool;

    public function markPaid(string $cartId): bool;

    /** Marca el hold como fallido; el cron libera la reserva del webservice. */
    public function release(string $cartId): bool;
}
