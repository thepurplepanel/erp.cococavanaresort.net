<?php

namespace App\Listeners;

use App\Events\GuestCheckedIn;
use App\Services\FolioService;

class PrepareFolioOnGuestCheckedIn
{
    public function __construct(
        private readonly FolioService $folioService,
    ) {}

    public function handle(GuestCheckedIn $event): void
    {
        $reservation = $event->reservation;
        $branch = $reservation->branch()->firstOrFail();

        $this->folioService->prepareForCheckIn($branch, $reservation);
    }
}
