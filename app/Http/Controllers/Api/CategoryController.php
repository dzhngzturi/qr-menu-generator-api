<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Validation\Rule;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use App\Models\Category;
use App\Http\Resources\CategoryResource;

class CategoryController extends Controller
{
    // GET /api/categories?restaurant=the-pearl
    public function index(Request $request)
    {
        $rid = $request->attributes->get('restaurant_id'); // <-- ВАЖНО

        $q = Category::query()
            ->where('restaurant_id', $rid)                  // <-- добави филтър
            ->when($request->boolean('only_active'), fn ($qq) => $qq->where('is_active', true))
            ->withCount('dishes');

        // сортиране
        if ($request->filled('sort')) {
            foreach (explode(',', $request->string('sort')) as $field) {
                $dir = str_starts_with($field, '-') ? 'desc' : 'asc';
                $col = ltrim($field, '-');
                if (in_array($col, ['position','name','created_at'])) {
                    $q->orderBy($col, $dir);
                }
            }
        } else {
            $q->orderBy('position')->orderBy('name');
        }

        $perPage = (int) $request->input('per_page', 15);
        if ($perPage === -1) {
            return CategoryResource::collection($q->get());
        }
        return CategoryResource::collection($q->paginate($perPage));
    }

    // POST /api/categories?restaurant=the-pearl  (admin)
    public function store(Request $request)
    {
        $rid = $request->attributes->get('restaurant_id'); // <-- ВАЖНО

        // Валидация с уникалност в рамките на ресторанта
        $data = $request->validate([
            'name'     => ['required','max:100', Rule::unique('categories','name')->where('restaurant_id', $rid)],
            'slug'     => ['nullable','max:120', Rule::unique('categories','slug')->where('restaurant_id', $rid)],
            'position' => ['nullable','integer','min:0'],
            'is_active'=> ['nullable','boolean'],
            'image'    => ['nullable','image','max:5120'],
        ]);

        // slug fallback
        $data['slug'] = $data['slug'] ?? Str::slug($data['name'], '-');

        // !!!! вържи към ресторанта
        $data['restaurant_id'] = $rid;

        // снимка – по желание в папка на ресторанта
        if ($request->hasFile('image')) {
            $ext = $request->file('image')->extension();
            $dest = "uploads/restaurants/{$rid}/categories/{$data['slug']}.$ext";
            Storage::disk('public')->put($dest, file_get_contents($request->file('image')->getRealPath()));
            $data['image_path'] = "storage/$dest";
        }

        $category = Category::create($data)->loadCount('dishes');
        Cache::flush(); // (можеш да минеш към кеш-keys per restaurant)
        return new CategoryResource($category);
    }

    // GET /api/categories/{category}?restaurant=the-pearl
    public function show(Request $request, Category $category)
    {
        $rid = $request->attributes->get('restaurant_id');
        abort_if($category->restaurant_id !== $rid, 403); // <-- защитa
        $category->loadCount('dishes');
        return new CategoryResource($category);
    }

    // PATCH /api/categories/{category}?restaurant=the-pearl  (admin)
    public function update(Request $request, Category $category)
    {
        $rid = $request->attributes->get('restaurant_id');
        abort_if($category->restaurant_id !== $rid, 403);

        $data = $request->validate([
            'name'     => ['sometimes','max:100',
                Rule::unique('categories','name')->ignore($category->id)->where('restaurant_id', $rid)],
            'slug'     => ['sometimes','max:120',
                Rule::unique('categories','slug')->ignore($category->id)->where('restaurant_id', $rid)],
            'position' => ['sometimes','integer','min:0'],
            'is_active'=> ['sometimes','boolean'],
            'image'    => ['sometimes','nullable','image','max:5120'],
        ]);

        // ако се сменя името и няма подаден slug — обнови slug
        if ($request->filled('name') && !$request->filled('slug')) {
            $data['slug'] = Str::slug($request->string('name'), '-');
        }

        if ($request->hasFile('image')) {
            // изтрий старата снимка, ако е на public disk
            if ($category->image_path && str_starts_with($category->image_path, 'storage/')) {
                $old = str_replace('storage/', '', $category->image_path);
                Storage::disk('public')->delete($old);
            }
            $slug = $data['slug'] ?? $category->slug;
            $ext  = $request->file('image')->extension();
            $dest = "uploads/restaurants/{$rid}/categories/{$slug}.$ext";
            Storage::disk('public')->put($dest, file_get_contents($request->file('image')->getRealPath()));
            $data['image_path'] = "storage/$dest";
        }

        $category->update($data);
        $category->loadCount('dishes');
        Cache::flush();
        return new CategoryResource($category);
    }

    // DELETE /api/categories/{category}?restaurant=the-pearl  (admin)
    public function destroy(Request $request, Category $category)
    {
        $rid = $request->attributes->get('restaurant_id');
        abort_if($category->restaurant_id !== $rid, 403);

        if ($category->image_path && str_starts_with($category->image_path, 'storage/')) {
            $old = str_replace('storage/', '', $category->image_path);
            Storage::disk('public')->delete($old);
        }

        $category->delete();
        Cache::flush();
        return response()->noContent();
    }

    // POST /api/categories/reorder?restaurant=the-pearl
    public function reorder(Request $request)
    {
        $rid = $request->attributes->get('restaurant_id');

        $data = $request->validate([
            'ids'   => ['required','array','min:1'],
            'ids.*' => ['integer','exists:categories,id'],
        ]);

        // гарантирай, че всички id-та са от текущия ресторант
        $count = Category::whereIn('id', $data['ids'])->where('restaurant_id', $rid)->count();
        abort_if($count !== count($data['ids']), 403, 'Cross-restaurant reorder is not allowed.');

        DB::transaction(function () use ($data) {
            foreach ($data['ids'] as $index => $id) {
                Category::where('id', $id)->update(['position' => $index + 1]);
            }
        });

        Cache::flush();
        return response()->json(['ok' => true]);
    }
}
