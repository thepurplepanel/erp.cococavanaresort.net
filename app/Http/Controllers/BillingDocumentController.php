<?php

namespace App\Http\Controllers;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Branch;
use App\Models\Folio;
use App\Models\FolioItem;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use Illuminate\View\View;

class BillingDocumentController extends Controller
{
    public function statement(Folio $folio): View
    {
        $branch = $this->currentBranch();
        $folio = $branch->folios()
            ->with([
                'reservation.guest',
                'guest',
                'company',
                'items' => fn ($query) => $query->orderBy('posted_on')->orderBy('id'),
                'payments.paymentMethod',
            ])
            ->findOrFail($folio->getKey());

        $items = $folio->items->whereNull('voided_at');
        $payments = $folio->payments->where('status', PaymentStatus::Completed);
        $chargeTotal = (int) $items->sum(
            fn (FolioItem $item): int => $item->amount + $item->tax_amount + $item->service_amount,
        );
        $receivedAmount = (int) $payments
            ->whereIn('type', [PaymentType::Payment, PaymentType::Deposit])
            ->sum('amount');
        $refundedAmount = (int) $payments
            ->where('type', PaymentType::Refund)
            ->sum('amount');

        return view('pages.billing.documents.statement', [
            'branch' => $branch,
            'folio' => $folio,
            'items' => $items,
            'payments' => $payments,
            'chargeTotal' => $chargeTotal,
            'receivedAmount' => $receivedAmount,
            'refundedAmount' => $refundedAmount,
            'balanceDue' => $chargeTotal - $receivedAmount + $refundedAmount,
        ]);
    }

    public function invoice(Invoice $invoice): View
    {
        $branch = $this->currentBranch();
        $invoice = $branch->invoices()
            ->with([
                'folio.guest',
                'folio.company',
                'folio.reservation.guest',
                'folio.payments',
                'items',
            ])
            ->findOrFail($invoice->getKey());

        abort_unless($invoice->status !== InvoiceStatus::Draft, 404);

        $payments = $invoice->folio->payments->where('status', PaymentStatus::Completed);
        $receivedAmount = (int) $payments
            ->whereIn('type', [PaymentType::Payment, PaymentType::Deposit])
            ->sum('amount');
        $refundedAmount = (int) $payments
            ->where('type', PaymentType::Refund)
            ->sum('amount');

        return view('pages.billing.documents.invoice', [
            'branch' => $branch,
            'invoice' => $invoice,
            'paidAmount' => $receivedAmount - $refundedAmount,
            'balanceDue' => $invoice->total - $receivedAmount + $refundedAmount,
        ]);
    }

    public function receipt(Payment $payment): View
    {
        $branch = $this->currentBranch();
        $payment = $branch->payments()
            ->with([
                'paymentMethod',
                'folio.guest',
                'folio.company',
                'folio.reservation.guest',
            ])
            ->findOrFail($payment->getKey());

        abort_unless(
            $payment->status === PaymentStatus::Completed
                && in_array($payment->type, [PaymentType::Payment, PaymentType::Deposit, PaymentType::Refund], true),
            404,
        );

        return view('pages.billing.documents.receipt', [
            'branch' => $branch,
            'payment' => $payment,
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
