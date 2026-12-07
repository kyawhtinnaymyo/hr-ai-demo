<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->string('role', 3)->default('EMP'); // EMP, SUP, HR
            $table->unsignedBigInteger('supervisor_id')->nullable()->index();
        });

        Schema::create('leave_types', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->string('name');
            $table->boolean('is_paid')->default(true);
            $table->timestamps();
        });

        Schema::create('leave_balances', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('leave_type_id')->index();
            $table->decimal('entitled', 5, 1);
            $table->decimal('taken', 5, 1);
            $table->decimal('remaining', 5, 1);
            $table->date('expires_on')->nullable();
            $table->timestamps();
        });

        Schema::create('leave_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('leave_type_id')->index();
            $table->date('from_date');
            $table->date('to_date');
            $table->decimal('days', 5, 1);
            $table->string('status', 10)->default('pending'); // pending, approved, rejected
            $table->string('relieving_name')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_requests');
        Schema::dropIfExists('leave_balances');
        Schema::dropIfExists('leave_types');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['company_id', 'role', 'supervisor_id']);
        });
    }
};
