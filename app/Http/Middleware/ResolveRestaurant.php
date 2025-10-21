<?php

namespace App\Http\Middleware;

use App\Models\Restaurant;
use Closure;

class ResolveRestaurant
{
    public function handle($request, Closure $next)
    {
        $slug = $request->query('restaurant'); // ?restaurant=the-pearl

        if (!$slug) {
            return response()->json(['message' => 'Missing restaurant query parameter'], 422);
        }

        $restaurant = Restaurant::where('slug', $slug)->first();

        if (!$restaurant) {
            return response()->json(['message' => 'Restaurant not found'], 404);
        }

        // закачаме в заявката
        $request->attributes->set('restaurant_id', $restaurant->id);
        $request->attributes->set('restaurant', $restaurant);

        return $next($request);
    }
}
