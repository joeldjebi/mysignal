<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('report_payment_settings', function (Blueprint $table): void {
            $table->boolean('damage_payment_required')->default(false)->after('payment_required');
        });
    }

    public function down(): void
    {
        Schema::table('report_payment_settings', function (Blueprint $table): void {
            $table->dropColumn('damage_payment_required');
        });
    }
};
