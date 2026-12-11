<?php

namespace App\Services;

use App\Models\Branch;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ReportSnapshotService
{
    public function capture(Branch $branch, CarbonImmutable $date): void
    {
        if ($date->toDateString() !== now($branch->timezone)->toDateString()) {
            return;
        }

        $dateString = $date->toDateString();
        $occupied = $branch->roomNights()
            ->whereDate('stay_date', $dateString)
            ->where('status', 'occupied')
            ->whereHas('reservationRoom', fn ($query) => $query
                ->where('stay_type', 'night')
                ->whereHas('reservation', fn ($query) => $query->where('status', 'checked_in')))
            ->pluck('room_id')
            ->unique()
            ->flip();
        $manualBlocks = $branch->roomBlocks()
            ->whereNull('reservation_room_id')
            ->where(function ($query) use ($date): void {
                $query->where(fn ($query) => $query->whereDate('block_date', $date->toDateString())->where('period', 'pm'))
                    ->orWhere(fn ($query) => $query->whereDate('block_date', $date->addDay()->toDateString())->where('period', 'am'));
            })
            ->pluck('room_id')
            ->unique()
            ->flip();

        $sellable = 0;
        $occupiedSellable = 0;
        $occupiedUnavailable = 0;
        $unavailable = [
            'out_of_order_rooms' => 0,
            'blocked_rooms' => 0,
            'inactive_rooms' => 0,
            'day_only_rooms' => 0,
            'manual_blocked_rooms' => 0,
        ];

        foreach ($branch->rooms()->get(['id', 'is_active', 'status', 'stay_types']) as $room) {
            $isOccupied = $occupied->has($room->id);
            $reason = match (true) {
                ! $room->is_active => 'inactive_rooms',
                $room->status === 'out_of_order' => 'out_of_order_rooms',
                $room->status === 'blocked' => 'blocked_rooms',
                $room->stay_types === 'day' => 'day_only_rooms',
                $manualBlocks->has($room->id) => 'manual_blocked_rooms',
                default => null,
            };

            if ($reason === null) {
                $sellable++;
                $occupiedSellable += (int) $isOccupied;
            } else {
                $unavailable[$reason]++;
                if ($isOccupied) {
                    $occupiedUnavailable++;
                }
            }
        }

        DB::table('report_occupancy_snapshots')->insert(array_merge($unavailable, [
            'branch_id' => $branch->getKey(),
            'business_date' => $dateString,
            'sellable_rooms' => $sellable,
            'occupied_rooms' => $occupiedSellable,
            'unavailable_occupied_rooms' => $occupiedUnavailable,
            'captured_at' => now(),
        ]));
    }
}
