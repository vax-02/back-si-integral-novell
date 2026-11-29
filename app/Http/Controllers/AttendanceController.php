<?php

namespace App\Http\Controllers;

use App\Models\AttendanceRecord;
use App\Models\Docente;
use App\Models\DocenteSchedule;
use App\Models\User;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AttendanceController extends Controller
{
    private const DAYS = [
        0 => 'Domingo',
        1 => 'Lunes',
        2 => 'Martes',
        3 => 'Miercoles',
        4 => 'Jueves',
        5 => 'Viernes',
        6 => 'Sabado',
    ];

    private static array $DAY_MAP = [
        'Lunes'     => 'Lunes',
        'Martes'    => 'Martes',
        'Miércoles' => 'Miercoles',
        'Miercoles' => 'Miercoles',
        'Jueves'    => 'Jueves',
        'Viernes'   => 'Viernes',
        'Sábado'    => 'Sabado',
        'Sabado'    => 'Sabado',
        'Domingo'   => 'Domingo',
    ];

    private static function normalizeDay(?string $day): string
    {
        if ($day === null) return '';
        return self::$DAY_MAP[$day] ?? $day;
    }

    private function personalRoles(): array
    {
        // Docente y Secretaria
        return [2, 3];
    }

    private function roleLabel(User $user): string
    {
        $ids = $user->roles?->pluck('id')->all() ?? [];
        if (in_array(3, $ids)) return 'Docente';
        if (in_array(2, $ids)) return 'Secretaria';
        if (in_array(1, $ids)) return 'Administrador';
        return 'Personal';
    }

    // ─────────────────────────────────────────────────────────────
    //  PERSONAL  GET /api/attendance/personal
    // ─────────────────────────────────────────────────────────────
    public function personal(Request $request)
    {
        $perPage = $request->input('per_page', 10);
        $search  = $request->input('search');

        $query = User::with(['roles', 'docente.degree', 'schedules'])
            ->whereHas('roles', fn($q) => $q->whereIn('roles.id', $this->personalRoles()));

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%$search%")
                  ->orWhere('first_lastname', 'like', "%$search%")
                  ->orWhere('second_lastname', 'like', "%$search%")
                  ->orWhere('ci', 'like', "%$search%")
                  ->orWhere('email', 'like', "%$search%");
            });
        }

        $query->orderBy('first_lastname')->orderBy('second_lastname')->orderBy('name');
        $paginator = $query->paginate($perPage);

        $paginator->getCollection()->transform(function ($user) {
            $role = $this->roleLabel($user);
            $degree = $user->docente?->degree?->abbreviation;
            return [
                'id' => $user->id,
                'docente_id' => $user->docente?->id,
                'name' => $user->name,
                'first_lastname' => $user->first_lastname,
                'second_lastname' => $user->second_lastname,
                'ci' => $user->ci,
                'email' => $user->email,
                'status' => $user->status,
                'role' => $role,
                'degree' => $degree,
                'biometric_pin' => $user->biometric_pin,
                'tolerance_minutes' => $user->tolerance_minutes,
                'schedules' => $user->schedules,
            ];
        });

        $total = User::whereHas('roles', fn($q) => $q->whereIn('roles.id', $this->personalRoles()))->count();
        $activos = User::where('status', 1)->whereHas('roles', fn($q) => $q->whereIn('roles.id', $this->personalRoles()))->count();

        return response()->json([
            'personal' => $paginator,
            'total' => $total,
            'activos' => $activos,
            'inactivos' => $total - $activos,
        ]);
    }

    // ─────────────────────────────────────────────────────────────
    //  CONFIG (PIN + TOLERANCIA)  PUT /api/attendance/personal/{user}/config
    // ─────────────────────────────────────────────────────────────
    public function updatePersonalConfig(Request $request, User $user)
    {
        $request->validate([
            'pin'     => ['nullable', 'string', 'max:20', 'unique:users,biometric_pin,' . $user->id],
            'minutes' => ['required', 'integer', 'min:0', 'max:60'],
        ]);

        $user->update([
            'biometric_pin'     => $request->filled('pin') ? $request->pin : null,
            'tolerance_minutes' => $request->minutes,
        ]);

        // keep docente in sync for backward compatibility
        if ($user->docente) {
            $user->docente->update([
                'biometric_pin'     => $user->biometric_pin,
                'tolerance_minutes' => $user->tolerance_minutes,
            ]);
        }

        return response()->json([
            'message' => 'Configuración de asistencia guardada.',
            'personal' => $user->only(['id', 'biometric_pin', 'tolerance_minutes']),
        ]);
    }

    // ─────────────────────────────────────────────────────────────
    //  HORARIOS  GET /api/attendance/personal/{user}/schedules
    // ─────────────────────────────────────────────────────────────
    public function getPersonalSchedules(User $user)
    {
        $schedules = DocenteSchedule::where('user_id', $user->id)
            ->orderByRaw("FIELD(day, 'Lunes','Martes','Miercoles','Jueves','Viernes','Sabado','Domingo')")
            ->orderBy('entry_time')
            ->get();

        return response()->json([
            'personal'  => $user->only(['id', 'name', 'first_lastname', 'second_lastname', 'biometric_pin', 'tolerance_minutes']),
            'schedules' => $schedules,
        ]);
    }

    // ─────────────────────────────────────────────────────────────
    //  HORARIOS  POST /api/attendance/personal/{user}/schedules
    // ─────────────────────────────────────────────────────────────
    public function storePersonalSchedule(Request $request, User $user)
    {
        $day = self::normalizeDay($request->day);

        $request->merge(['day' => $day]);
        $request->validate([
            'day'        => ['required', 'in:' . implode(',', array_values(self::DAYS))],
            'entry_time' => ['required', 'date_format:H:i'],
        ]);

        $schedule = DocenteSchedule::create([
            'user_id'    => $user->id,
            'docente_id' => $user->docente?->id,
            'day'        => $day,
            'entry_time' => $request->entry_time,
            'is_active'  => true,
        ]);

        return response()->json([
            'message'  => 'Horario agregado.',
            'schedule' => $schedule,
        ], 201);
    }

    // ─────────────────────────────────────────────────────────────
    //  HORARIOS  DELETE /api/attendance/personal/schedules/{schedule}
    // ─────────────────────────────────────────────────────────────
    public function destroyPersonalSchedule(DocenteSchedule $schedule)
    {
        $schedule->delete();
        return response()->json(['message' => 'Horario eliminado.']);
    }

    // ---- Backward compatibility (docente endpoints) ----
    public function updateConfig(Request $request, Docente $docente)
    {
        $user = $docente->user;
        if (!$user) return response()->json(['message' => 'Docente sin usuario'], 422);
        return $this->updatePersonalConfig($request, $user);
    }

    public function getSchedules(Docente $docente)
    {
        $user = $docente->user;
        $schedules = DocenteSchedule::where(function ($q) use ($docente, $user) {
            $q->where('docente_id', $docente->id);
            if ($user) $q->orWhere('user_id', $user->id);
        })
            ->orderByRaw("FIELD(day, 'Lunes','Martes','Miercoles','Jueves','Viernes','Sabado','Domingo')")
            ->orderBy('entry_time')
            ->get();

        return response()->json([
            'docente'   => $docente->load('user:id,name,first_lastname,second_lastname')->only(['id', 'user', 'biometric_pin', 'tolerance_minutes']),
            'schedules' => $schedules,
        ]);
    }

    public function storeSchedule(Request $request, Docente $docente)
    {
        $user = $docente->user;
        if (!$user) return response()->json(['message' => 'Docente sin usuario'], 422);
        return $this->storePersonalSchedule($request, $user);
    }

    public function destroySchedule(DocenteSchedule $schedule)
    {
        return $this->destroyPersonalSchedule($schedule);
    }

    // ─────────────────────────────────────────────────────────────
    //  IMPORTAR .dat  POST /api/attendance/import
    // ─────────────────────────────────────────────────────────────
    public function importAttendance(Request $request)
    {
        $request->validate([
            'file' => ['required', 'file'],
        ]);

        try {
            $file = $request->file('file');
            $content = file($file->getRealPath(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($content === false) {
                throw new Exception('No se pudo leer el archivo.');
            }

            $rows = [];
            $parsedPins = [];
            $invalid = 0;

            foreach ($content as $line) {
                $line = trim($line);
                if ($line === '') continue;

                $parts = explode("\t", $line);
                // Puede venir con espacios en vez de tabs: normalizar
                if (count($parts) < 2) {
                    $parts = preg_split('/\s+/', $line);
                }

                $pin = trim($parts[0] ?? '');
                $dateTime = trim($parts[1] ?? '');

                // Columna 3: indica si es ingreso. 1 = ingreso, ignorar resto.
                $isEntry = (int) trim($parts[2] ?? 0) === 1;

                $parsed = strtotime($dateTime);
                if ($pin === '' || $parsed === false || !$isEntry) {
                    $invalid++;
                    continue;
                }

                $key = $pin . '|' . date('Y-m-d H:i:s', $parsed);
                if (isset($rows[$key])) continue; // duplicado dentro del archivo

                $rows[$key] = [
                    'biometric_pin' => $pin,
                    'clock_at'      => date('Y-m-d H:i:s', $parsed),
                    'created_at'    => now(),
                    'updated_at'    => now(),
                ];
                $parsedPins[$pin] = true;
            }

            $pins = array_keys($parsedPins);
            $docenteMap = Docente::whereIn('biometric_pin', $pins)
                ->pluck('id', 'biometric_pin')
                ->toArray();
            $userMap = User::whereIn('biometric_pin', $pins)
                ->pluck('id', 'biometric_pin')
                ->toArray();

            foreach ($rows as &$row) {
                $row['docente_id'] = $docenteMap[$row['biometric_pin']] ?? null;
                $row['user_id'] = $userMap[$row['biometric_pin']] ?? null;
            }
            unset($row);

            $chunks = array_chunk($rows, 500);
            $before = AttendanceRecord::whereIn('biometric_pin', $pins)->count();

            DB::transaction(function () use ($chunks) {
                foreach ($chunks as $chunk) {
                    AttendanceRecord::insertOrIgnore($chunk);
                }
            });

            $after = AttendanceRecord::whereIn('biometric_pin', $pins)->count();
            $inserted = $after - $before;
            $skipped = count($rows) - $inserted;

            $unmapped = array_values(array_diff($pins, array_keys($docenteMap)));

            return response()->json([
                'message'  => 'Importación completada.',
                'summary'  => [
                    'total_lines' => count($content),
                    'valid'       => count($rows),
                    'invalid'     => $invalid,
                    'inserted'    => $inserted,
                    'skipped'     => $skipped,
                    'unmapped_pins' => $unmapped,
                ],
            ]);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    // ─────────────────────────────────────────────────────────────
    //  VALIDAR  GET /api/attendance/validate?from&to&personal_id|docente_id
    // ─────────────────────────────────────────────────────────────
    public function validateAttendance(Request $request)
    {
        $request->validate([
            'from'        => ['required', 'date_format:Y-m-d'],
            'to'          => ['required', 'date_format:Y-m-d'],
            'docente_id'  => ['nullable', 'integer', 'exists:docentes,id'],
            'personal_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $from = Carbon::parse($request->from)->startOfDay();
        $to = Carbon::parse($request->to)->endOfDay();
        if ($from->gt($to)) {
            return response()->json(['error' => 'La fecha inicial no puede ser mayor que la final.'], 422);
        }

        $query = User::with(['roles', 'docente.degree', 'schedules'])
            ->whereHas('roles', fn($q) => $q->whereIn('roles.id', $this->personalRoles()))
            ->whereHas('schedules');

        if ($request->personal_id) {
            $query->where('id', $request->personal_id);
        } elseif ($request->docente_id) {
            $query->whereHas('docente', fn($q) => $q->where('id', $request->docente_id));
        }

        $users = $query->get();

        $results = $users->map(function ($user) use ($from, $to) {
            $schedules = $user->schedules;
            $byDay = $schedules->groupBy('day')
                ->map(fn($items) => $items->pluck('entry_time')->sort()->values()->all());

            if ($byDay->isEmpty()) return null;

            $pin = $user->biometric_pin;
            $records = $pin
                ? AttendanceRecord::where('biometric_pin', $pin)
                    ->whereBetween('clock_at', [$from, $to])
                    ->orderBy('clock_at')
                    ->get()
                : collect();

            $days = [];
            $weekly = [];
            $monthly = [];
            $totalLate = 0;
            $totalDays = 0;
            $totalMinutesLate = 0;

            $cursor = $from->copy();
            while ($cursor->lte($to)) {
                $dayName = self::DAYS[$cursor->dayOfWeek];
                $dateStr = $cursor->format('Y-m-d');
                $refs = $byDay->get($dayName);

                if ($refs) {
                    $totalDays++;
                    $dayRecords = $records
                        ->filter(fn($r) => $r->clock_at->format('Y-m-d') === $dateStr)
                        ->sortBy('clock_at')
                        ->values();

                    $clockToRef = [];
                    foreach ($dayRecords as $ci => $r) {
                        $clockTime = strtotime($r->clock_at->format('H:i:s'));
                        $bestRef = null;
                        $bestDiff = PHP_INT_MAX;
                        foreach ($refs as $ri => $reference) {
                            $refTime = strtotime($reference);
                            $minWindow = $refTime - (($user->tolerance_minutes ?? 0) * 60);
                            $maxWindow = $refTime + (6 * 3600);
                            if ($clockTime < $minWindow) continue;
                            if ($clockTime > $maxWindow) continue;
                            $diff = abs($clockTime - $refTime);
                            if ($diff < $bestDiff) {
                                $bestDiff = $diff;
                                $bestRef = $ri;
                            }
                        }
                        if ($bestRef !== null) {
                            $clockToRef[$ci] = $bestRef;
                        }
                    }

                    $usedClocks = [];
                    $finalRef = [];
                    foreach ($refs as $ri => $reference) {
                        $candidates = [];
                        foreach ($clockToRef as $ci => $assignedRef) {
                            if ($assignedRef === $ri && !in_array($ci, $usedClocks)) {
                                $candidates[$ci] = strtotime($dayRecords[$ci]->clock_at->format('H:i:s'));
                            }
                        }
                        if (!empty($candidates)) {
                            asort($candidates);
                            $earliestCi = array_key_first($candidates);
                            $usedClocks[] = $earliestCi;
                            $finalRef[$ri] = $earliestCi;
                        }
                    }
                    $clockToRef = [];
                    foreach ($finalRef as $ri => $ci) {
                        $clockToRef[$ci] = $ri;
                    }

                    $entries = [];
                    foreach ($refs as $ri => $reference) {
                        $allowed = Carbon::parse($reference)->addMinutes($user->tolerance_minutes ?? 0);
                        $clock = null;
                        $status = 'falta';
                        $minutesLate = null;

                        foreach ($clockToRef as $ci => $assignedRef) {
                            if ($assignedRef === $ri) {
                                $clock = $dayRecords[$ci]->clock_at->format('H:i:s');
                                if (strtotime($clock) <= strtotime($allowed->format('H:i:s'))) {
                                    $status = 'puntual';
                                } else {
                                    $status = 'retraso';
                                    $minutesLate = (int) floor(
                                        (strtotime($clock) - strtotime($allowed->format('H:i:s'))) / 60
                                    );
                                    $totalLate++;
                                    $totalMinutesLate += $minutesLate;
                                }
                                break;
                            }
                        }

                        $entries[] = [
                            'reference_time' => $reference,
                            'first_clock'    => $clock,
                            'status'         => $status,
                            'minutes_late'   => $minutesLate,
                        ];
                    }

                    $days[] = [
                        'date'      => $dateStr,
                        'day'       => $dayName,
                        'tolerance' => $user->tolerance_minutes,
                        'entries'   => $entries,
                    ];
                }
                $cursor->addDay();
            }

            foreach ($days as $day) {
                $hasLate = collect($day['entries'])->contains(fn($e) => $e['status'] === 'retraso');
                $d = Carbon::parse($day['date']);
                $start = $d->copy()->startOfWeek();
                $end = $d->copy()->endOfWeek();
                $label = $start->format('d/m') . ' – ' . $end->format('d/m');
                if (!isset($weekly[$label])) {
                    $weekly[$label] = ['week_label' => $label, 'late_count' => 0, 'total_days' => 0];
                }
                $weekly[$label]['total_days']++;
                if ($hasLate) $weekly[$label]['late_count']++;
            }

            foreach ($days as $day) {
                $hasLate = collect($day['entries'])->contains(fn($e) => $e['status'] === 'retraso');
                $d = Carbon::parse($day['date']);
                $label = $d->format('F Y');
                $key = $d->format('Y-m');
                if (!isset($monthly[$key])) {
                    $monthly[$key] = ['month' => $key, 'month_label' => $label, 'late_count' => 0, 'total_days' => 0];
                }
                $monthly[$key]['total_days']++;
                if ($hasLate) $monthly[$key]['late_count']++;
            }

            $name = trim(($user->name ?? '') . ' ' . ($user->first_lastname ?? '') . ' ' . ($user->second_lastname ?? ''));
            $degree = $user->docente?->degree?->abbreviation;
            if ($degree) $name = $degree . ' ' . $name;

            return [
                'id'              => $user->id,
                'docente_id'      => $user->docente?->id,
                'name'            => $name,
                'role'            => $this->roleLabel($user),
                'ci'              => $user->ci ?? '—',
                'biometric_pin'   => $pin ?? null,
                'tolerance'       => $user->tolerance_minutes,
                'days'            => $days,
                'weekly'          => array_values($weekly),
                'monthly'         => array_values($monthly),
                'totals'          => [
                    'total_days'        => $totalDays,
                    'late_count'        => $totalLate,
                    'total_minutes_late'=> $totalMinutesLate,
                ],
            ];
        })->filter()->values();

        return response()->json(['docentes' => $results, 'personal' => $results]);
    }

    // ─────────────────────────────────────────────────────────────
    //  MI ASISTENCIA (solo lectura)  GET /api/attendance/my-attendance
    // ─────────────────────────────────────────────────────────────
    public function myAttendance(Request $request)
    {
        $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to'   => ['required', 'date_format:Y-m-d'],
        ]);

        $user = $request->user();
        $docente = Docente::where('user_id', $user->id)->first();

        if (!$docente) {
            return response()->json(['docente' => null]);
        }

        $from = Carbon::parse($request->from)->startOfDay();
        $to = Carbon::parse($request->to)->endOfDay();
        if ($from->gt($to)) {
            return response()->json(['error' => 'La fecha inicial no puede ser mayor que la final.'], 422);
        }

        $schedules = $docente->schedules;
        $byDay = $schedules->groupBy('day')
            ->map(fn($items) => $items->pluck('entry_time')->sort()->values()->all());

        if ($byDay->isEmpty()) {
            return response()->json(['docente' => null]);
        }

        $pin = $docente->biometric_pin;
        $records = $pin
            ? AttendanceRecord::where('biometric_pin', $pin)
                ->whereBetween('clock_at', [$from, $to])
                ->orderBy('clock_at')
                ->get()
            : collect();

        $days = [];
        $weekly = [];
        $monthly = [];
        $totalLate = 0;
        $totalDays = 0;
        $totalMinutesLate = 0;

        $cursor = $from->copy();
        while ($cursor->lte($to)) {
            $dayName = self::DAYS[$cursor->dayOfWeek];
            $dateStr = $cursor->format('Y-m-d');
            $refs = $byDay->get($dayName);

            if ($refs) {
                $totalDays++;
                $dayRecords = $records
                    ->filter(fn($r) => $r->clock_at->format('Y-m-d') === $dateStr)
                    ->sortBy('clock_at')
                    ->values();

                $clockToRef = [];
                foreach ($dayRecords as $ci => $r) {
                    $clockTime = strtotime($r->clock_at->format('H:i:s'));
                    $bestRef = null;
                    $bestDiff = PHP_INT_MAX;
                    foreach ($refs as $ri => $reference) {
                        $refTime = strtotime($reference);
                        $minWindow = $refTime - ($docente->tolerance_minutes * 60);
                        $maxWindow = $refTime + (6 * 3600);
                        if ($clockTime < $minWindow) continue;
                        if ($clockTime > $maxWindow) continue;
                        $diff = abs($clockTime - $refTime);
                        if ($diff < $bestDiff) {
                            $bestDiff = $diff;
                            $bestRef = $ri;
                        }
                    }
                    if ($bestRef !== null) {
                        $clockToRef[$ci] = $bestRef;
                    }
                }

                // Paso 2: para cada horario, si hay múltiples ingresos, quedarse con el más temprano
                $usedClocks = [];
                $finalRef = [];
                foreach ($refs as $ri => $reference) {
                    $candidates = [];
                    foreach ($clockToRef as $ci => $assignedRef) {
                        if ($assignedRef === $ri && !in_array($ci, $usedClocks)) {
                            $candidates[$ci] = strtotime($dayRecords[$ci]->clock_at->format('H:i:s'));
                        }
                    }
                    if (!empty($candidates)) {
                        asort($candidates);
                        $earliestCi = array_key_first($candidates);
                        $usedClocks[] = $earliestCi;
                        $finalRef[$ri] = $earliestCi;
                    }
                }
                // Invertir a formato clock_idx => ref_idx
                $clockToRef = [];
                foreach ($finalRef as $ri => $ci) {
                    $clockToRef[$ci] = $ri;
                }

                $entries = [];
                foreach ($refs as $ri => $reference) {
                    $allowed = Carbon::parse($reference)->addMinutes($docente->tolerance_minutes);
                    $clock = null;
                    $status = 'falta';
                    $minutesLate = null;

                    foreach ($clockToRef as $ci => $assignedRef) {
                        if ($assignedRef === $ri) {
                            $clock = $dayRecords[$ci]->clock_at->format('H:i:s');
                            if (strtotime($clock) <= strtotime($allowed->format('H:i:s'))) {
                                $status = 'puntual';
                            } else {
                                $status = 'retraso';
                                $minutesLate = (int) floor(
                                    (strtotime($clock) - strtotime($allowed->format('H:i:s'))) / 60
                                );
                                $totalLate++;
                                $totalMinutesLate += $minutesLate;
                            }
                            break;
                        }
                    }

                    $entries[] = [
                        'reference_time' => $reference,
                        'first_clock'    => $clock,
                        'status'         => $status,
                        'minutes_late'   => $minutesLate,
                    ];
                }

                $days[] = [
                    'date'      => $dateStr,
                    'day'       => $dayName,
                    'tolerance' => $docente->tolerance_minutes,
                    'entries'   => $entries,
                ];
            }
            $cursor->addDay();
        }

        foreach ($days as $day) {
            $hasLate = collect($day['entries'])->contains(fn($e) => $e['status'] === 'retraso');
            $d = Carbon::parse($day['date']);
            $start = $d->copy()->startOfWeek();
            $end = $d->copy()->endOfWeek();
            $label = $start->format('d/m') . ' – ' . $end->format('d/m');
            if (!isset($weekly[$label])) {
                $weekly[$label] = ['week_label' => $label, 'late_count' => 0, 'total_days' => 0];
            }
            $weekly[$label]['total_days']++;
            if ($hasLate) $weekly[$label]['late_count']++;
        }

        foreach ($days as $day) {
            $hasLate = collect($day['entries'])->contains(fn($e) => $e['status'] === 'retraso');
            $d = Carbon::parse($day['date']);
            $label = $d->format('F Y');
            $key = $d->format('Y-m');
            if (!isset($monthly[$key])) {
                $monthly[$key] = ['month' => $key, 'month_label' => $label, 'late_count' => 0, 'total_days' => 0];
            }
            $monthly[$key]['total_days']++;
            if ($hasLate) $monthly[$key]['late_count']++;
        }

        return response()->json([
            'docente' => [
                'id'            => $docente->id,
                'name'          => trim(($docente->user->name ?? '') . ' ' . ($docente->user->first_lastname ?? '') . ' ' . ($docente->user->second_lastname ?? '')),
                'tolerance'     => $docente->tolerance_minutes,
                'days'          => $days,
                'weekly'        => array_values($weekly),
                'monthly'       => array_values($monthly),
                'totals'        => [
                    'total_days'         => $totalDays,
                    'late_count'         => $totalLate,
                    'total_minutes_late' => $totalMinutesLate,
                ],
            ],
        ]);
    }
}
