<?php

namespace App\Livewire;

use App\Enums\SpoolStatus;
use App\Livewire\Concerns\ManagesInventory;
use App\Models\FilamentProduct;
use App\Models\Material;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** The user's stock: one row per filament, with its boxed and on-spool counts. */
#[Layout('layouts.app')]
#[Title('My spools')]
class Spools extends Component
{
    use ManagesInventory, WithPagination;

    #[Url(except: 'active')]
    public string $status = 'active';

    /** Filament type (material name, e.g. PLA); empty for all. */
    #[Url(except: '')]
    public string $material = '';

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function updatedMaterial(): void
    {
        $this->resetPage();
    }

    public function render(): View
    {
        $user = Auth::user();

        // Only spools you still have: used-up and archived spools never show here.
        $status = SpoolStatus::tryFrom($this->status);
        $statuses = in_array($status, SpoolStatus::owned(), true) ? [$status] : SpoolStatus::owned();

        $products = FilamentProduct::query()
            ->with('material')
            ->withOwnedCount($user)
            ->whereHas('spools', fn (Builder $q) => $q->whereBelongsTo($user)->whereIn('status', $statuses))
            ->when($this->material !== '', fn (Builder $q) => $q->whereRelation('material', 'name', $this->material))
            ->orderBy('article_number');

        // Boxed and on-spool counts for the chosen filament type, whatever the status filter.
        $counts = $user->spools()->getQuery()->active()
            ->when($this->material !== '', fn (Builder $q) => $q->whereRelation('product.material', 'name', $this->material))
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return view('livewire.spools', [
            'products' => $products->paginate(50),
            'statuses' => SpoolStatus::owned(),
            'materials' => Material::whereHas('products.spools', fn (Builder $q) => $q->whereBelongsTo($user))->orderBy('name')->pluck('name'),
            'boxedCount' => (int) ($counts[SpoolStatus::Boxed->value] ?? 0),
            'onSpoolCount' => (int) ($counts[SpoolStatus::OnSpool->value] ?? 0),
        ]);
    }
}
