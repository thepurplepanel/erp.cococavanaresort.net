<?php

namespace Database\Factories;

use App\Models\Folio;
use App\Models\Payment;
use App\Models\PaymentMethod;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'folio_id' => Folio::factory(),
            'payment_method_id' => PaymentMethod::factory(),
            'type' => 'payment',
            'amount' => 5_000,
            'status' => 'completed',
            'reference' => null,
            'gateway' => null,
            'gateway_ref' => null,
            'paid_at' => now(),
            'voided_at' => null,
            'voided_by' => null,
            'created_by' => null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Payment $payment): void {
            $folio = Folio::query()->findOrFail($payment->folio_id);
            $paymentMethod = PaymentMethod::query()->findOrFail($payment->payment_method_id);
            $paymentMethod->forceFill(['branch_id' => $folio->branch_id])->save();
            $payment->branch_id = $folio->branch_id;
        });
    }
}
