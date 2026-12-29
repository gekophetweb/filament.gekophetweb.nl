<?php

namespace App\Http\Resources;

use App\Models\PrintRequestMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * As a suggestion's message, plus the updated file the requester sent with it. The body is null for only a file.
 *
 * @mixin PrintRequestMessage
 */
class PrintRequestMessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'from_owner' => $this->from_owner,
            'body' => $this->body,
            'file' => $this->file ? [
                'id' => $this->file->id,
                'name' => $this->file->original_name,
                'size' => $this->file->size,
            ] : null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
