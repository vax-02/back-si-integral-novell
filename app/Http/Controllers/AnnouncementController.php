<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AnnouncementController extends Controller
{
    private const CATEGORIES = ['Aviso', 'Evento', 'Noticia'];

    /** Listado visible para cualquier usuario autenticado activo. */
    public function index(Request $request)
    {
        $query = Announcement::with('author:id,name,first_lastname,second_lastname')
            ->where('published_at', '<=', now())
            ->where(function ($query) {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>=', now()->toDateString());
            });

        if ($request->filled('category') && in_array($request->category, self::CATEGORIES, true)) {
            $query->where('category', $request->category);
        }

        $announcements = $query
            ->orderByDesc('is_featured')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Announcement $announcement) => $this->serialize($announcement))
            ->values();

        return response()->json(['announcements' => $announcements]);
    }

    public function show(Announcement $announcement)
    {
        $announcement->load('author:id,name,first_lastname,second_lastname');

        return response()->json(['announcement' => $this->serialize($announcement)]);
    }

    /** Solo admin/secretaría (validado también en las rutas). */
    public function store(Request $request)
    {
        $data = $request->validate($this->rules());
        $imagePath = null;

        try {
            $imagePath = $this->storeImage($request);

            $announcement = Announcement::create([
                'user_id' => $request->user()->id,
                'title' => $data['title'],
                'category' => $data['category'],
                'content' => $data['content'],
                'image_path' => $imagePath,
                'event_date' => $data['event_date'] ?? null,
                'location' => $data['location'] ?? null,
                'is_featured' => $request->boolean('is_featured'),
                'published_at' => now(),
                'expires_at' => $data['expires_at'] ?? null,
            ]);

            $announcement->load('author:id,name,first_lastname,second_lastname');

            return response()->json([
                'message' => 'Publicación creada correctamente.',
                'announcement' => $this->serialize($announcement),
            ], 201);
        } catch (Exception $e) {
            if ($imagePath) {
                Storage::disk('public')->delete($imagePath);
            }

            return response()->json([
                'error' => 'Error al crear la publicación: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function update(Request $request, Announcement $announcement)
    {
        $data = $request->validate($this->rules());
        $oldImagePath = $announcement->image_path;
        $newImagePath = null;

        try {
            $newImagePath = $this->storeImage($request);

            $announcement->update([
                'title' => $data['title'],
                'category' => $data['category'],
                'content' => $data['content'],
                'image_path' => $newImagePath ?? $oldImagePath,
                'event_date' => $data['event_date'] ?? null,
                'location' => $data['location'] ?? null,
                'is_featured' => $request->boolean('is_featured'),
                'expires_at' => $data['expires_at'] ?? null,
            ]);

            if ($newImagePath && $oldImagePath && $newImagePath !== $oldImagePath) {
                Storage::disk('public')->delete($oldImagePath);
            }
        } catch (Exception $e) {
            if ($newImagePath && $newImagePath !== $oldImagePath) {
                Storage::disk('public')->delete($newImagePath);
            }

            return response()->json([
                'error' => 'Error al actualizar la publicación: ' . $e->getMessage(),
            ], 500);
        }

        $announcement->load('author:id,name,first_lastname,second_lastname');

        return response()->json([
            'message' => 'Publicación actualizada correctamente.',
            'announcement' => $this->serialize($announcement),
        ]);
    }

    public function destroy(Announcement $announcement)
    {
        $imagePath = $announcement->image_path;

        try {
            $announcement->delete();

            if ($imagePath) {
                Storage::disk('public')->delete($imagePath);
            }

            return response()->json(['message' => 'Publicación eliminada correctamente.']);
        } catch (Exception $e) {
            return response()->json([
                'error' => 'Error al eliminar la publicación: ' . $e->getMessage(),
            ], 500);
        }
    }

    private function rules(): array
    {
        return [
            'title' => 'required|string|max:180',
            'category' => 'required|in:' . implode(',', self::CATEGORIES),
            'content' => 'required|string|max:5000',
            'event_date' => 'nullable|date',
            'location' => 'nullable|string|max:180',
            'is_featured' => 'nullable|boolean',
            'expires_at' => 'nullable|date|after_or_equal:today',
            'image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
        ];
    }

    private function storeImage(Request $request): ?string
    {
        if (!$request->hasFile('image')) {
            return null;
        }

        $file = $request->file('image');
        $fileName = time() . '_' . Str::random(8) . '.' . $file->getClientOriginalExtension();

        return $file->storeAs('announcements/' . date('Y') . '/' . date('m'), $fileName, 'public');
    }

    private function imageUrl(Announcement $announcement): ?string
    {
        if (!$announcement->image_path) {
            return null;
        }

        // Se usa el host real de la petición para que la imagen funcione también por LAN.
        $url = Storage::url($announcement->image_path);
        $path = parse_url($url, PHP_URL_PATH);

        return $path ? rtrim(request()->getSchemeAndHttpHost(), '/') . $path : $url;
    }

    private function serialize(Announcement $announcement): array
    {
        $author = $announcement->author;

        return [
            'id' => $announcement->id,
            'title' => $announcement->title,
            'content' => $announcement->content,
            'category' => $announcement->category,
            'event_date' => $announcement->event_date?->format('Y-m-d'),
            'event_date_label' => $announcement->event_date?->format('d/m/Y'),
            'location' => $announcement->location,
            'is_featured' => (bool) $announcement->is_featured,
            'is_new' => $announcement->published_at?->greaterThan(now()->subDays(7)) ?? false,
            'published_at' => $announcement->published_at?->format('d/m/Y H:i'),
            'expires_at' => $announcement->expires_at?->format('Y-m-d'),
            'image_url' => $this->imageUrl($announcement),
            'author' => $author ? [
                'id' => $author->id,
                'name' => trim(($author->name ?? '') . ' ' . ($author->first_lastname ?? '') . ' ' . ($author->second_lastname ?? '')),
            ] : null,
        ];
    }
}
