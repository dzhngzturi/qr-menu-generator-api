<?php
// app/Http/Controllers/Api/AllergenController.php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreAllergenRequest;
use App\Http\Requests\UpdateAllergenRequest;
use App\Http\Resources\AllergenResource;
use App\Models\Allergen;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Cache\TaggableStore;

class AllergenController extends Controller
{
    public function index(Request $request)
    {
        $rid = (int) $request->attributes->get('restaurant_id');

        // по желание – леко кеширане без tags (работи и с file)
        $key = 'allergens:list:'.$rid.':'.md5($request->fullUrl());
        return Cache::remember($key, 60, function () use ($request, $rid) {
            $q = Allergen::where('restaurant_id', $rid);

            if ($request->boolean('only_active')) {
                $q->where('is_active', true);
            }

            $q->orderBy('code');

            $per = (int) $request->input('per_page', 20);
            $data = $per === -1 ? $q->get() : $q->paginate(max(1, $per));

            return AllergenResource::collection($data);
        });
    }

    public function store(StoreAllergenRequest $request)
    {
        $rid = (int) $request->attributes->get('restaurant_id');

        $a = Allergen::create([
            'restaurant_id' => $rid,
            'code'          => $request->code,
            'name'          => $request->name,
            'is_active'     => (bool) $request->input('is_active', true),
        ]);

        $this->clearMenuCache($rid);

        return new AllergenResource($a);
    }

    public function update(UpdateAllergenRequest $request, Allergen $allergen)
    {
        $this->authorizeRestaurant($request, $allergen->restaurant_id);

        $allergen->update($request->validated());

        $this->clearMenuCache((int) $allergen->restaurant_id);

        return new AllergenResource($allergen);
    }

    public function destroy(Request $request, Allergen $allergen)
    {
        $this->authorizeRestaurant($request, $allergen->restaurant_id);

        $rid = (int) $allergen->restaurant_id;
        $allergen->delete();

        $this->clearMenuCache($rid);

        return response()->noContent();
    }

    private function authorizeRestaurant(Request $request, int $ownerRid): void
    {
        $rid = (int) $request->attributes->get('restaurant_id');
        abort_unless($rid === $ownerRid, 403, 'Forbidden');
    }

    /**
     * Чисти кеша безопасно: ако store поддържа tags → чистим по tag,
     * иначе – глобален flush (file драйвер).
     */
    private function clearMenuCache(int $rid): void
    {
        $store = Cache::getStore();

        if ($store instanceof TaggableStore) {
            Cache::tags(["menu:$rid"])->flush();
        } else {
            Cache::flush();
        }
    }
}
