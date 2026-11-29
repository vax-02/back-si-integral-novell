<?php

namespace App\Http\Controllers;

use App\Models\Student;
use App\Models\StudentCareer;
use App\Models\StudentSubject;
use App\Models\Qualification;
use App\Models\Subject;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class StudentPensumController extends Controller
{
    public function myPensum()
    {
        try {
            $user = Auth::user();

            $student = Student::where('user_id', $user->id)->first();

            if (!$student) {
                return response()->json([
                    'message' => 'No se encontró un estudiante asociado al usuario.',
                ], 404);
            }

            $studentCareers = StudentCareer::where('student_id', $student->id)
                ->with('career')
                ->get();

            if ($studentCareers->isEmpty()) {
                return response()->json([
                    'message' => 'El estudiante no está inscrito en ninguna carrera.',
                    'careers' => [],
                ]);
            }

            $careersData = [];

            $finalGrades = Qualification::where('student_id', $student->id)
                ->where('published', true)
                ->whereNotNull('final_grade')
                ->pluck('final_grade', 'subject_id');

            foreach ($studentCareers as $sc) {
                $career = $sc->career;
                if (!$career) continue;

                $careerStatus = $sc->status;

                $subjects = Subject::where('career_id', $career->id)
                    ->with('prerequisite')
                    ->orderBy('level')
                    ->get();

                $subjectsCount = $subjects->count();
                $duration = $career->duration;
                $type = $career->type;

                // Determinar etiquetas según tipo
                // type 1 = Anual (niveles 1,2,3... = Primer Año, Segundo Año...)
                // type 2 = Semestral (niveles 1,2,3... = Primer Semestre, Segundo Semestre...)
                $levelLabels = [];
                $cantidadNiveles = (int)$type * (int)$duration;
                for ($i = 1; $i <= $cantidadNiveles; $i++) {
                    $label = $this->numberLiteral((int)$i);
                    if ((int) $type == 1) {
                        $levelLabels[$i] = $label . ' Año';
                    } else {
                        $levelLabels[$i] = $label . ' Semestre';
                    }
                }

                // Agrupar materias por nivel
                $grouped = $subjects->groupBy('level')->map(function ($items, $level) use ($student, $levelLabels, $finalGrades, $careerStatus) {
                    return [
                        'level' => (int) $level,
                        'label' => $levelLabels[(int) $level] ?? 'Nivel ' . $level,
                        'subjects' => $items->map(function ($subject) use ($student, $finalGrades, $careerStatus) {
                            // Obtener estado desde student_subjects
                            $studentSubject = StudentSubject::where('student_id', $student->id)
                                ->where('subject_id', $subject->id)
                                ->first();

                            return [
                                'sigla' => $subject->sigla,
                                'name' => $subject->name,
                                'prerequisite_sigla' => $subject->prerequisite?->sigla,
                                // Si la carrera está dada de baja, las materias se muestran como historial.
                                'status' => $careerStatus === 'Activo'
                                    ? ($studentSubject?->status ?? 'Sin asignar')
                                    : 'Suspendido',
                                'final_grade' => $finalGrades->get($subject->id),
                            ];
                        }),
                    ];
                })->values();

                $careersData[] = [
                    'id' => $career->id,
                    'name' => $career->name,
                    'matricula' => $sc->matricula,
                    'career_status' => $careerStatus,
                    'duration' => $duration,
                    'type' => $type,
                    'total_subjects' => $subjectsCount,
                    'levels' => $grouped,
                ];
            }

            return response()->json([
                'careers' => $careersData,
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error al obtener el pensum del estudiante.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    private function numberLiteral(int $number)
    {
        switch ($number) {
            case 1: return 'Primer';
            case 2: return 'Segundo';
            case 3: return 'Tercer';
            case 4: return 'Cuarto';
            case 5: return 'Quinto';
            case 6: return 'Sexto';
            default: return 'Nivel ' . $number;
        }
    }
}