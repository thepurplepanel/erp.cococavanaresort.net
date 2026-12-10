<?php

namespace App\Enums;

enum FolioType: string
{
    case Guest = 'guest';
    case Company = 'company';
    case CityLedger = 'city_ledger';
}
