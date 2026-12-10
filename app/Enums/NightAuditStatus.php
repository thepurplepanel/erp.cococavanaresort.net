<?php

namespace App\Enums;

enum NightAuditStatus: string
{
    case Running = 'running';
    case Completed = 'completed';
    case Failed = 'failed';
}
