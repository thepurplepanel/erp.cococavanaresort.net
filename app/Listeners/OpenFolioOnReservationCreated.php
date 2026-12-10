<?php

namespace App\Listeners;

use App\Events\ReservationCreated;
use App\Services\FolioService;

class OpenFolioOnReservationCreated
{
    public function __construct(
        private readonly FolioService $folioService,
    ) {}

    public function handle(ReservationCreated $event): void
    {
        $reservation = $event->reservation;
        $branch = $reservation->branch()->firstOrFail();

        $this->folioService->openForReservation($branch, $reservation);
    }
}
