<?php

namespace App\Http\Controllers;

use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Enums\ReservationStatus;
use App\Models\Branch;
use App\Models\Quotation;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\View\View;

class ReservationDocumentController extends Controller
{
    public function quotation(Quotation $quotation): View
    {
        $branch = $this->currentBranch();
        $quotation = $branch->quotations()->findOrFail($quotation->getKey());

        return view('pages.reservations.documents.quotation', compact('branch', 'quotation'));
    }

    public function confirmation(Reservation $reservation): View
    {
        $branch = $this->currentBranch();
        $reservation = $this->findPrintableReservation($branch, $reservation, [
            'guest:id,first_name,last_name,email,phone',
            'company:id,name',
            'rooms.room:id,name,number',
            'rooms.ratePlan:id,name',
            'folios.payments',
        ]);

        $payments = $reservation->folios
            ->flatMap(fn ($folio) => $folio->payments)
            ->where('status', PaymentStatus::Completed);
        $receivedAmount = (int) $payments
            ->whereIn('type', [PaymentType::Payment, PaymentType::Deposit])
            ->sum('amount');
        $refundedAmount = (int) $payments
            ->where('type', PaymentType::Refund)
            ->sum('amount');

        return view('pages.reservations.documents.confirmation', [
            'branch' => $branch,
            'reservation' => $reservation,
            'paidAmount' => $receivedAmount - $refundedAmount,
            'balanceDue' => $reservation->total_amount - $receivedAmount + $refundedAmount,
        ]);
    }

    public function registration(Reservation $reservation): View
    {
        $branch = $this->currentBranch();
        $reservation = $this->findPrintableReservation($branch, $reservation, [
            'guest:id,first_name,last_name,email,phone',
            'company:id,name',
            'rooms.room:id,name,number',
            'rooms.ratePlan:id,name',
            'rooms.guests:id,first_name,last_name',
        ]);
        $registeredGuests = $reservation->rooms
            ->flatMap(fn ($room) => $room->guests)
            ->unique('id')
            ->values();

        return view('pages.reservations.documents.registration', [
            'branch' => $branch,
            'reservation' => $reservation,
            'registeredGuests' => $registeredGuests,
        ]);
    }

    /**
     * @param  array<int, string>  $relations
     */
    private function findPrintableReservation(Branch $branch, Reservation $reservation, array $relations): Reservation
    {
        $reservation = $branch->reservations()
            ->with($relations)
            ->findOrFail($reservation->getKey());

        abort_unless(in_array($reservation->status, [
            ReservationStatus::Confirmed,
            ReservationStatus::CheckedIn,
            ReservationStatus::CheckedOut,
        ], true), 404);

        return $reservation;
    }

    private function currentBranch(): Branch
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $branch = $user->currentBranch()->first();

        abort_unless($branch instanceof Branch, 403);

        return $branch;
    }
}
