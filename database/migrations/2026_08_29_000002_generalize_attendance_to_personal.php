<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('biometric_pin', 20)->nullable()->unique()->after('status');
            $table->unsignedInteger('tolerance_minutes')->default(5)->after('biometric_pin');
        });

        // Backfill from docentes
        $docentes = DB::table('docentes')
            ->whereNotNull('biometric_pin')
            ->orWhere('tolerance_minutes', '!=', 5)
            ->get(['user_id', 'biometric_pin', 'tolerance_minutes']);

        foreach ($docentes as $d) {
            DB::table('users')
                ->where('id', $d->user_id)
                ->update([
                    'biometric_pin' => $d->biometric_pin,
                    'tolerance_minutes' => $d->tolerance_minutes ?? 5,
                ]);
        }

        Schema::table('docente_schedules', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('id')->constrained()->onDelete('cascade');
            $table->index(['user_id', 'day']);
        });

        DB::statement('UPDATE docente_schedules ds INNER JOIN docentes d ON ds.docente_id = d.id SET ds.user_id = d.user_id');

        Schema::table('docente_schedules', function (Blueprint $table) {
            $table->unsignedBigInteger('docente_id')->nullable()->change();
        });

        Schema::table('attendance_records', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('id')->constrained()->onDelete('cascade');
        });

        DB::statement('UPDATE attendance_records ar INNER JOIN docentes d ON ar.docente_id = d.id SET ar.user_id = d.user_id WHERE ar.docente_id IS NOT NULL');

        Schema::table('attendance_records', function (Blueprint $table) {
            $table->unsignedBigInteger('docente_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
        });

        Schema::table('docente_schedules', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'day']);
            $table->dropConstrainedForeignId('user_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['biometric_pin']);
            $table->dropColumn(['biometric_pin', 'tolerance_minutes']);
        });
    }
};
