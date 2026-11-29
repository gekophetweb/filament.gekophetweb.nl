<?php

namespace App\Http\Resources;

use App\Models\Suggestion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A guest's own suggestion with its conversation, as the share page shows it: no read state.
 *
 * @mixin Suggestion
 */
class GuestSuggestionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'status' => $this->status->value,
            'body' => $this->body,
            'messages' => SuggestionMessageResource::collection($this->messages)->resolve($request),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
