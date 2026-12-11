<?php

namespace App\Services;

use App\Enums\FolioStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Branch;
use App\Models\Folio;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentService
{
    public function __construct(private AccountingBilling $accounting) {}

    public function record(
        Branch $branch,
        Folio $folio,
        int $paymentMethodId,
        int $amount,
        PaymentType $type,
        ?string $reference,
        ?User $actor,
    ): Payment {
        if ($amount < 1) {
            throw ValidationException::withMessages([
                'amount' => 'Enter an amount greater than zero.',
            ]);
        }

        $this->assertBranchMember($branch, $actor);

        return DB::transaction(function () use ($branch, $folio, $paymentMethodId, $amount, $type, $reference, $actor): Payment {
            Branch::query()->lockForUpdate()->findOrFail($branch->getKey());
            $lockedFolio = $branch->folios()->lockForUpdate()->findOrFail($folio->getKey());

            if ($lockedFolio->status === FolioStatus::Void) {
                throw ValidationException::withMessages([
                    'folio' => 'Payments cannot be recorded on a void folio.',
                ]);
            }

            $paymentMethod = $branch->paymentMethods()
                ->where('is_active', true)
                ->lockForUpdate()
                ->findOrFail($paymentMethodId);

            if ($type === PaymentType::Refund) {
                $received = (int) $lockedFolio->payments()
                    ->where('status', PaymentStatus::Completed->value)
                    ->whereIn('type', [PaymentType::Payment->value, PaymentType::Deposit->value])
                    ->sum('amount');
                $refunded = (int) $lockedFolio->payments()
                    ->where('status', PaymentStatus::Completed->value)
                    ->where('type', PaymentType::Refund->value)
                    ->sum('amount');

                if ($amount > $received - $refunded) {
                    throw ValidationException::withMessages([
                        'amount' => 'A refund cannot exceed the amount received.',
                    ]);
                }
            }

            $accountId = $this->accounting->paymentAccount($branch, $lockedFolio, $paymentMethod->getKey());
            $payment = $branch->payments()->create([
                'folio_id' => $lockedFolio->getKey(),
                'payment_method_id' => $paymentMethod->getKey(),
                'type' => $type,
                'amount' => $amount,
                'status' => PaymentStatus::Completed,
                'reference' => $reference,
                'paid_at' => now($branch->timezone),
                'created_by' => $actor?->getKey(),
                'accounting_account_id' => $accountId,
            ]);
            $this->accounting->paymentChanged($branch, $lockedFolio, $payment, false, $actor);

            return $payment;
        }, attempts: 3);
    }

    public function void(Branch $branch, Payment $payment, string $reason, ?User $actor): Payment
    {
        if (trim($reason) === '' || mb_strlen($reason) > 255) {
            throw ValidationException::withMessages([
                'reason' => 'Provide a reason of 255 characters or fewer for voiding this payment.',
            ]);
        }

        $this->assertBranchMember($branch, $actor);

        return DB::transaction(function () use ($branch, $payment, $reason, $actor): Payment {
            Branch::query()->lockForUpdate()->findOrFail($branch->getKey());
            $folio = $branch->folios()->lockForUpdate()->findOrFail($payment->folio_id);
            $lockedPayment = $branch->payments()
                ->where('folio_id', $folio->getKey())
                ->lockForUpdate()
                ->findOrFail($payment->getKey());

            if ($lockedPayment->status === PaymentStatus::Voided) {
                return $lockedPayment;
            }

            if ($lockedPayment->status !== PaymentStatus::Completed) {
                throw ValidationException::withMessages([
                    'payment' => 'Only completed payments can be voided.',
                ]);
            }

            if (in_array($lockedPayment->type, [PaymentType::Payment, PaymentType::Deposit], true)) {
                $received = (int) $folio->payments()
                    ->where('status', PaymentStatus::Completed->value)
                    ->whereIn('type', [PaymentType::Payment->value, PaymentType::Deposit->value])
                    ->sum('amount');
                $refunded = (int) $folio->payments()
                    ->where('status', PaymentStatus::Completed->value)
                    ->where('type', PaymentType::Refund->value)
                    ->sum('amount');

                if ($received - $lockedPayment->amount < $refunded) {
                    throw ValidationException::withMessages([
                        'payment' => 'This payment cannot be voided while completed refunds depend on it.',
                    ]);
                }
            }

            $lockedPayment->forceFill([
                'status' => PaymentStatus::Voided,
                'voided_at' => now($branch->timezone),
                'voided_by' => $actor?->getKey(),
                'void_reason' => $reason,
            ])->save();
            $this->accounting->paymentChanged($branch, $folio, $lockedPayment, true, $actor);

            return $lockedPayment;
        }, attempts: 3);
    }

    private function assertBranchMember(Branch $branch, ?User $actor): void
    {
        if ($actor !== null && ! $branch->users()->whereKey($actor->getKey())->exists()) {
            throw new AuthorizationException('You are not assigned to this branch.');
        }
    }
}
