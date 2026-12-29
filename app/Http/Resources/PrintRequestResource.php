<?php

namespace App\Http\Resources;

use App\Models\FilamentProduct;
use App\Models\PrintRequest;
use App\Models\PrintRequestFile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PrintRequest */
class PrintRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'status' => $this->status->value,
            'requester_name' => $this->requester_name,
            'requester_email' => $this->requester_email,
            'model_url' => $this->model_url,
            'stl' => $this->stl_path ? [
                'name' => $this->stl_original_name,
                'size' => $this->stl_size,
                'dimensions' => $this->stl_dimensions,
                'volume' => $this->stl_volume,
                'download_url' => url("/api/v1/print-requests/{$this->uuid}/stl"),
            ] : null,
            'estimate' => self::estimateOf($this->resource),
            'colors' => $this->colors->map(fn (FilamentProduct $color) => [
                'id' => $color->id,
                'article_name' => $color->article_name,
                'article_number' => $color->article_number,
                'material' => $color->material?->name,
                'color_hex' => $color->color_hex,
            ])->all(),
            'notes' => $this->notes,
            'reply' => $this->reply,
            'messages_count' => $this->whenCounted('messages'),
            'messages' => PrintRequestMessageResource::collection($this->whenLoaded('messages')),
            'files' => $this->whenLoaded('files', fn () => $this->files->map(fn (PrintRequestFile $file) => [
                'id' => $file->id,
                'name' => $file->original_name,
                'size' => $file->size,
                'download_url' => url("/api/v1/print-requests/{$this->uuid}/files/{$file->id}"),
                'created_at' => $file->created_at?->toIso8601String(),
            ])->all()),
            'private_note' => $this->private_note,
            'read_at' => $this->read_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * The rough filament estimate from the STL, as the owner and the requester both see it; null without a measured STL.
     *
     * @return array{grams_low: int, grams_high: int, label: string, price_label: string, looks_mis_scaled: bool}|null
     */
    public static function estimateOf(PrintRequest $printRequest): ?array
    {
        $estimate = $printRequest->filamentEstimate();

        return $estimate ? [
            'grams_low' => $estimate->lowGrams(),
            'grams_high' => $estimate->highGrams(),
            'label' => $estimate->label(),
            'price_label' => $estimate->priceLabel(),
            'looks_mis_scaled' => $printRequest->looksMisScaled(),
        ] : null;
    }
}
