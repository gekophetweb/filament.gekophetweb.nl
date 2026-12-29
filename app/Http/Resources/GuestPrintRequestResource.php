<?php

namespace App\Http\Resources;

use App\Models\PrintRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A guest's own print request, as the share page shows it: never the owner's private note, read state,
 * or a way to download the STL again.
 *
 * @mixin PrintRequest
 */
class GuestPrintRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'status' => $this->status->value,
            'model_url' => $this->model_url,
            'stl' => $this->stl_path ? [
                'name' => $this->stl_original_name,
                'size' => $this->stl_size,
                'dimensions' => $this->stl_dimensions,
                'volume' => $this->stl_volume,
            ] : null,
            'estimate' => PrintRequestResource::estimateOf($this->resource),
            'colors' => GuestColorResource::collection($this->colors)->resolve($request),
            'notes' => $this->notes,
            'reply' => $this->reply,
            'messages' => PrintRequestMessageResource::collection($this->messages)->resolve($request),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
