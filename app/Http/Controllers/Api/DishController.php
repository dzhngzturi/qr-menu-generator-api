<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDishRequest;
use App\Http\Requests\UpdateDishRequest;
use App\Http\Resources\DishResource;
use App\Models\Dish;
use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DishController extends Controller
{
    // GET /api/dishes?restaurant=the-pearl
    public function index(Request $request)
    {
        $rid = $request->attributes->get('restaurant_id');
        $key = 'dishes:list:' . $rid . ':' . md5($request->fullUrl());

        return Cache::remember($key, 60, function () use ($request, $rid) {
            $q = Dish::query()
                ->where('restaurant_id', $rid)
                ->with([
                    'category:id,name',
                    'allergens:id,code,name',   // ⬅️ добавено
                ])
                ->when($request->filled('category_id'),
                    fn ($qq) => $qq->where('category_id', $request->integer('category_id')))
                ->when($request->boolean('only_active'),
                    fn ($qq) => $qq->where('is_active', true))
                ->when($request->filled('search'), function ($qq) use ($request) {
                    $s = $request->string('search');
                    $qq->where(function ($w) use ($s) {
                        $w->where('name', 'like', "%{$s}%")
                          ->orWhere('description', 'like', "%{$s}%");
                    });
                });

            // сортиране (?sort=price,-name)
            if ($request->filled('sort')) {
                foreach (explode(',', $request->string('sort')) as $field) {
                    $dir = str_starts_with($field, '-') ? 'desc' : 'asc';
                    $col = ltrim($field, '-');
                    if (in_array($col, ['name','price','created_at'])) {
                        $q->orderBy($col, $dir);
                    }
                }
            } else {
                $q->orderBy('name');
            }

            $perPage = (int) $request->input('per_page', 15);
            if ($perPage === -1) {
                return DishResource::collection($q->get());
            }
            return DishResource::collection($q->paginate($perPage));
        });
    }

    // POST /api/dishes?restaurant=the-pearl  (admin)
    public function store(StoreDishRequest $request)
    {
        $rid = $request->attributes->get('restaurant_id');
        $data = $request->validated();

        // подсигури, че категорията е от същия ресторант
        if (!Category::where('id', $data['category_id'] ?? null)->where('restaurant_id', $rid)->exists()) {
            return response()->json(['message' => 'Invalid category for this restaurant'], 422);
        }

        // вържи ястието към ресторанта
        $data['restaurant_id'] = $rid;

        if ($request->hasFile('image')) {
            // стабилно име в папка на ресторанта
            $dishSlug = Str::slug($data['name'], '-');
            $ext = $request->file('image')->extension();
            $dest = "uploads/restaurants/{$rid}/dishes/{$dishSlug}.{$ext}";
            Storage::disk('public')->put($dest, file_get_contents($request->file('image')->getRealPath()));
            $data['image_path'] = "storage/{$dest}";
        }

        $dish = Dish::create($data);

        // ⬇️ синхронизирай алергените (ако са подадени)
        $dish->allergens()->sync($request->input('allergens', []));

        // зареди релациите за отговора
        $dish->load(['category:id,name','allergens:id,code,name']);

        Cache::flush(); // (по желание: чисти само ключовете за $rid)
        return new DishResource($dish);
    }

    // GET /api/dishes/{dish}?restaurant=the-pearl
    public function show(Request $request, Dish $dish)
    {
        $rid = $request->attributes->get('restaurant_id');
        abort_if($dish->restaurant_id !== $rid, 403);

        $dish->load(['category:id,name','allergens:id,code,name']); // ⬅️ добавено
        return new DishResource($dish);
    }

    // PATCH /api/dishes/{dish}?restaurant=the-pearl  (admin)
    public function update(UpdateDishRequest $request, Dish $dish)
    {
        $rid = $request->attributes->get('restaurant_id');
        abort_if($dish->restaurant_id !== $rid, 403);

        $data = $request->validated();

        // ако се сменя категорията, провери, че е от същия ресторант
        if (array_key_exists('category_id', $data)) {
            if (!Category::where('id', $data['category_id'])->where('restaurant_id', $rid)->exists()) {
                return response()->json(['message' => 'Invalid category for this restaurant'], 422);
            }
        }

        if ($request->hasFile('image')) {
            // изтрий старата снимка
            if ($dish->image_path && str_starts_with($dish->image_path, 'storage/')) {
                $old = str_replace('storage/', '', $dish->image_path);
                Storage::disk('public')->delete($old);
            }

            $name = $data['name'] ?? $dish->name;
            $dishSlug = Str::slug($name, '-');
            $ext = $request->file('image')->extension();
            $dest = "uploads/restaurants/{$rid}/dishes/{$dishSlug}.{$ext}";
            Storage::disk('public')->put($dest, file_get_contents($request->file('image')->getRealPath()));
            $data['image_path'] = "storage/{$dest}";
        }

        $dish->update($data);

        // ⬇️ ако фронтът е подал allergens → sync
        if ($request->has('allergens')) {
            $dish->allergens()->sync($request->input('allergens', []));
        }

        $dish->load(['category:id,name','allergens:id,code,name']); // ⬅️ добавено

        Cache::flush();
        return new DishResource($dish);
    }

    // DELETE /api/dishes/{dish}?restaurant=the-pearl  (admin)
    public function destroy(Request $request, Dish $dish)
    {
        $rid = $request->attributes->get('restaurant_id');
        abort_if($dish->restaurant_id !== $rid, 403);

        if ($dish->image_path && str_starts_with($dish->image_path, 'storage/')) {
            $old = str_replace('storage/', '', $dish->image_path);
            Storage::disk('public')->delete($old);
        }

        $dish->delete();
        Cache::flush();
        return response()->noContent();
    }
}
