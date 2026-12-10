@extends('layouts.document')

@section('title', 'Registration Form')
@section('back-url', route('reservations'))
@section('back-label', 'Back to reservations')

@section('document')
    @php
        $guestListLineCount = max(14, $registeredGuests->count());
    @endphp

    <div class="mb-4 flex flex-wrap items-start justify-between gap-4">
        <div class="flex flex-col gap-1">
            <p class="text-xs font-semibold tracking-[0.16em] text-brand">CONFIRMED BOOKING</p>
            <h1 class="text-xl font-semibold tracking-tight text-ink">Registration Form</h1>
            <p class="font-mono text-sm font-semibold tracking-[0.08em] text-ink">{{ $reservation->code }}</p>
        </div>
        <div class="text-right text-xs">
            <p class="text-xs font-semibold tracking-wide text-muted">BOOKING STATUS</p>
            <p class="mt-1 font-semibold capitalize text-ink">{{ str_replace('_', ' ', $reservation->status->value) }}</p>
        </div>
    </div>

    <section class="document-keep-together mb-3">
        <h2 class="mb-1 text-base font-semibold text-ink">Booking Details</h2>
        <div class="grid grid-cols-3 gap-x-3 gap-y-1 rounded-xl border border-border p-2 text-[10px]">
            <div>
                <p class="text-[9px] font-semibold tracking-wide text-muted">GUEST NAME</p>
                <p class="mt-0.5 font-medium text-ink">{{ $reservation->guest->first_name }} {{ $reservation->guest->last_name }}</p>
            </div>
            @if ($reservation->company)
                <div>
                    <p class="text-[9px] font-semibold tracking-wide text-muted">COMPANY</p>
                    <p class="mt-0.5 font-medium text-ink">{{ $reservation->company->name }}</p>
                </div>
            @endif
            <div>
                <p class="text-[9px] font-semibold tracking-wide text-muted">CHECK IN</p>
                <p class="mt-0.5 text-ink">{{ $reservation->check_in->format('F j, Y') }}</p>
            </div>
            <div>
                <p class="text-[9px] font-semibold tracking-wide text-muted">CHECK OUT</p>
                <p class="mt-0.5 text-ink">{{ $reservation->check_out->format('F j, Y') }}</p>
            </div>
            <div>
                <p class="text-[9px] font-semibold tracking-wide text-muted">NUMBER OF GUESTS</p>
                <p class="mt-0.5 text-ink">{{ $reservation->adults }} Adults, {{ $reservation->children }} Kids</p>
            </div>
            <div>
                <p class="text-[9px] font-semibold tracking-wide text-muted">BOOKED THROUGH</p>
                <p class="mt-0.5 capitalize text-ink">{{ str_replace('_', ' ', $reservation->source->value) }}</p>
            </div>
            <div @class(['col-span-3' => $reservation->company])>
                <p class="text-[9px] font-semibold tracking-wide text-muted">ROOM(S)</p>
                <p class="mt-0.5 text-ink">
                    @forelse ($reservation->rooms as $reservationRoom)
                        @if ($reservationRoom->room?->number && $reservationRoom->room?->name)
                            {{ $reservationRoom->room->number }} · {{ $reservationRoom->room->name }}
                        @else
                            {{ $reservationRoom->room?->number ?: $reservationRoom->room?->name ?: 'Room' }}
                        @endif
                        @if ($reservationRoom->ratePlan)
                            <span class="text-muted">({{ $reservationRoom->ratePlan->name }})</span>
                        @endif
                        @unless ($loop->last)
                            <span class="text-muted">, </span>
                        @endunless
                    @empty
                        Room details unavailable
                    @endforelse
                </p>
            </div>
        </div>
    </section>

    <section class="mb-3">
        <h2 class="mb-1 text-base font-semibold text-ink">Guest List</h2>
        <div class="grid grid-cols-2 gap-x-5 gap-y-0.5">
            @for ($guestIndex = 0; $guestIndex < $guestListLineCount; $guestIndex++)
                @php($registeredGuest = $registeredGuests->get($guestIndex))
                <div class="flex min-h-4 items-end gap-2 border-b border-border px-1 pb-0.5 text-[10px]">
                    <span class="text-muted">{{ $guestIndex + 1 }}.</span>
                    @if ($registeredGuest)
                        <span class="font-medium text-ink">{{ $registeredGuest->first_name }} {{ $registeredGuest->last_name }}</span>
                    @endif
                </div>
            @endfor
        </div>
    </section>

    <section class="mb-3">
        <h2 class="mb-1 text-base font-semibold text-ink">Terms and Conditions</h2>
        <p class="mb-1 text-[10px] font-semibold text-muted">Please read and understand the following house rules and policies:</p>
        <div class="grid grid-cols-2 gap-3 text-[10px] leading-[1.2]">
            <ol class="list-decimal space-y-0.5 pl-4">
                <li class="document-keep-together">
                    <p class="font-semibold text-ink">Pool Rules</p>
                    <ul class="mt-0.5 list-disc space-y-0 pl-4 text-ink">
                        <li>Pool hours are 7:00 AM to 8:30 PM. Proper swimming attire and safety precautions are required. The resort is not liable for pool-area accidents or injuries.</li>
                    </ul>
                </li>
                <li class="document-keep-together">
                    <p class="font-semibold text-ink">Office Hours</p>
                    <ul class="mt-0.5 list-disc space-y-0 pl-4 text-ink">
                        <li>Reception office hours are from 7:00 AM to 5:00 PM only.</li>
                    </ul>
                </li>
                <li class="document-keep-together">
                    <p class="font-semibold text-ink">Check-in and Check-out Policy</p>
                    <ul class="mt-0.5 list-disc space-y-0 pl-4 text-ink">
                        <li>Check-in is at 2:00 PM and check-out is at 11:00 AM. Late check-out is subject to availability and additional charges.</li>
                    </ul>
                </li>
                <li class="document-keep-together">
                    <p class="font-semibold text-ink">Property Care and Damages</p>
                    <ul class="mt-0.5 list-disc space-y-0 pl-4 text-ink">
                        <li>Do not write on, draw on, or mark resort property, or rearrange furniture without permission.</li>
                        <li>Damage to facilities, furniture, linens, or equipment is charged at the original replacement cost.</li>
                        <li>Lost room keys cost ₱500. Missing towels, linens, or room items are charged accordingly.</li>
                    </ul>
                </li>
            </ol>
            <ol start="5" class="list-decimal space-y-0.5 pl-4">
                <li class="document-keep-together">
                    <p class="font-semibold text-ink">Liability Disclaimer</p>
                    <ul class="mt-0.5 list-disc space-y-0 pl-4 text-ink">
                        <li>The resort is not responsible for lost belongings. Secure valuables and do not leave them unattended in common areas.</li>
                    </ul>
                </li>
                <li class="document-keep-together">
                    <p class="font-semibold text-ink">Smoking Policy</p>
                    <ul class="mt-0.5 list-disc space-y-0 pl-4 text-ink">
                        <li>Smoking is allowed only in the designated downstairs area. Smoking in rooms incurs a cleaning penalty.</li>
                    </ul>
                </li>
                <li class="document-keep-together">
                    <p class="font-semibold text-ink">No Pets Policy</p>
                    <ul class="mt-0.5 list-disc space-y-0 pl-4 text-ink">
                        <li>Pets are not allowed inside the resort premises.</li>
                    </ul>
                </li>
                <li class="document-keep-together">
                    <p class="font-semibold text-ink">Guest Conduct</p>
                    <ul class="mt-0.5 list-disc space-y-0 pl-4 text-ink">
                        <li>Quiet hours are 10:00 PM to 6:00 AM. The resort may refuse entry or remove guests who violate policies, disturb others, or engage in illegal activities without refund.</li>
                    </ul>
                </li>
            </ol>
        </div>
        <p class="mt-1 text-[10px] font-semibold leading-[1.2] text-ink">
            By signing below, I confirm that I have read, understood, and agreed to follow all resort rules and policies.
        </p>
    </section>

    <section class="document-keep-together flex justify-end pt-1">
        <div class="w-full max-w-sm text-center">
            <div class="h-5 border-b border-ink"></div>
            <p class="mt-1 text-[10px] text-muted">Signature Over Printed Name</p>
        </div>
    </section>
@endsection
