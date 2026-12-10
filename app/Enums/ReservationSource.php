<?php

namespace App\Enums;

enum ReservationSource: string
{
    case WalkIn = 'walk_in';
    case Phone = 'phone';
    case Website = 'website';
    case Ota = 'ota';
    case Agent = 'agent';
    case Corporate = 'corporate';
}
