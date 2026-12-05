<div class="mx-auto w-full max-w-app space-y-6">
    <section class="overflow-hidden sk-card p-0" aria-labelledby="production-batches-heading">
        <div class="flex flex-col gap-2.5 border-b border-[var(--color-line)] bg-[var(--color-field-muted)] px-5 py-3">
            <h3 id="production-batches-heading" class="sr-only">{{ __('batch_log.index.title') }}</h3>

            <p class="max-w-2xl text-xs text-[var(--color-ink-soft)]">{{ __('batch_log.index.intro') }}</p>

            <div class="flex flex-wrap items-center gap-2" role="search" aria-label="{{ __('batch_log.index.filters_label') }}">
                <label class="sk-field h-9 w-64 py-0">
                    <input wire:model.live.debounce.250ms="search" type="search" maxlength="120" autocomplete="off" placeholder="{{ __('batch_log.history.search') }}" class="sk-field-control" aria-label="{{ __('batch_log.history.search') }}" />
                </label>
                <div class="w-40">{{ $this->filterDatesForm->getComponent('dateFrom') }}</div>
                <div class="w-40">{{ $this->filterDatesForm->getComponent('dateTo') }}</div>
            </div>
        </div>

        @if ($batches->isEmpty())
            <div class="p-8 text-center">
                <h4 class="text-lg font-semibold text-[var(--color-ink-strong)]">{{ $hasFilters ? __('batch_log.history.no_matches') : __('batch_log.history.empty') }}</h4>
                @unless ($hasFilters)
                    <p class="mt-3 text-sm leading-7 text-[var(--color-ink-soft)]">{{ __('batch_log.index.empty_help') }}</p>
                @endunless
            </div>
        @else
            <x-sticky-table-scroll>
                <table class="sk-table [&_tbody_td]:border-b-0">
                    <thead wire:ignore.self data-sticky-table-header class="relative z-20 whitespace-nowrap shadow-[0_1px_0_0_var(--color-line)]">
                        <tr>
                            <x-table-sort-header field="date" :label="__('batch_log.snapshot.date_made')" :sort-field="$sortField" :sort-direction="$sortDirection" />
                            <th scope="col">{{ __('batch_log.snapshot.batch') }}</th>
                            <x-table-sort-header field="product" :label="__('batch_log.index.formula')" :sort-field="$sortField" :sort-direction="$sortDirection" />
                            <th scope="col">{{ __('batch_log.fields.product_size') }}</th>
                            <th scope="col" class="text-right">{{ __('batch_log.snapshot.batch_basis') }}</th>
                            <th scope="col" class="text-right">{{ __('batch_log.snapshot.units') }}</th>
                            <th scope="col" class="text-right">{{ __('batch_log.costs.per_unit') }}</th>
                            <th scope="col" class="text-right">{{ __('batch_log.index.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white">
                        @foreach ($batches as $batch)
                            @php($batchLabel = $batch->production_batch_number ?: __('batch_log.snapshot.no_batch_number'))
                            <tr wire:key="production-batch-{{ $batch->id }}">
                                <td class="numeric whitespace-nowrap text-[var(--color-ink-soft)]">{{ $batch->manufacture_date?->format('Y-m-d') ?? __('batch_log.snapshot.date_not_recorded') }}</td>
                                <td>
                                    <a href="{{ route('production-batches.show', $batch) }}" class="font-semibold text-[var(--color-ink-strong)] transition hover:text-[var(--color-accent-strong)]">{{ $batchLabel }}</a>
                                </td>
                                <td>
                                    @if ($batch->recipe !== null)
                                        <a href="{{ route('recipes.saved', ['recipe' => $batch->recipe, 'tab' => 'batches']) }}" class="text-[var(--color-accent-strong)] transition hover:text-[var(--color-accent)]">{{ $batch->recipe_name }}</a>
                                    @else
                                        <span class="text-[var(--color-ink-soft)]">{{ $batch->recipe_name }}</span>
                                    @endif
                                </td>
                                <td class="text-[var(--color-ink-soft)]">{{ $batch->product_size_label_snapshot ?: '—' }}</td>
                                <td class="numeric whitespace-nowrap text-right">{{ $this->formattedNumber($batch->batch_basis_value) }} {{ $batch->batch_basis_unit }}</td>
                                <td class="numeric text-right">{{ $batch->units_produced ?? '—' }}</td>
                                <td class="numeric whitespace-nowrap text-right">
                                    {{ $batch->cost_per_unit === null ? '—' : $this->formattedNumber($batch->cost_per_unit).' '.$batch->currency }}
                                    @if ($batch->has_unpriced_rows)
                                        <span class="block text-xs font-medium text-[var(--color-warning-strong)]">{{ __('batch_log.costs.incomplete') }}</span>
                                    @endif
                                </td>
                                <td class="text-right">
                                    <div class="inline-flex items-center gap-1">
                                        <x-table-row-action icon="printer" label="{{ __('batch_log.actions.print') }}" href="{{ route('production-batches.print', $batch) }}" aria-label="{{ __('batch_log.index.print_batch', ['batch' => $batchLabel]) }}" />
                                        @if ($deletePermissions[$batch->id] ?? false)
                                            <x-table-row-action icon="trash" label="{{ __('batch_log.actions.delete') }}" wire:click="confirmDelete({{ $batch->id }})" aria-label="{{ __('batch_log.index.delete_batch', ['batch' => $batchLabel]) }}" />
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-sticky-table-scroll>

            <x-table-pagination :paginator="$batches" :per-page-label="__('batch_log.index.per_page')" />
        @endif
    </section>

    @if ($pendingDeleteBatch)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" x-data @click.self="$wire.cancelDelete()" role="dialog" aria-modal="true" aria-labelledby="production-batch-delete-heading">
            <div class="sk-card w-full max-w-md p-6" @click.stop @keydown.escape.stop="$wire.cancelDelete()">
                <h3 id="production-batch-delete-heading" class="text-lg font-semibold text-[var(--color-ink-strong)]">{{ __('batch_log.index.delete_heading', ['batch' => $pendingDeleteBatch->production_batch_number ?: $pendingDeleteBatch->recipe_name]) }}</h3>
                <p class="mt-2 text-sm text-[var(--color-ink-soft)]">{{ __('batch_log.index.delete_description') }}</p>
                <form method="POST" action="{{ route('production-batches.destroy', $pendingDeleteBatch) }}" class="mt-5 flex gap-2">
                    @csrf
                    @method('DELETE')
                    <input type="hidden" name="return" value="index" />
                    <button type="button" wire:click="cancelDelete()" class="sk-btn sk-btn-outline min-h-11">{{ __('packaging.actions.cancel') }}</button>
                    <button type="submit" class="sk-btn min-h-11 flex-1 bg-[var(--color-danger-strong)] text-white hover:bg-[var(--color-danger)]">{{ __('batch_log.actions.delete') }}</button>
                </form>
            </div>
        </div>
    @endif
</div>
