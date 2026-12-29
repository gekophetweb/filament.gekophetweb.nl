<?php

namespace App\Http\Resources;

use App\Models\FilamentProduct;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A filament a guest can pick for a print request: what it is, how it looks and, in the list to pick from,
 * how many spools the owner has. Never the price.
 *
 * @mixin FilamentProduct
 */
class GuestColorResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'article_name' => $this->article_name,
            'article_number' => $this->article_number,
            'material' => $this->material?->name,
            'color_hex' => $this->color_hex,
            'color_hex_2' => $this->color_hex_2,
            'in_stock' => $this->whenHas('owned_count'),
        ];
    }
}
