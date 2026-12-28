<?php

namespace App\Http\Controllers;

use App\Models\Parallel;
use App\Models\Career;
use App\Models\Course;
use App\Models\Qualification;
use App\Models\Student;
use App\Models\StudentCareer;
use App\Models\StudentConvalidation;
use App\Models\StudentParallel;
use App\Models\StudentSubject;
use App\Models\Subject;
use App\Models\User;
use App\Models\UserRoles;
use Illuminate\Support\Facades\Hash;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

use function Illuminate\Support\now;

class StudentController extends Controller
{
    /** @var array IDs de student_subject ya procesadas en evaluateAdvance (evita duplicar) */
    private array $processedSubjectIds = [];

    /**
     * Pre-registro de estudiantes a un courses.
     */
    public function index(Request $request)
    {
        try{
            $perPage = $request->input('per_page', 10);
            $search  = $request->input('search');

            $query = Student::select([
                'id',
                'user_id',
                'birth_certificate',
                'user_id',
                'school_diploma',
                'carnet'
            ])->with([
                'user:id,name,first_lastname,second_lastname,email,cellphone,ci,status',
                'studentCareers.career:id,name',
            ]);

            if ($search) {
                $query->whereHas('user', function ($q) use ($search) {
                    $q->where('name', 'like', "%$search%")
                      ->orWhere('first_lastname', 'like', "%$search%")
                      ->orWhere('second_lastname', 'like', "%$search%")
                      ->orWhere('ci', 'like', "%$search%")
                      ->orWhere('email', 'like', "%$search%");
                });
            }
            $total = Student::count();

            $actives = Student::join('users', 'users.id', '=', 'students.user_id')
                ->where('users.status', 1)
                ->count();

            $inactive = Student::join('users', 'users.id', '=', 'students.user_id')
                ->where('users.status', 0)
                ->count();

            return response()->json([
                'students' => $query->paginate($perPage),
                'total'    => $total,
                'actives'  => $actives,
                'inactive' => $inactive,
            ]);
        }catch(\Exception $e){
            return response()->json([
                'message' => 'Error al obtener estudiantes.',
            ], 500);
        }
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {

    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            // User
            'name' => ['required', 'string', 'max:255'],
            'first_lastname' => ['required', 'string', 'max:255'],
            'second_lastname' => ['nullable', 'string', 'max:255'],
            'ci' => ['required', 'string', 'max:12', 'unique:users,ci'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'cellphone' => ['nullable', 'numeric', 'max:99999999'],

            // Student
            'career_id' => ['required', 'exists:careers,id'],
            'birth_certificate' => ['required'],
            'school_diploma' => ['required'],
            'carnet' => ['required'],
            'parallel_id' => ['required', 'exists:parallels,id'],
            'matricula' => ['nullable', 'string', 'max:20'],

            // Convalidación (opcional)
            'convalidation_type' => ['nullable', 'in:BTH,Tecnico_Medio'],
        ], [
            'ci.unique' => 'El C.I. ya está registrado',
            'email.unique' => 'El correo electrónico ya está registrado',
        ]);

        DB::beginTransaction();

        try {

            $career = Career::findOrFail($validated['career_id']);

            // Determinar nivel de inicio según convalidación
            $startLevel = 1;
            if (!empty($validated['convalidation_type'])) {
                $startLevel = $this->calculateConvalidationStartLevel(
                    $validated['convalidation_type'],
                    $career
                );
            }

            $parallel = Parallel::with('course')->findOrFail($validated['parallel_id']);
            $this->assertParallelAvailableForCareer($parallel, (int) $career->id, $startLevel);

            $user = User::create([
                'name' => $validated['name'],
                'first_lastname' => $validated['first_lastname'],
                'second_lastname' => $validated['second_lastname'] ?? null,
                'ci' => $validated['ci'],
                'email' => $validated['email'],
                'cellphone' => $validated['cellphone'] == 0 ? null : $validated['cellphone'],
                'password' => Hash::make($validated['ci'])
            ]);

            $student = Student::create([
                'user_id' => $user->id,
                'birth_certificate' => $validated['birth_certificate'],
                'school_diploma' => $validated['school_diploma'],
                'carnet' => $validated['carnet'],
            ]);

            StudentCareer::create([
                'student_id' => $student->id,
                'career_id' => $validated['career_id'],
                'enrolled' => now(),
                'matricula' => $validated['matricula'] ?? $this->generateMatricula($career, $user),
            ]);

            UserRoles::create([
                'user_id' => $user->id,
                'role_id' => 4,
            ]);

            StudentParallel::create([
                'student_id' => $student->id,
                'parallel_id' => $parallel->id,
                'turno' => $parallel->turno,
            ]);

            if (!empty($validated['convalidation_type'])) {
                // Registrar convalidación
                StudentConvalidation::create([
                    'student_id' => $student->id,
                    'career_id' => $validated['career_id'],
                    'type' => $validated['convalidation_type'],
                    'start_level' => $startLevel,
                ]);
            }

            // Asignar materias DESDE el nivel de inicio (las anteriores NO se crean)
            $subjects = Subject::where('career_id', $validated['career_id'])
                ->where('level', '>=', $startLevel)
                ->orderBy('level')
                ->get();

            $gestion = (int) date('Y');
            foreach ($subjects as $s) {
                StudentSubject::create([
                    'student_id' => $student->id,
                    'subject_id' => $s->id,
                    'status' => $s->level == $startLevel ? 'Registrado' : 'Falta',
                    'gestion' => $gestion,
                ]);
            }

            DB::commit();

            return response()->json([
                'message' => 'Estudiante registrado correctamente.',
                'convalidation' => !empty($validated['convalidation_type']) ? [
                    'type' => $validated['convalidation_type'],
                    'start_level' => $startLevel,
                ] : null,
            ], 201);

        } catch (Exception $e) {

            DB::rollBack();

            return response()->json([
                'message' => 'Error al registrar el estudiante.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function storeFromUser(Request $request)
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'career_id' => ['required', 'exists:careers,id'],
            'parallel_id' => ['required', 'exists:parallels,id'],
            'birth_certificate' => ['required'],
            'school_diploma' => ['required'],
            'carnet' => ['required'],
            'convalidation_type' => ['nullable', 'in:BTH,Tecnico_Medio'],
        ]);

        $exists = Student::where('user_id', $validated['user_id'])->exists();
        if ($exists) {
            return response()->json(['message' => 'Este usuario ya tiene un registro de estudiante.'], 422);
        }

        DB::beginTransaction();

        try {
            $user = User::findOrFail($validated['user_id']);
            $career = Career::findOrFail($validated['career_id']);

            $startLevel = 1;
            if (!empty($validated['convalidation_type'])) {
                $startLevel = $this->calculateConvalidationStartLevel(
                    $validated['convalidation_type'],
                    $career
                );
            }

            $parallel = Parallel::with('course')->findOrFail($validated['parallel_id']);
            $this->assertParallelAvailableForCareer($parallel, (int) $career->id, $startLevel);

            $student = Student::create([
                'user_id' => $user->id,
                'birth_certificate' => $validated['birth_certificate'],
                'school_diploma' => $validated['school_diploma'],
                'carnet' => $validated['carnet'],
            ]);

            $matricula = $validated['matricula'] ?? $this->generateMatricula($career, $user);

            StudentCareer::create([
                'student_id' => $student->id,
                'career_id' => $validated['career_id'],
                'enrolled' => now(),
                'matricula' => $matricula,
            ]);

            $hasRole = UserRoles::where('user_id', $user->id)
                ->where('role_id', 4)
                ->exists();

            if (!$hasRole) {
                UserRoles::create([
                    'user_id' => $user->id,
                    'role_id' => 4,
                ]);
            }

            StudentParallel::create([
                'student_id' => $student->id,
                'parallel_id' => $parallel->id,
                'turno' => $parallel->turno,
            ]);

            if (!empty($validated['convalidation_type'])) {
                StudentConvalidation::create([
                    'student_id' => $student->id,
                    'career_id' => $validated['career_id'],
                    'type' => $validated['convalidation_type'],
                    'start_level' => $startLevel,
                ]);
            }

            $subjects = Subject::where('career_id', $validated['career_id'])
                ->where('level', '>=', $startLevel)
                ->orderBy('level')
                ->get();

            $gestion = (int) date('Y');
            foreach ($subjects as $s) {
                StudentSubject::create([
                    'student_id' => $student->id,
                    'subject_id' => $s->id,
                    'status' => $s->level == $startLevel ? 'Registrado' : 'Falta',
                    'gestion' => $gestion,
                ]);
            }

            DB::commit();

            return response()->json([
                'message' => 'Estudiante registrado correctamente.',
            ], 201);

        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Error al registrar el estudiante.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    private function getLastInactiveParallelForCareer(int $studentId, int $careerId): ?StudentParallel
    {
        return StudentParallel::where('student_id', $studentId)
            ->whereHas('parallel.course', function ($query) use ($careerId) {
                $query->where('career_id', $careerId);
            })
            ->where('status', false)
            ->with('parallel.course')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Calcula (sin persistir) cómo quedarían las materias al readmitir.
     * Regla: conserva Aprobado/Reprobado; no aprobado se recalcula en toda la carrera.
     */
    private function computeReinstateAssignments(Student $student, int $careerId, int $maxSubjects = 6): array
    {
        $careerSubjects = Subject::where('career_id', $careerId)
            ->with('prerequisite:id,sigla,name')
            ->orderBy('level')
            ->orderBy('name')
            ->get();
        $careerSubjectIds = $careerSubjects->pluck('id');

        $allStudentSubjects = StudentSubject::where('student_id', $student->id)
            ->whereIn('subject_id', $careerSubjectIds)
            ->get();
        $studentSubjects = $allStudentSubjects->keyBy('subject_id');
        $hasStatus = function ($subjectId, string $status) use ($allStudentSubjects): bool {
            return $allStudentSubjects->contains(fn($ss) => (int) $ss->subject_id === (int) $subjectId && $ss->status === $status);
        };

        $publishedGrades = Qualification::where('student_id', $student->id)
            ->where('published', true)
            ->whereIn('subject_id', $careerSubjectIds)
            ->get()
            ->keyBy('subject_id');

        $isPassedSubject = function ($subjectId) use ($hasStatus, $publishedGrades): bool {
            if ($hasStatus($subjectId, 'Aprobado')) {
                return true;
            }
            $qual = $publishedGrades->get($subjectId);
            $finalGrade = $qual?->final_grade;
            $recoveryGrade = $qual?->recovery_grade;
            $passed = $finalGrade !== null && $finalGrade >= 61;
            $passedWithRecovery = $recoveryGrade !== null && $recoveryGrade >= 51 && !$passed;
            return $passed || $passedWithRecovery;
        };

        $result = [];
        $subjectsToEvaluate = $careerSubjects->sortBy([['level', 'asc'], ['name', 'asc']]);

        $registeredCount = 0;

        foreach ($subjectsToEvaluate as $subject) {
            // Skip aprobadas: no mostrar y no contar para el límite
            if ($isPassedSubject($subject->id)) {
                continue;
            }

            $existing = $studentSubjects->get($subject->id);
            $currentStatus = $existing?->status ?? 'Sin registro';

            // Si ya está Reprobado, conservar historial y permitir reasignación (nuevo registro Registrado)
            $isReprobado = $hasStatus($subject->id, 'Reprobado');
            $prerequisiteMet = true;
            $reason = $isReprobado ? 'Materia reprobada (se conserva historial). Puede reasignarse.' : 'Sin prerrequisito pendiente.';
            $prerequisiteSigla = null;
            if ($subject->subject_id) {
                $prerequisiteMet = $isPassedSubject($subject->subject_id);
                $pr = $subject->prerequisite;
                $prerequisiteSigla = $pr?->sigla;
                $reason = $prerequisiteMet
                    ? ($isReprobado ? 'Reprobada; prerrequisito cumplido: ' . ($pr?->sigla ?? 'N/A') . '.' : 'Prerrequisito cumplido: ' . ($pr?->sigla ?? 'N/A') . '.')
                    : 'Prerrequisito no cumplido: ' . ($pr?->sigla ?? 'N/A') . '.';
            }

            if ($isReprobado) {
                $willAssign = $prerequisiteMet && ($registeredCount < $maxSubjects);
                if ($willAssign) {
                    $registeredCount++;
                }
                $result[] = [
                    'subject_id' => $subject->id,
                    'sigla' => $subject->sigla,
                    'name' => $subject->name,
                    'level' => (int) $subject->level,
                    'current_status' => $currentStatus,
                    'resulting_status' => $willAssign ? 'Registrado' : 'Reprobado',
                    'action' => $willAssign ? 'enroll' : 'kept',
                    'reason' => $reason . ($prerequisiteMet ? '' : ''),
                    'prerequisite_sigla' => $prerequisiteSigla,
                    'prerequisite_met' => $prerequisiteMet,
                    'select_options' => ['no-asignar' => 'No asignar', 'assign' => 'Asignar'],
                    'default_action' => $willAssign ? 'assign' : 'no-asignar',
                    'counts_for_limit' => $willAssign,
                    'limit_note' => (!$willAssign && $prerequisiteMet && $registeredCount >= $maxSubjects) ? ' (límite alcanzado)' : '',
                ];
                continue;
            }

            // Materias sin registro o en Falta: evaluar prerrequisito
            $prerequisiteMet = true;
            $reason = 'Sin prerrequisito pendiente.';
            $prerequisiteSigla = null;
            if ($subject->subject_id) {
                $prerequisiteMet = $isPassedSubject($subject->subject_id);
                $pr = $subject->prerequisite;
                $prerequisiteSigla = $pr?->sigla;
                $reason = $prerequisiteMet
                    ? 'Prerrequisito cumplido: ' . ($pr?->sigla ?? 'N/A') . '.'
                    : 'Prerrequisito no cumplido: ' . ($pr?->sigla ?? 'N/A') . '.';
            }

            // Auto-asignar por defecto: solo si cumple prerrequisito y hay cupo dentro del límite,
            // priorizando niveles inferiores (ya viene ordenado por level asc).
            $autoAssign = $prerequisiteMet && $registeredCount < $maxSubjects;
            $resulting = $autoAssign ? 'Registrado' : 'Falta';

            $result[] = [
                'subject_id' => $subject->id,
                'sigla' => $subject->sigla,
                'name' => $subject->name,
                'level' => (int) $subject->level,
                'current_status' => $currentStatus,
                'resulting_status' => $resulting,
                'action' => $autoAssign ? 'assign' : 'no-asignar',
                'reason' => $reason,
                'prerequisite_met' => $prerequisiteMet,
                'prerequisite_sigla' => $prerequisiteSigla,
                'select_options' => ['no-asignar' => 'No asignar', 'assign' => 'Asignar'],
                'default_action' => $autoAssign ? 'assign' : 'no-asignar',
                'counts_for_limit' => $autoAssign,
                'limit_note' => (!$autoAssign && $prerequisiteMet && $registeredCount >= $maxSubjects)
                    ? 'Límite de ' . $maxSubjects . ' alcanzado.'
                    : '',
            ];

            if ($autoAssign) {
                $registeredCount++;
            }
        }

        $summary = [
            'total' => count($result),
            'registered' => count(array_filter($result, fn($r) => ($r['default_action'] ?? '') === 'assign')),
            'failed_kept' => count(array_filter($result, fn($r) => $r['resulting_status'] === 'Reprobado')),
            'approved' => 0,
            'pending' => count(array_filter($result, fn($r) => ($r['default_action'] ?? '') !== 'assign' && $r['resulting_status'] !== 'Reprobado')),
            'limit' => $maxSubjects,
            'registered_count' => $registeredCount,
        ];

        return ['items' => $result, 'summary' => $summary];
    }

    /**
     * Calcula el nivel de inicio según tipo de convalidación y tipo de carrera.
     * BTH: Anual → nivel 2, Semestral → nivel 3
     * Técnico Medio: Anual → nivel 3, Semestral → nivel 5
     */
    private function calculateConvalidationStartLevel(string $type, Career $career): int
    {
        $isSemestral = (int) $career->type === 2;

        if ($type === 'BTH') {
            return $isSemestral ? 3 : 2;
        }

        // Tecnico_Medio
        return $isSemestral ? 5 : 3;
    }

    /**
     * Valida que el paralelo pertenezca a la carrera/nivel esperado, esté habilitado y tenga cupo.
     */
    private function assertParallelAvailableForCareer(Parallel $parallel, int $careerId, ?int $expectedLevel = null, ?int $ignoreStudentId = null): void
    {
        if (!$parallel->status) {
            abort(response()->json(['error' => 'El paralelo seleccionado está inhabilitado.'], 422));
        }

        $course = $parallel->course;
        if (!$course || (int) $course->career_id !== (int) $careerId) {
            abort(response()->json(['error' => 'El paralelo no pertenece a la carrera seleccionada.'], 422));
        }

        if ($expectedLevel !== null && (int) $course->level !== (int) $expectedLevel) {
            abort(response()->json(['error' => 'El paralelo no corresponde al nivel esperado.'], 422));
        }

        if ($parallel->limit !== null) {
            $activeCount = StudentParallel::where('parallel_id', $parallel->id)
                ->where('status', true)
                ->when($ignoreStudentId, fn($q) => $q->where('student_id', '!=', $ignoreStudentId))
                ->count();

            if ($activeCount >= (int) $parallel->limit) {
                abort(response()->json(['error' => 'El paralelo no tiene cupo disponible.'], 422));
            }
        }
    }


    /**
     * Display the specified resource.
     */
    public function show(Student $student)
    {
        try{
            $student->load([
                'user:id,name,first_lastname,second_lastname,email,ci,cellphone',
                'studentCareers.career:id,name',
                'parallels' => function ($query) {
                    $query->where('status', true)
                        ->with('parallel.course:id,name,level,career_id');
                },
            ]);

            $student->studentCareers->each(function ($sc) use ($student) {
                $current = $student->parallels->firstWhere('parallel.course.career_id', $sc->career_id);
                $sc->current_parallel = $current && $current->parallel ? [
                    'id'          => $current->parallel->id,
                    'paralelo'    => $current->parallel->paralelo,
                    'turno'       => $current->parallel->turno,
                    'level'       => $current->parallel->course ? $current->parallel->course->level : null,
                    'course_name' => $current->parallel->course ? $current->parallel->course->name : null,
                ] : null;
            });

            $allChanges = StudentParallel::where('student_id', $student->id)
                ->with('parallel.course:id,name,level,career_id')
                ->orderBy('created_at')
                ->get();

            $allCourses = Course::whereIn('career_id', $student->studentCareers->pluck('career_id'))
                ->orderBy('level')
                ->get(['id', 'career_id', 'name', 'level']);

            $parallelHistory = [];

            foreach ($student->studentCareers as $sc) {
                $career = $sc->career;
                if (!$career) continue;

                $courses = $allCourses->where('career_id', $career->id)->values();

                $changes = $allChanges->filter(function ($sp) use ($career) {
                    return $sp->parallel?->course?->career_id == $career->id;
                })
                ->values()
                ->map(function ($sp, $index) {
                    return [
                        'ordinal'     => $index + 1,
                        'active'      => (bool) $sp->status,
                        'paralelo'    => $sp->parallel?->paralelo,
                        'turno'       => $sp->parallel?->turno,
                        'level'       => $sp->parallel?->course?->level,
                        'course_name' => $sp->parallel?->course?->name,
                        'changed_at'  => $sp->created_at?->toDateTimeString(),
                    ];
                });

                $parallelHistory[] = [
                    'career_id'   => $career->id,
                    'career_name' => $career->name,
                    'courses'     => $courses,
                    'changes'     => $changes,
                ];
            }

            $subjectHistory = StudentSubject::where('student_id', $student->id)
                ->with('subject.career:id,name')
                ->get()
                ->sortBy(function ($ss) {
                    return sprintf(
                        '%04d-%s',
                        (int) ($ss->subject?->level ?? 0),
                        strtolower((string) $ss->subject?->name)
                    );
                })
                ->values();

            $publishedQualifications = Qualification::where('student_id', $student->id)
                ->where('published', true)
                ->get();

            $finalGrades = $publishedQualifications
                ->whereNotNull('final_grade')
                ->pluck('final_grade', 'subject_id');

            $subjectHistory = $subjectHistory
                ->map(function ($ss) use ($finalGrades) {
                    return [
                        'name'        => $ss->subject?->name,
                        'sigla'       => $ss->subject?->sigla,
                        'level'       => $ss->subject?->level,
                        'status'      => $ss->status,
                        'final_grade' => $finalGrades->get($ss->subject_id),
                        'career_id'   => $ss->subject?->career_id,
                        'career_name' => $ss->subject?->career?->name,
                    ];
                });

            $careerIds = $student->studentCareers->pluck('career_id')->filter()->values();
            $careers = Career::whereIn('id', $careerIds)->get()->keyBy('id');
            $careerSubjects = Subject::whereIn('career_id', $careerIds)
                ->orderBy('level')
                ->orderBy('name')
                ->get()
                ->groupBy('career_id');

            $ssBySubject = StudentSubject::where('student_id', $student->id)
                ->whereIn('subject_id', $careerSubjects->flatten()->pluck('id'))
                ->get()
                ->keyBy('subject_id');

            $qualsBySubject = $publishedQualifications
                ->whereIn('subject_id', $careerSubjects->flatten()->pluck('id'))
                ->groupBy('subject_id');

            $planByCareer = [];
            $trackingByCareer = [];

            foreach ($careerIds as $careerId) {
                $career = $careers->get($careerId);
                $subjects = $careerSubjects->get($careerId, collect());

                $planSubjects = $subjects->map(function ($subject) use ($ssBySubject, $qualsBySubject) {
                    $ss = $ssBySubject->get($subject->id);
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

                    $status = $ss?->status ?? 'Falta';
                    $isApproved = $effective !== null && (float) $effective >= 61;
                    $isFailed = $effective !== null && (float) $effective < 61;

                    if ($status === 'Aprobado' || $isApproved) {
                        $status = 'Aprobado';
                    } elseif ($isFailed) {
                        // En plan de estudios, si reprobó se muestra como pendiente (Falta), sin nota.
                        $status = 'Falta';
                        $final = null;
                        $recovery = null;
                        $effective = null;
                    } elseif ($status !== 'Registrado') {
                        $status = 'Falta';
                    }

                    return [
                        'subject_id' => $subject->id,
                        'sigla' => $subject->sigla,
                        'name' => $subject->name,
                        'level' => (int) $subject->level,
                        'status' => $status,
                        'final_grade' => $final !== null ? (float) $final : null,
                        'recovery_grade' => $recovery !== null ? (float) $recovery : null,
                        'effective_grade' => $effective !== null ? (float) $effective : null,
                        'gestion' => $ss?->gestion ?? ($bestQual ? (int) ($bestQual->gestion ?: ($bestQual->created_at?->format('Y') ?: date('Y'))) : null),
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
                            'subject_id' => $subject->id,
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

                $trackingByGestion = $trackingRows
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

                $planByCareer[] = [
                    'career_id' => $careerId,
                    'career_name' => $career?->name ?? 'Carrera',
                    'career_type' => $career ? (int) $career->type : null,
                    'subjects' => $planSubjects,
                ];

                $trackingByCareer[] = [
                    'career_id' => $careerId,
                    'career_name' => $career?->name ?? 'Carrera',
                    'career_type' => $career ? (int) $career->type : null,
                    'gestiones' => $trackingByGestion,
                ];
            }

            return response()->json([
                'student'          => $student,
                'parallel_history' => $parallelHistory,
                'subject_history'  => $subjectHistory,
                'plan_by_career'   => $planByCareer,
                'tracking_by_career' => $trackingByCareer,
            ]);

        }catch(\Exception $e){
            return response()->json([
                'message' => 'Error al obtener estudiantes',
            ], 500);
        }
    }

    /**
     * Export student academic history as Excel.
     */
    public function exportAcademicHistory(Student $student)
    {
        try {
            $careerId = request('career_id');
            $service = new \App\Services\StudentAcademicHistoryExportService();
            $filePath = $service->generate($student->id, $careerId);

            $fileName = basename($filePath);

            return response()->download($filePath, $fileName, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])->deleteFileAfterSend(true);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error al generar el historial académico',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Student $student)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Student $student)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'first_lastname' => ['required', 'string', 'max:255'],
            'second_lastname' => ['nullable', 'string', 'max:255'],
            'ci' => ['nullable', 'string', 'max:12'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email,' . $student->user_id],
            'cellphone' => ['nullable', 'numeric', 'max:99999999'],
            'birth_certificate' => ['required', 'boolean'],
            'school_diploma' => ['required', 'boolean'],
            'carnet' => ['required', 'boolean'],
        ], [
            'ci.unique' => 'El C.I. ya está registrado',
            'email.unique' => 'El correo electrónico ya está registrado',
        ]);

        DB::beginTransaction();

        try {
            $user = $student->user;
            $user->update([
                'name' => $validated['name'],
                'first_lastname' => $validated['first_lastname'],
                'second_lastname' => $validated['second_lastname'] ?? null,
                'email' => $validated['email'],
                'cellphone' => $validated['cellphone'] ?? null,
            ]);

            $student->update([
                'birth_certificate' => $validated['birth_certificate'],
                'school_diploma' => $validated['school_diploma'],
                'carnet' => $validated['carnet'],
            ]);

            DB::commit();

            return response()->json([
                'message' => 'Estudiante actualizado correctamente.',
                'student' => $student->load('user'),
            ]);

        } catch (Exception $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Error al actualizar el estudiante.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    //dar de baja
    public function withdraw(Request $request, Student $student, Career $career)
    {
        try {
            $studentCareer = StudentCareer::where('student_id', $student->id)
                ->where('career_id', $career->id)
                ->firstOrFail();

            if ($studentCareer->status !== 'Activo') {
                return response()->json([
                    'error' => 'Solo se puede dar de baja una carrera activa.'
                ], 422);
            }

            DB::transaction(function () use ($studentCareer, $student, $career) {
                $studentCareer->update(['status' => 'Suspendido']);

                // Desactivar los paralelos activos del estudiante en esa carrera para liberar cupo.
                // La fila se conserva para poder reactivarla al readmitir.
                StudentParallel::where('student_id', $student->id)
                    ->whereHas('parallel.course', function ($query) use ($career) {
                        $query->where('career_id', $career->id);
                    })
                    ->where('status', true)
                    ->update([
                        'status' => false
                    ]);

                // Al dar de baja se quitan asignaciones: solo las materias "Registrado" pasan a "Falta".
                // Las Aprobado/Reprobado se conservan como registro histórico.
                $careerSubjectIds = Subject::where('career_id', $career->id)->pluck('id');
                StudentSubject::where('student_id', $student->id)
                    ->whereIn('subject_id', $careerSubjectIds)
                    ->where('status', 'Registrado')
                    ->update(['status' => 'Falta']);
            });

            return response()->json([
                'message' => 'Baja procesada correctamente.'
            ]);
        } catch (Exception $e) {
            return response()->json([
                'error' => 'Error al procesar baja: ' . $e->getMessage()
            ], 500);
        }
    }

    public function previewReinstate(Request $request, Student $student, $career)
    {
        try {
            $studentCareer = StudentCareer::where('student_id', $student->id)
                ->where('career_id', (int) $career)
                ->with('career')
                ->firstOrFail();

            if (!in_array($studentCareer->status, ['Suspendido', 'Retirado'], true)) {
                return response()->json(['error' => 'La carrera no está dada de baja.'], 422);
            }

            $maxSubjects = $request->input('max_subjects') ?? 6;

            $lastParallel = $this->getLastInactiveParallelForCareer($student->id, (int) $studentCareer->career_id);
            if (!$lastParallel || !$lastParallel->parallel || !$lastParallel->parallel->course) {
                return response()->json(['error' => 'No hay un paralelo previo para reactivar.'], 422);
            }

            $previousParallel = $lastParallel->parallel;
            $level = (int) $previousParallel->course->level;

            $parallels = Parallel::whereHas('course', function ($q) use ($studentCareer, $level) {
                    $q->where('career_id', $studentCareer->career_id)
                      ->where('level', $level);
                })
                ->with('course:id,name,level,career_id')
                ->withCount(['students as active_students_count' => function ($q) {
                    $q->where('status', true);
                }])
                ->orderBy('paralelo')
                ->get()
                ->map(function ($p) use ($previousParallel) {
                    $available = $p->limit === null ? null : max(((int) $p->limit) - (int) $p->active_students_count, 0);
                    $isPrevious = (int) $p->id === (int) $previousParallel->id;
                    $enabled = (bool) $p->status && ($p->limit === null || $available > 0 || $isPrevious);
                    return [
                        'id' => $p->id,
                        'paralelo' => $p->paralelo,
                        'turno' => $p->turno,
                        'limit' => $p->limit,
                        'active_students_count' => (int) $p->active_students_count,
                        'available_slots' => $available,
                        'enabled' => $enabled,
                        'is_previous' => $isPrevious,
                        'status' => (bool) $p->status,
                        'course' => [
                            'id' => $p->course?->id,
                            'name' => $p->course?->name,
                            'level' => $p->course?->level,
                        ],
                    ];
                })
                ->values();

            $defaultParallelId = $parallels->firstWhere('is_previous', true)['id'] ?? null;
            if ($defaultParallelId) {
                $prevOption = $parallels->firstWhere('id', $defaultParallelId);
                if (!$prevOption || !$prevOption['enabled']) {
                    $firstEnabled = $parallels->firstWhere('enabled', true);
                    $defaultParallelId = $firstEnabled['id'] ?? $defaultParallelId;
                }
            } else {
                $firstEnabled = $parallels->firstWhere('enabled', true);
                $defaultParallelId = $firstEnabled['id'] ?? null;
            }

            $assignments = $this->computeReinstateAssignments($student, (int) $studentCareer->career_id, $maxSubjects);

            $targetLevelSubjectCount = Subject::where('career_id', $studentCareer->career_id)
                ->where('level', $level)
                ->count();

            return response()->json([
                'career' => [
                    'id' => $studentCareer->career?->id,
                    'name' => $studentCareer->career?->name,
                ],
                'student_career_status' => $studentCareer->status,
                'target_level' => $level,
                'target_level_subject_count' => $targetLevelSubjectCount,
                'previous_parallel' => [
                    'id' => $previousParallel->id,
                    'paralelo' => $previousParallel->paralelo,
                    'turno' => $previousParallel->turno,
                    'course' => [
                        'name' => $previousParallel->course?->name,
                        'level' => $previousParallel->course?->level,
                    ],
                ],
                'default_parallel_id' => $defaultParallelId,
                'parallels' => $parallels,
                'assignments' => $assignments,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'error' => 'Error al preparar readmisión: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function reinstate(Request $request, Student $student, $career)
    {
        try {
            $studentCareer = StudentCareer::where('student_id', $student->id)
                ->where('career_id', (int) $career)
                ->firstOrFail();

            if (!in_array($studentCareer->status, ['Suspendido', 'Retirado'], true)) {
                return response()->json([
                    'error' => 'La carrera no está dada de baja.'
                ], 422);
            }

            $lastParallel = $this->getLastInactiveParallelForCareer($student->id, (int) $studentCareer->career_id);
            if (!$lastParallel || !$lastParallel->parallel) {
                return response()->json([
                    'error' => 'No hay un paralelo previo para reactivar.'
                ], 422);
            }

            $expectedLevel = (int) ($lastParallel->parallel->course?->level ?? 0);
            $requestedParallelId = $request->input('parallel_id');
            $parallel = $lastParallel->parallel;
            if ($requestedParallelId) {
                $parallel = Parallel::with('course')->find((int) $requestedParallelId);
                if (!$parallel) {
                    return response()->json(['error' => 'El paralelo seleccionado no existe.'], 422);
                }
            }

            if (!$parallel->status) {
                return response()->json([
                    'error' => 'El paralelo seleccionado está inhabilitado.'
                ], 422);
            }

            $this->assertParallelAvailableForCareer($parallel, (int) $studentCareer->career_id, $expectedLevel ?: null, $student->id);

            $reactivateRow = null;
            if ((int) $parallel->id === (int) $lastParallel->parallel_id) {
                $reactivateRow = $lastParallel;
            }

            $maxSubjects = (int) ($request->input('max_subjects') ?? 6);
            if ($maxSubjects < 0) $maxSubjects = 0;
            $manualSelections = $request->input('selections'); // [subject_id => 'assign'|'no-asignar']
            $manualSelections = is_array($manualSelections) ? $manualSelections : null;

            $registeredCount = 0;
            DB::beginTransaction();
                $studentCareer->update(['status' => 'Activo']);

                // Desactivar paralelos activos de esta carrera (por seguridad).
                StudentParallel::where('student_id', $student->id)
                    ->whereHas('parallel.course', function ($query) use ($studentCareer) {
                        $query->where('career_id', $studentCareer->career_id);
                    })
                    ->where('status', true)
                    ->update(['status' => false]);

                if ($reactivateRow) {
                    $reactivateRow->update(['status' => true]);
                } else {
                    StudentParallel::create([
                        'student_id' => $student->id,
                        'parallel_id' => $parallel->id,
                        'status' => true,
                    ]);
                }

                // Al reactivar se asignan las materias que corresponden.
                // - Aprobado: se conserva (historial).
                // - Reprobado: se conserva (registro de reprobado).
                // - No aprobado: se recalcula en TODA la carrera.
                //   Si el usuario envía selecciones manuales, se respetan (assign/no-asignar)
                //   siempre que cumplan prerrequisito y el límite.
                //   Sin selecciones, se auto-asigna por nivel inferior + prerrequisito hasta el límite.
                $careerSubjects = Subject::where('career_id', $studentCareer->career_id)->get();
                $careerSubjectIds = $careerSubjects->pluck('id');

                $allStudentSubjects = StudentSubject::where('student_id', $student->id)
                    ->whereIn('subject_id', $careerSubjectIds)
                    ->get();
                $hasStatus = function ($subjectId, string $status) use ($allStudentSubjects): bool {
                    return $allStudentSubjects->contains(fn($ss) => (int) $ss->subject_id === (int) $subjectId && $ss->status === $status);
                };

                $publishedGrades = Qualification::where('student_id', $student->id)
                    ->where('published', true)
                    ->whereIn('subject_id', $careerSubjectIds)
                    ->get()
                    ->keyBy('subject_id');

                $isPassedSubject = function ($subjectId) use ($hasStatus, $publishedGrades): bool {
                    if ($hasStatus($subjectId, 'Aprobado')) {
                        return true;
                    }
                    $qual = $publishedGrades->get($subjectId);
                    $finalGrade = $qual?->final_grade;
                    $recoveryGrade = $qual?->recovery_grade;
                    $passed = $finalGrade !== null && $finalGrade >= 61;
                    $passedWithRecovery = $recoveryGrade !== null && $recoveryGrade >= 51 && !$passed;
                    return $passed || $passedWithRecovery;
                };

                $subjectsToEvaluate = $careerSubjects->sortBy([['level', 'asc'], ['name', 'asc']]);

                foreach ($subjectsToEvaluate as $subject) {
                    if ($isPassedSubject($subject->id)) {
                        if (!$hasStatus($subject->id, 'Aprobado')) {
                            StudentSubject::updateOrCreate(
                                ['student_id' => $student->id, 'subject_id' => $subject->id],
                                ['status' => 'Aprobado', 'gestion' => (int) date('Y')]
                            );
                        }
                        continue;
                    }

                    $alreadyReprobado = $hasStatus($subject->id, 'Reprobado');

                    $prerequisiteMet = true;
                    if ($subject->subject_id) {
                        $prerequisiteMet = $isPassedSubject($subject->subject_id);
                    }

                    $shouldAssign = false;
                    if ($manualSelections !== null) {
                        $choice = $manualSelections[(string) $subject->id] ?? ($manualSelections[$subject->id] ?? 'no-asignar');
                        $shouldAssign = ($choice === 'assign' && $prerequisiteMet && $registeredCount < $maxSubjects);
                    } else {
                        $shouldAssign = ($prerequisiteMet && $registeredCount < $maxSubjects);
                    }

                    if ($alreadyReprobado) {
                        // Conservar historial reprobado; si se asigna, crear nueva inscripción Registrado (no pisar el reprobado)
                        if ($shouldAssign) {
                            $alreadyRegistered = StudentSubject::where('student_id', $student->id)
                                ->where('subject_id', $subject->id)
                                ->where('status', 'Registrado')
                                ->exists();
                            if (!$alreadyRegistered) {
                                StudentSubject::create([
                                    'student_id' => $student->id,
                                    'subject_id' => $subject->id,
                                    'status' => 'Registrado',
                                    'gestion' => (int) date('Y'),
                                ]);
                            }
                            $registeredCount++;
                        }
                        continue;
                    }

                    StudentSubject::updateOrCreate(
                        ['student_id' => $student->id, 'subject_id' => $subject->id],
                        [
                            'status' => $shouldAssign ? 'Registrado' : 'Falta',
                            'gestion' => (int) date('Y'),
                        ]
                    );

                    if ($shouldAssign) {
                        $registeredCount++;
                    }
                }

                if ($registeredCount < 1) {
                    DB::rollBack();
                    return response()->json([
                        'error' => 'Debe asignar al menos 1 materia para la readmisión.'
                    ], 422);
                }

            DB::commit();

            return response()->json([
                'message' => 'Readmisión procesada correctamente.',
                'parallel_id' => $parallel->id,
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'error' => 'Error al procesar readmisión: ' . $e->getMessage()
            ], 500);
        }
    }

    public function updateParallel(Request $request, Student $student)
    {
        $validated = $request->validate([
            'career_id' => ['required', 'exists:careers,id'],
            'parallel_id' => ['required', 'exists:parallels,id'],
        ]);

        DB::beginTransaction();
        try {
            $careerId = (int) $validated['career_id'];

            $studentCareer = StudentCareer::where('student_id', $student->id)
                ->where('career_id', $careerId)
                ->first();
            if (!$studentCareer) {
                return response()->json(['error' => 'El estudiante no está inscrito en esta carrera.'], 422);
            }
            if ($studentCareer->status !== 'Activo') {
                return response()->json(['error' => 'La carrera del estudiante no está activa.'], 422);
            }

            $exists = StudentParallel::where('student_id', $student->id)
                ->where('parallel_id', $validated['parallel_id'])
                ->where('status', true)->exists();

            if ($exists) {
                return response()->json([
                    'message' => 'El estudiante ya se encuentra asignado a este paralelo.'
                ], 409);
            }

            $parallel = Parallel::with('course')->findOrFail($validated['parallel_id']);
            $this->assertParallelAvailableForCareer($parallel, $careerId, null, $student->id);

            // Desactivar solo el paralelo de esa carrera
            StudentParallel::where('student_id', $student->id)
            ->whereHas('parallel.course', function ($query) use ($careerId) {
                $query->where('career_id', $careerId);
            })
            ->where('status', true)
            ->update([
                'status' => false
            ]);

            // Crear nuevo paralelo activo
            StudentParallel::create([
                'student_id' => $student->id,
                'parallel_id' => $parallel->id,
                'status' => true,
            ]);
            DB::commit();
            return response()->json([
                'message' => 'Paralelo actualizado correctamente.'
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'error' => 'Error al actualizar paralelo: ' . $e->getMessage()
            ], 500);
        }
    }

    public function assignParallel(Request $request, Student $student)
    {
        $validated = $request->validate([
            'career_id' => ['required', 'exists:careers,id'],
            'parallel_id' => ['required', 'exists:parallels,id'],
        ]);

        DB::beginTransaction();
        try {
            $careerId = (int) $validated['career_id'];

            $studentCareer = StudentCareer::where('student_id', $student->id)
                ->where('career_id', $careerId)
                ->first();
            if (!$studentCareer) {
                return response()->json(['error' => 'El estudiante no está inscrito en esta carrera.'], 422);
            }
            if ($studentCareer->status !== 'Activo') {
                return response()->json(['error' => 'La carrera del estudiante no está activa.'], 422);
            }

            $exists = StudentParallel::where('student_id', $student->id)
                ->where('parallel_id', $validated['parallel_id'])
                ->where('status', true)->exists();

            if ($exists) {
                return response()->json([
                    'message' => 'El estudiante ya se encuentra asignado a este paralelo.'
                ], 409);
            }

            $parallel = Parallel::with('course')->findOrFail($validated['parallel_id']);
            $this->assertParallelAvailableForCareer($parallel, $careerId, null, $student->id);

            // Desactivar solo paralelos activos del MISMO nivel/carrera (no otros niveles)
            StudentParallel::where('student_id', $student->id)
                ->where('status', true)
                ->whereHas('parallel.course', function ($query) use ($careerId, $parallel) {
                    $query->where('career_id', $careerId)
                          ->where('level', $parallel->course?->level);
                })
                ->update(['status' => false]);

            StudentParallel::create([
                'student_id' => $student->id,
                'parallel_id' => $parallel->id,
                'status' => true,
            ]);
            DB::commit();
            return response()->json([
                'message' => 'Paralelo asignado correctamente.'
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'error' => 'Error al asignar paralelo: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Avanzar de nivel / consolidar cierre de nivel.
     * Evalúa materias (notas publicadas), consolida estados y aplica el caso:
     * - Caso 1A: aprueba todo y nivel < final -> avanza a paralelo del siguiente nivel.
     * - Caso 1B/4A: aprueba todo y último nivel -> egresa (quita paralelo).
     * - Caso 2A: reprueba todo y nivel == 1 -> reinscribe, queda en mismo paralelo.
     * - Caso 2B: reprueba todo y nivel > 1 -> reinscribe, quita paralelo (asignación manual).
     * - Caso 3A/3B: mixto y nivel < final -> avanza con arrastre (lleva reprobadas + superiores posibles).
     * - Caso 4B: último nivel con reprobadas -> reinscribe faltantes, quita paralelo (asignación manual).
     */
    public function advanceLevel(Request $request, Student $student)
    {
        if (!auth()->user()->roles->contains('id', 1)) {
            return response()->json([
                'message' => 'Solo el administrador puede realizar esta acción.'
            ], 403);
        }

        $validated = $request->validate([
            'career_id' => ['required', 'exists:careers,id'],
            'parallel_id' => ['nullable', 'exists:parallels,id'],
            'max_subjects' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        $maxSubjects = $validated['max_subjects'] ?? 6;

        DB::beginTransaction();
        try {
            $career = Career::findOrFail($validated['career_id']);

            // Evaluar y persistir en una sola llamada (evita duplicados)
            $evaluation = $this->evaluateAdvance($student, $career, true, $maxSubjects);

            if (empty($evaluation['has_active_parallel'])) {
                DB::rollBack();
                return response()->json([
                    'message' => 'El estudiante no tiene un paralelo activo en esta carrera.'
                ], 422);
            }

            $blockReasons = $evaluation['block_reasons'] ?? [];
            $hardBlocks = collect($blockReasons)->filter(function ($r) {
                $status = $r['status'] ?? '';
                return $status === 'No inscrito' || $status === 'Sin calificación';
            })->values()->all();

            if (!empty($hardBlocks)) {
                DB::rollBack();
                $details = collect($hardBlocks)->pluck('sigla')->implode(', ');
                return response()->json([
                    'message' => 'No se puede consolidar: faltan calificaciones publicadas o inscripción en materias: ' . $details,
                    'can_advance' => false,
                    'block_reasons' => $hardBlocks,
                ], 422);
            }

            $isLastLevel = (bool) ($evaluation['is_last_level'] ?? false);
            $allFailed = (bool) ($evaluation['all_failed'] ?? false);
            $hasArrastre = (bool) ($evaluation['arrastre'] ?? false);
            $currentLevel = (int) $evaluation['current_level'];
            $careerType = (int) $career->type; // 1=anual,2=semestral

            $deactivateCurrentParallel = function () use ($student, $validated) {
                StudentParallel::where('student_id', $student->id)
                    ->whereHas('parallel.course', function ($query) use ($validated) {
                        $query->where('career_id', $validated['career_id']);
                    })
                    ->where('status', true)
                    ->update(['status' => false]);
            };

            // Caso 1B/4A: último nivel, todo aprobado -> egresa (quita paralelo)
            if ($isLastLevel && !$allFailed && !$hasArrastre) {
                $deactivateCurrentParallel();
                $studentCareer = StudentCareer::where('student_id', $student->id)
                    ->where('career_id', $career->id)
                    ->first();
                if ($studentCareer) {
                    $studentCareer->update(['status' => 'Egresado']);
                }
                DB::commit();
                return response()->json([
                    'message' => 'Egreso consolidado: aprobó todas las materias del último nivel. Se quitó el paralelo activo.',
                    'outcome' => 'graduated',
                    'current_level' => $currentLevel,
                    'new_level' => null,
                    'approved' => $evaluation['approved'],
                    'repeated' => $evaluation['repeated'],
                    'pending' => $evaluation['pending'],
                    'assigned' => $evaluation['assigned'],
                    'missing_by_prerequisite' => $evaluation['missing_by_prerequisite'],
                    'parallel' => null,
                ]);
            }

            // Caso 4B: último nivel con reprobadas (parcial o total) -> reinscribe faltantes y quita paralelo
            if ($isLastLevel && ($allFailed || $hasArrastre)) {
                $deactivateCurrentParallel();
                DB::commit();
                return response()->json([
                    'message' => 'Último nivel con materias pendientes/reprobadas: se reinscribieron las materias faltantes y se quitó el paralelo activo. Asignación manual.',
                    'outcome' => 'last_level_repeat_manual',
                    'current_level' => $currentLevel,
                    'new_level' => null,
                    'approved' => $evaluation['approved'],
                    'repeated' => $evaluation['repeated'],
                    'pending' => $evaluation['pending'],
                    'assigned' => $evaluation['assigned'],
                    'missing_by_prerequisite' => $evaluation['missing_by_prerequisite'],
                    'parallel' => null,
                ]);
            }

            // Caso 2A: reprueba todo y nivel == 1 -> queda en mismo paralelo, materias reinscritas
            if ($allFailed && $currentLevel === 1) {
                DB::commit();
                $current = $evaluation['current_parallel'] ?? null;
                return response()->json([
                    'message' => 'Reprobó todas las materias del nivel 1: se reinscribieron las materias y permanece en el mismo paralelo.',
                    'outcome' => 'repeat_same_parallel',
                    'current_level' => $currentLevel,
                    'new_level' => $currentLevel,
                    'approved' => $evaluation['approved'],
                    'repeated' => $evaluation['repeated'],
                    'pending' => $evaluation['pending'],
                    'assigned' => $evaluation['assigned'],
                    'missing_by_prerequisite' => $evaluation['missing_by_prerequisite'],
                    'parallel' => $current,
                ]);
            }

            // Caso 2B: reprueba todo y nivel > 1 -> quita paralelo, materias reinscritas (manual)
            if ($allFailed && $currentLevel > 1) {
                $deactivateCurrentParallel();
                DB::commit();
                return response()->json([
                    'message' => 'Reprobó todas las materias del nivel: se reinscribieron las materias y se quitó el paralelo activo. Asignación manual.',
                    'outcome' => 'repeat_no_parallel',
                    'current_level' => $currentLevel,
                    'new_level' => null,
                    'approved' => $evaluation['approved'],
                    'repeated' => $evaluation['repeated'],
                    'pending' => $evaluation['pending'],
                    'assigned' => $evaluation['assigned'],
                    'missing_by_prerequisite' => $evaluation['missing_by_prerequisite'],
                    'parallel' => null,
                ]);
            }

            // Caso 1A / Caso 3A/3B: avanza (con o sin arrastre) al siguiente nivel
            if (empty($validated['parallel_id'])) {
                DB::rollBack();
                return response()->json([
                    'message' => 'Debe seleccionar el paralelo destino del siguiente nivel.',
                ], 422);
            }

            $newParallel = Parallel::with('course')->findOrFail($validated['parallel_id']);

            if ($newParallel->course->career_id != $validated['career_id']) {
                DB::rollBack();
                return response()->json([
                    'message' => 'El paralelo seleccionado no pertenece a la carrera indicada.'
                ], 422);
            }

            if ((int) $newParallel->course->level !== (int) $evaluation['new_level']) {
                DB::rollBack();
                return response()->json([
                    'message' => 'El paralelo seleccionado no corresponde al siguiente nivel (nivel ' . $evaluation['new_level'] . ').'
                ], 422);
            }

            $existsActive = StudentParallel::where('student_id', $student->id)
                ->where('parallel_id', $validated['parallel_id'])
                ->where('status', true)
                ->exists();

            if ($existsActive) {
                DB::rollBack();
                return response()->json([
                    'message' => 'El estudiante ya se encuentra asignado a este paralelo.'
                ], 409);
            }

            $destStudentsCount = StudentParallel::where('parallel_id', $validated['parallel_id'])
                ->where('status', true)
                ->count();
            $available = (int) $newParallel->limit - $destStudentsCount;
            if ($available <= 0) {
                DB::rollBack();
                return response()->json([
                    'message' => 'El paralelo seleccionado no tiene cupo disponible.'
                ], 422);
            }

            $deactivateCurrentParallel();

            $studentParallel = StudentParallel::create([
                'student_id' => $student->id,
                'parallel_id' => $validated['parallel_id'],
                'status' => true,
            ]);

            DB::commit();

            $outcome = $hasArrastre ? 'advanced_with_arrastre' : 'advanced';
            $msg = $hasArrastre
                ? 'Nivel avanzado con arrastre: se movió al siguiente nivel y se reinscribieron las materias reprobadas.'
                : 'Nivel avanzado correctamente.';

            return response()->json([
                'message' => $msg,
                'outcome' => $outcome,
                'current_level' => $currentLevel,
                'new_level' => $evaluation['new_level'],
                'approved' => $evaluation['approved'],
                'repeated' => $evaluation['repeated'],
                'pending' => $evaluation['pending'],
                'assigned' => $evaluation['assigned'],
                'missing_by_prerequisite' => $evaluation['missing_by_prerequisite'],
                'parallel' => [
                    'id' => $studentParallel->parallel_id,
                    'paralelo' => $newParallel->paralelo,
                    'turno' => $newParallel->turno,
                    'course' => $newParallel->course->name,
                    'level' => $newParallel->course->level,
                ],
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Error al avanzar de nivel.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Procesa el avance automático de todos los estudiantes de un paralelo.
     * - Si TODAS las materias del nivel actual están aprobadas (>=61), avanza al siguiente nivel.
     * - Si NO puede avanzar, re-asigna solo las materias cuyo pre-requisito se cumplió
     *   y marca como "Reprobado" las materias bloqueadas (para historial).
     * Retorna el resumen de lo procesado.
     */
    public function processAutoAdvance(Parallel $parallel): array
    {
        $career = $parallel->course->career;

        $activeStudents = StudentParallel::where('parallel_id', $parallel->id)
            ->where('status', true)
            ->with('student')
            ->get();

        $results = [
            'advanced' => 0,
            're_registered' => 0,
            'blocked' => 0,
            'details' => [],
        ];

        foreach ($activeStudents as $sp) {
            $student = $sp->student;
            if (!$student) continue;

            $preview = $this->evaluateAdvance($student, $career, false);

            if (!$preview['has_active_parallel']) continue;

            if ($preview['is_last_level']) {
                // Último nivel: todos salen del paralelo; si faltaron materias se re-registra en el mismo paralelo.
                StudentParallel::where('student_id', $student->id)
                    ->where('parallel_id', $parallel->id)
                    ->where('status', true)
                    ->update(['status' => false]);

                if (!empty($preview['can_advance'])) {
                    // Último nivel y apto: finalizar estados de materias y egresar
                    $this->evaluateAdvance($student, $career, true);

                    $studentCareer = StudentCareer::where('student_id', $student->id)
                        ->where('career_id', $career->id)
                        ->first();
                    if ($studentCareer) {
                        $studentCareer->update(['status' => 'Egresado']);
                    }

                    StudentParallel::where('student_id', $student->id)
                        ->whereHas('parallel.course', function ($query) use ($career) {
                            $query->where('career_id', $career->id);
                        })
                        ->where('status', true)
                        ->update(['status' => false]);

                    $results['details'][] = [
                        'student_id' => $student->id,
                        'name' => trim(($student->user->name ?? '') . ' ' . ($student->user->first_lastname ?? '') . ' ' . ($student->user->second_lastname ?? '')),
                        'action' => 'graduated',
                    ];
                } else {
                    // No apto: queda sin paralelo asignado; materias reprobadas quedan Reprobado y se reinscriben como Registrado.
                    $evaluation = $this->evaluateAdvance($student, $career, true);
                    foreach (($evaluation['repeated'] ?? []) as $rep) {
                        $subjectId = $rep['id'] ?? null;
                        if (!$subjectId) continue;
                        $alreadyRegistered = StudentSubject::where('student_id', $student->id)
                            ->where('subject_id', $subjectId)
                            ->where('status', 'Registrado')
                            ->exists();
                        if (!$alreadyRegistered) {
                            StudentSubject::create([
                                'student_id' => $student->id,
                                'subject_id' => $subjectId,
                                'status' => 'Registrado',
                                'gestion' => (int) date('Y'),
                            ]);
                        }
                    }
                    $results['details'][] = [
                        'student_id' => $student->id,
                        'name' => trim(($student->user->name ?? '') . ' ' . ($student->user->first_lastname ?? '') . ' ' . ($student->user->second_lastname ?? '')),
                        'action' => 'last_level_failed_unassigned',
                        'reasons' => count($preview['block_reasons'] ?? []),
                    ];
                }
                continue;
            }

            if ($preview['can_advance']) {
                // TODAS las materias aprobadas → avanzar automáticamente
                $evaluation = $this->evaluateAdvance($student, $career, true);

                // Buscar paralelo del siguiente nivel con cupo
                $nextCourse = Course::where('career_id', $career->id)
                    ->where('level', $preview['new_level'])
                    ->first();

                if ($nextCourse) {
                    $nextParallel = Parallel::where('course_id', $nextCourse->id)
                        ->where('status', 1)
                        ->withCount(['students as students_count' => function ($q) {
                            $q->where('status', true);
                        }])
                        ->get()
                        ->first(function ($p) {
                            return $p->students_count < $p->limit;
                        });

                    if ($nextParallel) {
                        // Desactivar paralelo actual
                        StudentParallel::where('student_id', $student->id)
                            ->where('parallel_id', $parallel->id)
                            ->where('status', true)
                            ->update(['status' => false]);

                        // Asignar nuevo paralelo (nivel siguiente)
                        StudentParallel::create([
                            'student_id' => $student->id,
                            'parallel_id' => $nextParallel->id,
                            'status' => true,
                        ]);

                        // Arrastre: NIVEL == 1 => también enrolar en paralelo actual (2 paralelos). NIVEL > 1 => solo superior (inferior manual).
                        if (!empty($evaluation['arrastre']) && (int)($preview['current_level'] ?? 0) === 1) {
                            $prevParallel = Parallel::where('course_id', $parallel->course_id)
                                ->where('status', 1)
                                ->where('paralelo', $parallel->paralelo)
                                ->where('turno', $parallel->turno)
                                ->first() ?: $parallel;
                            $existsPrev = StudentParallel::where('student_id', $student->id)
                                ->where('parallel_id', $prevParallel->id)
                                ->where('status', true)
                                ->exists();
                            if (!$existsPrev) {
                                StudentParallel::create([
                                    'student_id' => $student->id,
                                    'parallel_id' => $prevParallel->id,
                                    'status' => true,
                                ]);
                            }
                        }

                        $results['advanced']++;
                        $results['details'][] = [
                            'student_id' => $student->id,
                            'name' => trim($student->user->name . ' ' . $student->user->first_lastname . ' ' . $student->user->second_lastname),
                            'action' => 'advanced',
                            'from_level' => $preview['current_level'],
                            'to_level' => $preview['new_level'],
                            'parallel' => $nextParallel->paralelo,
                        ];
                    } else {
                        $results['blocked']++;
                        $results['details'][] = [
                            'student_id' => $student->id,
                            'name' => trim($student->user->name . ' ' . $student->user->first_lastname . ' ' . $student->user->second_lastname),
                            'action' => 'no_capacity',
                        ];
                    }
                }
            } else {
                // NO puede avanzar
                if (!empty($preview['all_failed'])) {
                    // Reprueba todo: constancia reprobado + reinscripción.
                    // Nivel 1: se queda en el mismo paralelo. Nivel > 1: se le quita el paralelo.
                    $evaluation = $this->evaluateAdvance($student, $career, true);
                    $currentLevelEval = (int) ($preview['current_level'] ?? 0);
                    if ($currentLevelEval > 1) {
                        StudentParallel::where('student_id', $student->id)
                            ->where('parallel_id', $parallel->id)
                            ->where('status', true)
                            ->update(['status' => false]);
                    }
                    foreach (($evaluation['repeated'] ?? []) as $rep) {
                        $subjectId = $rep['id'] ?? null;
                        if (!$subjectId) continue;
                        $alreadyRegistered = StudentSubject::where('student_id', $student->id)
                            ->where('subject_id', $subjectId)
                            ->where('status', 'Registrado')
                            ->exists();
                        if (!$alreadyRegistered) {
                            StudentSubject::create([
                                'student_id' => $student->id,
                                'subject_id' => $subjectId,
                                'status' => 'Registrado',
                                'gestion' => (int) date('Y'),
                            ]);
                        }
                    }
                    $results['re_registered']++;
                    $results['details'][] = [
                        'student_id' => $student->id,
                        'name' => trim($student->user->name . ' ' . $student->user->first_lastname . ' ' . $student->user->second_lastname),
                        'action' => $currentLevelEval > 1 ? 'all_failed_unassigned' : 'all_failed_stay_parallel',
                        'reasons' => count($preview['block_reasons'] ?? []),
                    ];
                } else {
                    // Bloqueado por pendientes/sin calificación: re-asignar solo materias con prerequisito cumplido (queda en paralelo)
                    $this->reRegisterStudentSubjects($student, $career, $preview);

                    $results['re_registered']++;
                    $results['details'][] = [
                        'student_id' => $student->id,
                        'name' => trim($student->user->name . ' ' . $student->user->first_lastname . ' ' . $student->user->second_lastname),
                        'action' => 're_registered',
                        'reasons' => count($preview['block_reasons']),
                    ];
                }
            }
        }

        return $results;
    }

    /**
     * Re-asigna materias de un estudiante que NO puede avanzar.
     * - Materias con prerequisito cumplido → se asignan como 'Registrado' (para llevar)
     * - Materias bloqueadas → se marcan como 'Reprobado' con nota (para historial)
     */
    private function reRegisterStudentSubjects(Student $student, Career $career, array $preview): void
    {
        $currentLevel = $preview['current_level'];
        $careerSubjects = Subject::where('career_id', $career->id)->get();
        $careerSubjectIds = $careerSubjects->pluck('id');

        $studentSubjects = StudentSubject::where('student_id', $student->id)
            ->whereIn('subject_id', $careerSubjectIds)
            ->get()
            ->keyBy('subject_id');

        $publishedGrades = Qualification::where('student_id', $student->id)
            ->where('published', true)
            ->whereIn('subject_id', $careerSubjectIds)
            ->get()
            ->keyBy('subject_id');

        $currentLevelSubjects = $careerSubjects->where('level', $currentLevel);

        foreach ($currentLevelSubjects as $cs) {
            $ss = $studentSubjects->get($cs->id);
            $qual = $publishedGrades->get($cs->id);

            if (!$ss) continue;

            $hasGrade = $qual && $qual->final_grade !== null;
            $passed = $hasGrade && $qual->final_grade >= 61;
            $passedWithRecovery = $qual && !$passed && $qual->recovery_grade !== null && $qual->recovery_grade >= 51;

            if ($passed || $passedWithRecovery) {
                // Aprobada →保持 como 'Aprobado'
                if ($ss->status !== 'Aprobado') {
                    $ss->update(['status' => 'Aprobado']);
                }
            } else {
                // Reprobada o sin calificación → marcar como 'Reprobado' para historial
                if ($ss->status !== 'Reprobado') {
                    $ss->update(['status' => 'Reprobado']);
                }
            }
        }

        // Asignar materias del siguiente nivel cuyo prerequisito se cumplió
        if (!$preview['is_last_level']) {
            $newLevel = $preview['new_level'];
            $nextLevelSubjects = $careerSubjects->where('level', $newLevel)->sortBy('name');

            foreach ($nextLevelSubjects as $subject) {
                $prerequisiteMet = true;

                if ($subject->subject_id) {
                    $prereqQual = $publishedGrades->get($subject->subject_id);
                    $prereqApprovedStatus = $studentSubjects->contains(function ($ss) use ($subject) {
                        return (int) $ss->subject_id === (int) $subject->subject_id && $ss->status === 'Aprobado';
                    });

                    if ($prereqApprovedStatus) {
                        $prerequisiteMet = true;
                    } else {
                        $finalGrade = $prereqQual?->final_grade;
                        $recoveryGrade = $prereqQual?->recovery_grade;
                        $passed = $finalGrade !== null && $finalGrade >= 61;
                        $passedWithRecovery = $recoveryGrade !== null && $recoveryGrade >= 51 && !$passed;
                        $prerequisiteMet = $passed || $passedWithRecovery;
                    }
                }

                $existing = $studentSubjects->get($subject->id);

                if ($prerequisiteMet) {
                    // Prerequisito cumplido → asignar como 'Registrado'
                    if (!$existing || $existing->status !== 'Registrado') {
                        $rec = StudentSubject::updateOrCreate(
                            ['student_id' => $student->id, 'subject_id' => $subject->id],
                            ['status' => 'Registrado']
                        );
                        $this->processedSubjectIds[] = $rec->id;
                    }
                } else {
                    // Prerequisito NO cumplido → asignar como 'Falta'
                    if (!$existing || ($existing->status !== 'Falta' && $existing->status !== 'Reprobado')) {
                        $rec = StudentSubject::updateOrCreate(
                            ['student_id' => $student->id, 'subject_id' => $subject->id],
                            ['status' => 'Falta']
                        );
                    }
                }
            }
        }
    }

    /**
     * Vista previa (solo lectura) del avance de nivel: evalúa las materias
     * sin persistir ningún cambio.
     */
    public function previewAdvanceLevel(Request $request, Student $student)
    {
        if (!auth()->user()->roles->contains('id', 1)) {
            return response()->json([
                'message' => 'Solo el administrador puede realizar esta acción.'
            ], 403);
        }

        $validated = $request->validate([
            'career_id' => ['required', 'exists:careers,id'],
            'max_subjects' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        $maxSubjects = $validated['max_subjects'] ?? 6;

        try {
            $career = Career::findOrFail($validated['career_id']);

            $preview = $this->evaluateAdvance($student, $career, false, $maxSubjects);

            if (empty($preview['has_active_parallel'])) {
                return response()->json([
                    'message' => 'El estudiante no tiene un paralelo activo en esta carrera.'
                ], 422);
            }

            // Paralelos disponibles del siguiente nivel
            $availableParallels = [];

            if (!$preview['is_last_level']) {
                $course = Course::where('career_id', $career->id)
                    ->where('level', $preview['new_level'])
                    ->first();

                if ($course) {
                    $availableParallels = Parallel::where('course_id', $course->id)
                        ->where('status', 1)
                        ->with('course')
                        ->withCount([
                            'students as students_count' => function ($query) {
                                $query->where('status', true);
                            }
                        ])->get()->map(function ($parallel) {
                            $parallel->available = $parallel->limit - $parallel->students_count;
                            $parallel->course_name = $parallel->course->name ?? null;
                            return $parallel;
                        })->filter(function ($parallel) {
                            return $parallel->available > 0;
                        })->values();
                }
            }

            return response()->json([
                'message' => 'Vista previa del avance de nivel.',
                'current_level' => $preview['current_level'],
                'new_level' => $preview['new_level'],
                'total_levels' => $preview['total_levels'],
                'is_last_level' => $preview['is_last_level'],
                'can_advance' => $preview['can_advance'],
                'all_failed' => $preview['all_failed'] ?? false,
                'arrastre' => $preview['arrastre'] ?? false,
                'arrastre_subjects' => $preview['arrastre_subjects'] ?? [],
                'arrastre_count' => $preview['arrastre_count'] ?? 0,
                'block_reasons' => $preview['block_reasons'],
                'approved' => $preview['approved'],
                'repeated' => $preview['repeated'],
                'pending' => $preview['pending'] ?? [],
                'assigned' => $preview['assigned'],
                'missing_by_prerequisite' => $preview['missing_by_prerequisite'],
                'available_parallels' => $availableParallels,
                'current_parallel' => $preview['current_parallel'],
            ]);
        } catch (Exception $e) {
            return response()->json([
                'message' => 'Error al obtener la vista previa.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Egresar a un estudiante que cursa el último nivel de una carrera.
     */
    public function graduate(Request $request, Student $student)
    {
        if (!auth()->user()->roles->contains('id', 1)) {
            return response()->json([
                'message' => 'Solo el administrador puede realizar esta acción.'
            ], 403);
        }

        $validated = $request->validate([
            'career_id' => ['required', 'exists:careers,id'],
        ]);

        DB::beginTransaction();
        try {
            $career = Career::findOrFail($validated['career_id']);

            $currentStudentParallel = StudentParallel::where('student_id', $student->id)
                ->where('status', true)
                ->whereHas('parallel.course', function ($query) use ($career) {
                    $query->where('career_id', $career->id);
                })
                ->with('parallel.course')
                ->first();

            if (!$currentStudentParallel) {
                return response()->json([
                    'message' => 'El estudiante no tiene un paralelo activo en esta carrera.'
                ], 422);
            }

            $currentLevel = (int) $currentStudentParallel->parallel->course->level;
            $totalLevels = (int) $career->type * (int) $career->duration;

            if ($currentLevel < $totalLevels) {
                return response()->json([
                    'message' => 'El estudiante aún no cursa el último nivel de la carrera.'
                ], 422);
            }

            // Finalizar estados de materias del nivel actual (Aprobado/Reprobado)
            $evaluation = $this->evaluateAdvance($student, $career, true);
            if (empty($evaluation['has_active_parallel'])) {
                DB::rollBack();
                return response()->json([
                    'message' => 'El estudiante no tiene un paralelo activo en esta carrera.'
                ], 422);
            }

            $blockReasons = $evaluation['block_reasons'] ?? [];
            $hardBlocks = collect($blockReasons)->filter(function ($r) {
                $status = $r['status'] ?? '';
                return $status === 'No inscrito' || $status === 'Sin calificación';
            })->values()->all();
            if (!empty($hardBlocks)) {
                DB::rollBack();
                $details = collect($hardBlocks)->pluck('sigla')->implode(', ');
                return response()->json([
                    'message' => 'No se puede consolidar: faltan calificaciones publicadas o inscripción en materias: ' . $details,
                    'block_reasons' => $hardBlocks,
                ], 422);
            }

            $allFailed = (bool) ($evaluation['all_failed'] ?? false);
            $hasArrastre = (bool) ($evaluation['arrastre'] ?? false);

            // Liberar cupo: desactivar paralelos activos de esa carrera
            StudentParallel::where('student_id', $student->id)
                ->whereHas('parallel.course', function ($query) use ($career) {
                    $query->where('career_id', $career->id);
                })
                ->where('status', true)
                ->update(['status' => false]);

            $studentCareer = StudentCareer::where('student_id', $student->id)
                ->where('career_id', $career->id)
                ->firstOrFail();

            // Caso 4A: aprueba todo => egresa. Caso 4B: hay reprobadas => queda sin paralelo, reinscritas para asignación manual.
            if (!$allFailed && !$hasArrastre) {
                $studentCareer->update(['status' => 'Egresado']);
                DB::commit();
                return response()->json([
                    'message' => 'Estudiante egresado correctamente.',
                    'outcome' => 'graduated',
                    'status' => 'Egresado',
                    'evaluation' => [
                        'approved' => $evaluation['approved'] ?? [],
                        'repeated' => $evaluation['repeated'] ?? [],
                        'pending' => $evaluation['pending'] ?? [],
                    ],
                ]);
            }

            // Caso 4B: último nivel con reprobadas/parciales
            DB::commit();
            return response()->json([
                'message' => 'Último nivel con materias pendientes/reprobadas: se reinscribieron las materias faltantes y se quitó el paralelo activo. Asignación manual.',
                'outcome' => 'last_level_repeat_manual',
                'status' => $studentCareer->status,
                'evaluation' => [
                    'approved' => $evaluation['approved'] ?? [],
                    'repeated' => $evaluation['repeated'] ?? [],
                    'pending' => $evaluation['pending'] ?? [],
                ],
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Error al egresar al estudiante.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Vista previa masiva (solo lectura) del avance de nivel de todos los
     * estudiantes activos de un paralelo.
     */
    public function previewParallelAdvance(Request $request, Parallel $parallel)
    {
        if (!auth()->user()->roles->contains('id', 1)) {
            return response()->json([
                'message' => 'Solo el administrador puede realizar esta acción.'
            ], 403);
        }

        try {
            $course = Course::with('career')->findOrFail($parallel->course_id);
            $career = $course->career;

            $currentLevel = (int) $course->level;
            $newLevel = $currentLevel + 1;
            $totalLevels = (int) $career->type * (int) $career->duration;
            $isLastLevelCourse = $currentLevel >= $totalLevels;

            $nextLevelSubjectCount = 0;
            if (!$isLastLevelCourse) {
                $nextLevelSubjectCount = Subject::where('career_id', $career->id)
                    ->where('level', $newLevel)
                    ->count();
            }

            // Por defecto: cantidad de materias del nivel siguiente.
            if ($request->query('max_subjects') !== null && $request->query('max_subjects') !== '') {
                $maxSubjects = (int) $request->query('max_subjects');
            } else {
                $maxSubjects = $nextLevelSubjectCount > 0 ? $nextLevelSubjectCount : 6;
            }
            if ($maxSubjects < 0) $maxSubjects = 0;

            $assignments = StudentParallel::where('parallel_id', $parallel->id)
                ->where('status', true)
                ->with('student.user')
                ->get();

            $students = [];
            $summary = [
                'total' => $assignments->count(),
                'last_level' => 0,
                'no_active_parallel' => 0,
                'advanceable' => 0,
                'blocked' => 0,
                'with_alerts' => 0,
                'graduatable' => 0,
            ];

            foreach ($assignments as $assignment) {
                $student = $assignment->student;

                $preview = $this->evaluateAdvance($student, $career, false, $maxSubjects);

                if (empty($preview['has_active_parallel'])) {
                    $summary['no_active_parallel']++;
                    $students[] = [
                        'id' => $student->id,
                        'name' => trim(($student->user->name ?? '') . ' ' . ($student->user->first_lastname ?? '') . ' ' . ($student->user->second_lastname ?? '')),
                        'ci' => $student->user->ci ?? '—',
                        'is_last_level' => true,
                        'no_active_parallel' => true,
                        'current_level' => null,
                        'new_level' => null,
                        'approved' => [],
                        'repeated' => [],
                        'assigned' => [],
                        'missing_by_prerequisite' => [],
                        'prerequisite_alerts' => [],
                    ];
                    continue;
                }

                $isLastLevel = $preview['is_last_level'];
                $canGraduate = $isLastLevel && !empty($preview['can_advance']);

                if ($isLastLevel) {
                    $summary['last_level']++;
                    if ($canGraduate) $summary['graduatable']++;
                    // Los no aptos en último nivel no se cuentan como bloqueados de avance: se quedan en el paralelo.
                } elseif (empty($preview['can_advance'])) {
                    $summary['blocked']++;
                } else {
                    $summary['advanceable']++;
                }

                $careerSubjectIds = Subject::where('career_id', $career->id)->pluck('id');
                $publishedGradesForStudent = Qualification::where('student_id', $student->id)
                    ->where('published', true)
                    ->whereIn('subject_id', $careerSubjectIds)
                    ->get()
                    ->keyBy('subject_id');

                $prerequisiteAlerts = $this->prerequisiteAlerts($preview['missing_by_prerequisite'] ?? [], $publishedGradesForStudent);

                if (count($prerequisiteAlerts) > 0) {
                    $summary['with_alerts']++;
                }

                $students[] = [
                    'id' => $student->id,
                    'name' => trim(($student->user->name ?? '') . ' ' . ($student->user->first_lastname ?? '') . ' ' . ($student->user->second_lastname ?? '')),
                    'ci' => $student->user->ci ?? '—',
                    'is_last_level' => $isLastLevel,
                    'no_active_parallel' => false,
                    'can_advance' => $preview['can_advance'] ?? true,
                    'can_graduate' => $canGraduate,
                    'block_reasons' => $preview['block_reasons'] ?? [],
                    'current_level' => $preview['current_level'] ?? $currentLevel,
                    'new_level' => $preview['new_level'] ?? ($currentLevel + 1),
                    'approved' => $preview['approved'] ?? [],
                    'repeated' => $preview['repeated'] ?? [],
                    'pending' => $preview['pending'] ?? [],
                    'assigned' => $preview['assigned'] ?? [],
                    'missing_by_prerequisite' => $preview['missing_by_prerequisite'] ?? [],
                    'prerequisite_alerts' => $prerequisiteAlerts,
                ];
            }

            // Paralelos disponibles del siguiente nivel
            $availableParallels = [];

            if (!$isLastLevelCourse) {
                $nextCourse = Course::where('career_id', $career->id)
                    ->where('level', $newLevel)
                    ->first();

                if ($nextCourse) {
                    $availableParallels = Parallel::where('course_id', $nextCourse->id)
                        ->where('status', 1)
                        ->with('course')
                        ->withCount([
                            'students as students_count' => function ($query) {
                                $query->where('status', true);
                            }
                        ])->get()->map(function ($p) use ($summary) {
                            $p->available = $p->limit - $p->students_count;
                            $p->required = $summary['advanceable'] ?? 0;
                            $p->is_empty = ((int) $p->students_count === 0);
                            $p->sufficient = $p->is_empty && ($p->available >= ($summary['advanceable'] ?? 0));
                            $p->course_name = $p->course->name ?? null;
                            return $p;
                        })->filter(function ($p) {
                            return $p->available > 0;
                        })->values();
                }
            }

            return response()->json([
                'message' => 'Vista previa del avance de nivel del paralelo.',
                'current_level' => $currentLevel,
                'new_level' => $newLevel,
                'total_levels' => $totalLevels,
                'is_last_level' => $isLastLevelCourse,
                'career_type' => (int) $career->type,
                'parallel' => [
                    'id' => $parallel->id,
                    'paralelo' => $parallel->paralelo,
                    'turno' => $parallel->turno,
                    'course' => $course->name,
                ],
                'summary' => $summary,
                'students' => $students,
                'available_parallels' => $availableParallels,
                'max_subjects' => $maxSubjects,
                'next_level_subject_count' => $nextLevelSubjectCount,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'message' => 'Error al obtener la vista previa del paralelo.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Avanza de nivel a todos los estudiantes activos de un paralelo hacia
     * un paralelo del siguiente nivel.
     */
    public function advanceParallelLevel(Request $request, Parallel $parallel)
    {
        if (!auth()->user()->roles->contains('id', 1)) {
            return response()->json([
                'message' => 'Solo el administrador puede realizar esta acción.'
            ], 403);
        }

        if ($request->has('parallel_id') && ($request->input('parallel_id') === '' || $request->input('parallel_id') === 'null')) {
            $request->merge(['parallel_id' => null]);
        }

        $validated = $request->validate([
            'parallel_id' => ['nullable', 'integer', 'exists:parallels,id'],
            'max_subjects' => ['nullable', 'integer', 'min:0', 'max:50'],
        ]);

        $maxSubjects = array_key_exists('max_subjects', $validated) ? (int) $validated['max_subjects'] : null;
        $selectionsByStudent = $request->input('selections');
        $selectionsByStudent = is_array($selectionsByStudent) ? $selectionsByStudent : [];

        DB::beginTransaction();
        try {
            $course = Course::with('career')->findOrFail($parallel->course_id);
            $career = $course->career;

            $currentLevel = (int) $course->level;
            $newLevel = $currentLevel + 1;
            $totalLevels = (int) $career->type * (int) $career->duration;

            if ($maxSubjects === null) {
                $maxSubjects = Subject::where('career_id', $career->id)->where('level', $newLevel)->count();
                if ($maxSubjects <= 0) $maxSubjects = 6;
            }

            $isLastLevelCourse = $currentLevel >= $totalLevels;
            $newParallel = null;

            $assignments = StudentParallel::where('parallel_id', $parallel->id)
                ->where('status', true)
                ->with('student.user')
                ->get();

            if (!$isLastLevelCourse) {
                if (empty($validated['parallel_id'])) {
                    return response()->json([
                        'message' => 'Debe seleccionar un paralelo destino para el siguiente nivel.'
                    ], 422);
                }
                // Validar paralelo destino
                $newParallel = Parallel::with('course')->findOrFail($validated['parallel_id']);

                if ($newParallel->course->career_id != $career->id) {
                    return response()->json([
                        'message' => 'El paralelo seleccionado no pertenece a la carrera indicada.'
                    ], 422);
                }

                if ((int) $newParallel->course->level !== $newLevel) {
                    return response()->json([
                        'message' => 'El paralelo seleccionado no corresponde al siguiente nivel (nivel ' . $newLevel . ').'
                    ], 422);
                }

                // Contar cuántos estudiantes avanzarán realmente (con paralelo activo, sin ser último nivel, y que puedan avanzar)
                $advanceableCount = 0;
                foreach ($assignments as $assignment) {
                    $advancePreview = $this->evaluateAdvance($assignment->student, $career);

                    if (empty($advancePreview['has_active_parallel']) || $advancePreview['is_last_level']) {
                        continue;
                    }

                    if (empty($advancePreview['can_advance'])) {
                        continue;
                    }

                    $advanceableCount++;
                }

                // Validar cupo del paralelo destino
                $destStudentsCount = StudentParallel::where('parallel_id', $validated['parallel_id'])
                    ->where('status', true)
                    ->count();

                // Regla de negocio: el paralelo destino debe estar vacío para evitar choque de cohortes.
                if ($destStudentsCount > 0) {
                    return response()->json([
                        'message' => 'El paralelo de destino debe estar vacío para evitar mezcla de grupos. Seleccione otro paralelo (tiene ' . $destStudentsCount . ' estudiante(s) activo(s)).'
                    ], 422);
                }

                $available = (int) $newParallel->limit - $destStudentsCount;

                if ($advanceableCount > $available) {
                    return response()->json([
                        'message' => 'El paralelo seleccionado no tiene cupo suficiente. Se requieren ' . $advanceableCount . ' cupo(s) y solo hay ' . $available . ' disponible(s).'
                    ], 422);
                }
            }

            $students = [];
            $skippedLastLevel = [];
            $skippedBlocked = [];
            $summary = [
                'total' => $assignments->count(),
                'advanced' => 0,
                'graduated' => 0,
                'skipped_last_level' => 0,
                'skipped_no_active' => 0,
                'skipped_blocked' => 0,
                'with_alerts' => 0,
            ];

            foreach ($assignments as $assignment) {
                $student = $assignment->student;

                $studentSelections = $selectionsByStudent[(string) $student->id] ?? ($selectionsByStudent[$student->id] ?? null);
                $studentSelections = is_array($studentSelections) ? $studentSelections : null;

                // Evaluar y persistir en una sola llamada (evita duplicados)
                $evaluation = $this->evaluateAdvance($student, $career, true, $maxSubjects, $studentSelections);

                if (empty($evaluation['has_active_parallel'])) {
                    $summary['skipped_no_active']++;
                    continue;
                }

                if ($evaluation['is_last_level']) {
                    // Último nivel: todos salen del paralelo (se desactiva relación),
                    // luego los que NO pueden egresar se registran de nuevo en el mismo paralelo.
                    StudentParallel::where('student_id', $student->id)
                        ->where('parallel_id', $parallel->id)
                        ->where('status', true)
                        ->update(['status' => false]);

                    if (!empty($evaluation['can_advance'])) {
                        $studentCareer = StudentCareer::where('student_id', $student->id)
                            ->where('career_id', $career->id)
                            ->first();
                        if ($studentCareer) {
                            $studentCareer->update(['status' => 'Egresado']);
                        }

                        // Asegurar que no quede ningún paralelo activo de esta carrera
                        StudentParallel::where('student_id', $student->id)
                            ->whereHas('parallel.course', function ($query) use ($career) {
                                $query->where('career_id', $career->id);
                            })
                            ->where('status', true)
                            ->update(['status' => false]);

                        $summary['graduated']++;
                        $students[] = [
                            'id' => $student->id,
                            'name' => trim(($student->user->name ?? '') . ' ' . ($student->user->first_lastname ?? '') . ' ' . ($student->user->second_lastname ?? '')),
                            'action' => 'graduated',
                            'current_level' => $evaluation['current_level'] ?? $currentLevel,
                            'approved' => $evaluation['approved'] ?? [],
                            'repeated' => $evaluation['repeated'] ?? [],
                            'pending' => $evaluation['pending'] ?? [],
                        ];
                    } else {
                        // Faltaron materias / no puede egresar: queda sin paralelo asignado.
                        // evaluateAdvance(commit) ya dejó las materias reprobadas como Reprobado y creó reinscripción Registrado.
                        foreach (($evaluation['repeated'] ?? []) as $rep) {
                            $subjectId = $rep['id'] ?? null;
                            if (!$subjectId) continue;
                            $alreadyRegistered = StudentSubject::where('student_id', $student->id)
                                ->where('subject_id', $subjectId)
                                ->where('status', 'Registrado')
                                ->exists();
                            if (!$alreadyRegistered) {
                                StudentSubject::create([
                                    'student_id' => $student->id,
                                    'subject_id' => $subjectId,
                                    'status' => 'Registrado',
                                    'gestion' => (int) date('Y'),
                                ]);
                            }
                        }

                        $summary['skipped_last_level']++;
                        $skippedLastLevel[] = [
                            'id' => $student->id,
                            'name' => trim(($student->user->name ?? '') . ' ' . ($student->user->first_lastname ?? '') . ' ' . ($student->user->second_lastname ?? '')),
                            'reason' => 'Último nivel con materias pendientes/reprobadas (queda sin paralelo, materias reasignadas)',
                            'block_reasons' => $evaluation['block_reasons'] ?? [],
                        ];
                    }
                    continue;
                }

                if (empty($evaluation['can_advance'])) {
                    // Caso "reprueba todo": reasigna materias y deja constancia de reprobado.
                    // Nivel 1: se queda en el mismo paralelo. Nivel > 1: se le quita el paralelo.
                    if (!empty($evaluation['all_failed'])) {
                        $currentLevelEval = (int) ($evaluation['current_level'] ?? $currentLevel);

                        if ($currentLevelEval > 1) {
                            StudentParallel::where('student_id', $student->id)
                                ->whereHas('parallel.course', function ($query) use ($career) {
                                    $query->where('career_id', $career->id);
                                })
                                ->where('status', true)
                                ->update(['status' => false]);
                        }
                        // Nivel == 1: se mantiene en el mismo paralelo (no se desactiva)

                        foreach (($evaluation['repeated'] ?? []) as $rep) {
                            $subjectId = $rep['id'] ?? null;
                            if (!$subjectId) continue;
                            $alreadyRegistered = StudentSubject::where('student_id', $student->id)
                                ->where('subject_id', $subjectId)
                                ->where('status', 'Registrado')
                                ->exists();
                            if (!$alreadyRegistered) {
                                StudentSubject::create([
                                    'student_id' => $student->id,
                                    'subject_id' => $subjectId,
                                    'status' => 'Registrado',
                                    'gestion' => (int) date('Y'),
                                ]);
                            }
                        }

                        $summary['skipped_last_level']++; // reutiliza contador de "no avanza / queda"
                        $skippedLastLevel[] = [
                            'id' => $student->id,
                            'name' => trim(($student->user->name ?? '') . ' ' . ($student->user->first_lastname ?? '') . ' ' . ($student->user->second_lastname ?? '')),
                            'reason' => $currentLevelEval > 1
                                ? 'Reprobó todas las materias del nivel (queda sin paralelo, materias reasignadas con constancia de reprobado)'
                                : 'Reprobó todas las materias del nivel (se queda en el mismo paralelo, materias reasignadas con constancia de reprobado)',
                            'block_reasons' => $evaluation['block_reasons'] ?? [],
                        ];
                        continue;
                    }

                    $summary['skipped_blocked']++;
                    $skippedBlocked[] = [
                        'id' => $student->id,
                        'name' => trim(($student->user->name ?? '') . ' ' . ($student->user->first_lastname ?? '') . ' ' . ($student->user->second_lastname ?? '')),
                        'block_reasons' => $evaluation['block_reasons'] ?? [],
                    ];
                    continue;
                }

                $careerSubjectIdsAdv = Subject::where('career_id', $career->id)->pluck('id');
                $publishedGradesForStudent = Qualification::where('student_id', $student->id)
                    ->where('published', true)
                    ->whereIn('subject_id', $careerSubjectIdsAdv)
                    ->get()
                    ->keyBy('subject_id');

                $prerequisiteAlerts = $this->prerequisiteAlerts($evaluation['missing_by_prerequisite'] ?? [], $publishedGradesForStudent);

                if (count($prerequisiteAlerts) > 0) {
                    $summary['with_alerts']++;
                }

                // Mover al estudiante al paralelo destino (evitar duplicado activo)
                $destParallelId = $newParallel ? $newParallel->id : null;
                $alreadyAtDestination = $destParallelId
                    ? StudentParallel::where('student_id', $student->id)
                        ->where('parallel_id', $destParallelId)
                        ->where('status', true)
                        ->exists()
                    : false;

                if ($destParallelId && !$alreadyAtDestination) {
                    // Desactivar paralelos activos de la carrera (luego se reactivan/crean los necesarios)
                    StudentParallel::where('student_id', $student->id)
                        ->whereHas('parallel.course', function ($query) use ($career) {
                            $query->where('career_id', $career->id);
                        })
                        ->where('status', true)
                        ->update(['status' => false]);

                    // Paralelo principal: nivel siguiente
                    StudentParallel::create([
                        'student_id' => $student->id,
                        'parallel_id' => $destParallelId,
                        'status' => true,
                    ]);

                    // Caso arrastre (REPRUEBA Y APRUEBA):
                    // - NIVEL == 1: tiene 2 paralelos (siguiente + actual) para calificar arrastres.
                    // - NIVEL > 1: solo paralelo superior; el inferior se asigna manualmente.
                    $currentLevelEval = (int) ($evaluation['current_level'] ?? $currentLevel);
                    if (!empty($evaluation['arrastre']) && $currentLevelEval === 1 && !empty($evaluation['current_parallel']['id'])) {
                        $currentParallelModel = Parallel::with('course')->find($evaluation['current_parallel']['id']);
                        $prevParallel = null;
                        if ($currentParallelModel && $currentParallelModel->course) {
                            $prevParallel = Parallel::where('course_id', $currentParallelModel->course_id)
                                ->where('status', 1)
                                ->where('id', $currentParallelModel->id)
                                ->first();
                            if (!$prevParallel) {
                                $prevParallel = Parallel::where('course_id', $currentParallelModel->course_id)
                                    ->where('status', 1)
                                    ->where('paralelo', $currentParallelModel->paralelo)
                                    ->where('turno', $currentParallelModel->turno)
                                    ->first();
                            }
                        }
                        if (!$prevParallel) {
                            $prevCourse = Course::where('career_id', $career->id)
                                ->where('level', $evaluation['current_level'] ?? $currentLevel)
                                ->first();
                            if ($prevCourse) {
                                $prevParallel = Parallel::where('course_id', $prevCourse->id)->where('status', 1)->first();
                            }
                        }
                        if ($prevParallel) {
                            $existsPrev = StudentParallel::where('student_id', $student->id)
                                ->where('parallel_id', $prevParallel->id)
                                ->where('status', true)
                                ->exists();
                            if (!$existsPrev) {
                                StudentParallel::create([
                                    'student_id' => $student->id,
                                    'parallel_id' => $prevParallel->id,
                                    'status' => true,
                                ]);
                            }
                        }
                    }
                }

                $summary['advanced']++;

                $students[] = [
                    'id' => $student->id,
                    'name' => trim(($student->user->name ?? '') . ' ' . ($student->user->first_lastname ?? '') . ' ' . ($student->user->second_lastname ?? '')),
                    'ci' => $student->user->ci ?? '—',
                    'current_level' => $evaluation['current_level'],
                    'new_level' => $evaluation['new_level'],
                    'approved' => $evaluation['approved'],
                    'repeated' => $evaluation['repeated'],
                    'pending' => $evaluation['pending'],
                    'assigned' => $evaluation['assigned'],
                    'missing_by_prerequisite' => $evaluation['missing_by_prerequisite'],
                    'prerequisite_alerts' => $prerequisiteAlerts,
                ];
            }

            DB::commit();

            return response()->json([
                'message' => $isLastLevelCourse ? 'Estudiantes egresados correctamente.' : 'Paralelo avanzado de nivel correctamente.',
                'current_level' => $currentLevel,
                'new_level' => $isLastLevelCourse ? null : $newLevel,
                'total_levels' => $totalLevels,
                'is_last_level' => $isLastLevelCourse,
                'summary' => $summary,
                'skipped_last_level' => $skippedLastLevel,
                'skipped_blocked' => $skippedBlocked,
                'students' => $students,
                'parallel' => $newParallel ? [
                    'id' => $newParallel->id,
                    'paralelo' => $newParallel->paralelo,
                    'turno' => $newParallel->turno,
                    'course' => $newParallel->course->name,
                    'level' => $newParallel->course->level,
                ] : null,
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Error al avanzar de nivel el paralelo.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Avance automático de nivel para todos los estudiantes de un paralelo.
     * Se ejecuta después de publicar notas.
     * - Aprobados → avanzan automáticamente al siguiente nivel.
     * - Bloqueados → se re-asignan solo materias con prerequisito cumplido.
     */
    public function autoAdvanceParallel(Request $request, Parallel $parallel)
    {
        if (!auth()->user()->roles->contains('id', 1)) {
            return response()->json([
                'message' => 'Solo el administrador puede realizar esta acción.'
            ], 403);
        }

        try {
            $results = $this->processAutoAdvance($parallel);

            return response()->json([
                'message' => 'Proceso de avance automático completado.',
                'summary' => [
                    'advanced' => $results['advanced'],
                    're_registered' => $results['re_registered'],
                    'blocked' => $results['blocked'],
                ],
                'details' => $results['details'],
            ]);
        } catch (Exception $e) {
            return response()->json([
                'message' => 'Error al procesar avance automático.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Construye las alertas de pre-requisito: materia adeudada → materia que
     * no puede llevar. Incluye la nota de la materia pre-requisito.
     */
    private function prerequisiteAlerts(array $missingByPrerequisite, $publishedGrades): array
    {
        $alerts = [];

        foreach ($missingByPrerequisite as $missing) {
            $blocked = Subject::find($missing['id']);
            $prereq = $blocked && $blocked->subject_id ? Subject::find($blocked->subject_id) : null;

            if ($prereq) {
                $qual = $publishedGrades->get($prereq->id);
                $finalGrade = $qual?->final_grade;
                $recoveryGrade = $qual?->recovery_grade;

                $passed = $finalGrade !== null && $finalGrade >= 61;
                $passedWithRecovery = $recoveryGrade !== null && $recoveryGrade >= 51 && !$passed;

                if ($passed) {
                    $observation = 'Aprobado';
                } elseif ($passedWithRecovery) {
                    $observation = 'Aprobado con recuperación';
                } elseif ($finalGrade !== null) {
                    $observation = 'Reprobado';
                } else {
                    $observation = 'Sin calificación';
                }

                $alerts[] = [
                    'prerequisite' => [
                        'id' => $prereq->id,
                        'sigla' => $prereq->sigla,
                        'name' => $prereq->name,
                        'final_grade' => $finalGrade,
                        'recovery_grade' => $recoveryGrade,
                        'observation' => $observation,
                    ],
                    'blocked' => [
                        'id' => $blocked->id,
                        'sigla' => $blocked->sigla,
                        'name' => $blocked->name,
                        'level' => $blocked->level,
                    ],
                ];
            }
        }

        return $alerts;
    }

    /**
     * Evalúa el avance de nivel de un estudiante en una carrera. Con $commit en true
     * persiste los cambios de estado de materias (Aprobado/Reprobado/Registrado/Falta).
     */
    private function evaluateAdvance(Student $student, Career $career, bool $commit = false, int $maxSubjects = 6, ?array $manualSelections = null): array
    {
        $this->processedSubjectIds = [];

        $currentStudentParallel = StudentParallel::where('student_id', $student->id)
            ->where('status', true)
            ->whereHas('parallel.course', function ($query) use ($career) {
                $query->where('career_id', $career->id);
            })
            ->with('parallel.course')
            ->first();

        if (!$currentStudentParallel) {
            return ['has_active_parallel' => false];
        }

        $currentLevel = (int) $currentStudentParallel->parallel->course->level;
        $newLevel = $currentLevel + 1;

        // Total de niveles según tipo (1=Anual, 2=Semestral) × duración
        $totalLevels = (int) $career->type * (int) $career->duration;
        $isLastLevel = $newLevel > $totalLevels;

        $careerSubjects = Subject::where('career_id', $career->id)->get();
        $careerSubjectIds = $careerSubjects->pluck('id');

        // Materias actuales del estudiante en esta carrera
        $studentSubjects = StudentSubject::where('student_id', $student->id)
            ->whereIn('subject_id', $careerSubjectIds)
            ->get()
            ->keyBy('subject_id');

        // 1) Evaluar aprobación de materias en estado 'Registrado'
        $publishedGrades = Qualification::where('student_id', $student->id)
            ->where('published', true)
            ->whereIn('subject_id', $careerSubjectIds)
            ->get()
            ->keyBy('subject_id');

        // Ignorar calificaciones de intentos anteriores cuando ya existe una reinscripción (Registrado) más nueva.
        $latestRegistrations = StudentSubject::where('student_id', $student->id)
            ->whereIn('subject_id', $careerSubjectIds)
            ->where('status', 'Registrado')
            ->get()
            ->keyBy('subject_id');
        $publishedGrades = $publishedGrades->filter(function ($q) use ($latestRegistrations) {
            $reg = $latestRegistrations->get($q->subject_id);
            return !($reg && $reg->created_at > $q->updated_at);
        });

        $approved = [];
        $repeated = [];
        $pending = [];

        // Incluir materias ya aprobadas (estado Aprobado) en la previsualización
        $approvedIds = [];
        foreach ($studentSubjects as $ss) {
            if ($ss->status !== 'Aprobado') {
                continue;
            }
            $subject = $careerSubjects->firstWhere('id', $ss->subject_id);
            if (!$subject) continue;
            if (in_array($subject->id, $approvedIds)) continue;
            $approvedIds[] = $subject->id;
            $qual = $publishedGrades->get($ss->subject_id);
            $prereqInfo = null;
            if ($subject?->subject_id) {
                $pr = $careerSubjects->firstWhere('id', $subject->subject_id);
                $prereqInfo = $pr?->sigla ?? $pr?->name;
            }
            $finalGrade = $qual?->final_grade;
            $recoveryGrade = $qual?->recovery_grade;
            $passed = $finalGrade !== null && $finalGrade >= 61;
            $passedWithRecovery = $recoveryGrade !== null && $recoveryGrade >= 51 && !$passed;
            $approved[] = [
                'id' => $subject->id,
                'sigla' => $subject->sigla,
                'name' => $subject->name,
                'level' => $subject->level,
                'subject_sigla' => $prereqInfo,
                'observation' => $passedWithRecovery ? 'Aprobado con recuperación' : 'Aprobado',
                'final_grade' => $finalGrade,
                'recovery_grade' => $recoveryGrade,
            ];
        }

        foreach ($studentSubjects as $ss) {
            if ($ss->status !== 'Registrado') {
                continue;
            }

            // Evitar procesar registros ya evaluados en esta transacción
            if (in_array($ss->id, $this->processedSubjectIds)) {
                continue;
            }

            $subject = $careerSubjects->firstWhere('id', $ss->subject_id);
            $qual = $publishedGrades->get($ss->subject_id);

            // Marcar como procesada para evitar duplicados en segunda llamada
            $this->processedSubjectIds[] = $ss->id;

            $hasGrade = $qual && $qual->final_grade !== null;
            $passed = $hasGrade && $qual->final_grade >= 61;
            $passedWithRecovery = $qual && !$passed && $qual->recovery_grade !== null && $qual->recovery_grade >= 51;
            $isPassed = $passed || $passedWithRecovery;
            $prereqInfo = null;
            if ($subject?->subject_id) {
                $pr = $careerSubjects->firstWhere('id', $subject->subject_id);
                $prereqInfo = $pr?->sigla ?? $pr?->name;
            }

            if ($isPassed) {
                if ($commit) {
                    $ss->update(['status' => 'Aprobado']);
                }
                $approved[] = [
                    'id' => $subject->id,
                    'sigla' => $subject->sigla,
                    'name' => $subject->name,
                    'level' => $subject->level,
                    'subject_sigla' => $prereqInfo,
                    'observation' => $passed ? 'Aprobado' : 'Aprobado con recuperación',
                    'final_grade' => $qual?->final_grade,
                    'recovery_grade' => $qual?->recovery_grade,
                ];
            } elseif (!$hasGrade) {
                // Sin calificación publicada — pendiente, NO es "repite"
                $pending[] = [
                    'id' => $subject->id,
                    'sigla' => $subject->sigla,
                    'name' => $subject->name,
                    'level' => $subject->level,
                    'subject_sigla' => $prereqInfo,
                    'observation' => 'Sin calificación',
                    'final_grade' => null,
                    'recovery_grade' => null,
                ];
            } else {
                // Tiene nota pero reprobó → cambiar a 'Reprobado' y crear nuevo registro para reinscripción
                if ($commit) {
                    $ss->update(['status' => 'Reprobado']);

                    // Solo se crea un registro nuevo si aún no existe una inscripción vigente.
                    // $ss ya quedó como 'Reprobado', así que no se cuenta a sí mismo.
                    $alreadyRegistered = StudentSubject::where('student_id', $student->id)
                        ->where('subject_id', $subject->id)
                        ->where('status', 'Registrado')
                        ->exists();

                    if (!$alreadyRegistered) {
                        $newRecord = StudentSubject::create([
                            'student_id' => $student->id,
                            'subject_id' => $subject->id,
                            'status' => 'Registrado',
                            'gestion' => (int) date('Y'),
                        ]);
                        $this->processedSubjectIds[] = $newRecord->id;
                    }
                }
                $repeated[] = [
                    'id' => $subject->id,
                    'sigla' => $subject->sigla,
                    'name' => $subject->name,
                    'level' => $subject->level,
                    'subject_sigla' => $prereqInfo,
                    'observation' => 'Reprobado',
                    'final_grade' => $qual->final_grade,
                    'recovery_grade' => $qual->recovery_grade,
                ];
            }
        }

        $assigned = [];
        $missingByPrerequisite = [];

        // 2) Asignar materias del siguiente nivel según pre-requisitos.
        // Si hay arrastres (materias reprobadas), primero se llevan TODAS las arrastres y
        // solo se agregan materias del siguiente nivel si hay espacio dentro del límite.
        $arrastreCount = count($repeated);
        $currentLevelIds = $careerSubjects->where('level', $currentLevel)->pluck('id');
        $allCurrentFailed = $currentLevelIds->count() > 0
            && $currentLevelIds->every(fn($id) => collect($repeated)->contains(fn($r) => (int)$r['id'] === (int)$id));
        $maxNextLevelSubjects = $arrastreCount > 0 ? max(0, ((int)$maxSubjects) - $arrastreCount) : (int)$maxSubjects;
        $assignedCount = 0;
        // No asignar siguiente nivel si reprobó TODO el nivel actual (caso 2) o si es último nivel.
        if (!$isLastLevel && !$allCurrentFailed) {
            $nextLevelSubjects = $careerSubjects
                ->where('level', $newLevel)
                ->sortBy('name');

            foreach ($nextLevelSubjects as $subject) {
                $prerequisiteMet = true;

                if ($subject->subject_id) {
                    $prereq = $studentSubjects->get($subject->subject_id);
                    $prereqQual = $publishedGrades->get($subject->subject_id);

                    $prereqApprovedStatus = $studentSubjects->contains(function ($ss) use ($subject) {
                        return (int) $ss->subject_id === (int) $subject->subject_id && $ss->status === 'Aprobado';
                    });

                    if ($prereqApprovedStatus) {
                        $prerequisiteMet = true;
                    } elseif (!$prereq) {
                        $prerequisiteMet = false;
                    } else {
                        $finalGrade = $prereqQual?->final_grade;
                        $recoveryGrade = $prereqQual?->recovery_grade;
                        $passed = $finalGrade !== null && $finalGrade >= 61;
                        $passedWithRecovery = $recoveryGrade !== null && $recoveryGrade >= 51 && !$passed;
                        $prerequisiteMet = $passed || $passedWithRecovery;
                    }
                }

                $prereqInfo = null;
                if ($subject->subject_id) {
                    $pr = $careerSubjects->firstWhere('id', $subject->subject_id);
                    $prereqInfo = $pr?->sigla ?? $pr?->name;
                }

                $shouldAssign = false;
                if (is_array($manualSelections)) {
                    $choice = $manualSelections[(string) $subject->id] ?? ($manualSelections[$subject->id] ?? null);
                    if ($choice === 'assign') {
                        $shouldAssign = $prerequisiteMet && $assignedCount < $maxNextLevelSubjects;
                    } elseif ($choice === 'no-asignar') {
                        $shouldAssign = false;
                    } else {
                        // Sin selección explícita: comportamiento por defecto
                        $shouldAssign = $prerequisiteMet && $assignedCount < $maxNextLevelSubjects;
                    }
                } else {
                    $shouldAssign = $prerequisiteMet && $assignedCount < $maxNextLevelSubjects;
                }

                if ($shouldAssign) {
                    if ($commit) {
                        $assignedRecord = StudentSubject::updateOrCreate(
                            ['student_id' => $student->id, 'subject_id' => $subject->id],
                            ['status' => 'Registrado', 'gestion' => (int) date('Y')]
                        );
                        $this->processedSubjectIds[] = $assignedRecord->id;
                        $studentSubjects[$subject->id] = StudentSubject::where('student_id', $student->id)
                            ->where('subject_id', $subject->id)
                            ->first();
                    }
                    $assigned[] = [
                        'id' => $subject->id,
                        'sigla' => $subject->sigla,
                        'name' => $subject->name,
                        'level' => $subject->level,
                        'subject_sigla' => $prereqInfo,
                        'prerequisite_met' => $prerequisiteMet,
                    ];
                    $assignedCount++;
                } else {
                    if ($commit) {
                        StudentSubject::updateOrCreate(
                            ['student_id' => $student->id, 'subject_id' => $subject->id],
                            ['status' => 'Falta', 'gestion' => (int) date('Y')]
                        );
                    }
                    $missingByPrerequisite[] = [
                        'id' => $subject->id,
                        'sigla' => $subject->sigla,
                        'name' => $subject->name,
                        'level' => $subject->level,
                        'subject_sigla' => $prereqInfo,
                        'prerequisite_met' => $prerequisiteMet,
                    ];
                }
            }
        }

        // 3) Determinar si el estudiante puede avanzar / egresar
        // Reglas:
        // - Hard block: materia no inscrita o sin calificación publicada (no se puede evaluar).
        // - Arrastre: materia reprobada (nota < 61 y sin recuperación aprobatoria). NO bloquea por sí sola;
        //   se arrastra (se reinscribe) y, si hay cupo en el límite, se agregan materias del nivel siguiente.
        // - Reprueba TODO (todas las materias del nivel actual reprobadas, ninguna aprobada): NO avanza y queda sin paralelo.
        // - Último nivel: egresa solo si no hay hard blocks ni materias reprobadas/pendientes.
        $currentLevelSubjects = $careerSubjects->where('level', $currentLevel);
        $canAdvance = $isLastLevel ? true : true; // se decide abajo
        $blockReasons = [];
        $hardBlockReasons = [];
        $arrastreBlockReasons = [];
        $currentLevelApprovedCount = 0;
        $currentLevelFailedCount = 0;
        $currentLevelTotal = $currentLevelSubjects->count();

        foreach ($currentLevelSubjects as $cs) {
            $ss = $studentSubjects->get($cs->id);
            $prereqInfo = null;
            if ($cs->subject_id) {
                $pr = $careerSubjects->firstWhere('id', $cs->subject_id);
                $prereqInfo = $pr?->sigla ?? $pr?->name;
            }
            if (!$ss || $ss->status === 'Falta') {
                // Materia no registrada en la gestión / Falta: no es "sin calificación", pero impide egreso.
                if (!$ss && $commit) {
                    StudentSubject::firstOrCreate(
                        ['student_id' => $student->id, 'subject_id' => $cs->id],
                        ['status' => 'Falta', 'gestion' => (int) date('Y')]
                    );
                }
                $canAdvance = false;
                $reason = [
                    'id' => $cs->id,
                    'sigla' => $cs->sigla,
                    'name' => $cs->name,
                    'level' => $cs->level,
                    'subject_sigla' => $prereqInfo,
                    'status' => 'Falta',
                    'reason' => 'Materia no registrada en la gestión (Falta)',
                    'final_grade' => null,
                    'recovery_grade' => null,
                    'observation' => 'Falta',
                ];
                $blockReasons[] = $reason;
                $hardBlockReasons[] = $reason;
            } elseif ($ss->status === 'Reprobado') {
                $qual = $publishedGrades->get($cs->id);
                $finalGrade = $qual?->final_grade;
                $recoveryGrade = $qual?->recovery_grade;
                $passed = $finalGrade !== null && $finalGrade >= 61;
                $passedWithRecovery = $recoveryGrade !== null && $recoveryGrade >= 51 && !$passed;
                $effectiveGrade = $passedWithRecovery ? $recoveryGrade : $finalGrade;
                $observation = $passed ? 'Aprobado' : ($passedWithRecovery ? 'Aprobado con recuperación' : 'Reprobado');

                if ($passedWithRecovery) {
                    $currentLevelApprovedCount++;
                    $approved[] = [
                        'id' => $cs->id,
                        'sigla' => $cs->sigla,
                        'name' => $cs->name,
                        'level' => $cs->level,
                        'subject_sigla' => $prereqInfo,
                        'observation' => 'Aprobado con recuperación',
                        'final_grade' => $finalGrade,
                        'recovery_grade' => $recoveryGrade,
                    ];
                } else {
                    $currentLevelFailedCount++;
                    $arrastreBlockReasons[] = [
                        'id' => $cs->id,
                        'sigla' => $cs->sigla,
                        'name' => $cs->name,
                        'level' => $cs->level,
                        'subject_sigla' => $prereqInfo,
                        'status' => 'Reprobado',
                        'reason' => 'Materia reprobada (arrastre)',
                        'final_grade' => $finalGrade,
                        'recovery_grade' => $recoveryGrade,
                        'observation' => $observation,
                    ];
                }
            } elseif ($ss->status === 'Registrado') {
                $qual = $publishedGrades->get($cs->id);
                if (!$qual || $qual->final_grade === null) {
                    $canAdvance = false;
                    $reason = [
                        'id' => $cs->id,
                        'sigla' => $cs->sigla,
                        'name' => $cs->name,
                        'level' => $cs->level,
                        'subject_sigla' => $prereqInfo,
                        'status' => 'Sin calificación',
                        'reason' => 'La materia no tiene calificación publicada',
                        'final_grade' => null,
                        'recovery_grade' => null,
                        'observation' => 'Sin calificación',
                    ];
                    $blockReasons[] = $reason;
                    $hardBlockReasons[] = $reason;
                } elseif ($qual->final_grade < 61) {
                    $recoveryGrade = $qual->recovery_grade;
                    $passed = false;
                    $passedWithRecovery = $recoveryGrade !== null && $recoveryGrade >= 51;
                    $effectiveGrade = $passedWithRecovery ? $recoveryGrade : $qual->final_grade;
                    $observation = $passedWithRecovery ? 'Aprobado con recuperación' : 'Reprobado';

                    if ($passedWithRecovery) {
                        $currentLevelApprovedCount++;
                        $approved[] = [
                            'id' => $cs->id,
                            'sigla' => $cs->sigla,
                            'name' => $cs->name,
                            'level' => $cs->level,
                            'subject_sigla' => $prereqInfo,
                            'observation' => 'Aprobado con recuperación',
                            'final_grade' => $qual->final_grade,
                            'recovery_grade' => $recoveryGrade,
                        ];
                    } else {
                        $currentLevelFailedCount++;
                        $arrastreBlockReasons[] = [
                            'id' => $cs->id,
                            'sigla' => $cs->sigla,
                            'name' => $cs->name,
                            'level' => $cs->level,
                            'subject_sigla' => $prereqInfo,
                            'status' => 'Reprobado',
                            'reason' => 'Materia reprobada (arrastre): nota ' . $qual->final_grade . ' (menor a 61)',
                            'final_grade' => $qual->final_grade,
                            'recovery_grade' => $recoveryGrade,
                            'observation' => $observation,
                        ];
                    }
                } else {
                    $currentLevelApprovedCount++;
                    $recoveryGrade = $qual->recovery_grade;
                    $passedWithRecovery = $recoveryGrade !== null && $recoveryGrade >= 51;
                    $observation = $passedWithRecovery ? 'Aprobado con recuperación' : 'Aprobado';
                    $approved[] = [
                        'id' => $cs->id,
                        'sigla' => $cs->sigla,
                        'name' => $cs->name,
                        'level' => $cs->level,
                        'subject_sigla' => $prereqInfo,
                        'observation' => $observation,
                        'final_grade' => $qual->final_grade,
                        'recovery_grade' => $recoveryGrade,
                    ];
                }
            }
        }

        $allFailed = ($currentLevelTotal > 0 && $currentLevelFailedCount === $currentLevelTotal);
        $hasArrastre = $currentLevelFailedCount > 0 && !$allFailed;

        // Reprueba todo => no avanza, queda sin paralelo (se reasignan materias y queda constancia reprobado)
        if ($allFailed) {
            $canAdvance = false;
            foreach ($arrastreBlockReasons as $r) { $blockReasons[] = $r; }
        } elseif (count($hardBlockReasons) > 0) {
            $canAdvance = false;
            // $blockReasons ya contiene hard blockers
        } elseif ($isLastLevel) {
            // Último nivel: si hay arrastres no egresa
            if (count($arrastreBlockReasons) > 0) {
                $canAdvance = false;
                foreach ($arrastreBlockReasons as $r) { $blockReasons[] = $r; }
            } else {
                $canAdvance = true;
            }
        } else {
            // No último nivel:
            // - sin arrastres: avanza normal si hay materias asignadas del siguiente nivel
            // - con arrastres (pero no todo reprobado): avanza con arrastre (lleva arrastres + las del siguiente nivel que quepan)
            if ($hasArrastre) {
                $canAdvance = true;
                // arrastres se reportan aparte (no como hard block)
            } else {
                $canAdvance = (count($assigned) > 0);
            }
        }

        return [
            'has_active_parallel' => true,
            'current_level' => $currentLevel,
            'new_level' => $newLevel,
            'total_levels' => $totalLevels,
            'is_last_level' => $isLastLevel,
            'can_advance' => $canAdvance,
            'block_reasons' => $blockReasons,
            'approved' => $approved,
            'repeated' => $repeated,
            'pending' => $pending,
            'assigned' => $assigned,
            'missing_by_prerequisite' => $missingByPrerequisite,
            'max_subjects' => $maxSubjects,
            'arrastre' => $hasArrastre,
            'all_failed' => $allFailed,
            'arrastre_count' => $currentLevelFailedCount,
            'arrastre_subjects' => $arrastreBlockReasons,
            'current_parallel' => [
                'id' => $currentStudentParallel->parallel_id,
                'paralelo' => $currentStudentParallel->parallel->paralelo,
                'turno' => $currentStudentParallel->parallel->turno,
                'course' => $currentStudentParallel->parallel->course->name,
                'level' => $currentStudentParallel->parallel->course->level,
            ],
        ];
    }

    public function addCareer(Request $request)
    {
        $validated = $request->validate([
            'student_id'  => ['required', 'exists:students,id'],
            'career_id'   => ['required', 'exists:careers,id'],
            'parallel_id' => ['required', 'exists:parallels,id'],
            'convalidation_type' => ['nullable', 'in:BTH,Tecnico_Medio'],
        ]);

        DB::beginTransaction();
        try {
            $student = Student::findOrFail($validated['student_id']);
            $user = User::findOrFail($student->user_id);

            // Verificar si ya está registrado
            $exists = StudentCareer::where('student_id', $validated['student_id'])
                ->where('career_id', $validated['career_id'])
                ->exists();

            if ($exists) {
                return response()->json([
                    'message' => 'El estudiante ya está inscrito en esta carrera.'
                ], 409);
            }

            $career = Career::findOrFail($validated['career_id']);

            // Determinar nivel de inicio según convalidación
            $startLevel = 1;
            if (!empty($validated['convalidation_type'])) {
                $startLevel = $this->calculateConvalidationStartLevel(
                    $validated['convalidation_type'],
                    $career
                );
            }

            $parallel = Parallel::with('course')->findOrFail($validated['parallel_id']);
            $this->assertParallelAvailableForCareer($parallel, (int) $career->id, $startLevel);

            $studentCareer = StudentCareer::create([
                'student_id' => $validated['student_id'],
                'career_id'  => $validated['career_id'],
                'enrolled'   => now(),
                'matricula'  => $validated['matricula'] ?? $this->generateMatricula($career, $user),
            ]);

            StudentParallel::create([
                'student_id' => $validated['student_id'],
                'parallel_id' => $parallel->id,
                'status' => true,
            ]);

            if (!empty($validated['convalidation_type'])) {
                // Registrar convalidación
                StudentConvalidation::create([
                    'student_id' => $validated['student_id'],
                    'career_id' => $validated['career_id'],
                    'type' => $validated['convalidation_type'],
                    'start_level' => $startLevel,
                ]);
            }

            // Asignar materias DESDE el nivel de inicio
            $subjects = Subject::where('career_id', $validated['career_id'])
                ->where('level', '>=', $startLevel)
                ->orderBy('level')
                ->get();

            $gestion = (int) date('Y');
            foreach ($subjects as $s) {
                StudentSubject::create([
                    'student_id' => $validated['student_id'],
                    'subject_id' => $s->id,
                    'status' => $s->level == $startLevel ? 'Registrado' : 'Falta',
                    'gestion' => $gestion,
                ]);
            }

            DB::commit();

            return response()->json([
                'message' => 'Carrera asignada correctamente.',
                'data' => $studentCareer,
                'convalidation' => !empty($validated['convalidation_type']) ? [
                    'type' => $validated['convalidation_type'],
                    'start_level' => $startLevel,
                ] : null,
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Ocurrió un error al registrar la carrera.',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Student $student)
    {
        //
    }

    /**
     * Bloquear/activar el acceso del estudiante al sistema.
     */
    public function toggleStatus(Student $student)
    {
        try {
            $user = $student->user;

            if (!$user) {
                return response()->json([
                    'message' => 'El estudiante no tiene usuario asociado.',
                ], 422);
            }

            if ($user->id === auth()->id()) {
                return response()->json([
                    'message' => 'No puede bloquear su propio acceso.',
                ], 422);
            }

            $user->status = $user->status ? 0 : 1;

            if ((int) $user->status !== 1) {
                $user->tokens()->delete();
            }

            $user->save();

            return response()->json([
                'message' => $user->status ? 'Estudiante activado.' : 'Estudiante bloqueado.',
                'status'  => (int) $user->status,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Ocurrió un error al cambiar el estado del estudiante.',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function workshopEnrollments(Student $student)
    {
        try {
            $enrollments = \App\Models\WorkshopEnrollment::where('student_id', $student->id)
                ->with('edition.workshop')
                ->orderBy('id', 'asc')
                ->get();

            return response()->json(['enrollments' => $enrollments]);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Error al obtener inscripciones', 'error' => $e->getMessage()], 500);
        }
    }

    public function myWorkshops()
    {
        try {
            $user = auth()->user();
            $student = \App\Models\Student::where('user_id', $user->id)->first();

            if (!$student) {
                return response()->json(['enrollments' => []]);
            }

            $enrollments = \App\Models\WorkshopEnrollment::where('student_id', $student->id)
                ->with('edition.workshop.modules')
                ->orderBy('id', 'asc')
                ->get();

            return response()->json(['enrollments' => $enrollments]);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Error al obtener inscripciones', 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * Genera el número de matrícula con el formato:
     * [Inicial Carrera][Nº inscrito en la carrera 3 dígitos]-[Año 2 dígitos]-[Iniciales APM+Nombre]
     * Ejemplo: C002-26-CNJ
     */
    private function generateMatricula(Career $career, User $user): string
    {
        return $this->buildMatricula(
            $career,
            $user->first_lastname,
            $user->second_lastname,
            $user->name,
            $this->nextMatriculaSequence($career)
        );
    }

    /**
     * Devuelve la vista previa de la matrícula que se asignará al inscribir
     * al estudiante, consultando el siguiente correlativo de la carrera.
     */
    public function previewMatricula(Request $request)
    {
        $validated = $request->validate([
            'career_id' => ['required', 'exists:careers,id'],
            'first_lastname' => ['required', 'string', 'max:255'],
            'second_lastname' => ['nullable', 'string', 'max:255'],
            'name' => ['required', 'string', 'max:255'],
        ]);

        $career = Career::findOrFail($validated['career_id']);

        return response()->json([
            'matricula' => $this->buildMatricula(
                $career,
                $validated['first_lastname'],
                $validated['second_lastname'] ?? null,
                $validated['name'],
                $this->nextMatriculaSequence($career)
            ),
        ]);
    }

    private function buildMatricula(
        Career $career,
        ?string $firstLastname,
        ?string $secondLastname,
        ?string $name,
        int $sequence
    ): string {
        // Inicial de la carrera (primera letra en mayúscula)
        $careerInitial = strtoupper(mb_substr($career->name, 0, 1));

        // Número correlativo de la carrera con padding de 3 dígitos
        $number = str_pad((string) $sequence, 3, '0', STR_PAD_LEFT);

        // Año actual - últimos 2 dígitos
        $year = now()->format('y');

        // Iniciales del estudiante: Apellido Paterno + Apellido Materno + Nombre
        $initials = strtoupper(
            mb_substr($firstLastname ?? '', 0, 1) .
            mb_substr($secondLastname ?? '', 0, 1) .
            mb_substr($name ?? '', 0, 1)
        );

        return "{$careerInitial}{$number}-{$year}-{$initials}";
    }

    /**
     * Calcula el siguiente correlativo de matrícula dentro de una carrera
     * consultando las matrículas ya registradas con el formato [Inicial][NNN]-[YY].
     */
    private function nextMatriculaSequence(Career $career): int
    {
        $careerInitial = strtoupper(mb_substr($career->name, 0, 1));
        $pattern = '/^' . preg_quote($careerInitial, '/') . '(\d{3})-\d{2}-/u';

        $maxSequence = StudentCareer::where('career_id', $career->id)
            ->whereNotNull('matricula')
            ->pluck('matricula')
            ->reduce(function (int $max, string $matricula) use ($pattern) {
                if (preg_match($pattern, $matricula, $matches)) {
                    return max($max, (int) $matches[1]);
                }

                return $max;
            }, 0);

        return $maxSequence + 1;
    }

    /**
     * Obtiene las materias de la carrera del estudiante con su estado actual.
     * Útil para la asignación manual de materias antes de avanzar de nivel.
     */
    public function getCareerSubjects(Request $request, Student $student)
    {
        try {
            $careerId = $request->validate(['career_id' => ['required', 'exists:careers,id']]);

            $subjects = Subject::where('career_id', $careerId['career_id'])->orderBy('level')->orderBy('name')->get();

            $studentSubjects = StudentSubject::where('student_id', $student->id)
                ->whereIn('subject_id', $subjects->pluck('id'))
                ->get()
                ->keyBy('subject_id');

            $publishedGrades = Qualification::where('student_id', $student->id)
                ->where('published', true)
                ->whereIn('subject_id', $subjects->pluck('id'))
                ->get()
                ->keyBy('subject_id');

            $result = $subjects->map(function ($subject) use ($studentSubjects, $publishedGrades) {
                $ss = $studentSubjects->get($subject->id);
                $qual = $publishedGrades->get($subject->id);
                $finalGrade = $qual?->final_grade;
                $recoveryGrade = $qual?->recovery_grade;
                $passed = $finalGrade !== null && $finalGrade >= 61;
                $passedWithRecovery = $recoveryGrade !== null && $recoveryGrade >= 51 && !$passed;
                $observation = null;
                if ($ss) {
                    $failedRegistered = ($ss->status === 'Registrado' && $finalGrade !== null && $finalGrade < 61 && !$passedWithRecovery);
                    if ($ss->status === 'Aprobado') {
                        $observation = 'Aprobado';
                    } elseif ($passedWithRecovery) {
                        $observation = 'Aprobado con recuperación';
                    } elseif ($ss->status === 'Reprobado') {
                        $observation = 'Reprobado';
                    } elseif ($failedRegistered) {
                        $observation = 'Reprobado (reinscrito)';
                    } elseif ($ss->status === 'Registrado' && ($qual === null || $finalGrade === null)) {
                        $observation = 'Sin calificación';
                    } else {
                        $observation = $ss->status;
                    }
                } else {
                    $observation = 'No inscrito';
                }

                return [
                    'id' => $subject->id,
                    'sigla' => $subject->sigla,
                    'name' => $subject->name,
                    'level' => $subject->level,
                    'prerequisite_id' => $subject->subject_id,
                    'enrolled' => $ss ? true : false,
                    'status' => $ss ? $ss->status : 'No inscrito',
                    'final_grade' => $finalGrade,
                    'recovery_grade' => $recoveryGrade,
                    'observation' => $observation,
                    'has_published_grade' => $qual ? true : false,
                ];
            });

            return response()->json(['subjects' => $result]);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Error al obtener materias', 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * Asigna o cambia el estado de materias de un estudiante de forma manual.
     * El admin puede forzar el estado de una materia para permitir el avance.
     */
    public function assignSubjects(Request $request, Student $student)
    {
        try {
            $validated = $request->validate([
                'career_id' => ['required', 'exists:careers,id'],
                'subjects' => ['required', 'array'],
                'subjects.*.subject_id' => ['required', 'exists:subjects,id'],
                'subjects.*.status' => ['required', 'in:Registrado,Falta'],
            ]);

            DB::beginTransaction();

            foreach ($validated['subjects'] as $item) {
                $subjectId = $item['subject_id'];
                $status = $item['status'];

                $approved = StudentSubject::where('student_id', $student->id)
                    ->where('subject_id', $subjectId)
                    ->where('status', 'Aprobado')
                    ->exists();
                if ($approved) continue; // no tocar materias aprobadas

                $registered = StudentSubject::where('student_id', $student->id)
                    ->where('subject_id', $subjectId)
                    ->where('status', 'Registrado')
                    ->first();

                if ($status === 'Registrado') {
                    if ($registered) {
                        $registered->gestion = (int) date('Y');
                        $registered->save();
                    } else {
                        // Mantiene historial (p.ej. Reprobado) y crea nueva inscripción
                        StudentSubject::create([
                            'student_id' => $student->id,
                            'subject_id' => $subjectId,
                            'status' => 'Registrado',
                            'gestion' => (int) date('Y'),
                        ]);
                    }
                } else { // Falta
                    if ($registered) {
                        $registered->status = 'Falta';
                        $registered->gestion = (int) date('Y');
                        $registered->save();
                    } else {
                        StudentSubject::create([
                            'student_id' => $student->id,
                            'subject_id' => $subjectId,
                            'status' => 'Falta',
                            'gestion' => (int) date('Y'),
                        ]);
                    }
                }
            }

            DB::commit();

            return response()->json(['message' => 'Materias actualizadas correctamente.']);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Error al asignar materias', 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * Obtiene el detalle de calificaciones de un estudiante por carrera.
     * Retorna todas las materias del nivel actual con sus notas, estado y observación.
     */
    public function getStudentGradesDetail(Request $request, Student $student)
    {
        try {
            $validated = $request->validate([
                'career_id' => ['required', 'exists:careers,id'],
            ]);

            $career = Career::findOrFail($validated['career_id']);

            $currentStudentParallel = StudentParallel::where('student_id', $student->id)
                ->where('status', true)
                ->whereHas('parallel.course', function ($query) use ($career) {
                    $query->where('career_id', $career->id);
                })
                ->with('parallel.course')
                ->first();

            if (!$currentStudentParallel) {
                return response()->json(['message' => 'El estudiante no tiene paralelo activo en esta carrera.'], 422);
            }

            $currentLevel = (int) $currentStudentParallel->parallel->course->level;

            $careerSubjects = Subject::where('career_id', $career->id)->get();
            $careerSubjectIds = $careerSubjects->pluck('id');

            $studentSubjects = StudentSubject::where('student_id', $student->id)
                ->whereIn('subject_id', $careerSubjectIds)
                ->get()
                ->keyBy('subject_id');

            $publishedGrades = Qualification::where('student_id', $student->id)
                ->where('published', true)
                ->whereIn('subject_id', $careerSubjectIds)
                ->with('details.evaluationColumn')
                ->get()
                ->keyBy('subject_id');

            $result = $careerSubjects->map(function ($cs) use ($studentSubjects, $publishedGrades, $currentLevel) {
                $ss = $studentSubjects->get($cs->id);
                $qual = $publishedGrades->get($cs->id);

                $finalGrade = $qual?->final_grade;
                $recoveryGrade = $qual?->recovery_grade;

                $hasGrade = $finalGrade !== null;
                $passed = $hasGrade && $finalGrade >= 61;
                $passedWithRecovery = $qual && !$passed && $recoveryGrade !== null && $recoveryGrade >= 51;

                if (!$ss) {
                    $observation = 'No inscrito';
                } elseif ($passed) {
                    $observation = 'Aprobado';
                } elseif ($passedWithRecovery) {
                    $observation = 'Aprobado con recuperación';
                } elseif ($hasGrade) {
                    $observation = 'Reprobado';
                } else {
                    $observation = 'Sin calificación';
                }

                // Detalle de evaluaciones (columnas de nota)
                $details = [];
                if ($qual && $qual->details) {
                    $details = $qual->details->map(function ($d) {
                        return [
                            'evaluation' => $d->evaluationColumn?->name,
                            'type' => $d->evaluationColumn?->type,
                            'parcial' => $d->evaluationColumn?->parcial,
                            'weight' => $d->evaluationColumn?->weight,
                            'grade' => $d->grade,
                        ];
                    })->toArray();
                }

                return [
                    'id' => $cs->id,
                    'sigla' => $cs->sigla,
                    'name' => $cs->name,
                    'level' => $cs->level,
                    'is_current_level' => $cs->level === $currentLevel,
                    'enrolled' => $ss ? true : false,
                    'status' => $ss ? $ss->status : 'No inscrito',
                    'final_grade' => $finalGrade,
                    'recovery_grade' => $recoveryGrade,
                    'observation' => $observation,
                    'has_published_grade' => $qual ? true : false,
                    'details' => $details,
                ];
            });

            return response()->json([
                'student' => [
                    'id' => $student->id,
                    'name' => trim($student->user->name . ' ' . $student->user->first_lastname . ' ' . $student->user->second_lastname),
                ],
                'career' => [
                    'id' => $career->id,
                    'name' => $career->name,
                ],
                'current_level' => $currentLevel,
                'subjects' => $result,
            ]);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Error al obtener calificaciones', 'error' => $e->getMessage()], 500);
        }
    }
}
