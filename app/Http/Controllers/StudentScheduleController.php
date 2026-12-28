<?php

namespace App\Http\Controllers;

use App\Models\Student;
use App\Models\StudentParallel;
use App\Models\Schedule;
use App\Models\DocenteSubject;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class StudentScheduleController extends Controller
{
    public function mySchedule()
    {
        try {
            $user = Auth::user();

            $student = Student::where('user_id', $user->id)->first();

            if (!$student) {
                return response()->json([
                    'message' => 'No se encontró un estudiante asociado al usuario.',
                ], 404);
            }

            $studentParallels = StudentParallel::where('student_id', $student->id)
                ->where('status', 1)
                ->with([
                    'parallel.course.career',
                ])
                ->get();

            if ($studentParallels->isEmpty()) {
                return response()->json([
                    'message' => 'No te encuentras en ningún paralelo activo.',
                    'parallels' => [],
                    'careers' => [],
                ]);
            }

            $parallelsData = [];

            foreach ($studentParallels as $sp) {
                $parallel = $sp->parallel;
                if (!$parallel) continue;
                $course = $parallel->course;
                $career = $course?->career;

                $schedules = Schedule::where('parallel_id', $parallel->id)
                    ->with('subject')
                    ->orderBy('day')
                    ->orderBy('start_time')
                    ->get();

                $scheduleData = $schedules->map(function ($schedule) use ($parallel) {
                    $docenteAssignment = DocenteSubject::where('subject_id', $schedule->subject_id)
                        ->where('parallel_id', $parallel->id)
                        ->where('status', 1)
                        ->with('docente')
                        ->first();

                    $docente = $docenteAssignment?->docente;

                    return [
                        'day' => $schedule->day,
                        'start_time' => substr($schedule->start_time, 0, 5),
                        'end_time' => substr($schedule->end_time, 0, 5),
                        'subject_id' => $schedule->subject_id,
                        'subject' => [
                            'sigla' => $schedule->subject?->sigla,
                            'name' => $schedule->subject?->name,
                        ],
                        'docente' => $docente ? trim(
                            $docente->name . ' ' .
                            ($docente->first_lastname ?? '') . ' ' .
                            ($docente->second_lastname ?? '')
                        ) : null,
                    ];
                })->values();

                $parallelsData[] = [
                    'parallel_id' => $parallel->id,
                    'career_id' => $career?->id,
                    'career_name' => $career?->name ?? 'Sin carrera',
                    'course_name' => $course?->name,
                    'course_level' => $course?->level,
                    'turno' => $parallel->turno,
                    'paralelo' => $parallel->paralelo,
                    'label' => trim(($career?->name ?? 'Carrera') . ' - ' . ($course?->name ?? '') . ' ' . ($parallel->paralelo ?? '') . ' (' . ($parallel->turno ?? '') . ')'),
                    'schedules' => $scheduleData,
                ];
            }

            return response()->json([
                'parallels' => $parallelsData,
                // compat
                'careers' => $parallelsData,
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error al obtener el horario del estudiante.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}