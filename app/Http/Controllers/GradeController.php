<?php

namespace App\Http\Controllers;

use App\Models\Docente;
use App\Models\EvaluationColumn;
use App\Models\Parallel;
use App\Models\Qualification;
use App\Models\QualificationDetail;
use App\Models\Student;
use App\Models\StudentParallel;
use App\Models\StudentSubject;
use App\Models\Subject;
use App\Services\GradeExportService;
use App\Services\ParcialReportExportService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class GradeController extends Controller
{
    /**
     * Obtener estudiantes de un paralelo con sus calificaciones
     */
    public function getStudents(Request $request, int $parallelId)
    {
        $request->validate([
            'subject_id' => 'required|integer|exists:subjects,id',
        ]);

        try {
            $parallel = Parallel::with('course')->findOrFail($parallelId);
            $subjectId = (int) $request->input('subject_id');
            $this->assertDocenteAssignment($request, $subjectId, $parallelId);

            $studentIds = StudentParallel::where('parallel_id', $parallelId)
                ->where('status', true)
                ->pluck('student_id');

            $students = Student::whereIn('id', $studentIds)
                ->whereHas('user', function ($query) {
                    $query->where('status', 1);
                })
                ->with('user')
                ->get();

            $columns = EvaluationColumn::where('subject_id', $subjectId)
                ->where('parallel_id', $parallelId)
                ->orderBy('order')
                ->get();

            $year = $this->resolveGestion(date('Y'));
            $qualificationsQuery = Qualification::where('subject_id', $subjectId)
                ->where('course_id', $parallel->course_id)
                ->where('parallel_id', $parallelId)
                ->with('details');
            $this->applyGestionFilter($qualificationsQuery, $year);
            $qualifications = $qualificationsQuery->get()->keyBy('student_id');

            $currentRegistrations = \App\Models\StudentSubject::whereIn('student_id', $studentIds)
                ->where('subject_id', $subjectId)
                ->where('status', 'Registrado')
                ->get()
                ->keyBy('student_id');

            $qualifications = $qualifications->filter(function ($qual) use ($currentRegistrations) {
                $latestReg = $currentRegistrations->get($qual->student_id);
                return !($latestReg && $latestReg->created_at > $qual->updated_at);
            });

            $subject = Subject::find($subjectId);

            // No mostrar estudiantes que ya aprobaron la materia
            $approvedStudentIds = \App\Models\StudentSubject::whereIn('student_id', $studentIds)
                ->where('subject_id', $subjectId)
                ->where('status', 'Aprobado')
                ->pluck('student_id')
                ->unique();
            $students = $students->filter(fn($s) => !$approvedStudentIds->contains($s->id))->values();

            $studentsData = $students->map(function ($student) use ($columns, $qualifications, $subject) {
                $qual = $qualifications->get($student->id);
                $grades = [];

                foreach ($columns as $col) {
                    $detail = $qual?->details->firstWhere('evaluation_column_id', $col->id);
                    $grades[$col->id] = [
                        'id' => $detail?->id,
                        'grade' => $detail?->grade,
                    ];
                }

                $theoreticalAvg = null;
                $practicalAvg = null;
                $finalGrade = null;

                if ($qual) {
                    $theoreticalAvg = $this->calculateTypeAverage($columns, $qual->details, 'teorica');
                    $practicalAvg = $this->calculateTypeAverage($columns, $qual->details, 'practica');
                    $finalGrade = $this->calculateFinalGrade($theoreticalAvg, $practicalAvg, $subject);
                }

                return [
                    'id' => $student->id,
                    'name' => $student->user->name.' '.$student->user->first_lastname,
                    'ci' => $student->user->ci,
                    'status' => (int) $student->user->status,
                    'grades' => $grades,
                    'theoretical_average' => $theoreticalAvg !== null ? round($theoreticalAvg, 2) : null,
                    'practical_average' => $practicalAvg !== null ? round($practicalAvg, 2) : null,
                    'final_grade' => $finalGrade !== null ? round($finalGrade, 2) : null,
                    'recovery_grade' => $qual?->recovery_grade,
                ];
            });

            $totalQualifications = $qualifications->count();
            $publishedQualifications = $qualifications->filter(fn ($q) => $q->published)->count();
            $allPublished = $totalQualifications > 0 && $totalQualifications === $publishedQualifications;

            return response()->json([
                'students' => $studentsData,
                'columns' => $columns,
                'parallel' => $parallel->load('course.career'),
                'published' => $allPublished,
                'year' => $year,
                'subject' => $subject ? [
                    'theory_weight' => $subject->theory_weight,
                    'practice_weight' => $subject->practice_weight,
                    'num_parciales' => $subject->num_parciales,
                ] : null,
            ]);
        } catch (HttpException $e) {
            return response()->json(['error' => $e->getMessage()], $e->getStatusCode());
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Guardar/actualizar una calificación (instantáneo al salir del input)
     */
    public function saveGrade(Request $request)
    {
        $request->validate([
            'student_id' => 'required|integer|exists:students,id',
            'subject_id' => 'required|integer|exists:subjects,id',
            'course_id' => 'required|integer|exists:courses,id',
            'parallel_id' => 'required|integer|exists:parallels,id',
            'evaluation_column_id' => 'required|integer|exists:evaluation_columns,id',
            'grade' => 'nullable|numeric|min:0|max:100',
        ]);

        try {
            DB::beginTransaction();

            $this->assertDocenteAssignment($request, (int) $request->subject_id, (int) $request->parallel_id);
            $this->assertStudentInParallel((int) $request->student_id, (int) $request->parallel_id);
            $this->assertCourseMatchesParallel((int) $request->course_id, (int) $request->parallel_id);
            $this->assertEvaluationColumn((int) $request->evaluation_column_id, (int) $request->subject_id, (int) $request->parallel_id);
            $gestion = $this->resolveGestion(date('Y'));
            $this->assertNotPublished((int) $request->subject_id, (int) $request->parallel_id, $gestion);

            $qualification = Qualification::where('student_id', $request->student_id)
                ->where('subject_id', $request->subject_id)
                ->where('course_id', $request->course_id)
                ->where('parallel_id', $request->parallel_id)
                ->where(function ($q) use ($gestion) {
                    $q->where('gestion', $gestion)
                      ->orWhereNull('gestion');
                })
                ->orderByRaw('CASE WHEN gestion = ? THEN 0 ELSE 1 END', [$gestion])
                ->first();

            if (! $qualification) {
                $qualification = Qualification::create([
                    'student_id' => $request->student_id,
                    'subject_id' => $request->subject_id,
                    'course_id' => $request->course_id,
                    'parallel_id' => $request->parallel_id,
                    'gestion' => $gestion,
                    'qualification' => 0,
                    'final_grade' => null,
                ]);
            } elseif ($qualification->gestion === null) {
                $qualification->gestion = $gestion;
                $qualification->save();
            }

            QualificationDetail::updateOrCreate(
                [
                    'qualification_id' => $qualification->id,
                    'evaluation_column_id' => $request->evaluation_column_id,
                ],
                [
                    'grade' => $request->grade,
                ]
            );

            $allColumns = EvaluationColumn::where('subject_id', $request->subject_id)
                ->where('parallel_id', $request->parallel_id)
                ->get();

            $allDetails = QualificationDetail::where('qualification_id', $qualification->id)
                ->get()
                ->keyBy('evaluation_column_id');

            $subject = Subject::find($request->subject_id);

            $theoreticalAvg = $this->calculateTypeAverage($allColumns, $allDetails->values(), 'teorica');
            $practicalAvg = $this->calculateTypeAverage($allColumns, $allDetails->values(), 'practica');
            $finalGrade = $this->calculateFinalGrade($theoreticalAvg, $practicalAvg, $subject);

            $qualification->update([
                'final_grade' => $finalGrade !== null ? round($finalGrade, 2) : null,
            ]);

            DB::commit();

            return response()->json([
                'message' => 'Calificación guardada.',
                'qualification_id' => $qualification->id,
                'theoretical_average' => $theoreticalAvg !== null ? round($theoreticalAvg, 2) : null,
                'practical_average' => $practicalAvg !== null ? round($practicalAvg, 2) : null,
                'final_grade' => $finalGrade !== null ? round($finalGrade, 2) : null,
            ]);
        } catch (HttpException $e) {
            DB::rollBack();

            return response()->json(['error' => $e->getMessage()], $e->getStatusCode());
        } catch (Exception $e) {
            DB::rollBack();

            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Crear columna de evaluación
     */
    public function saveColumn(Request $request)
    {
        $request->validate([
            'subject_id' => 'required|integer|exists:subjects,id',
            'parallel_id' => 'required|integer|exists:parallels,id',
            'course_id' => 'required|integer|exists:courses,id',
            'name' => 'required|string|max:255',
            'type' => 'required|in:teorica,practica',
            'parcial' => 'required|integer|min:1|max:4',
            'weight' => 'required|numeric|min:0|max:1',
            'order' => 'integer|min:0',
        ]);

        try {
            $this->assertDocenteAssignment($request, (int) $request->subject_id, (int) $request->parallel_id);
            $this->assertCourseMatchesParallel((int) $request->course_id, (int) $request->parallel_id);
            $this->assertNotPublished((int) $request->subject_id, (int) $request->parallel_id, date('Y'));

            $column = EvaluationColumn::create([
                'subject_id' => $request->subject_id,
                'parallel_id' => $request->parallel_id,
                'course_id' => $request->course_id,
                'name' => $request->name,
                'type' => $request->type,
                'parcial' => $request->parcial,
                'weight' => $request->weight,
                'order' => $request->order ?? 0,
            ]);

            return response()->json([
                'message' => 'Columna creada.',
                'column' => $column,
            ], 201);
        } catch (HttpException $e) {
            return response()->json(['error' => $e->getMessage()], $e->getStatusCode());
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Eliminar columna de evaluación
     */
    public function deleteColumn(Request $request, $id)
    {
        try {
            $column = EvaluationColumn::findOrFail($id);
            $this->assertDocenteAssignment($request, (int) $column->subject_id, (int) $column->parallel_id);
            $this->assertNotPublished((int) $column->subject_id, (int) $column->parallel_id, date('Y'));

            QualificationDetail::where('evaluation_column_id', $id)->delete();
            $column->delete();

            return response()->json(['message' => 'Columna eliminada.']);
        } catch (HttpException $e) {
            return response()->json(['error' => $e->getMessage()], $e->getStatusCode());
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Publicar notas de una materia+paralelo
     */
    public function publish(Request $request)
    {
        $request->validate([
            'subject_id' => 'required|integer|exists:subjects,id',
            'parallel_id' => 'required|integer|exists:parallels,id',
        ]);

        try {
            DB::beginTransaction();
            $this->assertDocenteAssignment($request, (int) $request->subject_id, (int) $request->parallel_id);

            $year = $this->resolveGestion(date('Y'));
            $query = Qualification::where('subject_id', $request->subject_id)
                ->where('parallel_id', $request->parallel_id);
            $this->applyGestionFilter($query, $year);
            $qualifications = $query->with('details')->get();

            if ($qualifications->isEmpty()) {
                DB::rollBack();
                return response()->json(['error' => 'No hay calificaciones para publicar en la gestión ' . $year . '.'], 422);
            }

            // Validar que no existan estudiantes con notas en blanco
            $studentIds = \App\Models\StudentParallel::where('parallel_id', $request->parallel_id)
                ->where('status', true)
                ->pluck('student_id');

            $approvedStudentIds = \App\Models\StudentSubject::whereIn('student_id', $studentIds)
                ->where('subject_id', $request->subject_id)
                ->where('status', 'Aprobado')
                ->pluck('student_id')
                ->unique();

            $expectedStudentIds = \App\Models\Student::whereIn('id', $studentIds)
                ->whereHas('user', function ($q) { $q->where('status', 1); })
                ->whereNotIn('id', $approvedStudentIds)
                ->pluck('id');

            $columns = \App\Models\EvaluationColumn::where('subject_id', $request->subject_id)
                ->where('parallel_id', $request->parallel_id)
                ->pluck('id');

            if ($columns->isNotEmpty() && $expectedStudentIds->isNotEmpty()) {
                $qualsByStudent = $qualifications->keyBy('student_id');
                foreach ($expectedStudentIds as $studentId) {
                    $qual = $qualsByStudent->get($studentId);
                    if (!$qual) {
                        DB::rollBack();
                        return response()->json(['error' => 'Hay estudiantes con notas en blanco. Debe completar los registros antes de publicar.'], 422);
                    }

                    $gradedColumns = $qual->details
                        ->whereIn('evaluation_column_id', $columns)
                        ->filter(function ($detail) {
                            return $detail->grade !== null && $detail->grade !== '';
                        })
                        ->pluck('evaluation_column_id')
                        ->unique();

                    if ($gradedColumns->count() < $columns->count()) {
                        DB::rollBack();
                        return response()->json(['error' => 'Hay estudiantes con notas en blanco. Debe completar los registros antes de publicar.'], 422);
                    }
                }
            }

            Qualification::whereIn('id', $qualifications->pluck('id'))->update(['published' => true]);

            // Importante: publicar NO cambia el estado en student_subjects.
            // El docente puede publicar/despublicar notas parciales durante la gestión.
            // El estado (Aprobado/Reprobado) se consolida al ejecutar "Subir de nivel".

            DB::commit();
            return response()->json([
                'message' => 'Notas publicadas correctamente.',
                'published' => true,
                'year' => $year,
            ]);
        } catch (HttpException $e) {
            DB::rollBack();
            return response()->json(['error' => $e->getMessage()], $e->getStatusCode());
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Despublicar notas de una materia+paralelo
     */
    public function unpublish(Request $request)
    {
        $request->validate([
            'subject_id' => 'required|integer|exists:subjects,id',
            'parallel_id' => 'required|integer|exists:parallels,id',
        ]);

        try {
            $this->assertDocenteAssignment($request, (int) $request->subject_id, (int) $request->parallel_id);

            $year = $this->resolveGestion(date('Y'));
            $query = Qualification::where('subject_id', $request->subject_id)
                ->where('parallel_id', $request->parallel_id);
            $this->applyGestionFilter($query, $year);
            $qualifications = $query->get();

            if ($qualifications->isEmpty()) {
                return response()->json(['error' => 'No hay calificaciones para despublicar en la gestión ' . $year . '.'], 422);
            }

            // Bloqueo solo si la materia ya fue consolidada como Aprobada por "Subir de nivel".
            // Publicar/despublicar durante la gestión está permitido (notas parciales).
            $locked = [];
            foreach ($qualifications as $qual) {
                $ssApproved = StudentSubject::where('student_id', $qual->student_id)
                    ->where('subject_id', $qual->subject_id)
                    ->where('status', 'Aprobado')
                    ->exists();

                if ($ssApproved) {
                    $locked[] = $qual->student_id;
                }
            }

            if (!empty($locked)) {
                $locked = array_values(array_unique($locked));
                return response()->json([
                    'error' => 'No se puede despublicar: hay estudiantes con la materia aprobada (consolidada en subir de nivel).',
                    'locked_student_ids' => $locked,
                ], 409);
            }

            Qualification::whereIn('id', $qualifications->pluck('id'))->update(['published' => false]);

            return response()->json([
                'message' => 'Notas despublicadas correctamente.',
                'published' => false,
                'year' => $year,
            ]);
        } catch (HttpException $e) {
            return response()->json(['error' => $e->getMessage()], $e->getStatusCode());
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Actualizar columna (nombre, peso, orden, tipo, parcial)
     */
    public function updateColumn(Request $request, $id)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'weight' => 'required|numeric|min:0|max:1',
            'order' => 'nullable|integer|min:0',
            'type' => 'sometimes|in:teorica,practica',
            'parcial' => 'sometimes|integer|min:1|max:4',
        ]);

        try {
            $column = EvaluationColumn::findOrFail($id);
            $this->assertDocenteAssignment($request, (int) $column->subject_id, (int) $column->parallel_id);
            $this->assertNotPublished((int) $column->subject_id, (int) $column->parallel_id, date('Y'));

            $data = [
                'name' => $request->name,
                'weight' => $request->weight,
            ];
            if ($request->has('order')) {
                $data['order'] = $request->order;
            }
            if ($request->has('type')) {
                $data['type'] = $request->type;
            }
            if ($request->has('parcial')) {
                $data['parcial'] = $request->parcial;
            }
            $column->update($data);

            return response()->json([
                'message' => 'Columna actualizada.',
                'column' => $column,
            ]);
        } catch (HttpException $e) {
            return response()->json(['error' => $e->getMessage()], $e->getStatusCode());
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Guardar nota de recuperación
     */
    public function saveRecoveryGrade(Request $request)
    {
        $request->validate([
            'student_id' => 'required|integer|exists:students,id',
            'subject_id' => 'required|integer|exists:subjects,id',
            'course_id' => 'required|integer|exists:courses,id',
            'parallel_id' => 'required|integer|exists:parallels,id',
            'recovery_grade' => 'nullable|numeric|min:0|max:100',
        ]);

        try {
            $this->assertDocenteAssignment($request, (int) $request->subject_id, (int) $request->parallel_id);
            $this->assertStudentInParallel((int) $request->student_id, (int) $request->parallel_id);
            $this->assertCourseMatchesParallel((int) $request->course_id, (int) $request->parallel_id);
            $this->assertNotPublished((int) $request->subject_id, (int) $request->parallel_id, date('Y'));

            $qualification = Qualification::where('student_id', $request->student_id)
                ->where('subject_id', $request->subject_id)
                ->where('course_id', $request->course_id)
                ->where('parallel_id', $request->parallel_id);
            $this->applyGestionFilter($qualification, date('Y'));
            $qualification = $qualification->first();

            if (! $qualification) {
                return response()->json(['error' => 'No existe calificación para este estudiante.'], 404);
            }

            $qualification->update([
                'recovery_grade' => $request->recovery_grade,
            ]);

            return response()->json([
                'message' => 'Nota de recuperación guardada.',
                'recovery_grade' => $request->recovery_grade,
            ]);
        } catch (HttpException $e) {
            return response()->json(['error' => $e->getMessage()], $e->getStatusCode());
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Actualizar configuración de la materia (pesos teoría/práctica, número de parciales)
     */
    public function updateSubjectConfig(Request $request)
    {
        $request->validate([
            'subject_id' => 'required|integer|exists:subjects,id',
            'parallel_id' => 'required|integer|exists:parallels,id',
            'theory_weight' => 'required|numeric|min:0|max:1',
            'practice_weight' => 'required|numeric|min:0|max:1',
            'num_parciales' => 'required|integer|min:1|max:4',
        ]);

        try {
            $this->assertDocenteAssignment($request, (int) $request->subject_id, (int) $request->parallel_id);
            $this->assertNotPublished((int) $request->subject_id, (int) $request->parallel_id, date('Y'));

            $subject = Subject::findOrFail($request->subject_id);
            $subject->update([
                'theory_weight' => $request->theory_weight,
                'practice_weight' => $request->practice_weight,
                'num_parciales' => $request->num_parciales,
            ]);

            return response()->json([
                'message' => 'Configuración de materia actualizada.',
                'subject' => [
                    'theory_weight' => $subject->theory_weight,
                    'practice_weight' => $subject->practice_weight,
                    'num_parciales' => $subject->num_parciales,
                ],
            ]);
        } catch (HttpException $e) {
            return response()->json(['error' => $e->getMessage()], $e->getStatusCode());
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Informe de parciales por materia
     */
    public function parcialReport(Request $request)
    {
        $request->validate([
            'subject_id' => 'required|integer|exists:subjects,id',
            'parallel_id' => 'required|integer|exists:parallels,id',
        ]);

        try {
            $this->assertDocenteAssignment($request, (int) $request->subject_id, (int) $request->parallel_id);

            $parallel = Parallel::with('course.career')->findOrFail($request->parallel_id);
            $subject = Subject::findOrFail($request->subject_id);
            $year = $this->resolveGestion(date('Y'));

            $columns = EvaluationColumn::where('subject_id', $subject->id)
                ->where('parallel_id', $parallel->id)
                ->orderBy('parcial')
                ->orderBy('order')
                ->get();

            $columnsByParcial = $columns->groupBy('parcial');

            $studentIds = StudentParallel::where('parallel_id', $parallel->id)
                ->where('status', true)
                ->pluck('student_id');

            $students = Student::whereIn('id', $studentIds)
                ->whereHas('user', function ($query) {
                    $query->where('status', 1);
                })
                ->with('user')
                ->get();

            $qualificationsQuery = Qualification::where('subject_id', $subject->id)
                ->where('course_id', $parallel->course_id)
                ->where('parallel_id', $parallel->id)
                ->with('details');
            $this->applyGestionFilter($qualificationsQuery, date('Y'));
            $qualifications = $qualificationsQuery->get()->keyBy('student_id');

            $reportData = $students->map(function ($student) use ($columnsByParcial, $qualifications, $subject) {
                $qual = $qualifications->get($student->id);
                $parciales = [];

                foreach ($columnsByParcial as $parcialNum => $parcialCols) {
                    $theoSum = 0;
                    $theoWeightSum = 0;
                    $praSum = 0;
                    $praWeightSum = 0;

                    foreach ($parcialCols as $col) {
                        $detail = $qual?->details->firstWhere('evaluation_column_id', $col->id);
                        $grade = $detail?->grade;

                        if ($grade !== null) {
                            if ($col->type === 'teorica') {
                                $theoSum += $grade * $col->weight;
                                $theoWeightSum += $col->weight;
                            } else {
                                $praSum += $grade * $col->weight;
                                $praWeightSum += $col->weight;
                            }
                        }
                    }

                    $theoAvg = $theoWeightSum > 0 ? round($theoSum / $theoWeightSum, 2) : null;
                    $praAvg = $praWeightSum > 0 ? round($praSum / $praWeightSum, 2) : null;

                    $parcialFinal = null;
                    if ($theoAvg !== null && $praAvg !== null) {
                        $parcialFinal = round(
                            ($theoAvg * $subject->theory_weight) + ($praAvg * $subject->practice_weight),
                            2
                        );
                    } elseif ($theoAvg !== null) {
                        $parcialFinal = $theoAvg;
                    } elseif ($praAvg !== null) {
                        $parcialFinal = $praAvg;
                    }

                    $parciales[$parcialNum] = [
                        'theoretical_average' => $theoAvg,
                        'practical_average' => $praAvg,
                        'final_grade' => $parcialFinal,
                    ];
                }

                $promedioFinal = null;
                $validParciales = array_filter($parciales, fn ($p) => $p['final_grade'] !== null);
                if (count($validParciales) > 0) {
                    $sum = array_sum(array_map(fn ($p) => $p['final_grade'], $validParciales));
                    $promedioFinal = round($sum / count($validParciales), 2);
                }

                $observation = null;
                $effectiveGrade = $promedioFinal;
                $passedWithRecovery = $qual?->recovery_grade !== null && $promedioFinal !== null && $promedioFinal < 61 && $qual->recovery_grade >= 51;
                if ($passedWithRecovery) {
                    $effectiveGrade = $qual->recovery_grade;
                }
                if ($effectiveGrade !== null) {
                    $observation = $effectiveGrade >= 61 ? 'Aprobado' : 'Reprobado';
                    if ($passedWithRecovery) {
                        $observation = 'Aprobado con recuperación';
                    }
                } else {
                    $observation = 'Abandono';
                }

                return [
                    'id' => $student->id,
                    'name' => trim(($student->user->name ?? '').' '.($student->user->first_lastname ?? '').' '.($student->user->second_lastname ?? '')),
                    'ci' => $student->user->ci ?? '',
                    'parciales' => $parciales,
                    'promedio_final' => $promedioFinal,
                    'recovery_grade' => $qual?->recovery_grade,
                    'observation' => $observation,
                ];
            });

            $totalStudents = $reportData->count();
            $aprobados = $reportData->where('observation', 'Aprobado')->count();
            $reprobados = $reportData->where('observation', 'Reprobado')->count();
            $promedioGeneral = $reportData->where('promedio_final', '!==', null)
                ->avg('promedio_final');

            return response()->json([
                'subject' => [
                    'id' => $subject->id,
                    'name' => $subject->name,
                    'sigla' => $subject->sigla,
                    'theory_weight' => $subject->theory_weight,
                    'practice_weight' => $subject->practice_weight,
                    'num_parciales' => $subject->num_parciales,
                ],
                'parallel' => [
                    'id' => $parallel->id,
                    'paralelo' => $parallel->paralelo,
                    'turno' => $parallel->turno,
                ],
                'career' => $parallel->course?->career ? $parallel->course->career->only(['id', 'name', 'type']) : null,
                'columns_by_parcial' => $columnsByParcial->map(function ($cols) {
                    return $cols->map(fn ($c) => [
                        'id' => $c->id,
                        'name' => $c->name,
                        'type' => $c->type,
                        'weight' => $c->weight,
                    ])->values();
                }),
                'students' => $reportData,
                'summary' => [
                    'total_estudiantes' => $totalStudents,
                    'aprobados' => $aprobados,
                    'reprobados' => $reprobados,
                    'promedio_general' => (int) round($promedioGeneral),
                ],
            ]);
        } catch (HttpException $e) {
            return response()->json(['error' => $e->getMessage()], $e->getStatusCode());
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Listado general de calificaciones de un paralelo: matriz estudiantes x materias
     */
    public function generalByParallel(int $parallelId, Request $request)
    {
        try {
            $parallel = Parallel::with('course.career')->findOrFail($parallelId);
            $course = $parallel->course;
            $year = date('Y');

            $subjects = Subject::where('career_id', $course->career_id)
                ->where('level', $course->level)
                ->orderBy('name')
                ->get(['id', 'name', 'sigla']);

            $qualificationsQuery = Qualification::where('course_id', $course->id)
                ->where('parallel_id', $parallelId)
                ->whereIn('subject_id', $subjects->pluck('id'));

            if ($year) {
                $qualificationsQuery->where(function ($q) use ($year) {
                    $q->where('gestion', $year)
                      ->orWhere(function ($q2) use ($year) {
                          $q2->whereNull('gestion')->whereYear('created_at', $year);
                      });
                });
            }

            $qualifications = $qualificationsQuery->get()
                ->keyBy(fn ($q) => $q->student_id.'_'.$q->subject_id);

            if ($year) {
                $studentIds = $qualifications->pluck('student_id')->unique();
            } else {
                $studentIds = StudentParallel::where('parallel_id', $parallelId)
                    ->where('status', true)
                    ->pluck('student_id');
            }

            $students = Student::whereIn('id', $studentIds)
                ->with('user')
                ->get();

            $rows = $students->map(function ($student) use ($subjects, $qualifications) {
                $grades = [];
                $sum = 0;
                $count = 0;

                foreach ($subjects as $subject) {
                    $qual = $qualifications->get($student->id.'_'.$subject->id);
                    $final = $qual?->final_grade;
                    $recoveryGrade = $qual?->recovery_grade;

                    $displayGrade = $final;
                    if ($recoveryGrade !== null && $final !== null && $final < 61) {
                        $displayGrade = $recoveryGrade;
                    }

                    $grades[$subject->id] = $displayGrade !== null ? round($displayGrade, 2) : null;
                    if ($displayGrade !== null) {
                        $sum += $displayGrade;
                        $count++;
                    }
                }

                return [
                    'id' => $student->id,
                    'name' => trim(($student->user->name ?? '').' '.($student->user->first_lastname ?? '').' '.($student->user->second_lastname ?? '')),
                    'ci' => $student->user->ci ?? '—',
                    'grades' => $grades,
                    'average' => $count > 0 ? round($sum / $count, 2) : null,
                ];
            });

            $appliedGrades = collect($rows->pluck('grades')->toArray());
            $allGrades = [];
            foreach ($appliedGrades as $studentGrades) {
                foreach ($studentGrades as $grade) {
                    if ($grade !== null) {
                        $allGrades[] = $grade;
                    }
                }
            }

            $approved = collect($allGrades)->filter(fn ($g) => $g >= 61)->count();
            $failed = collect($allGrades)->filter(fn ($g) => $g < 61)->count();

            $availableYears = Qualification::where('course_id', $course->id)
                ->where('parallel_id', $parallelId)
                ->selectRaw('COALESCE(gestion, YEAR(created_at)) as y')
                ->distinct()
                ->orderByDesc('y')
                ->pluck('y')
                ->filter()
                ->values();

            return response()->json([
                'parallel' => $parallel,
                'course' => $course->only(['id', 'name', 'level']),
                'career' => $course->career ? $course->career->only(['id', 'name', 'type']) : null,
                'year' => $year ? (int) $year : null,
                'available_years' => $availableYears,
                'subjects' => $subjects,
                'students' => $rows,
                'summary' => [
                    'promedio_general' => count($allGrades) > 0 ? (int) round(array_sum($allGrades) / count($allGrades)) : null,
                    'aprobados' => $approved,
                    'reprobados' => $failed,
                    'total_notas' => count($allGrades),
                    'total_estudiantes' => $rows->count(),
                    'total_materias' => $subjects->count(),
                ],
            ]);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Gestiones (años) con calificaciones registradas
     */
    public function years()
    {
        try {
            $years = Qualification::selectRaw('COALESCE(gestion, YEAR(created_at)) as y')
                ->distinct()
                ->orderByDesc('y')
                ->pluck('y')
                ->filter()
                ->values();

            return response()->json([
                'years' => $years,
            ]);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Exportar calificaciones de un paralelo y gestión a Excel.
     */
    public function exportCalificaciones(Request $request)
    {
        $request->validate([
            'parallel_id' => 'required|integer|exists:parallels,id',
            'year' => 'required|integer|min:1900|max:2100',
        ]);

        try {
            $service = new GradeExportService;
            $path = $service->generate((int) $request->parallel_id, (int) $request->year);

            $parallel = Parallel::with('course')->find($request->parallel_id);
            $filename = 'Calificaciones_'.($parallel?->course?->name ?? 'curso')
                .'_'.($parallel?->paralelo ?? '')
                .'_'.$request->year.'.xlsx';
            $filename = str_replace(' ', '_', $filename);

            return response()->download($path, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
                'Pragma' => 'no-cache',
                'Expires' => '0',
            ])->deleteFileAfterSend(true);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Exportar informe de parciales a Excel
     */
    public function exportParcialReport(Request $request)
    {
        $request->validate([
            'subject_id' => 'required|integer|exists:subjects,id',
            'parallel_id' => 'required|integer|exists:parallels,id',
        ]);

        try {
            $this->assertDocenteAssignment($request, (int) $request->subject_id, (int) $request->parallel_id);

            $year = $this->resolveGestion(date('Y'));
            $service = new ParcialReportExportService;
            $path = $service->generate((int) $request->subject_id, (int) $request->parallel_id, $year);

            $subject = Subject::find($request->subject_id);
            $parallel = Parallel::with('course')->find($request->parallel_id);
            $filename = 'Informe_Parciales_'.($subject?->sigla ?? 'materia')
                .'_'.($parallel?->paralelo ?? '')
                .'.xlsx';
            $filename = str_replace(' ', '_', $filename);

            return response()->download($path, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
                'Pragma' => 'no-cache',
                'Expires' => '0',
            ])->deleteFileAfterSend(true);
        } catch (HttpException $e) {
            return response()->json(['error' => $e->getMessage()], $e->getStatusCode());
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    private function getAuthenticatedDocente(Request $request): Docente
    {
        $docente = Docente::where('user_id', $request->user()->id)->first();

        if (!$docente) {
            throw new HttpException(403, 'Tu usuario no tiene perfil de docente activo.');
        }

        return $docente;
    }

    private function assertDocenteAssignment(Request $request, int $subjectId, int $parallelId): void
    {
        if ($request->user()->roles->contains('id', 1)) {
            return;
        }

        $docente = $this->getAuthenticatedDocente($request);

        $assigned = DB::table('docente_subject')
            ->where('docente_id', $docente->id)
            ->where('subject_id', $subjectId)
            ->where('parallel_id', $parallelId)
            ->where('status', true)
            ->exists();

        if (!$assigned) {
            throw new HttpException(403, 'No tienes una asignación activa para esta materia y paralelo.');
        }
    }

    private function assertStudentInParallel(int $studentId, int $parallelId): void
    {
        $assigned = StudentParallel::where('student_id', $studentId)
            ->where('parallel_id', $parallelId)
            ->where('status', true)
            ->exists();

        if (!$assigned) {
            throw new HttpException(403, 'El estudiante no pertenece al paralelo seleccionado.');
        }
    }

    private function assertEvaluationColumn(int $columnId, int $subjectId, int $parallelId): EvaluationColumn
    {
        $column = EvaluationColumn::where('id', $columnId)
            ->where('subject_id', $subjectId)
            ->where('parallel_id', $parallelId)
            ->first();

        if (!$column) {
            throw new HttpException(422, 'La columna no pertenece a la materia y paralelo seleccionados.');
        }

        return $column;
    }

    private function assertCourseMatchesParallel(int $courseId, int $parallelId): void
    {
        $matches = Parallel::where('id', $parallelId)
            ->where('course_id', $courseId)
            ->exists();

        if (!$matches) {
            throw new HttpException(422, 'El curso no corresponde al paralelo seleccionado.');
        }
    }

    private function resolveGestion($year): int
    {
        $gestion = is_numeric($year) ? (int) $year : (int) date('Y');
        if ($gestion < 2000 || $gestion > 2100) {
            throw new HttpException(422, 'La gestión indicada no es válida.');
        }
        return $gestion;
    }

    private function applyGestionFilter($query, $year): void
    {
        if ($year === null || $year === '') {
            return;
        }
        $gestion = $this->resolveGestion($year);
        $query->where(function ($q) use ($gestion) {
            $q->where('gestion', $gestion)
              ->orWhere(function ($q2) use ($gestion) {
                  $q2->whereNull('gestion')->whereYear('created_at', $gestion);
              });
        });
    }

    private function assertNotPublished(int $subjectId, int $parallelId, $year = null): void
    {
        $gestion = $this->resolveGestion($year ?? date('Y'));
        $query = Qualification::where('subject_id', $subjectId)
            ->where('parallel_id', $parallelId)
            ->where('published', true);
        $this->applyGestionFilter($query, $gestion);

        if ($query->exists()) {
            throw new HttpException(409, 'Las notas de la gestión ' . $gestion . ' están publicadas. Despublícalas antes de modificarlas (solo si no hay materias aprobadas fijadas).');
        }
    }

    private function isQualificationApproved($qual): bool
    {
        $final = $qual->final_grade;
        $recovery = $qual->recovery_grade;
        if ($final === null) {
            return false;
        }
        if ((float) $final >= 61) {
            return true;
        }
        return $recovery !== null && (float) $recovery >= 51;
    }

    /**
     * Calcular promedio ponderado de un tipo específico (teorica/practica)
     */
    private function calculateTypeAverage($columns, $details, string $type): ?float
    {
        $sum = 0;
        $weightSum = 0;

        foreach ($columns as $col) {
            if ($col->type !== $type) {
                continue;
            }

            $detail = $details instanceof Collection
                ? $details->firstWhere('evaluation_column_id', $col->id)
                : collect($details)->firstWhere('evaluation_column_id', $col->id);

            if ($detail && $detail->grade !== null) {
                $sum += $detail->grade * $col->weight;
                $weightSum += $col->weight;
            }
        }

        return $weightSum > 0 ? $sum / $weightSum : null;
    }

    /**
     * Calcular nota final con ponderación teoría/práctica
     */
    private function calculateFinalGrade(?float $theoreticalAvg, ?float $practicalAvg, ?Subject $subject): ?float
    {
        if (! $subject) {
            if ($theoreticalAvg !== null && $practicalAvg !== null) {
                return ($theoreticalAvg + $practicalAvg) / 2;
            }

            return $theoreticalAvg ?? $practicalAvg;
        }

        if ($theoreticalAvg !== null && $practicalAvg !== null) {
            return ($theoreticalAvg * $subject->theory_weight) + ($practicalAvg * $subject->practice_weight);
        }

        if ($theoreticalAvg !== null) {
            return $theoreticalAvg;
        }

        if ($practicalAvg !== null) {
            return $practicalAvg;
        }

        return null;
    }
}
