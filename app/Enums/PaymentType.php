<?php

namespace App\Enums;

enum PaymentType: string
{
    case Payment = 'payment';
    case Deposit = 'deposit';
    case Refund = 'refund';
}
