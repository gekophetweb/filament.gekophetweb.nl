<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Every STL or ZIP sent for a print request, on the local disk. The newest is the one to print; the request's
 * own stl_* columns describe that one.
 */
#[Fillable(['print_request_id', 'print_request_message_id', 'path', 'original_name', 'size'])]
class PrintRequestFile extends Model
{
    protected function casts(): array
    {
        return [
            'size' => 'integer',
        ];
    }

    /** @return BelongsTo<PrintRequest, $this> */
    public function printRequest(): BelongsTo
    {
        return $this->belongsTo(PrintRequest::class);
    }

    /** Always as an attachment, never shown in the browser. */
    public function download(): StreamedResponse
    {
        abort_unless(Storage::disk('local')->exists($this->path), 404);

        return Storage::disk('local')->download(
            $this->path,
            $this->original_name ?: basename($this->path),
            ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff'],
        );
    }
}
