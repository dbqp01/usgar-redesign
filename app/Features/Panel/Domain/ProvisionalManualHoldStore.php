<?php
declare(strict_types=1);

namespace App\Features\Panel\Domain;

use App\Core\BookingStatus;
use App\Features\Booking\Domain\ProvisionalBookingRepository;

/** Adapta el hold web existente (provisional_bookings) al sync de la hoja. */
final class ProvisionalManualHoldStore implements ManualHoldStoreInterface {
    public function __construct(private readonly ProvisionalBookingRepository $repository) {
    }

    public function create(array $data): bool {
        return $this->repository->create($data);
    }

    public function markPaid(string $cartId): bool {
        return $this->repository->updateStatus($cartId, BookingStatus::Paid->value);
    }

    public function release(string $cartId): bool {
        // failed es la transicion permitida para un hold sin dinero;
        // releaseStaleWebserviceHolds lo libera en el siguiente cron.
        return $this->repository->updateStatus($cartId, BookingStatus::Failed->value);
    }
}
