<?php

namespace App\Services;

use App\Enums\FolioStatus;
use App\Enums\NightAuditStatus;
use App\Enums\ReservationStayType;
use App\Enums\RoomNightStatus;
use App\Models\Branch;
use App\Models\NightAudit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Throwable;

class NightAuditService
{
    public function __construct(
        private readonly FolioService $folioService,
        private readonly ReportSnapshotService $reportSnapshotService,
    ) {}

    public function run(Branch $branch, CarbonImmutable $businessDate, ?User $actor): NightAudit
    {
        if ($actor !== null && ! $branch->users()->whereKey($actor->getKey())->exists()) {
            throw new AuthorizationException('You are not assigned to this branch.');
        }

        $businessDate = $businessDate->startOfDay();
        $date = $businessDate->toDateString();

        try {
            return DB::transaction(function () use ($branch, $businessDate, $date, $actor): NightAudit {
                $lockedBranch = Branch::query()->lockForUpdate()->findOrFail($branch->getKey());
                $audit = $lockedBranch->nightAudits()
                    ->whereDate('business_date', $date)
                    ->lockForUpdate()
                    ->first();

                if ($audit?->status === NightAuditStatus::Completed) {
                    return $audit;
                }

                if ($audit === null) {
                    $audit = $lockedBranch->nightAudits()->create([
                        'business_date' => $date,
                        'status' => NightAuditStatus::Running,
                        'run_by' => $actor?->getKey(),
                        'started_at' => now($lockedBranch->timezone),
                    ]);
                } else {
                    $audit->forceFill([
                        'status' => NightAuditStatus::Running,
                        'run_by' => $actor?->getKey(),
                        'started_at' => now($lockedBranch->timezone),
                        'completed_at' => null,
                    ])->save();
                }

                $roomNights = $lockedBranch->roomNights()
                    ->whereDate('stay_date', $businessDate->toDateString())
                    ->where('status', RoomNightStatus::Occupied->value)
                    ->whereHas('reservationRoom', function ($query): void {
                        $query->where('stay_type', ReservationStayType::Night->value)
                            ->whereHas('reservation', fn ($query) => $query->where('status', 'checked_in'));
                    })
                    ->with(['reservationRoom.reservation', 'reservationRoom.room'])
                    ->orderBy('id')
                    ->get();

                foreach ($roomNights as $roomNight) {
                    $reservation = $roomNight->reservationRoom->reservation;
                    $folio = $lockedBranch->folios()
                        ->where('reservation_id', $reservation->getKey())
                        ->first();

                    if ($folio === null) {
                        $folio = $this->folioService->openForReservation($lockedBranch, $reservation);
                    }

                    if ($folio->status !== FolioStatus::Open) {
                        continue;
                    }

                    $this->folioService->postRoomNightCharge($lockedBranch, $folio, $roomNight, 'night_audit', $actor);
                }

                $this->reportSnapshotService->capture($lockedBranch, $businessDate);

                $audit->forceFill([
                    'status' => NightAuditStatus::Completed,
                    'completed_at' => now($lockedBranch->timezone),
                ])->save();

                return $audit;
            }, attempts: 3);
        } catch (Throwable $exception) {
            $audit = $branch->nightAudits()->firstOrCreate(
                ['business_date' => $date],
                [
                    'status' => NightAuditStatus::Failed,
                    'run_by' => $actor?->getKey(),
                    'started_at' => now($branch->timezone),
                ],
            );

            if ($audit->status !== NightAuditStatus::Completed) {
                $audit->forceFill([
                    'status' => NightAuditStatus::Failed,
                    'completed_at' => null,
                ])->save();
            }

            throw $exception;
        }
    }
}
