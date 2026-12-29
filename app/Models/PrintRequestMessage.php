<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One message in the chat on a print request. The requester can send an updated file with it, or only a file.
 */
#[Fillable(['from_owner', 'body'])]
class PrintRequestMessage extends Model
{
    protected function casts(): array
    {
        return [
            'from_owner' => 'boolean',
        ];
    }

    /** @return BelongsTo<PrintRequest, $this> */
    public function printRequest(): BelongsTo
    {
        return $this->belongsTo(PrintRequest::class);
    }

    /** @return HasOne<PrintRequestFile, $this> */
    public function file(): HasOne
    {
        return $this->hasOne(PrintRequestFile::class);
    }
}
