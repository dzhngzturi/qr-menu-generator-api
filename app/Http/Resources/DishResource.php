<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DishResource extends JsonResource
{
    /**
     * @param  \Illuminate\Http\Request  $request
     */
    public function toArray($request): array
    {
        return [
            'id'          => $this->id,

            // Категория: винаги връщаме id; name — само ако е eager-loaded
            'category'    => array_filter([
                'id'   => $this->category_id,
                'name' => $this->whenLoaded('category', fn () => $this->category->name),
            ], fn ($v) => !is_null($v)),

            'name'        => $this->name,
            'description' => $this->description,
            'price'       => (float) $this->price,

            // По-надежден генератор на публичен URL
            'image_url'   => $this->image_path ? asset($this->image_path) : null,

            'is_active'   => (bool) $this->is_active,
            'created_at'  => $this->created_at?->toISOString(),
            'updated_at'  => $this->updated_at?->toISOString(),

            // Алергени — само ако са eager-loaded
            'allergens'   => $this->whenLoaded('allergens', function () {
                return $this->allergens->map(fn ($a) => [
                    'id'   => $a->id,
                    'code' => $a->code,
                    'name' => $a->name,
                ]);
            }),
        ];
    }
}
