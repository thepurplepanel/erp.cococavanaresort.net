<?php

namespace App\Enums;

enum RoomNightStatus: string
{
    case Held = 'held';
    case Occupied = 'occupied';
    case Blocked = 'blocked';
}
