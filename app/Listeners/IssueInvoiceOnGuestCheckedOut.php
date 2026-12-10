<?php

namespace App\Listeners;

use App\Events\GuestCheckedOut;
use App\Services\FolioService;
use App\Services\InvoiceService;

class IssueInvoiceOnGuestCheckedOut
{
    public function __construct(
        private readonly FolioService $folioService,
        private readonly InvoiceService $invoiceService,
    ) {}

    public function handle(GuestCheckedOut $event): void
    {
        $reservation = $event->reservation;
        $branch = $reservation->branch()->firstOrFail();
        $folio = $this->folioService->prepareForCheckOut($branch, $reservation);

        $closedFolio = $this->folioService->close($branch, $folio);

        $this->invoiceService->issue($branch, $closedFolio);
    }
}
