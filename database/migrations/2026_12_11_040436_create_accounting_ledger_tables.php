<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('accounting_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('code', 32);
            $table->string('name');
            $table->enum('type', ['asset', 'liability', 'equity', 'income', 'expense']);
            $table->enum('financial_kind', ['cash', 'bank', 'wallet', 'clearing'])->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['branch_id', 'id']);
            $table->unique(['branch_id', 'code']);
        });

        Schema::create('accounting_books', function (Blueprint $table): void {
            $table->foreignId('branch_id')->primary()->constrained()->restrictOnDelete();
            $table->date('closed_through')->nullable();
            $table->date('activated_on')->nullable();
            $table->char('currency', 3)->nullable();
            $table->unsignedBigInteger('next_entry_number')->default(1);
            $table->timestamps();
        });

        Schema::create('journal_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('number');
            $table->date('entry_date');
            $table->char('currency', 3);
            $table->string('description');
            $table->string('source_type')->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unsignedBigInteger('reverses_entry_id')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['branch_id', 'id']);
            $table->unique(['branch_id', 'number']);
            $table->unique(['branch_id', 'source_type', 'source_id']);
            $table->unique(['branch_id', 'reverses_entry_id']);
            $table->index(['branch_id', 'entry_date']);
            $table->foreign(['branch_id', 'reverses_entry_id'])->references(['branch_id', 'id'])->on('journal_entries')->restrictOnDelete();
        });

        Schema::create('journal_lines', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('journal_entry_id');
            $table->unsignedBigInteger('accounting_account_id');
            $table->unsignedBigInteger('debit')->default(0);
            $table->unsignedBigInteger('credit')->default(0);
            $table->foreign(['branch_id', 'journal_entry_id'])->references(['branch_id', 'id'])->on('journal_entries')->restrictOnDelete();
            $table->foreign(['branch_id', 'accounting_account_id'])->references(['branch_id', 'id'])->on('accounting_accounts')->restrictOnDelete();
            $table->index(['branch_id', 'accounting_account_id']);
        });

        Schema::table('payment_methods', function (Blueprint $table): void {
            $table->unsignedBigInteger('accounting_account_id')->nullable();
            $table->foreign(['branch_id', 'accounting_account_id'], 'payment_methods_account_fk')
                ->references(['branch_id', 'id'])->on('accounting_accounts')->restrictOnDelete();
        });
        Schema::table('payments', function (Blueprint $table): void {
            $table->unsignedBigInteger('accounting_account_id')->nullable();
            $table->foreign(['branch_id', 'accounting_account_id'], 'payments_account_fk')
                ->references(['branch_id', 'id'])->on('accounting_accounts')->restrictOnDelete();
        });

        Schema::create('accounting_folio_allocations', function (Blueprint $table): void {
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('folio_id');
            $table->bigInteger('allocated')->default(0);
            $table->date('last_entry_date');
            $table->primary(['branch_id', 'folio_id']);
            $table->foreign(['branch_id', 'folio_id'])->references(['branch_id', 'id'])->on('folios')->restrictOnDelete();
        });

        Schema::create('accounting_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->enum('type', ['general', 'reversal']);
            $table->date('entry_date');
            $table->string('description');
            $table->json('lines')->nullable();
            $table->unsignedBigInteger('reverses_entry_id')->nullable();
            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $table->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_reason')->nullable();
            $table->unsignedBigInteger('journal_entry_id')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'status']);
            $table->foreign(['branch_id', 'reverses_entry_id'])->references(['branch_id', 'id'])->on('journal_entries')->restrictOnDelete();
            $table->foreign(['branch_id', 'journal_entry_id'])->references(['branch_id', 'id'])->on('journal_entries')->restrictOnDelete();
        });

        Schema::create('accounting_reconciliations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('accounting_account_id');
            $table->date('as_of');
            $table->bigInteger('book_balance');
            $table->bigInteger('actual_balance');
            $table->string('explanation')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->foreign(['branch_id', 'accounting_account_id'], 'acct_reconciliation_account_fk')->references(['branch_id', 'id'])->on('accounting_accounts')->restrictOnDelete();
            $table->index(['branch_id', 'accounting_account_id', 'as_of'], 'acct_reconciliation_lookup');
        });

        Schema::create('accounting_period_closures', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->date('closed_through');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['branch_id', 'closed_through']);
        });

        Schema::create('accounting_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('event');
            $table->json('details');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['branch_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounting_events');
        Schema::dropIfExists('accounting_period_closures');
        Schema::dropIfExists('accounting_reconciliations');
        Schema::dropIfExists('accounting_requests');
        Schema::dropIfExists('accounting_folio_allocations');
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropForeign('payments_account_fk');
            $table->dropColumn('accounting_account_id');
        });
        Schema::table('payment_methods', function (Blueprint $table): void {
            $table->dropForeign('payment_methods_account_fk');
            $table->dropColumn('accounting_account_id');
        });
        Schema::dropIfExists('journal_lines');
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('accounting_books');
        Schema::dropIfExists('accounting_accounts');
    }
};
