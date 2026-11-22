<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('saas_backup_settings', function (Blueprint $table): void {
            $table->string('frequency', 16)->default('daily')->after('is_enabled');
            $table->unsignedTinyInteger('interval_hours')->default(6)->after('frequency');
            $table->unsignedTinyInteger('weekday')->default(0)->after('interval_hours');
            $table->unsignedTinyInteger('month_day')->default(1)->after('weekday');
        });
    }

    public function down(): void
    {
        Schema::table('saas_backup_settings', function (Blueprint $table): void {
            $table->dropColumn(['frequency', 'interval_hours', 'weekday', 'month_day']);
        });
    }
};
