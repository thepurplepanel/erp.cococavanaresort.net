<?php

use App\Http\Controllers\AccountingReportController;
use App\Http\Controllers\BillingDocumentController;
use App\Http\Controllers\HrReportController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ReservationDocumentController;
use App\Http\Middleware\SetCurrentBranch;
use App\Models\Message;
use App\Models\User;
use App\Notifications\NewDirectMessageNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::redirect('/', 'dashboard');

Route::middleware(['auth', SetCurrentBranch::class])->group(function () {
    Route::livewire('/dashboard', 'pages::dashboard')->name('dashboard');
    Route::livewire('/setup', 'pages::setup')->name('setup');
    Route::livewire('/account', 'pages::account.index')->name('account');
    Route::livewire('/account/edit', 'pages::account.form')->name('account.edit');
    Route::livewire('/messages', 'pages::messages')->name('messages');
    Route::livewire('/branches/create', 'pages::branches.form')->middleware('can:branches.manage')->name('branches.create');
    Route::livewire('/branches/organization/edit', 'pages::branches.organization.form')->middleware('can:organizations.manage')->name('branches.organization.edit');
    Route::livewire('/branches/{branch}/edit', 'pages::branches.form')->middleware('can:branches.manage')->name('branches.edit');
    Route::livewire('/branches', 'pages::branches.index')->middleware('can:branches.view')->name('branches');
    Route::livewire('/reservations/create', 'pages::reservations.form')->middleware('can:reservations.manage')->name('reservations.create');
    Route::livewire('/reservations/quotations', 'pages::reservations.quotations')->middleware('can:reservations.manage')->name('reservations.quotations');
    Route::get('/reservations/quotations/{quotation}/print', [ReservationDocumentController::class, 'quotation'])
        ->middleware('can:reservations.manage')
        ->name('reservations.quotations.print');
    Route::livewire('/reservations/{reservation}/edit', 'pages::reservations.form')->middleware('can:reservations.manage')->name('reservations.edit');
    Route::get('/reservations/{reservation}/registration', [ReservationDocumentController::class, 'registration'])
        ->middleware('can:reservations.view')
        ->name('reservations.registration');
    Route::get('/reservations/{reservation}/confirmation', [ReservationDocumentController::class, 'confirmation'])
        ->middleware('can:reservations.view')
        ->name('reservations.confirmation');
    Route::livewire('/reservations/availability', 'pages::reservations.availability')->middleware('can:reservations.view')->name('reservations.availability');
    Route::livewire('/reservations', 'pages::reservations.index')->middleware('can:reservations.view')->name('reservations');
    Route::livewire('/guests/create', 'pages::guests.form')->middleware('can:guests.manage')->name('guests.create');
    Route::livewire('/guests/{guest}/edit', 'pages::guests.form')->middleware('can:guests.manage')->name('guests.edit');
    Route::livewire('/guests', 'pages::guests.index')->middleware('can:guests.view')->name('guests');
    Route::livewire('/companies/create', 'pages::companies.form')->middleware('can:companies.manage')->name('companies.create');
    Route::livewire('/companies/{company}/edit', 'pages::companies.form')->middleware('can:companies.manage')->name('companies.edit');
    Route::livewire('/companies', 'pages::companies.index')->middleware('can:companies.view')->name('companies');
    Route::livewire('/rooms/create', 'pages::rooms.form')->middleware('can:rooms.manage')->name('rooms.create');
    Route::livewire('/rooms/{room}/edit', 'pages::rooms.form')->middleware('can:rooms.manage')->name('rooms.edit');
    Route::livewire('/rooms/categories', 'pages::rooms.categories.index')->middleware('can:rooms.view')->name('rooms.categories');
    Route::livewire('/rooms/categories/create', 'pages::rooms.categories.form')->middleware('can:rooms.manage')->name('rooms.categories.create');
    Route::livewire('/rooms/categories/{roomType}/edit', 'pages::rooms.categories.form')->middleware('can:rooms.manage')->name('rooms.categories.edit');
    Route::livewire('/rooms/amenities', 'pages::rooms.amenities.index')->middleware('can:rooms.view')->name('rooms.amenities');
    Route::livewire('/rooms/amenities/create', 'pages::rooms.amenities.form')->middleware('can:rooms.manage')->name('rooms.amenities.create');
    Route::livewire('/rooms/amenities/{amenity}/edit', 'pages::rooms.amenities.form')->middleware('can:rooms.manage')->name('rooms.amenities.edit');
    Route::livewire('/rooms', 'pages::rooms.index')->middleware('can:rooms.view')->name('rooms');
    Route::livewire('/rates/create', 'pages::rates.form')->middleware('can:rates.manage')->name('rates.seasonal-rates.create');
    Route::livewire('/rates/{rate}/edit', 'pages::rates.form')->middleware('can:rates.manage')->name('rates.seasonal-rates.edit');
    Route::livewire('/rates/rate-plans', 'pages::rates.rate-plans.index')->middleware('can:rates.view')->name('rates.rate-plans');
    Route::livewire('/rates/rate-plans/create', 'pages::rates.rate-plans.form')->middleware('can:rates.manage')->name('rates.rate-plans.create');
    Route::livewire('/rates/rate-plans/{ratePlan}/edit', 'pages::rates.rate-plans.form')->middleware('can:rates.manage')->name('rates.rate-plans.edit');
    Route::livewire('/rates/cancellation-policies', 'pages::rates.cancellation-policies.index')->middleware('can:rates.view')->name('rates.cancellation-policies');
    Route::livewire('/rates/cancellation-policies/create', 'pages::rates.cancellation-policies.form')->middleware('can:rates.manage')->name('rates.cancellation-policies.create');
    Route::livewire('/rates/cancellation-policies/{cancellationPolicy}/edit', 'pages::rates.cancellation-policies.form')->middleware('can:rates.manage')->name('rates.cancellation-policies.edit');
    Route::livewire('/rates/seasonal-rates', 'pages::rates.seasonal-rates.index')->middleware('can:rates.view')->name('rates.seasonal-rates');
    Route::livewire('/rates/stay-restrictions', 'pages::rates.stay-restrictions.index')->middleware('can:rates.view')->name('rates.stay-restrictions');
    Route::livewire('/rates/stay-restrictions/create', 'pages::rates.stay-restrictions.form')->middleware('can:rates.manage')->name('rates.stay-restrictions.create');
    Route::livewire('/rates/stay-restrictions/{rateRestriction}/edit', 'pages::rates.stay-restrictions.form')->middleware('can:rates.manage')->name('rates.stay-restrictions.edit');
    Route::livewire('/rates/promotions', 'pages::rates.promotions.index')->middleware('can:rates.view')->name('rates.promotions');
    Route::livewire('/rates/promotions/create', 'pages::rates.promotions.form')->middleware('can:rates.manage')->name('rates.promotions.create');
    Route::livewire('/rates/promotions/{promoCode}/edit', 'pages::rates.promotions.form')->middleware('can:rates.manage')->name('rates.promotions.edit');
    Route::livewire('/rates/taxes-service-charges', 'pages::rates.taxes-service-charges.index')->middleware('can:rates.view')->name('rates.taxes-service-charges');
    Route::livewire('/rates/taxes-service-charges/create', 'pages::rates.taxes-service-charges.form')->middleware('can:rates.manage')->name('rates.taxes-service-charges.create');
    Route::livewire('/rates/taxes-service-charges/{taxRule}/edit', 'pages::rates.taxes-service-charges.form')->middleware('can:rates.manage')->name('rates.taxes-service-charges.edit');
    Route::livewire('/rates', 'pages::rates.index')->middleware('can:rates.view')->name('rates');
    Route::livewire('/billing/folios/{folio}', 'pages::billing.folios.show')->middleware('can:billing.view')->name('billing.folios.show');
    Route::get('/billing/folios/{folio}/statement', [BillingDocumentController::class, 'statement'])
        ->middleware('can:billing.view')
        ->name('billing.folios.statement');
    Route::get('/billing/invoices/{invoice}', [BillingDocumentController::class, 'invoice'])
        ->middleware('can:billing.view')
        ->name('billing.invoices.show');
    Route::get('/billing/payments/{payment}/receipt', [BillingDocumentController::class, 'receipt'])
        ->middleware('can:billing.view')
        ->name('billing.payments.receipt');
    Route::livewire('/billing/payment-methods/create', 'pages::billing.payment-methods.form')->middleware('can:billing.manage')->name('billing.payment-methods.create');
    Route::livewire('/billing/payment-methods/{paymentMethod}/edit', 'pages::billing.payment-methods.form')->middleware('can:billing.manage')->name('billing.payment-methods.edit');
    Route::livewire('/billing/payment-methods', 'pages::billing.payment-methods.index')->middleware('can:billing.manage')->name('billing.payment-methods');
    Route::livewire('/billing', 'pages::billing.index')->middleware('can:billing.view')->name('billing');
    Route::livewire('/night-audits', 'pages::night-audits.index')->middleware('can:night-audits.view')->name('night-audits');
    Route::livewire('/reports', 'pages::reports')->name('reports');
    Route::get('/reports/export', [ReportController::class, 'export'])->name('reports.export');
    Route::get('/reports/print', [ReportController::class, 'print'])->name('reports.print');
    Route::livewire('/accounting', 'pages::accounting')->middleware('can:accounting.view')->name('accounting');
    Route::livewire('/accounting/accounts/create', 'pages::accounting.form')->middleware(['can:accounting.view', 'can:accounting.manage'])->name('accounting.accounts.create');
    Route::livewire('/accounting/accounts/{account}/edit', 'pages::accounting.form')->whereNumber('account')->middleware(['can:accounting.view', 'can:accounting.manage'])->name('accounting.accounts.edit');
    Route::livewire('/accounting/journal', 'pages::accounting')->middleware('can:accounting.view')->name('accounting.journal');
    Route::livewire('/accounting/approvals', 'pages::accounting')->middleware('can:accounting.view')->name('accounting.approvals');
    Route::livewire('/accounting/reconciliation', 'pages::accounting')->middleware('can:accounting.view')->name('accounting.reconciliation');
    Route::livewire('/accounting/statements', 'pages::accounting')->middleware('can:accounting.view')->name('accounting.statements');
    Route::livewire('/accounting/periods', 'pages::accounting')->middleware('can:accounting.view')->name('accounting.periods');
    Route::get('/accounting/export', [AccountingReportController::class, 'export'])->middleware('can:accounting.view')->name('accounting.export');
    Route::get('/accounting/print', [AccountingReportController::class, 'print'])->middleware('can:accounting.view')->name('accounting.print');
    Route::livewire('/hr/employees/create', 'pages::hr.employees.form')->middleware(['can:hr.employees.view', 'can:hr.employees.manage'])->name('hr.employees.create');
    Route::livewire('/hr/employees/{employee}/edit', 'pages::hr.employees.form')->whereNumber('employee')->middleware(['can:hr.employees.view', 'can:hr.employees.manage'])->name('hr.employees.edit');
    Route::livewire('/hr/employees/{employee}/employment', 'pages::hr.employees.employment')->whereNumber('employee')->middleware('can:hr.employees.view')->name('hr.employees.employment');
    Route::livewire('/hr/employees/{employee}/private-details', 'pages::hr.employees.private-details')->whereNumber('employee')->middleware(['can:hr.employees.view', 'can:hr.employees.sensitive.view'])->name('hr.employees.private-details');
    Route::livewire('/hr/employees', 'pages::hr.employees.index')->middleware('can:hr.employees.view')->name('hr.employees');
    Route::livewire('/hr/attendance', 'pages::hr.attendance')->middleware(['can:hr.employees.view', 'can:hr.attendance.view'])->name('hr.attendance');
    Route::livewire('/hr/schedules', 'pages::hr.schedules')->middleware(['can:hr.employees.view', 'can:hr.attendance.view'])->name('hr.schedules');
    Route::livewire('/hr/holidays', 'pages::hr.holidays')->middleware(['can:hr.employees.view', 'can:hr.attendance.view'])->name('hr.holidays');
    Route::livewire('/hr/leave', 'pages::hr.leave')->middleware(['can:hr.employees.view', 'can:hr.leave.view'])->name('hr.leave');
    Route::livewire('/hr/payroll/{period}/payslips/{line}', 'pages::hr.payroll.payslip')->whereNumber(['period', 'line'])->middleware('can:hr.payroll.view')->name('hr.payroll.payslip');
    Route::livewire('/hr/payroll/{period}', 'pages::hr.payroll.period')->whereNumber('period')->middleware('can:hr.payroll.view')->name('hr.payroll.period');
    Route::livewire('/hr/payroll', 'pages::hr.payroll.index')->middleware('can:hr.payroll.view')->name('hr.payroll');
    Route::livewire('/hr/advances', 'pages::hr.advances')->middleware(['can:hr.employees.view', 'can:hr.advances.view'])->name('hr.advances');
    Route::livewire('/hr/bonuses', 'pages::hr.bonuses')->middleware(['can:hr.employees.view', 'can:hr.payroll.view', 'can:hr.bonuses.view'])->name('hr.bonuses');
    Route::livewire('/hr/reports', 'pages::hr.reports')->middleware('can:hr.reports.view')->name('hr.reports');
    Route::get('/hr/reports/print', [HrReportController::class, 'print'])->middleware('can:hr.reports.view')->name('hr.reports.print');
    Route::get('/hr/reports/export', [HrReportController::class, 'export'])->middleware('can:hr.reports.view')->name('hr.reports.export');
    Route::livewire('/team/create', 'pages::team.form')->middleware('can:users.manage')->name('team.create');
    Route::livewire('/team/{member}/edit', 'pages::team.form')->middleware('can:users.manage')->name('team.edit');
    Route::livewire('/team', 'pages::team.index')->middleware('can:users.view')->name('team');
    Route::livewire('/roles/create', 'pages::roles.form')->middleware('can:roles.manage')->name('roles.create');
    Route::livewire('/roles/{role}/edit', 'pages::roles.form')->middleware('can:roles.manage')->name('roles.edit');
    Route::livewire('/roles', 'pages::roles.index')->middleware('can:roles.view')->name('roles');
    Route::livewire('/settings/create', 'pages::settings.form')->middleware('can:settings.manage')->name('settings.create');
    Route::livewire('/settings/{setting}/edit', 'pages::settings.form')->middleware('can:settings.manage')->name('settings.edit');
    Route::livewire('/settings', 'pages::settings.index')->middleware('can:settings.view')->name('settings');
    Route::livewire('/activity', 'pages::activity')->middleware('can:activity-log.view')->name('activity');

    Route::post('/branches/switch', function (Request $request): RedirectResponse {
        $user = $request->user();

        abort_unless($user instanceof User, 403);

        $validated = $request->validate([
            'branch_id' => ['required', 'integer'],
        ]);
        $branch = $user->branches()
            ->whereKey($validated['branch_id'])
            ->where('branches.is_active', true)
            ->firstOrFail();

        $user->switchToBranch($branch);

        return redirect()->route('dashboard');
    })->name('branches.switch');

    Route::post('/notifications/{notification}/open', function (Request $request, string $notification): RedirectResponse {
        $user = $request->user();

        abort_unless($user instanceof User, 403);
        abort_if($user->current_branch_id === null, 404);

        $databaseNotification = $user->notifications()
            ->whereKey($notification)
            ->where('type', NewDirectMessageNotification::class)
            ->firstOrFail();
        $notificationData = $databaseNotification->data;

        abort_unless((int) ($notificationData['branch_id'] ?? 0) === (int) $user->current_branch_id, 404);

        $messageId = $notificationData['message_id'] ?? null;
        abort_unless(is_numeric($messageId), 404);

        $message = Message::query()
            ->where('branch_id', $user->current_branch_id)
            ->where('recipient_id', $user->id)
            ->whereKey($messageId)
            ->firstOrFail();

        DB::transaction(function () use ($databaseNotification, $message): void {
            $message->forceFill(['read_at' => $message->read_at ?? now()])->save();
            $databaseNotification->markAsRead();
        });

        return redirect()->route('messages');
    })->name('notifications.open');

    Route::post('/logout', function () {
        auth()->logout();
        session()->invalidate();
        session()->regenerateToken();

        return redirect()->route('login');
    })->name('logout');

    Route::get('/logout', function () {
        auth()->logout();
        session()->invalidate();
        session()->regenerateToken();

        return redirect()->route('login');
    })->name('logout.get');
});

Route::middleware('guest')->group(function () {
    Route::livewire('/login', 'pages::auth.login')->name('login');
});
