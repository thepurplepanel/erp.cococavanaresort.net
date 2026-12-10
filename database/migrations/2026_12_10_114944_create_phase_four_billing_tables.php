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
        Schema::create('folios', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('folio_no');
            $table->unsignedBigInteger('reservation_id')->nullable()->index();
            $table->unsignedBigInteger('guest_id')->nullable()->index();
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->enum('type', ['guest', 'company', 'city_ledger']);
            $table->enum('status', ['open', 'closed', 'void'])->default('open');
            $table->char('currency', 3);
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->unique(['branch_id', 'folio_no']);
            $table->unique(['branch_id', 'id']);
            $table->index(['branch_id', 'status']);
            $table->unique(['branch_id', 'reservation_id']);
        });

        Schema::create('payment_methods', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->enum('type', ['cash', 'card', 'bank_transfer', 'gateway', 'ewallet']);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['branch_id', 'id']);
            $table->unique(['branch_id', 'name']);
        });

        Schema::create('folio_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('folio_id');
            $table->enum('type', ['charge', 'adjustment', 'reversal']);
            $table->string('description');
            $table->decimal('quantity', 10, 2)->default(1);
            $table->bigInteger('unit_amount');
            $table->bigInteger('amount');
            $table->bigInteger('tax_amount')->default(0);
            $table->bigInteger('service_amount')->default(0);
            $table->string('source_module')->nullable();
            $table->string('source_type')->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->date('posted_on');
            $table->unsignedBigInteger('reverses_item_id')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['branch_id', 'id']);
            $table->unique(['branch_id', 'folio_id', 'source_module', 'source_type', 'source_id'], 'folio_items_source_unique');
            $table->unique(['branch_id', 'reverses_item_id']);
            $table->index(['branch_id', 'folio_id', 'posted_on']);
            $table->foreign(['branch_id', 'folio_id'])
                ->references(['branch_id', 'id'])
                ->on('folios')
                ->restrictOnDelete();
            $table->foreign(['branch_id', 'reverses_item_id'])
                ->references(['branch_id', 'id'])
                ->on('folio_items')
                ->restrictOnDelete();
        });

        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('folio_id');
            $table->unsignedBigInteger('payment_method_id');
            $table->enum('type', ['payment', 'deposit', 'refund']);
            $table->unsignedBigInteger('amount');
            $table->enum('status', ['pending', 'completed', 'failed', 'voided'])->default('pending');
            $table->string('reference')->nullable();
            $table->string('gateway')->nullable();
            $table->string('gateway_ref')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['branch_id', 'id']);
            $table->index(['branch_id', 'folio_id', 'status']);
            $table->index(['gateway', 'gateway_ref']);
            $table->foreign(['branch_id', 'folio_id'])
                ->references(['branch_id', 'id'])
                ->on('folios')
                ->restrictOnDelete();
            $table->foreign(['branch_id', 'payment_method_id'])
                ->references(['branch_id', 'id'])
                ->on('payment_methods')
                ->restrictOnDelete();
        });

        Schema::create('invoices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('folio_id');
            $table->string('invoice_no');
            $table->enum('status', ['draft', 'issued', 'void'])->default('draft');
            $table->timestamp('issued_at')->nullable();
            $table->bigInteger('subtotal')->default(0);
            $table->bigInteger('tax_total')->default(0);
            $table->bigInteger('service_total')->default(0);
            $table->bigInteger('total')->default(0);
            $table->string('pdf_path')->nullable();
            $table->timestamps();
            $table->unique(['branch_id', 'invoice_no']);
            $table->unique(['branch_id', 'id']);
            $table->unique(['branch_id', 'folio_id']);
            $table->index(['branch_id', 'status', 'issued_at']);
            $table->foreign(['branch_id', 'folio_id'])
                ->references(['branch_id', 'id'])
                ->on('folios')
                ->restrictOnDelete();
        });

        Schema::create('invoice_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('invoice_id');
            $table->unsignedBigInteger('folio_item_id');
            $table->string('description');
            $table->bigInteger('amount');
            $table->bigInteger('tax_amount')->default(0);
            $table->bigInteger('service_amount')->default(0);
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['branch_id', 'invoice_id', 'folio_item_id']);
            $table->foreign(['branch_id', 'invoice_id'])
                ->references(['branch_id', 'id'])
                ->on('invoices')
                ->restrictOnDelete();
            $table->foreign(['branch_id', 'folio_item_id'])
                ->references(['branch_id', 'id'])
                ->on('folio_items')
                ->restrictOnDelete();
        });

        Schema::create('night_audits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->date('business_date');
            $table->enum('status', ['running', 'completed', 'failed'])->default('running');
            $table->foreignId('run_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['branch_id', 'business_date']);
            $table->index(['branch_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('night_audits');
        Schema::dropIfExists('invoice_items');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('folio_items');
        Schema::dropIfExists('payment_methods');
        Schema::dropIfExists('folios');
    }
};
