<div>
    <div class="mb-4 flex flex-wrap items-center gap-3">
        <h1 class="text-xl font-semibold">My spools</h1>
        <select wire:model.live="material" aria-label="Filament type" class="ml-auto rounded-lg border-stone-300 bg-white px-3 py-2 text-sm shadow-sm">
            <option value="">All filament types</option>
            @foreach ($materials as $name)
                <option wire:key="material-{{ $name }}" value="{{ $name }}">{{ $name }}</option>
            @endforeach
        </select>
        <select wire:model.live="status" aria-label="Status" class="rounded-lg border-stone-300 bg-white px-3 py-2 text-sm shadow-sm">
            <option value="active">Boxed and on spool</option>
            @foreach ($statuses as $s)
                <option wire:key="status-{{ $s->value }}" value="{{ $s->value }}">{{ $s->label() }}</option>
            @endforeach
        </select>
        <a href="{{ route('spools.export') }}" class="whitespace-nowrap rounded-lg border border-stone-300 bg-white px-3 py-2 text-sm shadow-sm hover:bg-stone-50"
           title="Download all your spools (any status) as a CSV file">Export CSV ↓</a>
    </div>

    <div class="mb-4 grid grid-cols-2 gap-3 sm:max-w-md">
        @foreach (['In boxes' => $boxedCount, 'On spools' => $onSpoolCount] as $label => $count)
            <div wire:key="count-{{ $label }}" class="rounded-xl bg-white px-4 py-3 shadow-sm">
                <p class="text-xs text-stone-500">{{ $label }}{{ $material !== '' ? " · {$material}" : '' }}</p>
                <p class="text-2xl font-semibold tabular-nums">{{ $count }}</p>
            </div>
        @endforeach
    </div>

    {{-- relative: keeps the screen-reader-only header inside the scroll area, or it widens the page on phones. --}}
    <div class="relative overflow-x-auto rounded-xl bg-white shadow-sm">
        <table class="w-full text-sm">
            <thead class="border-b border-stone-200 text-left text-xs text-stone-500">
                <tr>
                    <th class="px-3 py-2 font-medium">Filament</th>
                    <th class="px-3 py-2 font-medium">Article no.</th>
                    <th class="whitespace-nowrap px-3 py-2 text-right font-medium">Boxed</th>
                    <th class="whitespace-nowrap px-3 py-2 text-right font-medium">On spool</th>
                    <th class="px-3 py-2 font-medium"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
            @forelse ($products as $product)
                <tr wire:key="product-{{ $product->id }}" class="border-t border-stone-100">
                    <td class="px-3 py-2">
                        <a href="{{ route('filaments.show', $product) }}" class="flex items-center gap-3 font-medium hover:underline">
                            <span class="h-6 w-6 shrink-0 rounded-full ring-1 ring-stone-300" style="background: {{ $product->swatchCss() }}"></span>
                            {{ $product->article_name }}
                            <span class="text-xs font-normal text-stone-500">{{ $product->material->name }} {{ $product->line }}</span>
                        </a>
                    </td>
                    <td class="px-3 py-2 font-mono text-xs text-stone-600">{{ $product->article_number }}</td>
                    @foreach ([$product->boxed_count, $product->on_spool_count] as $count)
                        <td @class(['px-3 py-2 text-right tabular-nums', 'font-semibold' => $count > 0, 'text-stone-400' => $count === 0])>{{ $count }}</td>
                    @endforeach
                    <td class="whitespace-nowrap px-3 py-2 text-right">
                        <button type="button" wire:click="putOnSpool({{ $product->id }})" wire:loading.attr="disabled" @disabled($product->boxed_count === 0)
                                title="Take a boxed spool out and put it on the spool holder"
                                class="rounded-md border border-stone-300 px-2 py-1 text-xs hover:bg-stone-50 disabled:cursor-not-allowed disabled:opacity-40">Put on spool</button>
                        <button type="button" wire:click="useUp({{ $product->id }})" wire:loading.attr="disabled" @disabled($product->on_spool_count === 0)
                                wire:confirm="Mark one spool of {{ $product->article_name }} as used up?"
                                title="Mark a spool on the holder as used up"
                                class="rounded-md border border-stone-300 px-2 py-1 text-xs hover:bg-stone-50 disabled:cursor-not-allowed disabled:opacity-40">Used up</button>
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="py-12 text-center text-stone-500">
                    No spools here yet. Add one from the <a href="{{ route('catalog') }}" class="underline">catalog</a>.
                </td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-6">{{ $products->links() }}</div>
</div>
