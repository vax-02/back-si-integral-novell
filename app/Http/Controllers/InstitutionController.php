<?php

namespace App\Http\Controllers;

use App\Models\Institution;
use Exception;
use Illuminate\Http\Request;

class InstitutionController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        try {
            $i = Institution::first();

            return response()->json([
                'address' => $i->address ?? '',
                'cellphone' => $i->cellphone ?? '',
                'email' => $i->email ?? '',
                'rm' => $i->rm ?? '',
                'facebook' => $i->facebook ?? '',
                'tiktok' => $i->tiktok ?? '',
                'whatsapp' => $i->whatsapp ?? '',
                'instagram' => $i->instagram ?? '',
            ]);
        } catch (Exception $e) {
            return response()->json([
                'address' => '',
                'cellphone' => '',
                'email' => '',
                'rm' => '',
                'facebook' => '',
                'tiktok' => '',
                'whatsapp' => '',
                'instagram' => '',
            ]);
        }
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Institution $institution)
    {
        try {
            $request->merge([
                'cellphone' => $this->normalizeCellphone((string) $request->input('cellphone', '')),
            ]);

            $validated = $request->validate([
                'address' => 'required|string|max:255',
                'cellphone' => 'required|string|digits:8',
                'email' => 'required|email|max:50',
                'rm' => 'nullable|string|max:20',
                'facebook' => 'nullable|string|max:255',
                'tiktok' => 'nullable|string|max:255',
                'whatsapp' => 'nullable|string|max:255',
                'instagram' => 'nullable|string|max:255',
            ]);

            $institution->update($validated);

            return response()->json([
                'message' => 'Información actualizada',
                'institution' => $institution->fresh(),
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'message' => 'Error de validación',
                'errors' => $e->errors(),
            ], 422);
        } catch (Exception $e) {
            return response()->json([
                'message' => 'Error al actualizar la institución',
            ], 500);
        }
    }

    private function normalizeCellphone(string $cellphone): string
    {
        $digits = preg_replace('/\D+/', '', $cellphone) ?? '';

        if (strlen($digits) === 11 && str_starts_with($digits, '591')) {
            $digits = substr($digits, 3);
        }

        if (strlen($digits) === 9 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        return $digits;
    }
}
