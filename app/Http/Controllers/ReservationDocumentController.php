<?php

namespace App\Http\Controllers;

use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Enums\ReservationStatus;
use App\Models\Branch;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\View\View;

class ReservationDocumentController extends Controller
{
    public function confirmation(Reservation $reservation): View
    {
        $branch = $this->currentBranch();
        $reservation = $branch->reservations()
            ->with([
                'guest:id,first_name,last_name,email,phone',
                'company:id,name',
                'rooms.room:id,name,number',
                'rooms.ratePlan:id,name',
                'folios.payments',
            ])
            ->findOrFail($reservation->getKey());

        abort_unless(in_array($reservation->status, [
            ReservationStatus::Confirmed,
            ReservationStatus::CheckedIn,
            ReservationStatus::CheckedOut,
        ], true), 404);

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

    private function currentBranch(): Branch
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $branch = $user->currentBranch()->first();

        abort_unless($branch instanceof Branch, 403);

        return $branch;
    }
}
