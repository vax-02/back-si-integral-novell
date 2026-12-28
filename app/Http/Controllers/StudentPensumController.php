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

            $publishedQualifications = Qualification::where('student_id', $student->id)
                ->where('published', true)
                ->get();

            $finalGrades = $publishedQualifications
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

                $studentSubjects = StudentSubject::where('student_id', $student->id)
                    ->whereIn('subject_id', $subjects->pluck('id'))
                    ->get()
                    ->keyBy('subject_id');

                $qualsBySubject = $publishedQualifications
                    ->whereIn('subject_id', $subjects->pluck('id'))
                    ->groupBy('subject_id');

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

                $grouped = $subjects->groupBy('level')->map(function ($items, $level) use ($studentSubjects, $qualsBySubject, $levelLabels, $careerStatus) {
                    return [
                        'level' => (int) $level,
                        'label' => $levelLabels[(int) $level] ?? 'Nivel ' . $level,
                        'subjects' => $items->map(function ($subject) use ($studentSubjects, $qualsBySubject, $careerStatus) {
                            $ss = $studentSubjects->get($subject->id);
                            $quals = $qualsBySubject->get($subject->id, collect());
                            $bestQual = $quals->sortByDesc(function ($q) {
                                $effective = $q->final_grade;
                                if ($effective !== null && $q->recovery_grade !== null && (float) $effective < 61 && (float) $q->recovery_grade >= 51) {
                                    $effective = $q->recovery_grade;
                                }
                                $approved = $effective !== null && (float) $effective >= 61;
                                return ($approved ? 1000 : 0) + (float) ($effective ?? -1);
                            })->first();

                            $final = $bestQual?->final_grade;
                            $recovery = $bestQual?->recovery_grade;
                            $effective = $final;
                            if ($effective !== null && $recovery !== null && (float) $effective < 61 && (float) $recovery >= 51) {
                                $effective = $recovery;
                            }

                            $status = $careerStatus === 'Activo' ? ($ss?->status ?? 'Sin asignar') : 'Suspendido';
                            $isApproved = $effective !== null && (float) $effective >= 61;
                            $isFailed = $effective !== null && (float) $effective < 61;

                            if ($careerStatus === 'Activo') {
                                if ($status === 'Aprobado' || $isApproved) {
                                    $status = 'Aprobado';
                                } elseif ($isFailed) {
                                    // Plan de estudios: reprobado se muestra como Falta y sin nota.
                                    $status = 'Falta';
                                    $final = null;
                                    $recovery = null;
                                    $effective = null;
                                } elseif ($status !== 'Registrado') {
                                    $status = $ss?->status ?? 'Sin asignar';
                                }
                            }

                            return [
                                'sigla' => $subject->sigla,
                                'name' => $subject->name,
                                'prerequisite_sigla' => $subject->prerequisite?->sigla,
                                'status' => $status,
                                'final_grade' => $final !== null ? (float) $final : null,
                                'effective_grade' => $effective !== null ? (float) $effective : null,
                            ];
                        }),
                    ];
                })->values();

                $trackingRows = collect();
                foreach ($subjects as $subject) {
                    $quals = $qualsBySubject->get($subject->id, collect());
                    foreach ($quals as $q) {
                        $final = $q->final_grade;
                        $recovery = $q->recovery_grade;
                        $effective = $final;
                        $passedWithRecovery = false;
                        if ($effective !== null && $recovery !== null && (float) $effective < 61 && (float) $recovery >= 51) {
                            $effective = $recovery;
                            $passedWithRecovery = true;
                        }
                        $obs = 'Sin nota';
                        if ($effective !== null) {
                            if ((float) $effective >= 61) {
                                $obs = $passedWithRecovery ? 'Aprobado (recuperación)' : 'Aprobado';
                            } else {
                                $obs = 'Reprobado';
                            }
                        }

                        $trackingRows->push([
                            'sigla' => $subject->sigla,
                            'name' => $subject->name,
                            'level' => (int) $subject->level,
                            'gestion' => (int) ($q->gestion ?: $q->created_at?->format('Y') ?: date('Y')),
                            'final_grade' => $final !== null ? (float) $final : null,
                            'recovery_grade' => $recovery !== null ? (float) $recovery : null,
                            'effective_grade' => $effective !== null ? (float) $effective : null,
                            'observation' => $obs,
                        ]);
                    }
                }

                $tracking = $trackingRows
                    ->sortBy([['gestion', 'desc'], ['level', 'asc'], ['name', 'asc']])
                    ->groupBy('gestion')
                    ->map(function ($rows, $gestion) {
                        $items = $rows->values();
                        return [
                            'gestion' => (int) $gestion,
                            'subjects' => $items,
                            'approved' => $items->filter(fn ($r) => str_starts_with($r['observation'], 'Aprobado'))->count(),
                            'failed' => $items->filter(fn ($r) => $r['observation'] === 'Reprobado')->count(),
                        ];
                    })
                    ->values();

                $careersData[] = [
                    'id' => $career->id,
                    'name' => $career->name,
                    'matricula' => $sc->matricula,
                    'career_status' => $careerStatus,
                    'duration' => $duration,
                    'type' => $type,
                    'total_subjects' => $subjectsCount,
                    'levels' => $grouped,
                    'tracking' => $tracking,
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