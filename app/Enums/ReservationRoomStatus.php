<?php

namespace App\Enums;

enum ReservationRoomStatus: string
{
    case Reserved = 'reserved';
    case Assigned = 'assigned';
    case InHouse = 'in_house';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
}
