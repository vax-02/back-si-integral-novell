<?php

namespace App\Http\Controllers;

use App\Models\Docente;
use App\Models\Material;
use App\Models\Parallel;
use App\Models\Student;
use App\Models\StudentParallel;
use Illuminate\Http\Request;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Ramsey\Uuid\Type\Integer;
use Symfony\Component\HttpKernel\Exception\HttpException;

class MaterialController extends Controller
{
    /**
     * Listar materiales del docente logueados, agrupados por archivo
     */
    public function index(Request $request)
    {
        try {
            $user = $request->user();
            $docente = Docente::where('user_id', $user->id)->first();

            if (!$docente) {
                return response()->json(['materials' => []]);
            }

            $query = Material::where('docente_id', $docente->id)
                ->with(['subject:id,name,sigla', 'parallels:id,paralelo,turno']);

            if ($request->filled('subject_id')) {
                $query->where('subject_id', $request->subject_id);
            }

            $materials = $query->orderBy('created_at', 'desc')->get();

            // Agrupar por file_path para mostrar un solo registro por archivo
            $grouped = $materials->groupBy('file_path')->map(function ($group) {
                $first = $group->first();
                $allParallels = $group->every('all_parallels', true);

                return [
                    'id'            => $first->id,
                    'file_path'     => $first->file_path,
                    'file_name'     => $first->file_name,
                    'file_type'     => $first->file_type,
                    'title'         => $first->title,
                    'description'   => $first->description,
                    'created_at'    => $first->created_at,
                    'all_parallels' => $allParallels,
                    'subjects'      => $group->map(function ($m) {
                        return [
                            'id'     => $m->subject_id,
                            'name'   => $m->subject->name ?? null,
                            'sigla'  => $m->subject->sigla ?? null,
                        ];
                    })->unique('id')->values(),
                    'parallels'     => $group->pluck('parallels')->flatten()->unique('id')->values(),
                    'material_ids'  => $group->pluck('id')->values(),
                ];
            })->values();

            return response()->json([
                'materials' => $grouped,
            ]);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Subir un nuevo material
     */
    public function store(Request $request)
    {
        $rules = [
            'subject_id'    => 'nullable|integer|exists:subjects,id',
            'subject_ids'   => 'nullable|array',
            'subject_ids.*' => 'integer|exists:subjects,id',
            'subjects'      => 'nullable|array',
            'subjects.*.subject_id'     => 'required|integer|exists:subjects,id',
            'subjects.*.all_parallels'  => 'nullable|in:0,1,true,false,on,off',
            'subjects.*.parallel_ids'   => 'nullable|array',
            'subjects.*.parallel_ids.*' => 'integer|exists:parallels,id',
            'title'         => 'required|string|max:255',
            'description'   => 'nullable|string|max:1000',
            'all_parallels' => 'nullable|in:0,1,true,false,on,off',
            'parallel_ids'  => 'nullable|array',
            'parallel_ids.*' => 'integer|exists:parallels,id',
        ];

        // Modo archivo: se exige el archivo. Modo enlace: se exige la URL/texto.
        if ($request->hasFile('file')) {
            $rules['file'] = 'required|file|mimes:jpg,jpeg,png,pdf,doc,docx,xls,xlsx,ppt,pptx|max:20480';
        } else {
            $rules['link'] = 'required|string|max:1000';
        }

        $request->validate($rules);

        try {
            $user = $request->user();
            $docente = Docente::where('user_id', $user->id)->first();

            if (!$docente) {
                return response()->json(['error' => 'Tu usuario no tiene perfil de docente activo'], 404);
            }

            // Normalizar selección: subjects[] (por materia con sus paralelos) o subject_ids/subject_id
            if ($request->filled('subjects')) {
                $selections = collect($request->subjects)->map(function ($item) {
                    return [
                        'subject_id'    => (int) $item['subject_id'],
                        'all_parallels' => filter_var($item['all_parallels'] ?? false, FILTER_VALIDATE_BOOLEAN),
                        'parallel_ids'  => array_map('intval', $item['parallel_ids'] ?? []),
                    ];
                })->values();
            } else {
                $subjectIds = collect($request->filled('subject_ids') ? $request->subject_ids : [])
                    ->map('intval')
                    ->push((int) $request->subject_id)
                    ->unique()
                    ->filter()
                    ->values()
                    ->all();

                if (empty($subjectIds)) {
                    return response()->json(['error' => 'Selecciona al menos una materia.'], 422);
                }

                $allParallels = $request->boolean('all_parallels', true);
                $globalParallelIds = $request->filled('parallel_ids') ? $request->parallel_ids : [];
                $selections = collect($subjectIds)->map(function ($sid) use ($allParallels, $globalParallelIds) {
                    return [
                        'subject_id'    => $sid,
                        'all_parallels' => $allParallels,
                        'parallel_ids'  => $globalParallelIds,
                    ];
                });
            }

            // Validar que cada materia tenga visibilidad (todos los paralelos o al menos uno específico)
            foreach ($selections as $sel) {
                if (!$sel['all_parallels'] && empty($sel['parallel_ids'])) {
                    return response()->json([
                        'error' => 'Selecciona al menos un paralelo para la materia ' . $sel['subject_id'] . '.',
                    ], 422);
                }
            }

            $this->assertDocenteSelections($docente, $selections);

            if (!$request->hasFile('file')) {
                // Modo enlace: no se escribe en Storage. Se reutilizan columnas existentes.
                $linkText = trim((string) ($request->input('link') ?: $request->input('description')));
                $url = $this->extractUrl($linkText);

                if (!$url) {
                    return response()->json(['error' => 'Ingresa una URL válida (http o https).'], 422);
                }

                $filePath    = 'link:' . Str::uuid()->toString();
                $fileType    = 'link';
                $fileName    = $this->linkLabel($url);
                $description = $linkText;
            } else {
                $file = $request->file('file');
                $fileName = time() . '_' . $file->getClientOriginalName();
                $filePath = $file->storeAs('materials/' . $docente->id, $fileName, 'public');
                $fileType = substr($file->getClientMimeType(), 0, 191);
                $description = $request->description;
            }

            $materials = [];

            // Crear un material por materia seleccionada (comparten el mismo archivo/enlace)
            foreach ($selections as $sel) {
                $material = Material::create([
                    'docente_id'    => $docente->id,
                    'subject_id'    => $sel['subject_id'],
                    'title'         => $request->title,
                    'description'   => $description,
                    'file_path'     => $filePath,
                    'file_name'     => $fileName,
                    'file_type'     => $fileType,
                    'all_parallels' => $sel['all_parallels'],
                ]);

                // Si es para paralelos específicos, registrar en material_parallel
                if (!$sel['all_parallels'] && !empty($sel['parallel_ids'])) {
                    $material->parallels()->attach(array_unique($sel['parallel_ids']));
                }

                $material->load(['subject:id,name,sigla', 'parallels:id,paralelo,turno']);
                $materials[] = $material;
            }

            return response()->json([
                'message'   => 'Material subido correctamente.',
                'materials' => $materials,
            ], 201);
        } catch (HttpException $e) {
            return response()->json(['error' => $e->getMessage()], $e->getStatusCode());
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Actualizar visibilidad de un material (materias y paralelos visibles)
     */
    public function update(Request $request, $id)
    {
        $request->validate([
            'all_parallels' => 'nullable|in:0,1,true,false,on,off',
            'parallel_ids'  => 'nullable|array',
            'parallel_ids.*' => 'integer|exists:parallels,id',
            'subject_ids'   => 'nullable|array',
            'subject_ids.*' => 'integer|exists:subjects,id',
        ]);

        try {
            $user = $request->user();
            $docente = Docente::where('user_id', $user->id)->first();

            if (!$docente) {
                return response()->json(['error' => 'Docente no encontrado'], 404);
            }

            $material = Material::where('id', $id)
                ->where('docente_id', $docente->id)
                ->firstOrFail();

            $allParallels = $request->boolean('all_parallels', false);
            $parallelIds = $request->filled('parallel_ids') ? $request->parallel_ids : [];

            // Materias que verán el material (por defecto la materia actual)
            $subjectIds = $request->filled('subject_ids')
                ? array_map('intval', $request->subject_ids)
                : [(int) $material->subject_id];
            $subjectIds = array_values(array_unique(array_filter($subjectIds)));

            if (empty($subjectIds)) {
                return response()->json(['error' => 'Selecciona al menos una materia.'], 422);
            }

            $selections = array_map(fn ($subjectId) => [
                'subject_id' => $subjectId,
                'all_parallels' => $allParallels,
                'parallel_ids' => $parallelIds,
            ], $subjectIds);
            $this->assertDocenteSelections($docente, $selections);

            // Grupo: materiales que comparten el mismo archivo físico (misma subida)
            $group = Material::where('file_path', $material->file_path)
                ->where('docente_id', $docente->id)
                ->get();

            // 1) Crear materiales para las materias recién seleccionadas
            $newMaterials = [];
            foreach ($subjectIds as $subjectId) {
                if ($group->contains('subject_id', $subjectId)) {
                    continue;
                }
                $newMaterial = Material::create([
                    'docente_id'    => $docente->id,
                    'subject_id'    => $subjectId,
                    'title'         => $material->title,
                    'description'   => $material->description,
                    'file_path'     => $material->file_path,
                    'file_name'     => $material->file_name,
                    'file_type'     => $material->file_type,
                    'all_parallels' => $allParallels,
                ]);
                if (!$allParallels && !empty($parallelIds)) {
                    $newMaterial->parallels()->attach(array_unique($parallelIds));
                }
                $newMaterial->load(['subject:id,name,sigla', 'parallels:id,paralelo,turno']);
                $newMaterials[] = $newMaterial;
            }

            // 2) Eliminar materiales del grupo que ya no están seleccionados
            foreach ($group as $m) {
                if (!in_array($m->subject_id, $subjectIds)) {
                    $m->parallels()->detach();
                    $m->delete();
                }
            }

            // 3) Actualizar visibilidad (paralelos) de los materiales que permanecen
            $updatedMaterials = [];
            foreach ($group as $m) {
                if (!in_array($m->subject_id, $subjectIds)) {
                    continue;
                }
                $m->all_parallels = $allParallels;
                $m->save();
                $m->parallels()->detach();
                if (!$allParallels && !empty($parallelIds)) {
                    $m->parallels()->attach(array_unique($parallelIds));
                }
                $m->load(['subject:id,name,sigla', 'parallels:id,paralelo,turno']);
                $updatedMaterials[] = $m;
            }

            // Eliminar archivo físico si el grupo quedó vacío (los enlaces no tienen archivo)
            if (!$this->isLinkMaterial($material->file_path)
                && Material::where('file_path', $material->file_path)
                    ->where('docente_id', $docente->id)
                    ->count() === 0) {
                Storage::disk('public')->delete($material->file_path);
            }

            return response()->json([
                'message'   => 'Visibilidad actualizada correctamente.',
                'materials' => array_merge($updatedMaterials, $newMaterials),
            ]);
        } catch (HttpException $e) {
            return response()->json(['error' => $e->getMessage()], $e->getStatusCode());
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Listar materiales enlazados a un paralelo específico (uso administrativo)
     */
    public function materialsByParallel(Parallel $parallel)
    {
        try {
            $parallel->load('course');

            $materials = Material::where(function ($q) use ($parallel) {
                // Enlazados explícitamente al paralelo
                $q->whereHas('parallels', function ($q2) use ($parallel) {
                    $q2->where('parallel_id', $parallel->id);
                });

                // Materiales visibles en todos los paralelos del curso de la materia
                if ($parallel->course) {
                    $q->orWhere(function ($q3) use ($parallel) {
                        $q3->where('all_parallels', true)
                           ->whereHas('subject', function ($q4) use ($parallel) {
                               $q4->where('career_id', $parallel->course->career_id)
                                  ->where('level', $parallel->course->level);
                           });
                    });
                }
            })
            ->with([
                'subject:id,name,sigla',
                'parallels:id,paralelo,turno',
                'docente.user:id,name,first_lastname,second_lastname',
            ])
            ->orderBy('created_at', 'desc')
            ->get();

            return response()->json([
                'materials' => $materials,
            ]);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Listar materiales visibles para el estudiante logueado
     */
    public function studentMaterials(Request $request)
    {
        try {
            $user = $request->user();
            $student = Student::where('user_id', $user->id)->first();

            if (!$student) {
                return response()->json(['materials' => []]);
            }

            // Obtener paralelos del estudiante
            $studentParallels = StudentParallel::where('student_id', $student->id)
                ->where('status', true)
                ->pluck('parallel_id')
                ->toArray();

            if (empty($studentParallels)) {
                return response()->json(['materials' => []]);
            }

            // Materiales visibles: all_parallels = true O que tengan relación con los paralelos del estudiante
            $materials = Material::where(function ($q) use ($studentParallels) {
                    $q->where('all_parallels', true)
                      ->orWhereHas('parallels', function ($q2) use ($studentParallels) {
                          $q2->whereIn('parallel_id', $studentParallels);
                      });
                })
                ->with([
                    'subject:id,name,sigla,level',
                    'subject.career:id,name',
                    'parallels:id,paralelo,turno',
                    'docente.user:id,name,first_lastname,second_lastname',
                ])
                ->orderBy('created_at', 'desc')
                ->get();

            return response()->json([
                'materials' => $materials,
            ]);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Eliminar un material
     */
    public function destroy(Request $request, $id)
    {
        try {
            $user = $request->user();
            $isAdmin = $user->roles()->where('roles.id', 1)->exists();

            $material = Material::findOrFail($id);

            if (!$isAdmin) {
                $docente = Docente::where('user_id', $user->id)->first();
                if (!$docente || (int) $material->docente_id !== (int) $docente->id) {
                    return response()->json(['error' => 'No tienes permiso para eliminar este material.'], 403);
                }
            }

            // Obtener todos los materiales que comparten el mismo archivo
            $group = Material::where('file_path', $material->file_path)
                ->where('docente_id', $material->docente_id)
                ->get();

            foreach ($group as $m) {
                $m->parallels()->detach();
                $m->delete();
            }

            // Eliminar archivo físico solo si no es un enlace (si no existe, no fallar)
            if (!$this->isLinkMaterial($material->file_path)) {
                try {
                    if (Storage::disk('public')->exists($material->file_path)) {
                        Storage::disk('public')->delete($material->file_path);
                    }
                } catch (\Throwable $e) {
                    // No bloquear la eliminación del registro si el archivo ya no existe/falla el borrado físico.
                }
            }

            return response()->json([
                'message' => 'Material eliminado correctamente.',
            ]);
        } catch (HttpException $e) {
            return response()->json(['error' => $e->getMessage()], $e->getStatusCode());
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Descargar un material
     */
    public function download(Request $request, Material $material)
    {
        try {
            $this->assertCanDownload($request, $material);

            if ($this->isLinkMaterial($material->file_path)) {
                $url = $this->extractUrl((string) $material->description);

                if (!$url) {
                    return response()->json(['error' => 'Enlace no disponible'], 404);
                }

                // El cliente abre la URL; el servidor nunca la descarga (evita SSRF).
                return response()->json([
                    'type' => 'link',
                    'url'  => $url,
                ])->header('Cache-Control', 'no-store');
            }

            if (!Storage::disk('public')->exists($material->file_path)) {
                return response()->json(['error' => 'Archivo no encontrado'], 404);
            }

            return Storage::disk('public')->download($material->file_path, $material->file_name);
        } catch (HttpException $e) {
            return response()->json(['error' => $e->getMessage()], $e->getStatusCode());
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /** Los enlaces se marcan con un prefijo que nunca genera el almacenamiento físico. */
    private function isLinkMaterial($filePath): bool
    {
        return str_starts_with((string) $filePath, 'link:');
    }

    /** Extrae la primera URL http/https válida de un texto. */
    private function extractUrl(string $text): ?string
    {
        if (!preg_match('/https?:\/\/[^\s<>"\']+/iu', $text, $matches)) {
            return null;
        }

        $url = rtrim($matches[0], '.,;:!?]}');

        // Quitar paréntesis finales solo si sobran (ej. "(ver https://ejemplo.com/a)").
        while (str_ends_with($url, ')') && substr_count($url, ')') > substr_count($url, '(')) {
            $url = substr($url, 0, -1);
        }

        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) ? $url : null;
    }

    /** Etiqueta visible para el enlace (dominio del sitio). */
    private function linkLabel(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return $host ? mb_substr((string) $host, 0, 255) : 'Enlace externo';
    }

    private function getAuthenticatedDocente(Request $request): Docente
    {
        $docente = Docente::where('user_id', $request->user()->id)->first();

        if (!$docente) {
            throw new HttpException(403, 'Tu usuario no tiene perfil de docente activo.');
        }

        return $docente;
    }

    private function assertDocenteSelections(Docente $docente, $selections): void
    {
        foreach ($selections as $selection) {
            $subjectId = (int) $selection['subject_id'];
            $parallelIds = array_values(array_unique(array_map('intval', $selection['parallel_ids'] ?? [])));
            $assignmentQuery = DB::table('docente_subject')
                ->where('docente_id', $docente->id)
                ->where('subject_id', $subjectId)
                ->where('status', true);

            if (!empty($parallelIds)) {
                $assignedCount = (clone $assignmentQuery)
                    ->whereIn('parallel_id', $parallelIds)
                    ->distinct()
                    ->count('parallel_id');

                if ($assignedCount !== count($parallelIds)) {
                    throw new HttpException(403, 'No tienes una asignación activa para todos los paralelos seleccionados.');
                }

                continue;
            }

            if (!($selection['all_parallels'] ?? false)) {
                throw new HttpException(422, 'Selecciona al menos un paralelo para la materia '.$subjectId.'.');
            }

            if (!$assignmentQuery->exists()) {
                throw new HttpException(403, 'No tienes una asignación activa para la materia '.$subjectId.'.');
            }
        }
    }

    private function assertCanDownload(Request $request, Material $material): void
    {
        $user = $request->user();

        if ($user->roles->contains('id', 1) || $user->roles->contains('id', 2)) {
            return;
        }

        $docente = Docente::where('user_id', $user->id)->first();

        if ($docente && (int) $material->docente_id === $docente->id) {
            return;
        }

        $student = Student::where('user_id', $user->id)->first();

        if ($student) {
            $studentParallelIds = StudentParallel::where('student_id', $student->id)
                ->where('status', true)
                ->pluck('parallel_id');

            if ($material->all_parallels || $material->parallels()
                ->whereIn('parallel_id', $studentParallelIds)
                ->exists()) {
                return;
            }
        }

        throw new HttpException(403, 'No tienes permiso para descargar este material.');
    }
}
