<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\UserRoles;
use App\Models\Docente;
use App\Models\DocenteSubject;
use Auth;
use Exception;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function login(Request $request)
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string'],
        ]);

        try {

            $user = User::with('roles')
                ->where('email', $validated['email'])
                ->first();

            if (!$user || !Hash::check($validated['password'], $user->password)) {
                return response()->json([
                    'message' => 'Credenciales invalidas',
                    'code' => 'CREDENCIALES'
                ], 401);
            }

            if ((int) $user->status !== 1) {
                return response()->json([
                    'message' => 'Usuario inactivo',
                    'code'=> 'INACTIVO'
                ], 403);
            }

            $expiresAt = now()->addHours(8);

            $basicUserData = [
                'id' => $user->id,
                'roles' => $user->roles,
                'ci' => $user->ci,
                'name' => $user->name,
                'first_lastname' => $user->first_lastname,
                'second_lastname' => $user->second_lastname,
                'email' => $user->email,
                'cellphone' => $user->cellphone,
                'status' => $user->status,
            ];

            $token = $user->createToken('auth_token')->plainTextToken;

            return response()->json([
                'message' => 'Login successful.',
                'token_type' => 'Bearer',
                'token' => $token,
                'expires_at' => $expiresAt->toIso8601String(),
                'user' => $basicUserData,
            ]);

        } catch (Exception $exception) {
            return $this->errorResponse($exception);
        }
    }

    public function updateProfile(Request $request, User $user){
        if (auth()->user()->id !== $user->id) {
            return response()->json([
                'message' => 'No tienes permiso para editar este perfil.',
            ], 403);
        }

        $validated = $request->validate([
            'phone' => ['required', 'string', 'digits_between:8', 'regex:/^[0-9]+$/'],
        ]);

        try {
            $user->cellphone = $validated['phone'];
            $user->save();

            return response()->json([
                'message' => 'Perfil actualizado correctamente.',
                'user' => $user,
            ], 200);
        } catch (Exception $exception) {
            return response()->json([
                'message' => 'Error al actualizar el perfil.',
            ], 500);
        }
    }
    public function updatePassword(Request $request){
        $request->validate([
            'current' => 'required',
            'new' => 'required|min:8',
        ]);

        $user = auth()->user();
        if (!Hash::check($request->current, $user->password)) {
            return response()->json([
                'message' => 'Contraseña actual incorrecta'
            ], 400);
        }
        $user->password = Hash::make($request->new);
        $user->save();

        return response()->json([
            'message' => 'Contraseña actualizada'
        ]);
    }

    public function index(Request $request)
    {
        try {
            $perPage = $request->input('per_page', 10);
            $search = $request->input('search');
            
            $query = User::with('roles')->where('id','!=',auth()->user()->id);
            
            if ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%$search%")
                    ->orWhere('email', 'like', "%$search%");
                });
            }
        

            $totalUsers = User::count();
            $totalAdmins = UserRoles::where('role_id',1)->count();
            $totalSecretaries = UserRoles::where('role_id',2)->count();
            $totalDocentes = UserRoles::where('role_id',3)->count();
            $totalEstudiantes = UserRoles::where('role_id',4)->count(); 


            return response()->json([
                'total_users' => $totalUsers,
                'users' => $query->paginate($perPage),
                'total_admins' => $totalAdmins ? $totalAdmins : 0,
                'total_secretarias' => $totalSecretaries ? $totalSecretaries : 0,
                'total_docentes' => $totalDocentes ? $totalDocentes : 0,
                'total_estudiantes' => $totalEstudiantes ? $totalEstudiantes : 0,
            ]);
        } catch (Exception $exception) {
            return $this->errorResponse($exception);
        }
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return response()->json([
            'message' => 'Method not allowed. Use POST /api/users.',
        ], 405);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'role_id' => ['required', 'integer', 'exists:roles,id'],
            'ci' => ['required', 'string', 'max:12', 'unique:users,ci'],
            'name' => ['required', 'string', 'max:255'],
            'first_lastname' => ['required', 'string', 'max:255'],
            'second_lastname' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'cellphone' => ['nullable', 'string', 'max:8'],
            'status' => ['sometimes', 'integer', 'in:0,1'],
        ]);
        

        try {
            $validated['password'] = Hash::make($validated['ci']);

            $roleId = $validated['role_id'];
            unset($validated['role_id']);

            $user = User::create($validated);
            UserRoles::create([
                'user_id' => $user->id,
                'role_id' => $roleId,
            ]);

            return response()->json([
                'message' => 'User created successfully.',
                'data' => $user->load('roles'),
            ], 201);
        } catch (Exception $exception) {
            return $this->errorResponse($exception);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(User $user)
    {
        try {
            return response()->json($user->load('role'));
        } catch (Exception $exception) {
            return $this->errorResponse($exception);
        }
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(User $user)
    {
        return response()->json([
            'message' => 'Method not allowed. Use PUT/PATCH /api/users/'.$user->id.'.',
        ], 405);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, User $user)
    {
        $validated = $request->validate([
            'role_id' => ['sometimes', 'required', 'integer', 'exists:roles,id'],
            'ci' => [
                'sometimes',
                'required',
                'string',
                'max:12',
                Rule::unique('users', 'ci')->ignore($user->id),
            ],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'first_lastname' => ['sometimes', 'required', 'string', 'max:255'],
            'second_lastname' => ['nullable', 'string', 'max:255'],
            'email' => [
                'sometimes',
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($user->id),
            ],
            'password' => ['sometimes', 'required', 'string', 'min:8'],
            'cellphone' => ['nullable', 'string', 'max:8'],
            'status' => ['sometimes', 'integer', 'in:0,1'],
        ]);

        try {
            if (isset($validated['role_id'])) {
                $roleId = $validated['role_id'];
                unset($validated['role_id']);

                UserRoles::where('user_id', $user->id)->delete();
                UserRoles::create([
                    'user_id' => $user->id,
                    'role_id' => $roleId,
                ]);
            }

            if (isset($validated['password'])) {
                $validated['password'] = Hash::make($validated['password']);
            }

            $user->update($validated);

            return response()->json([
                'message' => 'User updated successfully.',
                'data' => $user->load('roles'),
            ]);
        } catch (Exception $exception) {
            return $this->errorResponse($exception);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(User $user)
    {
        if (auth()->user()->id === $user->id) {
            return response()->json(['message' => 'No puedes eliminar tu propia cuenta.'], 403);
        }

        $hasAdminRole = $user->roles->contains('id', 1);
        if ($hasAdminRole) {
            $adminCount = UserRoles::where('role_id', 1)->count();
            if ($adminCount <= 1) {
                return response()->json(['message' => 'No se puede eliminar el único administrador.'], 403);
            }
        }

        try {
            $user->tokens()->delete();
            $user->delete();

            return response()->json([
                'message' => 'User deleted successfully.',
            ]);
        } catch (Exception $exception) {
            return $this->errorResponse($exception);
        }
    }

    private function errorResponse(Exception $exception)
    {
        report($exception);

        return response()->json([
            'message' => 'An error occurred while processing the request.',
        ], 500);
    }
    public function changeStatus(User $user)
    {
        if (auth()->user()->id === $user->id) {
            return response()->json(['message' => 'No puedes bloquear tu propia cuenta.'], 403);
        }

        $hasAdminRole = $user->roles->contains('id', 1);
        if ($hasAdminRole) {
            $adminCount = UserRoles::where('role_id', 1)->count();
            if ($adminCount <= 1) {
                return response()->json(['message' => 'No se puede bloquear al único administrador.'], 403);
            }
        }

        try {
            $user->status = $user->status ? 0 : 1;

            if ((int) $user->status !== 1) {
                $user->tokens()->delete();

                $hasDocenteRole = $user->roles->contains('id', 3);
                if ($hasDocenteRole) {
                    $docente = Docente::where('user_id', $user->id)->first();
                    if ($docente) {
                        DocenteSubject::where('docente_id', $docente->id)
                            ->where('status', true)
                            ->update(['status' => false]);
                    }
                }
            }

            $user->save();

            return response()->json([
                'message' => 'Estado actualizado correctamente.',
                'status' => $user->status,
            ]);
        } catch (Exception $exception) {
            return $this->errorResponse($exception);
        }
    }

    public function syncRoles(Request $request, User $user)
    {
        $validated = $request->validate([
            'role_ids' => ['required', 'array'],
            'role_ids.*' => ['integer', 'exists:roles,id'],
        ]);

        try {
            UserRoles::where('user_id', $user->id)->delete();

            foreach ($validated['role_ids'] as $roleId) {
                UserRoles::create([
                    'user_id' => $user->id,
                    'role_id' => $roleId,
                ]);
            }

            return response()->json([
                'message' => 'Roles actualizados correctamente.',
                'user' => $user->load('roles'),
            ]);
        } catch (Exception $exception) {
            return $this->errorResponse($exception);
        }
    }

    public function resetPassword(User $user)
    {
        try {
            $newPassword = Hash::make($user->ci);
            $user->password = $newPassword;
            $user->save();

            $user->tokens()->delete();

            return response()->json([
                'message' => 'Contraseña restablecida correctamente.',
            ]);
        } catch (Exception $exception) {
            return $this->errorResponse($exception);
        }
    }
}
