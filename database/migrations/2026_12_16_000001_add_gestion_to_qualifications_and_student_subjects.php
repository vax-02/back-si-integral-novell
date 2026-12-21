<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('qualifications', function (Blueprint $table) {
            $table->unsignedSmallInteger('gestion')->nullable()->after('published');
            $table->index(['course_id', 'parallel_id', 'subject_id', 'gestion'], 'qualifications_context_gestion_idx');
        });

        Schema::table('student_subjects', function (Blueprint $table) {
            $table->unsignedSmallInteger('gestion')->nullable()->after('status');
            $table->index(['student_id', 'gestion'], 'student_subjects_student_gestion_idx');
        });

        // Backfill qualifications: la gestión real corresponde a la creación/asignación original.
        // (updated_at fue contaminado por ediciones/publicaciones posteriores.)
        DB::statement("UPDATE qualifications SET gestion = YEAR(created_at) WHERE gestion IS NULL AND created_at IS NOT NULL");

        // Backfill student_subjects: preferir la gestión de la calificación del mismo alumno+materia
        // (cubre importaciones históricas donde student_subjects se creó con NOW()).
        DB::statement("
            UPDATE student_subjects ss
            JOIN (
                SELECT student_id, subject_id, MAX(COALESCE(gestion, YEAR(created_at))) AS g
                FROM qualifications
                WHERE created_at IS NOT NULL
                GROUP BY student_id, subject_id
            ) q ON q.student_id = ss.student_id AND q.subject_id = ss.subject_id
            SET ss.gestion = q.g
            WHERE ss.gestion IS NULL AND q.g IS NOT NULL
        ");

        // Fallback para registros sin calificación (p.ej. técnico medio / asignaciones sin nota).
        DB::statement("UPDATE student_subjects SET gestion = YEAR(created_at) WHERE gestion IS NULL AND created_at IS NOT NULL");

        // Fallback final.
        $currentYear = (int) date('Y');
        DB::table('qualifications')->whereNull('gestion')->update(['gestion' => $currentYear]);
        DB::table('student_subjects')->whereNull('gestion')->update(['gestion' => $currentYear]);
    }

    public function down(): void
    {
        Schema::table('student_subjects', function (Blueprint $table) {
            $table->dropIndex('student_subjects_student_gestion_idx');
            $table->dropColumn('gestion');
        });

        Schema::table('qualifications', function (Blueprint $table) {
            $table->dropIndex('qualifications_context_gestion_idx');
            $table->dropColumn('gestion');
        });
    }
};
