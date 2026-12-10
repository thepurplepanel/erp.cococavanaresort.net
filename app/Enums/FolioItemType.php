<?php

namespace App\Enums;

enum FolioItemType: string
{
    case Charge = 'charge';
    case Adjustment = 'adjustment';
    case Reversal = 'reversal';
}
