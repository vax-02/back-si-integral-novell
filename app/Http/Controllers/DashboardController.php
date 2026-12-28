<?php

namespace App\Http\Controllers;

use App\Models\Career;
use App\Models\Course;
use App\Models\Docente;
use App\Models\DocenteSubject;
use App\Models\Institution;
use App\Models\Parallel;
use App\Models\Pay;
use App\Models\Qualification;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\StudentCareer;
use App\Models\StudentParallel;
use App\Models\Subject;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class DashboardController extends Controller
{
    /** Nota mínima de aprobación */
    private const PASSING_GRADE = 61;

    public function index(Request $request)
    {
        try {
            $now = Carbon::now();
            $gestion = (int) $request->input('gestion', $now->year);
            $careerId = $request->filled('career_id') ? (int) $request->input('career_id') : null;

            $startOfYear = Carbon::create($gestion, 1, 1)->startOfYear();
            $endOfYear = $startOfYear->copy()->endOfYear();
            $isCurrentYear = $gestion === (int) $now->year;
            $lastMonth = $isCurrentYear ? $now->month : 12;
            $prevGestion = $gestion - 1;

            $institution = Institution::first();
            $careers = Career::where('status', 1)->orderBy('name')->get(['id', 'name']);
            $hasGestion = Schema::hasColumn('qualifications', 'gestion');

            // Gestiones disponibles (años reales con datos)
            $years = collect();
            $years = $years->merge(
                Pay::where('status', 1)->selectRaw('DISTINCT YEAR(created_at) as y')->pluck('y')
            );
            $years = $years->merge(
                StudentCareer::selectRaw('DISTINCT YEAR(created_at) as y')->pluck('y')
            );
            if ($hasGestion) {
                $years = $years->merge(
                    Qualification::whereNotNull('gestion')->selectRaw('DISTINCT gestion as y')->pluck('y')
                );
                $years = $years->merge(
                    Qualification::whereNull('gestion')->selectRaw('DISTINCT YEAR(created_at) as y')->pluck('y')
                );
            } else {
                $years = $years->merge(
                    Qualification::selectRaw('DISTINCT YEAR(created_at) as y')->pluck('y')
                );
            }
            $years = $years->filter(fn($y) => is_numeric($y) && (int)$y > 2000)
                ->map(fn($y) => (int)$y)
                ->unique()
                ->sortDesc()
                ->values();
            if ($years->isEmpty()) {
                $years = collect([(int)$now->year]);
            }

            // ──────────────────────────────────────────────
            // Filtro base por carrera (para métricas académicas/matrícula)
            // ──────────────────────────────────────────────
            $careerFilter = function ($q) use ($careerId) {
                if ($careerId) {
                    $q->where('career_id', $careerId);
                }
            };

            // ──────────────────────────────────────────────
            // Ingresos por mes (neto) de la gestión
            // ──────────────────────────────────────────────
            $monthlyIncomeRaw = Pay::where('pays.status', 1)
                ->whereBetween('pays.created_at', [$startOfYear, $endOfYear])
                ->when($careerId, function ($q) use ($careerId) {
                    $q->join('concepts', 'concepts.id', '=', 'pays.concept_id')
                      ->where('concepts.career_id', $careerId);
                })
                ->selectRaw("DATE_FORMAT(pays.created_at, '%Y-%m') AS `year_month`, SUM(pays.amount - pays.discount) AS total")
                ->groupBy(DB::raw("DATE_FORMAT(pays.created_at, '%Y-%m')"))
                ->orderByRaw("DATE_FORMAT(pays.created_at, '%Y-%m') ASC")
                ->get()
                ->pluck('total', 'year_month');

            $monthNames = [
                '01' => 'Ene', '02' => 'Feb', '03' => 'Mar', '04' => 'Abr',
                '05' => 'May', '06' => 'Jun', '07' => 'Jul', '08' => 'Ago',
                '09' => 'Sep', '10' => 'Oct', '11' => 'Nov', '12' => 'Dic',
            ];

            $months = [];
            for ($i = 0; $i < $lastMonth; $i++) {
                $key = $startOfYear->copy()->addMonths($i)->format('Y-m');
                $months[] = [
                    'month' => $monthNames[$startOfYear->copy()->addMonths($i)->format('m')],
                    'total' => (float) ($monthlyIncomeRaw[$key] ?? 0),
                ];
            }

            // Comparativo año anterior (mismos meses)
            $prevStart = Carbon::create($prevGestion, 1, 1)->startOfYear();
            $prevEnd = $prevStart->copy()->endOfYear();
            $prevIncomeRaw = Pay::where('pays.status', 1)
                ->whereBetween('pays.created_at', [$prevStart, $prevEnd])
                ->when($careerId, function ($q) use ($careerId) {
                    $q->join('concepts', 'concepts.id', '=', 'pays.concept_id')
                      ->where('concepts.career_id', $careerId);
                })
                ->selectRaw("DATE_FORMAT(pays.created_at, '%Y-%m') AS `year_month`, SUM(pays.amount - pays.discount) AS total")
                ->groupBy(DB::raw("DATE_FORMAT(pays.created_at, '%Y-%m')"))
                ->get()
                ->pluck('total', 'year_month');

            $monthsPrev = [];
            for ($i = 0; $i < $lastMonth; $i++) {
                $key = $prevStart->copy()->addMonths($i)->format('Y-m');
                $monthsPrev[] = (float) ($prevIncomeRaw[$key] ?? 0);
            }

            // ──────────────────────────────────────────────
            // KPIs generales
            // ──────────────────────────────────────────────
            $studentsQuery = Student::whereHas('user', function ($q) {
                $q->where('status', 1);
            })->when($careerId, function ($q) use ($careerId) {
                $q->whereHas('studentCareers', function ($qc) use ($careerId) {
                    $qc->where('career_id', $careerId)->where('status', 'Activo');
                });
            });
            $totalStudents = (clone $studentsQuery)->count();

            $assignedStudents = StudentParallel::where('status', true)
                ->when($careerId, function ($q) use ($careerId) {
                    $q->whereHas('parallel.course', function ($qc) use ($careerId) {
                        $qc->where('career_id', $careerId);
                    });
                })
                ->distinct('student_id')
                ->count('student_id');

            $unassignedStudents = max($totalStudents - $assignedStudents, 0);

            $totalDocentes = Docente::whereHas('user', function ($q) {
                $q->where('status', 1);
            })->count();

            $totalCareers = Career::where('status', 1)->when($careerId, fn($q) => $q->where('id', $careerId))->count();
            $totalSubjects = Subject::when($careerId, fn($q) => $q->where('career_id', $careerId))->count();
            $totalParallels = Parallel::where('status', 1)
                ->when($careerId, function ($q) use ($careerId) {
                    $q->whereHas('course', fn($qc) => $qc->where('career_id', $careerId));
                })->count();
            $totalCapacity = Parallel::where('status', 1)
                ->when($careerId, function ($q) use ($careerId) {
                    $q->whereHas('course', fn($qc) => $qc->where('career_id', $careerId));
                })->sum('limit');

            $occupancyRate = $totalCapacity > 0
                ? round($assignedStudents / $totalCapacity * 100, 1)
                : 0;

            // ──────────────────────────────────────────────
            // Ingresos (neto) y conteo de pagos
            // ──────────────────────────────────────────────
            $paysBase = Pay::where('pays.status', 1)
                ->when($careerId, function ($q) use ($careerId) {
                    $q->join('concepts as cfilter', 'cfilter.id', '=', 'pays.concept_id')
                      ->where('cfilter.career_id', $careerId);
                });

            $incomeToday = (clone $paysBase)->whereDate('pays.created_at', $now->toDateString())->sum(DB::raw('pays.amount - pays.discount'));
            $monthRef = $isCurrentYear ? $now->month : 12;
            $incomeMonth = (clone $paysBase)->whereYear('pays.created_at', $gestion)
                ->whereMonth('pays.created_at', $monthRef)
                ->sum(DB::raw('pays.amount - pays.discount'));
            $incomeYear = (clone $paysBase)->whereYear('pays.created_at', $gestion)->sum(DB::raw('pays.amount - pays.discount'));
            $discountYear = (clone $paysBase)->whereYear('pays.created_at', $gestion)->sum('pays.discount');

            $incomePrevYear = Pay::where('pays.status', 1)
                ->whereYear('pays.created_at', $prevGestion)
                ->when($careerId, function ($q) use ($careerId) {
                    $q->join('concepts as cprev', 'cprev.id', '=', 'pays.concept_id')
                      ->where('cprev.career_id', $careerId);
                })->sum(DB::raw('pays.amount - pays.discount'));

            $paysCountBase = Pay::where('pays.status', 1)
                ->when($careerId, function ($q) use ($careerId) {
                    $q->join('concepts as ccount', 'ccount.id', '=', 'pays.concept_id')
                      ->where('ccount.career_id', $careerId);
                });
            $paysToday = (clone $paysCountBase)->whereDate('pays.created_at', $now->toDateString())->count();
            $weekStart = $now->copy()->startOfWeek();
            $paysWeek = (clone $paysCountBase)->where('pays.created_at', '>=', $weekStart)->count();
            $paysMonth = (clone $paysCountBase)->whereYear('pays.created_at', $gestion)
                ->whereMonth('pays.created_at', $monthRef)
                ->count();
            $paysYear = (clone $paysCountBase)->whereYear('pays.created_at', $gestion)->count();
            $avgTicket = $paysYear > 0 ? round($incomeYear / $paysYear, 2) : 0;
            $incomeYearDelta = $incomePrevYear > 0 ? round((($incomeYear - $incomePrevYear) / $incomePrevYear) * 100, 1) : null;

            // ──────────────────────────────────────────────
            // Ingresos por carrera (neto, gestión)
            // ──────────────────────────────────────────────
            $incomeByCareer = Pay::where('pays.status', 1)
                ->whereYear('pays.created_at', $gestion)
                ->join('concepts', 'concepts.id', '=', 'pays.concept_id')
                ->join('careers', 'careers.id', '=', 'concepts.career_id')
                ->when($careerId, fn($q) => $q->where('careers.id', $careerId))
                ->select('careers.name as career', DB::raw('SUM(pays.amount - pays.discount) as total'))
                ->groupBy('careers.id', 'careers.name')
                ->orderByDesc('total')
                ->limit(6)
                ->get()
                ->map(fn($row) => ['name' => $row->career, 'total' => (float) $row->total])
                ->values();

            // ──────────────────────────────────────────────
            // Ingresos por concepto (neto, gestión)
            // ──────────────────────────────────────────────
            $incomeByConcept = Pay::where('pays.status', 1)
                ->whereYear('pays.created_at', $gestion)
                ->join('concepts', 'concepts.id', '=', 'pays.concept_id')
                ->when($careerId, fn($q) => $q->where('concepts.career_id', $careerId))
                ->select('concepts.type as type', 'concepts.description as description', DB::raw('SUM(pays.amount - pays.discount) as total'))
                ->groupBy('concepts.id', 'concepts.type', 'concepts.description')
                ->orderByDesc('total')
                ->limit(6)
                ->get()
                ->map(fn($row) => [
                    'name'  => trim($row->description ?? '') !== '' ? $row->description : $row->type,
                    'total' => (float) $row->total,
                ])
                ->values();

            // Ingresos por método de pago
            $incomeByMethod = Pay::where('pays.status', 1)
                ->whereYear('pays.created_at', $gestion)
                ->when($careerId, function ($q) use ($careerId) {
                    $q->join('concepts', 'concepts.id', '=', 'pays.concept_id')
                      ->where('concepts.career_id', $careerId);
                })
                ->select('pays.payment_method as method', DB::raw('SUM(pays.amount - pays.discount) as total'), DB::raw('COUNT(*) as count'))
                ->groupBy('pays.payment_method')
                ->orderByDesc('total')
                ->get()
                ->map(function ($r) {
                    $raw = strtolower(trim((string)($r->method ?? '')));
                    $name = match ($raw) {
                        'efectivo', 'cash' => 'Efectivo',
                        'qr' => 'QR',
                        'transferencia', 'transfer' => 'Transferencia',
                        'tarjeta', 'card' => 'Tarjeta',
                        '' => 'Sin método',
                        default => strlen($raw) <= 3 ? strtoupper($raw) : ucfirst($raw),
                    };
                    return [
                        'name' => $name,
                        'total' => (float) $r->total,
                        'count' => (int) $r->count,
                    ];
                })
                ->groupBy('name')
                ->map(fn($rows, $name) => [
                    'name' => $name,
                    'total' => (float) collect($rows)->sum('total'),
                    'count' => (int) collect($rows)->sum('count'),
                ])
                ->values()
                ->sortByDesc('total')
                ->values();

            // Ingresos por fuente (carrera / talleres)
            $incomeBySource = Pay::where('pays.status', 1)
                ->whereYear('pays.created_at', $gestion)
                ->when($careerId, function ($q) use ($careerId) {
                    $q->where('source', 'career')
                      ->join('concepts', 'concepts.id', '=', 'pays.concept_id')
                      ->where('concepts.career_id', $careerId);
                })
                ->select('pays.source as source', DB::raw('SUM(pays.amount - pays.discount) as total'), DB::raw('COUNT(*) as count'))
                ->groupBy('pays.source')
                ->orderByDesc('total')
                ->get()
                ->map(fn($r) => [
                    'name' => $r->source === 'workshop' ? 'Talleres' : 'Carreras',
                    'source' => $r->source,
                    'total' => (float) $r->total,
                    'count' => (int) $r->count,
                ])
                ->values();

            // ──────────────────────────────────────────────
            // Estudiantes (matrícula) por carrera
            // ──────────────────────────────────────────────
            $studentsByCareer = StudentCareer::join('careers', 'careers.id', '=', 'student_careers.career_id')
                ->when($careerId, fn($q) => $q->where('careers.id', $careerId))
                ->select(
                    'careers.name as career',
                    DB::raw("SUM(CASE WHEN student_careers.status = 'Activo' THEN 1 ELSE 0 END) as active"),
                    DB::raw("SUM(CASE WHEN student_careers.status = 'Retirado' OR student_careers.status = 'Suspendido' THEN 1 ELSE 0 END) as withdrawn")
                )
                ->groupBy('careers.id', 'careers.name')
                ->orderByDesc('active')
                ->get()
                ->map(fn($row) => [
                    'name' => $row->career,
                    'active' => (int) $row->active,
                    'withdrawn' => (int) $row->withdrawn,
                ])
                ->values();

            // Nuevas matrículas vs bajas en la gestión (por mes de created_at/updated_at)
            $enrollmentsByMonth = StudentCareer::whereYear('created_at', $gestion)
                ->when($careerId, fn($q) => $q->where('career_id', $careerId))
                ->selectRaw("MONTH(created_at) as m, COUNT(*) as total")
                ->groupBy(DB::raw("MONTH(created_at)"))
                ->get()
                ->pluck('total', 'm');
            $withdrawalsByMonth = StudentCareer::whereYear('updated_at', $gestion)
                ->whereIn('status', ['Retirado', 'Suspendido'])
                ->when($careerId, fn($q) => $q->where('career_id', $careerId))
                ->selectRaw("MONTH(updated_at) as m, COUNT(*) as total")
                ->groupBy(DB::raw("MONTH(updated_at)"))
                ->get()
                ->pluck('total', 'm');
            $enrollmentTrend = [];
            for ($i = 0; $i < $lastMonth; $i++) {
                $m = $i + 1;
                $enrollmentTrend[] = [
                    'month' => $monthNames[str_pad((string)$m, 2, '0', STR_PAD_LEFT)],
                    'new' => (int) ($enrollmentsByMonth[$m] ?? 0),
                    'withdrawn' => (int) ($withdrawalsByMonth[$m] ?? 0),
                ];
            }

            // ──────────────────────────────────────────────
            // Estudiantes por nivel de curso (pirámide de matrícula)
            // ──────────────────────────────────────────────
            $studentsByLevel = StudentParallel::where('student_parallels.status', true)
                ->join('parallels', 'parallels.id', '=', 'student_parallels.parallel_id')
                ->join('courses', 'courses.id', '=', 'parallels.course_id')
                ->join('careers', 'careers.id', '=', 'courses.career_id')
                ->when($careerId, fn($q) => $q->where('courses.career_id', $careerId))
                ->select('courses.name as course_name', 'courses.level as level', 'careers.name as career_name', DB::raw('COUNT(*) as count'))
                ->groupBy('courses.id', 'courses.name', 'courses.level', 'careers.name')
                ->orderBy('careers.name')
                ->orderBy('level', 'asc')
                ->get()
                ->map(fn($row) => [
                    'course_name' => $row->course_name,
                    'career_name' => $row->career_name,
                    'label' => $careerId ? $row->course_name : ($row->course_name . ' · ' . $row->career_name),
                    'count' => (int) $row->count,
                ])
                ->values();

            // ──────────────────────────────────────────────
            // Salud académica (gestión)
            // ──────────────────────────────────────────────
            $qualBase = Qualification::query()
                ->when($hasGestion, function ($q) use ($gestion) {
                    $q->where(function ($q2) use ($gestion) {
                        $q2->where('gestion', $gestion)
                           ->orWhere(function ($q3) use ($gestion) {
                               $q3->whereNull('gestion')->whereYear('created_at', $gestion);
                           });
                    });
                })
                ->when(!$hasGestion, function ($q) use ($gestion) {
                    $q->whereYear('created_at', $gestion);
                })
                ->when($careerId, function ($q) use ($careerId) {
                    $q->whereHas('subject', fn($qs) => $qs->where('career_id', $careerId));
                });

            $publishedCount = (clone $qualBase)->where('published', true)->whereNotNull('final_grade')->count();
            $approvedCount = (clone $qualBase)->where('published', true)->whereNotNull('final_grade')->where('final_grade', '>=', self::PASSING_GRADE)->count();
            $failedCount = (clone $qualBase)->where('published', true)->whereNotNull('final_grade')->where('final_grade', '<', self::PASSING_GRADE)->count();
            $unpublishedCount = (clone $qualBase)->where(function ($q) {
                $q->where('published', false)->orWhereNull('published');
            })->count();
            $approvalRate = $publishedCount > 0 ? round($approvedCount / $publishedCount * 100, 1) : 0;

            $recoveryCount = (clone $qualBase)->whereNotNull('recovery_grade')->count();
            $recoveryPassed = (clone $qualBase)->whereNotNull('recovery_grade')->where('recovery_grade', '>=', self::PASSING_GRADE)->count();
            $recoveryRate = $recoveryCount > 0 ? round($recoveryPassed / $recoveryCount * 100, 1) : 0;

            // Materias con mayor reprobación (calificaciones publicadas, gestión)
            $subjectFailure = Qualification::when($hasGestion, function ($q) use ($gestion) {
                    $q->where(function ($q2) use ($gestion) {
                        $q2->where('gestion', $gestion)
                           ->orWhere(function ($q3) use ($gestion) {
                               $q3->whereNull('gestion')->whereYear('created_at', $gestion);
                           });
                    });
                })
                ->when(!$hasGestion, function ($q) use ($gestion) {
                    $q->whereYear('created_at', $gestion);
                })
                ->where('published', true)
                ->whereNotNull('final_grade')
                ->when($careerId, function ($q) use ($careerId) {
                    $q->whereHas('subject', fn($qs) => $qs->where('career_id', $careerId));
                })
                ->with('subject:id,name,sigla,career_id')
                ->get(['subject_id', 'final_grade'])
                ->groupBy('subject_id')
                ->map(function ($qualifications) {
                    $total = $qualifications->count();
                    $failed = $qualifications->filter(fn($q) => $q->final_grade < self::PASSING_GRADE)->count();
                    $subject = $qualifications->first()->subject;
                    return [
                        'name'           => $subject ? $subject->name : '—',
                        'sigla'          => $subject ? $subject->sigla : '',
                        'total_students' => $total,
                        'failed_students'=> $failed,
                        'failure_rate'   => $total > 0 ? round($failed / $total * 100, 1) : 0,
                    ];
                })
                ->sortByDesc('failure_rate')
                ->take(7)
                ->values();

            // Promedio por carrera (publicadas, gestión)
            $avgByCareer = Qualification::when($hasGestion, function ($q) use ($gestion) {
                    $q->where(function ($q2) use ($gestion) {
                        $q2->where('qualifications.gestion', $gestion)
                           ->orWhere(function ($q3) use ($gestion) {
                               $q3->whereNull('qualifications.gestion')
                                  ->whereYear('qualifications.created_at', $gestion);
                           });
                    });
                })
                ->when(!$hasGestion, function ($q) use ($gestion) {
                    $q->whereYear('qualifications.created_at', $gestion);
                })
                ->where('qualifications.published', true)
                ->whereNotNull('qualifications.final_grade')
                ->join('subjects', 'subjects.id', '=', 'qualifications.subject_id')
                ->join('careers', 'careers.id', '=', 'subjects.career_id')
                ->when($careerId, fn($q) => $q->where('careers.id', $careerId))
                ->select('careers.name as career', DB::raw('AVG(qualifications.final_grade) as avg_grade'), DB::raw('COUNT(*) as total'))
                ->groupBy('careers.id', 'careers.name')
                ->orderByDesc('avg_grade')
                ->get()
                ->map(fn($r) => ['name' => $r->career, 'avg' => round((float)$r->avg_grade, 1), 'total' => (int)$r->total])
                ->values();

            // ──────────────────────────────────────────────
            // Actividad reciente de pagos
            // ──────────────────────────────────────────────
            $recentPayActivity = Pay::where('pays.status', 1)
                ->when($careerId, function ($q) use ($careerId) {
                    $q->join('concepts as crecent', 'crecent.id', '=', 'pays.concept_id')
                      ->where('crecent.career_id', $careerId);
                })
                ->with(['student.user:id,name,first_lastname,second_lastname', 'concept:id,description,type'])
                ->select('pays.*')
                ->latest('pays.created_at')
                ->limit(8)
                ->get()
                ->map(function ($pay) {
                    $student = $pay->student?->user;
                    return [
                        'student' => $student ? trim(($student->name ?? '') . ' ' . ($student->first_lastname ?? '') . ' ' . ($student->second_lastname ?? '')) : '—',
                        'concept' => $pay->concept ? ($pay->concept->description ?: $pay->concept->type) : '—',
                        'amount'  => (float) ($pay->amount - $pay->discount),
                        'time'    => $pay->created_at ? $pay->created_at->locale('es')->diffForHumans() : '',
                    ];
                })
                ->values();

            // ──────────────────────────────────────────────
            // Paralelos con mayor ocupación
            // ──────────────────────────────────────────────
            $busiestParallels = Parallel::where('status', 1)
                ->when($careerId, function ($q) use ($careerId) {
                    $q->whereHas('course', fn($qc) => $qc->where('career_id', $careerId));
                })
                ->with(['course:id,name,career_id', 'course.career:id,name'])
                ->withCount(['students as students_count' => function ($query) {
                    $query->where('status', true);
                }])
                ->get()
                ->map(function ($parallel) {
                    $occupancy = $parallel->limit > 0
                        ? round($parallel->students_count / $parallel->limit * 100, 1)
                        : 0;
                    return [
                        'paralelo'       => $parallel->paralelo,
                        'turno'          => $parallel->turno,
                        'course_name'    => $parallel->course ? $parallel->course->name : '—',
                        'career_name'    => $parallel->course && $parallel->course->career ? $parallel->course->career->name : '—',
                        'students_count' => (int) $parallel->students_count,
                        'limit'          => (int) $parallel->limit,
                        'occupancy'      => $occupancy,
                    ];
                })
                ->sortByDesc('occupancy')
                ->take(8)
                ->values();

            // ──────────────────────────────────────────────
            // Alertas operativas
            // ──────────────────────────────────────────────
            $parallelsNoDocente = Parallel::where('status', 1)
                ->when($careerId, fn($q) => $q->whereHas('course', fn($qc) => $qc->where('career_id', $careerId)))
                ->whereDoesntHave('docenteSubjects')
                ->count();

            $subjectsNoDocente = Subject::when($careerId, fn($q) => $q->where('career_id', $careerId))
                ->whereDoesntHave('docenteSubjects')
                ->count();

            $fullParallels = $busiestParallels->filter(fn($p) => $p['occupancy'] >= 100)->count();

            // Estudiantes con materias registradas (no aprobadas) que les falta paralelo para el nivel de esas materias
            $candidateStudents = Student::whereHas('user', function ($q) {
                    $q->where('status', 1);
                })
                ->when($careerId, function ($q) use ($careerId) {
                    $q->whereHas('studentCareers', function ($qc) use ($careerId) {
                        $qc->where('career_id', $careerId)->where('status', 'Activo');
                    });
                })
                ->whereHas('studentSubjects', function ($q) use ($gestion, $careerId) {
                    $q->where('student_subjects.status', 'Registrado')
                      ->where(function ($q2) use ($gestion) {
                          $q2->where('student_subjects.gestion', $gestion)
                             ->orWhereNull('student_subjects.gestion');
                      });
                    if ($careerId) {
                        $q->whereHas('subject', fn($s) => $s->where('career_id', $careerId));
                    }
                })
                ->with([
                    'user:id,name,first_lastname,second_lastname',
                    'studentCareers' => function ($q) use ($careerId) {
                        $q->when($careerId, fn($qq) => $qq->where('career_id', $careerId))
                          ->with('career:id,name');
                    },
                    'parallels' => function ($q) {
                        $q->where('student_parallels.status', true)
                          ->with(['parallel:id,paralelo,turno,course_id', 'parallel.course:id,name,level,career_id']);
                    },
                    'studentSubjects' => function ($q) use ($gestion, $careerId) {
                        $q->where('student_subjects.status', 'Registrado')
                          ->where(function ($q2) use ($gestion) {
                              $q2->where('student_subjects.gestion', $gestion)
                                 ->orWhereNull('student_subjects.gestion');
                          })
                          ->with(['subject:id,name,level,career_id', 'subject.career:id,name']);
                        if ($careerId) {
                            $q->whereHas('subject', fn($s) => $s->where('career_id', $careerId));
                        }
                    },
                ])
                ->get();

            $studentsWithoutParallel = $candidateStudents
                ->map(function ($student) use ($careerId) {
                    $user = $student->user;
                    $name = $user
                        ? trim(($user->name ?? '') . ' ' . ($user->first_lastname ?? '') . ' ' . ($user->second_lastname ?? ''))
                        : '—';

                    $subjects = $student->studentSubjects
                        ->filter(fn($ss) => $ss->subject && (!$careerId || (int)$ss->subject->career_id === (int)$careerId));

                    if ($subjects->isEmpty()) return null;

                    $activeParallels = $student->parallels
                        ->filter(fn($sp) => $sp->parallel && $sp->parallel->course)
                        ->map(fn($sp) => $sp->parallel);

                    // Agrupar por carrera de materia
                    $rows = [];
                    $byCareer = $subjects->groupBy(fn($ss) => (int)$ss->subject->career_id);
                    foreach ($byCareer as $subjectCareerId => $careerSubjects) {
                        $subjectCareer = $careerSubjects->first()?->subject?->career;
                        $levels = $careerSubjects
                            ->pluck('subject.level')
                            ->filter(fn($l) => $l !== null && $l !== '')
                            ->map(fn($l) => (int)$l)
                            ->unique()
                            ->sort()
                            ->values();

                        $careerParallels = $activeParallels->filter(fn($p) => (int)$p->course->career_id === (int)$subjectCareerId);
                        $parallelLevels = $careerParallels
                            ->map(fn($p) => (int)$p->course->level)
                            ->unique()
                            ->sort()
                            ->values();

                        $missingLevels = $levels->filter(fn($lvl) => !$parallelLevels->contains((int)$lvl))->values();
                        if ($missingLevels->isEmpty()) continue;

                        $rows[] = [
                            'student_id' => $student->id,
                            'student' => $name !== '' ? $name : '—',
                            'career_id' => (int)$subjectCareerId,
                            'career' => $subjectCareer?->name ?? '—',
                            'levels' => $levels,
                            'levels_text' => $levels->isEmpty() ? '—' : $levels->implode(', '),
                            'missing_levels' => $missingLevels,
                            'missing_levels_text' => $missingLevels->implode(', '),
                            'subjects_count' => $careerSubjects->count(),
                            'status' => 'REGISTRADA',
                            'current_parallel' => $careerParallels->isEmpty()
                                ? null
                                : $careerParallels->map(function ($p) {
                                    $course = $p->course?->name ?? 'Curso';
                                    $turno = $p->turno ? ' · ' . $p->turno : '';
                                    return $course . ' ' . $p->paralelo . $turno . ' (Nivel ' . ($p->course?->level ?? '—') . ')';
                                })->implode(' | '),
                        ];
                    }
                    return empty($rows) ? null : $rows;
                })
                ->filter()
                ->flatten(1)
                ->values();

            $studentsWithoutParallelTotal = $studentsWithoutParallel->count();
            $studentsWithoutParallel = $studentsWithoutParallel->take(30)->values();

            $alerts = [
                [
                    'level' => $unassignedStudents > 0 ? 'warning' : 'ok',
                    'label' => 'Estudiantes activos sin paralelo',
                    'value' => $unassignedStudents,
                    'hint' => 'Asignar paralelo para habilitar control académico',
                ],
                [
                    'level' => $unpublishedCount > 0 ? 'warning' : 'ok',
                    'label' => 'Registros de notas sin publicar',
                    'value' => $unpublishedCount,
                    'hint' => 'Publicar notas para cierre de gestión',
                ],
                [
                    'level' => $parallelsNoDocente > 0 ? 'warning' : 'ok',
                    'label' => 'Paralelos sin docente asignado',
                    'value' => $parallelsNoDocente,
                    'hint' => 'Revisar asignación docente-paralelo',
                ],
                [
                    'level' => $subjectsNoDocente > 0 ? 'info' : 'ok',
                    'label' => 'Materias sin docente asignado',
                    'value' => $subjectsNoDocente,
                    'hint' => 'Verificar carga académica',
                ],
                [
                    'level' => $fullParallels > 0 ? 'danger' : 'ok',
                    'label' => 'Paralelos al 100% o sobrecupo',
                    'value' => $fullParallels,
                    'hint' => 'Abrir paralelo o ampliar cupo',
                ],
            ];

            return response()->json([
                'institution' => $institution ? [
                    'name'      => $institution->name,
                    'address'   => $institution->address,
                    'cellphone' => $institution->cellphone,
                    'email'     => $institution->email,
                ] : null,
                'gestion' => $gestion,
                'available_gestiones' => $years,
                'filters' => [
                    'career_id' => $careerId,
                    'careers' => $careers->map(fn($c) => ['id' => $c->id, 'name' => $c->name])->values(),
                ],
                'kpis' => [
                    'total_students'    => $totalStudents,
                    'assigned_students' => $assignedStudents,
                    'unassigned_students' => $unassignedStudents,
                    'total_docentes'    => $totalDocentes,
                    'total_careers'     => $totalCareers,
                    'total_subjects'    => $totalSubjects,
                    'total_parallels'   => $totalParallels,
                    'total_capacity'    => $totalCapacity,
                    'occupancy_rate'    => $occupancyRate,
                    'income_year'       => (float) $incomeYear,
                    'income_prev_year'  => (float) $incomePrevYear,
                    'income_year_delta' => $incomeYearDelta,
                    'income_month'      => (float) $incomeMonth,
                    'income_today'      => (float) $incomeToday,
                    'discount_year'     => (float) $discountYear,
                    'avg_ticket'        => (float) $avgTicket,
                    'pays_today'        => $paysToday,
                    'pays_week'         => $paysWeek,
                    'pays_month'        => $paysMonth,
                    'pays_year'         => $paysYear,
                    'published_count'   => $publishedCount,
                    'approved_count'    => $approvedCount,
                    'failed_count'      => $failedCount,
                    'unpublished_count' => $unpublishedCount,
                    'approval_rate'     => $approvalRate,
                    'recovery_count'    => $recoveryCount,
                    'recovery_passed'   => $recoveryPassed,
                    'recovery_rate'     => $recoveryRate,
                ],
                'monthly_income'      => $months,
                'monthly_income_prev' => $monthsPrev,
                'income_by_career'    => $incomeByCareer,
                'income_by_concept'   => $incomeByConcept,
                'income_by_method'    => $incomeByMethod,
                'income_by_source'    => $incomeBySource,
                'students_by_career'  => $studentsByCareer,
                'enrollment_trend'    => $enrollmentTrend,
                'students_by_level'   => $studentsByLevel,
                'avg_by_career'       => $avgByCareer,
                'subject_failure'     => $subjectFailure,
                'recent_pay_activity' => $recentPayActivity,
                'busiest_parallels'   => $busiestParallels,
                'students_without_parallel' => [
                    'total' => $studentsWithoutParallelTotal,
                    'items' => $studentsWithoutParallel,
                ],
                'alerts'              => $alerts,
            ]);
        } catch (Exception $e) {
            Log::error('Dashboard error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'message' => 'Error al obtener datos del dashboard',
                'detail' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Resumen de publicación por carrera; devuelve el detalle de materias pendientes.
     */
    public function publicationSummary(Request $request)
    {
        try {
            $now = Carbon::now();
            $gestion = (int) $request->input('gestion', $now->year);
            $careerId = $request->filled('career_id') ? (int) $request->input('career_id') : null;

            $hasGestion = Schema::hasColumn('qualifications', 'gestion');

            $qualifications = Qualification::query()
                ->when($hasGestion, function ($q) use ($gestion) {
                    $q->where(function ($q2) use ($gestion) {
                        $q2->where('qualifications.gestion', $gestion)
                           ->orWhere(function ($q3) use ($gestion) {
                               $q3->whereNull('qualifications.gestion')
                                  ->whereYear('qualifications.created_at', $gestion);
                           });
                    });
                })
                ->when(!$hasGestion, function ($q) use ($gestion) {
                    $q->whereYear('qualifications.created_at', $gestion);
                })
                ->with([
                    'subject:id,name,sigla,career_id,level',
                    'subject.career:id,name,type',
                    'parallel:id,paralelo,turno,course_id',
                    'parallel.course:id,name',
                ])
                ->when($careerId, function ($q) use ($careerId) {
                    $q->whereHas('subject', fn($qs) => $qs->where('career_id', $careerId));
                })
                ->get(['id', 'student_id', 'subject_id', 'parallel_id', 'published', 'gestion', 'created_at']);

            $assignments = DocenteSubject::where('status', true)
                ->with(['docente.user:id,name,first_lastname,second_lastname'])
                ->get(['docente_id', 'subject_id', 'parallel_id', 'status']);

            $docenteByKey = [];
            foreach ($assignments as $a) {
                $key = $a->subject_id . '_' . $a->parallel_id;
                $user = $a->docente?->user;
                if ($user) {
                    $name = trim(($user->name ?? '') . ' ' . ($user->first_lastname ?? '') . ' ' . ($user->second_lastname ?? ''));
                    if (!isset($docenteByKey[$key]) || $docenteByKey[$key] === '') {
                        $docenteByKey[$key] = $name !== '' ? $name : '—';
                    }
                }
            }

            $grouped = $qualifications->groupBy(fn($q) => $q->subject_id . '_' . ($q->parallel_id ?? 0));

            $pending = [];
            $publishedSubjectsByCareer = [];

            foreach ($grouped as $group) {
                $first = $group->first();
                $subject = $first->subject;
                if (!$subject) {
                    continue;
                }
                $total = $group->count();
                $published = $group->filter(fn($q) => $q->published)->count();
                $careerName = $subject->career?->name ?: '—';
                $levelLabel = (int) ($subject->career?->type ?? 0) === 1 ? 'Año' : 'Semestre';
                $level = (int) ($subject->level ?? 0);
                $countedKey = $first->subject_id . '_' . $subject->career_id;
                if ($published === $total) {
                    if (!isset($publishedSubjectsByCareer[$countedKey])) {
                        $publishedSubjectsByCareer[$countedKey] = true;
                    }
                    continue;
                }
                $key = $first->subject_id . '_' . ($first->parallel_id ?? 0);
                $pending[] = [
                    'subject_id' => (int) $subject->id,
                    'subject' => $subject->name,
                    'sigla' => $subject->sigla,
                    'level' => $level,
                    'level_label' => $levelLabel,
                    'level_text' => $levelLabel . ' ' . $level,
                    'career_id' => (int) $subject->career_id,
                    'career' => $careerName,
                    'gestion' => $gestion,
                    'course' => $first->parallel?->course?->name ?: '—',
                    'parallel_id' => $first->parallel_id ? (int) $first->parallel_id : null,
                    'parallel' => $first->parallel?->paralelo ?: '—',
                    'turno' => $first->parallel?->turno ?: '—',
                    'docente' => $docenteByKey[$key] ?? 'Sin asignar',
                    'total_qualifications' => $total,
                    'published_qualifications' => $published,
                    'missing_qualifications' => $total - $published,
                    'status' => $published > 0 ? 'parcial' : 'pendiente',
                ];
            }

            $careers = Career::where('status', 1)
                ->when($careerId, fn($q) => $q->where('id', $careerId))
                ->orderBy('name')
                ->get(['id', 'name', 'type'])
                ->map(function ($career) use ($qualifications, $publishedSubjectsByCareer, $pending) {
                    $careerQualifications = $qualifications->filter(fn($q) => $q->subject?->career_id == $career->id);
                    $subjectCount = $careerQualifications->pluck('subject_id')->unique()->count();
                    $publishedCount = collect($publishedSubjectsByCareer)
                        ->filter(fn($v, $k) => str_ends_with($k, '_' . $career->id))
                        ->count();
                    $missingSubjects = collect($pending)->where('career_id', $career->id)->pluck('subject_id')->unique()->count();
                    $missingQualifications = $careerQualifications->filter(fn($q) => !$q->published)->count();
                    return [
                        'career_id' => (int) $career->id,
                        'career' => $career->name,
                        'level_label' => (int) $career->type === 1 ? 'Año' : 'Semestre',
                        'total_subjects' => $subjectCount,
                        'published_subjects' => $publishedCount,
                        'pending_subjects' => $subjectCount - $publishedCount,
                        'missing_subjects' => $missingSubjects,
                        'missing_qualifications' => $missingQualifications,
                    ];
                })
                ->values();

            usort($pending, function ($a, $b) {
                return [$a['career'], $a['level'], $a['subject'], $a['parallel']]
                    <=> [$b['career'], $b['level'], $b['subject'], $b['parallel']];
            });

            return response()->json([
                'gestion' => $gestion,
                'career_id' => $careerId,
                'careers' => $careers,
                'pending' => array_values($pending),
            ]);
        } catch (Exception $e) {
            Log::error('Publication summary error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'message' => 'Error al obtener resumen de publicación',
                'detail' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

}
