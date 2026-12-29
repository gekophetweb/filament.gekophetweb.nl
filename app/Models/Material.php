<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name'])]
class Material extends Model
{
    use HasFactory;

    /** Material name of support filament ("Support for PLA" and so on, see ImportCatalog). */
    public const SUPPORT = 'Support';

    /** @return HasMany<FilamentProduct, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(FilamentProduct::class);
    }
}
