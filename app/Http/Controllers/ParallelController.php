<?php

namespace App\Http\Controllers;

use App\Models\Course;
use App\Models\Parallel;
use App\Models\StudentParallel;
use Exception;
use Illuminate\Http\Request;

class ParallelController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        try{
            //$parallels = Parallel::where('course_id',$request->courseId)->get();
            //$parallels = Parallel::where('course_id', $request->courseId)->withCount('students')->get();
            $parallels = Parallel::where('course_id', $request->courseId)
                ->withCount([
                    'students as students_count' => function ($query) {
                        $query->where('status', true);
                        // o ->where('status', 1);
                    }
                ])
                ->get();
            $totalCapacity = $parallels->sum('limit');

            return response()->json([
                'summary' => [
                    'total_students' => 0,
                    'total_capacity' => $totalCapacity,
                ],
                'parallels' => $parallels
            ]);
        }catch(Exception $e){
            return response()->json([],500);
        }
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        try{
            $validated = $request->validate([
                'course_id' => ['required', 'integer', 'exists:courses,id'],
                'parallel' => ['required', 'string', 'max:2'],
                'limit' => ['required', 'integer', 'min:1', 'max:100'],
                'turno' => ['required', 'in:Mañana,Tarde,Noche']
            ]);

            $parallel = Parallel::create([
                'course_id' => $request->course_id,
                'paralelo' => $request->parallel,
                'limit' => $request->limit,
                'turno' => $request->turno
            ]);

            return response()->json([
                'message' => 'Paralelo creado correctamente',
                'parallel' => $parallel
            ], 201);

        }catch(Exception $e){
            return response()->json([
                'error' => 'Error al crear el paralelo',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    public function getFirstCourse(Request $request, $id)
    {
        try {
            $level = (int) $request->query('level', 1);

            $course = Course::where('career_id', $id)
                ->where('level', $level)
                ->first();

            if (!$course) {
                return response()->json([
                    'message' => 'No se encontró un curso para esta carrera.'
                ], 404);
            }

            $parallels = Parallel::where('course_id', $course->id)->where('status', 1)
                ->withCount([
                    'students as students_count' => function ($query) {
                        $query->where('status', true);
                    }
                ])->get()->map(function ($parallel) {
                    $parallel->available = $parallel->limit - $parallel->students_count;
                    return $parallel;
                })->filter(function ($parallel) {
                    return $parallel->available > 0;
                })->values();

            return response()->json([
                'parallels' => $parallels
            ], 200);
        } catch (Exception $e) {
            return response()->json([
                'message' => 'Error interno del servidor.'.$e,
            ], 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(Parallel $parallel)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Parallel $parallel)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Parallel $parallel)
    {
        try{
            $validated = $request->validate([
                'course_id' => ['required', 'integer', 'exists:courses,id'],
                'parallel' => ['required', 'string', 'max:2'],
                'limit' => ['required', 'integer', 'min:1', 'max:100'],
                'turno' => ['required', 'in:Mañana,Tarde,Noche']
            ]);

            //Validar para cambiar limite
            $p = Parallel::withCount([
                'students as students_count' => function ($query) {
                $query->where('status', true);
            }])->findOrFail($parallel->id);

            if($p->students_count <= $request->limit){
                $parallel->course_id = $request->course_id;
                $parallel->paralelo = $request->parallel;
                $parallel->limit = $request->limit;
                $parallel->turno = $request->turno;
                $parallel->save();
            }else{
                return response()->json(['message' => 'No se puede reducir el cupo'],422);
            }
            return response()->json(['message' => 'Paralelo actualizado'],200);

        }catch(Exception $e){
            return response()->json(
                ['data' => null,
                'error' => $e],
            500);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Parallel $parallel)
    {
        //
    }

    /**
     * Lista los estudiantes activos de un paralelo
     */
    public function students(Parallel $parallel)
    {
        try {
            $course = Course::with('career')->findOrFail($parallel->course_id);
            $career = $course->career;

            $subjects = \App\Models\Subject::where('career_id', $course->career_id)
                ->where('level', $course->level)
                ->orderBy('name')
                ->get(['id', 'name', 'sigla', 'level']);

            $studentParallels = StudentParallel::where('parallel_id', $parallel->id)
                ->where('status', true)
                ->with('student.user')
                ->get();

            $studentIds = $studentParallels->pluck('student_id')->filter()->values();

            $qualifications = \App\Models\Qualification::whereIn('student_id', $studentIds)
                ->whereIn('subject_id', $subjects->pluck('id'))
                ->get()
                ->groupBy('student_id');

            $studentSubjects = \App\Models\StudentSubject::whereIn('student_id', $studentIds)
                ->whereIn('subject_id', $subjects->pluck('id'))
                ->get()
                ->groupBy('student_id');

            $students = $studentParallels
                ->map(function ($sp) use ($career, $subjects, $qualifications, $studentSubjects) {
                    $student = $sp->student;
                    $user = $student?->user;

                    $studentQuals = $qualifications->get($student->id, collect())->keyBy('subject_id');
                    $studentSubs = $studentSubjects->get($student->id, collect())->groupBy('subject_id');

                    $subjectGrades = $subjects->map(function ($subject) use ($studentQuals, $studentSubs) {
                        $q = $studentQuals->get($subject->id);
                        $subs = $studentSubs->get($subject->id, collect());
                        $latestReg = $subs->where('status', 'Registrado')->sortByDesc('id')->first();
                        $hasAnySubjectRecord = $subs->count() > 0;
                        $isFalta = !$hasAnySubjectRecord || ($subs->contains(fn($ss) => $ss->status === 'Falta') && !$latestReg && !$subs->contains(fn($ss) => in_array($ss->status, ['Aprobado','Reprobado'])));

                        // Si la materia fue reinscrita (nuevo Registro) después de la calificación,
                        // la nota anterior pertenece al intento reprobado y no debe mostrarse.
                        $isStaleAttemptGrade = $q && $latestReg && $latestReg->created_at > $q->updated_at;
                        if ($isStaleAttemptGrade) {
                            $q = null;
                        }

                        $final = $q?->final_grade;
                        $recovery = $q?->recovery_grade;
                        $hasAnyGrade = $final !== null || $recovery !== null;
                        $published = (bool) ($q?->published ?? false);

                        // Nota a mostrar: si hay recuperación usarla como referencia final visible, si no la final
                        $displayGrade = $recovery !== null ? $recovery : $final;

                        $isMissingRegistration = $isFalta && !$hasAnyGrade;
                        $missingPublish = $hasAnyGrade && !$published;

                        return [
                            'subject_id' => $subject->id,
                            'sigla' => $subject->sigla,
                            'name' => $subject->name,
                            'final_grade' => $final,
                            'recovery_grade' => $recovery,
                            'display_grade' => $displayGrade,
                            'published' => $published,
                            'has_grade' => $hasAnyGrade,
                            'missing_publish' => $missingPublish,
                            'is_falta' => $isMissingRegistration,
                            'registration_status' => $latestReg ? 'Registrado' : ($subs->sortByDesc('id')->first()?->status ?? 'Falta'),
                        ];
                    })->values();

                    $missingPublishCount = $subjectGrades->where('missing_publish', true)->count();
                    $missingGradeCount = $subjectGrades->where('has_grade', false)->where('is_falta', false)->count();
                    $faltaCount = $subjectGrades->where('is_falta', true)->count();

                    $paternal = trim((string) ($user?->first_lastname ?? ''));
                    $maternal = trim((string) ($user?->second_lastname ?? ''));
                    $names = trim((string) ($user?->name ?? ''));
                    $fullName = trim(implode(' ', array_filter([$paternal, $maternal, $names])));

                    return [
                        'id'              => $student->id,
                        'name'            => $fullName,
                        'first_lastname'  => $paternal,
                        'second_lastname' => $maternal,
                        'names'           => $names,
                        'can_advance'     => false, // no usado en esta vista
                        'block_reasons'   => [],
                        'subjects'        => $subjectGrades,
                        'missing_publish_count' => $missingPublishCount,
                        'missing_grade_count'   => $missingGradeCount,
                        'falta_count'           => $faltaCount,
                        'has_pending_publish'   => $missingPublishCount > 0,
                    ];
                })
                ->sortBy(function ($s) {
                    return mb_strtolower(trim(($s['first_lastname'] ?? '') . ' ' . ($s['second_lastname'] ?? '') . ' ' . ($s['names'] ?? '')));
                })
                ->values();

            return response()->json([
                'parallel' => $parallel->only(['id', 'paralelo', 'turno', 'limit']),
                'course' => [
                    'id' => $course->id,
                    'name' => $course->name,
                    'level' => $course->level,
                    'career_name' => $career?->name,
                ],
                'subjects' => $subjects,
                'students' => $students,
                'total'    => $students->count(),
            ]);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function toggleStatus(Parallel $parallel)
    {
        try {
            if($parallel->status){
                //validar que no haya estudiantes
                $p = Parallel::withCount([
                    'students as students_count' => function ($query) {
                    $query->where('status', true);
                }])->findOrFail($parallel->id);

                if($p->students_count > 0){
                    return response()->json([
                        'message' => 'El paralelo no puede modificarse.'
                    ],422);
                }
            }

            $parallel->status = $parallel->status ? 0 : 1;
            $parallel->save();

            return response()->json([
                'status' => $parallel->status,
                'message' => $parallel->status ? 'Paralelo activada correctamente.' : 'Paralelo desactivada correctamente.',
            ],200);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'No se pudo cambiar el estado del paralelo.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
