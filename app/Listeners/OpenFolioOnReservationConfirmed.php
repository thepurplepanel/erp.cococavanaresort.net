<?php

namespace App\Listeners;

use App\Events\ReservationConfirmed;
use App\Services\FolioService;

class OpenFolioOnReservationConfirmed
{
    public function __construct(
        private readonly FolioService $folioService,
    ) {}

    public function handle(ReservationConfirmed $event): void
    {
        $reservation = $event->reservation;
        $branch = $reservation->branch()->firstOrFail();

        $this->folioService->openForReservation($branch, $reservation);
    }
}
