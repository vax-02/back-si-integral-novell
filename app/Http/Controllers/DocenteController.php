<?php

namespace App\Http\Controllers;

use App\Models\Docente;
use App\Models\DocenteSubject;
use App\Models\Parallel;
use App\Models\Qualification;
use App\Models\User;
use App\Models\UserRoles;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class DocenteController extends Controller
{
    public function index(Request $request)
    {
        try {
            $perPage = $request->input('per_page', 10);
            $search  = $request->input('search');

            $query = Docente::with(['user', 'degree', 'subjects.career', 'schedules']);
     /*       $query = Docente::with([
                'user',
                'degree',
                'subjects' => function ($q) {
                    $q->where('subjects.status', 1)
                    ->with([
                        'career' => function ($q) {
                            $q->where('careers.status', 1);
                        }
                    ]);
                }
            ]);

*/
            if ($search) {
                $query->whereHas('user', function ($q) use ($search) {
                    $q->where('users.name',           'like', "%$search%")
                      ->orWhere('first_lastname','like', "%$search%")
                      ->orWhere('second_lastname','like', "%$search%")
                      ->orWhere('ci',            'like', "%$search%")
                      ->orWhere('email',         'like', "%$search%");
                });
            }
            //return response()->json(['error' => $query->paginate($perPage)],500);

            $total    = Docente::count();
            $activos = Docente::whereHas('user', function ($query) {
                $query->where('status', 1);
            })->count();

            $inactivos = Docente::whereHas('user', function ($query) {
                $query->where('status', 0);
            })->count();

            $paginator = $query->paginate($perPage);
            $paginator->getCollection()->transform(function ($docente) {
                return $this->attachSubjectDetails($docente);
            });

            return response()->json([
                'docentes'  => $paginator,
                'total'     => $total,
                'activos'   => $activos,
                'inactivos' => $inactivos,
            ]);
        } catch (Exception $e) {
            return response()->json(['error'=>$e],500);
        }
    }

    public function store(Request $request)
    {
        $request->validate([
            // Datos del usuario
            'name'             => ['required', 'string', 'max:255'],
            'first_lastname'   => ['required', 'string', 'max:255'],
            'second_lastname'  => ['nullable', 'string', 'max:255'],
            'ci'               => ['required', 'string', 'max:12', 'unique:users,ci'],
            'email'            => ['required', 'email', 'max:255', 'unique:users,email'],
            'cellphone'        => ['nullable', 'string', 'max:8'],
            // Datos del docente
            'degree_id'        => ['required', 'integer', 'exists:degrees,id'],
            'cv'               => ['sometimes', 'boolean'],
            'professional_title' => ['sometimes', 'boolean'],
            'carnet'           => ['sometimes', 'boolean'],
            'certificate'      => ['sometimes', 'boolean'],
        ]);

        try {
            DB::beginTransaction();

            $user = User::create([
                'name'           => $request->name,
                'first_lastname' => $request->first_lastname,
                'second_lastname'=> $request->second_lastname,
                'ci'             => $request->ci,
                'email'          => $request->email,
                'cellphone'      => $request->cellphone,
                'password'       => Hash::make($request->ci), // contraseña por defecto: el CI
            ]);

            UserRoles::create([
                'user_id' => $user->id,
                'role_id' => 3
            ]);
            $docente = Docente::create([
                'user_id'           => $user->id,
                'degree_id'         => $request->degree_id,
                'cv'                => $request->boolean('cv', false),
                'professional_title'=> $request->boolean('professional_title', false),
                'carnet'            => $request->boolean('carnet', false),
                'certificate'       => $request->boolean('certificate', false),
            ]);

            DB::commit();

            return response()->json([
                'message' => 'Docente creado exitosamente.',
                'data'    => $docente->load(['user', 'degree', 'subjects']),
            ], 201);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([],500);
        }
    }

    public function storeFromUser(Request $request)
    {
        $request->validate([
            'user_id'          => ['required', 'integer', 'exists:users,id'],
            'degree_id'        => ['required', 'integer', 'exists:degrees,id'],
            'cv'               => ['sometimes', 'boolean'],
            'professional_title' => ['sometimes', 'boolean'],
            'carnet'           => ['sometimes', 'boolean'],
            'certificate'      => ['sometimes', 'boolean'],
        ]);

        $exists = Docente::where('user_id', $request->user_id)->exists();
        if ($exists) {
            return response()->json(['message' => 'Este usuario ya tiene un registro de docente.'], 422);
        }

        try {
            DB::beginTransaction();

            $docente = Docente::create([
                'user_id'           => $request->user_id,
                'degree_id'         => $request->degree_id,
                'cv'                => $request->boolean('cv', false),
                'professional_title'=> $request->boolean('professional_title', false),
                'carnet'            => $request->boolean('carnet', false),
                'certificate'       => $request->boolean('certificate', false),
            ]);

            $hasRole = UserRoles::where('user_id', $request->user_id)
                ->where('role_id', 3)
                ->exists();

            if (!$hasRole) {
                UserRoles::create([
                    'user_id' => $request->user_id,
                    'role_id' => 3,
                ]);
            }

            DB::commit();

            return response()->json([
                'message' => 'Docente creado exitosamente.',
                'data'    => $docente->load(['user', 'degree', 'subjects']),
            ], 201);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    // ─────────────────────────────────────────────────────────────
    //  SHOW  GET /api/docentes/{docente}
    // ─────────────────────────────────────────────────────────────
    public function show(Docente $docente)
    {
        try {
            return response()->json($this->attachSubjectDetails(
                $docente->load(['user', 'degree', 'subjects.career'])
            ));
        } catch (Exception $e) {
            return response()->json([],500);
        }
    }

    /**
     * Adjunta a cada materia asignada el paralelo con su curso y carrera,
     * para mostrar materia, carrera, curso, paralelo y turno.
     */
    private function attachSubjectDetails(Docente $docente)
    {
        $docente->subjects->each(function ($subject) {
            $parallel = Parallel::with('course.career')->find($subject->pivot->parallel_id);

            $subject->setAttribute('parallel', $parallel ? [
                'id'            => $parallel->id,
                'paralelo'      => $parallel->paralelo,
                'turno'         => $parallel->turno,
                'course_id'     => $parallel->course?->id,
                'course_name'   => $parallel->course?->name,
                'course_level'  => $parallel->course?->level,
                'career_id'     => $parallel->course?->career?->id,
                'career_name'   => $parallel->course?->career?->name,
            ] : null);
        });

        return $docente;
    }

    // ─────────────────────────────────────────────────────────────
    //  UPDATE  PUT /api/docentes/{docente}
    // ─────────────────────────────────────────────────────────────
    public function update(Request $request, Docente $docente)
    {
        $request->validate([
            'name'             => ['sometimes', 'string', 'max:255'],
            'first_lastname'   => ['sometimes', 'string', 'max:255'],
            'second_lastname'  => ['nullable',  'string', 'max:255'],
            'ci'               => ['sometimes', 'string', 'max:12', 'unique:users,ci,' . $docente->user_id],
            'email'            => ['sometimes', 'email',  'max:255', 'unique:users,email,' . $docente->user_id],
            'cellphone'        => ['nullable',  'string', 'max:8'],
            'degree_id'        => ['sometimes', 'integer', 'exists:degrees,id'],
            'cv'               => ['sometimes', 'boolean'],
            'professional_title' => ['sometimes', 'boolean'],
            'carnet'           => ['sometimes', 'boolean'],
            'certificate'      => ['sometimes', 'boolean'],
        ]);

        try {
            DB::beginTransaction();

            // Actualizar datos del usuario
            $userFields = array_filter([
                'name'           => $request->name,
                'first_lastname' => $request->first_lastname,
                'second_lastname'=> $request->second_lastname,
                'ci'             => $request->ci,
                'email'          => $request->email,
                'cellphone'      => $request->cellphone,
            ], fn($v) => !is_null($v));

            if (!empty($userFields)) {
                $docente->user->update($userFields);
            }

            // Actualizar datos del docente
            $docenteFields = array_filter([
                'degree_id'         => $request->degree_id,
                'cv'                => $request->has('cv')                 ? $request->boolean('cv')                 : null,
                'professional_title'=> $request->has('professional_title') ? $request->boolean('professional_title') : null,
                'carnet'            => $request->has('carnet')             ? $request->boolean('carnet')             : null,
                'certificate'       => $request->has('certificate')        ? $request->boolean('certificate')        : null,
                'biometric_pin'     => $request->has('biometric_pin')      ? $request->biometric_pin                  : null,
                'tolerance_minutes' => $request->has('tolerance_minutes')  ? $request->tolerance_minutes              : null,
            ], fn($v) => !is_null($v));

            if (!empty($docenteFields)) {
                $docente->update($docenteFields);
            }

            DB::commit();

            return response()->json([
                'message' => 'Docente actualizado exitosamente.',
                'data'    => $docente->fresh(['user', 'degree', 'subjects']),
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([],500);
        }
    }

    public function toggleStatus(Docente $docente)
    {
        try {
            DB::beginTransaction();
                $user = $docente->user;
                $user->status = $user->status ? 0 : 1;
                if(!$user->status){
                    DocenteSubject::where('docente_id',$docente->id)->update(['status' => false]);
                    $user->tokens()->delete();
                }
                $user->save();
            DB::commit();

            return response()->json([
                'message' =>  $user->status ? 'Docente activado.' : 'Docente bloqueado.',
                'status'  => $user->status,
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json(['error' => $e],500);
        }
    }

    // ─────────────────────────────────────────────────────────────
    //  MY SUBJECTS  GET /api/docente/my-subjects
    //  Devuelve las materias asignadas al docente logueado con detalles
    // ─────────────────────────────────────────────────────────────
    public function mySubjects(Request $request)
    {
        try {
            $user = $request->user();
            $docente = Docente::where('user_id', $user->id)->first();

            if (!$docente) {
                return response()->json(['subjects' => []]);
            }

            $year = (int) ($request->input('year') ?: date('Y'));

            $assignments = $docente->subjects()
                ->wherePivot('status', true)
                ->with(['career'])
                ->get()
                ->map(function ($subject) use ($year) {
                    $parallel = Parallel::with('course.career')
                        ->find($subject->pivot->parallel_id);

                    $qualificationsQuery = Qualification::where('subject_id', $subject->id)
                        ->where('parallel_id', $subject->pivot->parallel_id)
                        ->where(function ($q) use ($year) {
                            $q->where('gestion', $year)
                              ->orWhere(function ($q2) use ($year) {
                                  $q2->whereNull('gestion')->whereYear('created_at', $year);
                              });
                        });

                    $gradesCount = (clone $qualificationsQuery)->count();
                    $published = $gradesCount > 0 && (clone $qualificationsQuery)->where('published', true)->exists();
                    $allPublished = $gradesCount > 0 && !(clone $qualificationsQuery)->where('published', false)->exists();

                    $career = $subject->career ?: ($parallel?->course?->career);
                    return [
                        'id'              => $subject->id,
                        'name'            => $subject->name,
                        'sigla'           => $subject->sigla,
                        'level'           => $subject->level,
                        'career'          => $career ? $career->name : '—',
                        'career_type'     => $career ? (int) $career->type : null,
                        'parallel_id'     => $subject->pivot->parallel_id,
                        'parallel_name'   => $parallel ? $parallel->paralelo : '—',
                        'turno'           => $parallel ? $parallel->turno : '—',
                        'course_id'       => $parallel && $parallel->course ? $parallel->course->id : null,
                        'course_name'     => $parallel && $parallel->course ? $parallel->course->name : '—',
                        'course_level'    => $parallel && $parallel->course ? $parallel->course->level : null,
                        'grades_published' => $published,
                        'grades_all_published' => $allPublished,
                        'grades_count'    => $gradesCount,
                        'gestion'         => $year,
                    ];
                });

            return response()->json([
                'subjects' => $assignments,
                'year' => $year,
            ]);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    // ─────────────────────────────────────────────────────────────
    //  ASSIGN SUBJECT  POST /api/docentes/{docente}/subjects
    // ─────────────────────────────────────────────────────────────
    public function assignSubject(Request $request, Docente $docente)
    {
        $request->validate([
            'subject_id' => ['required', 'integer', 'exists:subjects,id'],
        ]);

        try {
            // syncWithoutDetaching evita duplicar, solo añade si no existe
            $docente->subjects()->syncWithoutDetaching([$request->subject_id]);

            // Asegura que la asignación quede activa (status true)
            DB::table('docente_subject')
                ->where('docente_id', $docente->id)
                ->where('subject_id', $request->subject_id)
                ->update(['status' => true]);

            return response()->json([
                'message'  => 'Materia asignada exitosamente.',
                'subjects' => $this->attachSubjectDetails(
                    $docente->load(['subjects.career'])
                )->subjects,
            ]);
        } catch (Exception $e) {
            return response()->json([],500);
        }
    }

    // ─────────────────────────────────────────────────────────────
    //  REMOVE SUBJECT  DELETE /api/docentes/{docente}/subjects/{subject}
    // ─────────────────────────────────────────────────────────────
    public function removeSubject(Docente $docente, int $subjectId)
    {
        try {
            $docente->subjects()->detach($subjectId);

            return response()->json([
                'message'  => 'Materia removida exitosamente.',
                'subjects' => $this->attachSubjectDetails(
                    $docente->load(['subjects.career'])
                )->subjects,
            ]);
        } catch (Exception $e) {
            return response()->json([],500);
        }
    }

    // ─────────────────────────────────────────────────────────────
    //  DESTROY  DELETE /api/docentes/{docente}
    // ─────────────────────────────────────────────────────────────
    public function destroy(Docente $docente)
    {
        try {
            $docente->delete();
            return response()->json(['message' => 'Docente eliminado exitosamente.']);
        } catch (Exception $e) {
            return response()->json([],500);
        }
    }
}
