@extends('layouts.print')

@php
    $formatNumber = static fn (mixed $value, int $decimals = 2): string => $decimals === 0
        ? number_format((float) $value, 0, '.', '')
        : rtrim(rtrim(number_format((float) $value, $decimals, '.', ''), '0'), '.');
    $formatMoney = static fn (mixed $value, string $currency): string => $formatNumber($value, 2).' '.$currency;
    $formatQuantity = static fn (mixed $value, string $unit): string => $formatNumber($value, $unit === 'g' ? 0 : 2).' '.$unit;
    $sizeSuffix = filled($productionBatch->product_size_label_snapshot) ? ' · '.$productionBatch->product_size_label_snapshot : '';
    $batchTitle = $productionBatch->recipe_name.$sizeSuffix;
@endphp

@section('title', $batchTitle.' · '.__('batch_log.snapshot.print_title').' · '.config('app.name'))

@section('content')
    <div class="space-y-4 text-[13px] leading-5 text-slate-950">
        <div class="print-hidden flex flex-col gap-3 border border-slate-300 bg-white p-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="text-xs font-semibold uppercase tracking-[0.18em] text-slate-500">{{ __('batch_log.snapshot.eyebrow') }}</p>
                <p class="mt-1 text-sm text-slate-600">{{ $batchTitle }}</p>
            </div>

            <div class="flex flex-wrap gap-2">
                <a href="{{ route('production-batches.show', $productionBatch) }}" class="inline-flex rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-800 transition hover:bg-slate-50">
                    {{ __('batch_log.actions.back') }}
                </a>
                <button type="button" onclick="window.print()" class="inline-flex rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white transition hover:bg-slate-700">
                    {{ __('batch_log.actions.print') }}
                </button>
            </div>
        </div>

        <article class="document-sheet border border-slate-300 bg-white p-6 print:border-0 print:p-0">
            <header class="border-b-2 border-slate-950 pb-3">
                <div class="grid gap-3 sm:grid-cols-[minmax(0,1fr)_17rem]">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">{{ __('batch_log.snapshot.eyebrow') }}</p>
                        <h1 class="mt-1 text-2xl font-semibold text-slate-950">{{ $batchTitle }}</h1>
                        <p class="mt-1 text-xs text-slate-600">{{ __('batch_log.snapshot.saved_formula') }}</p>
                    </div>

                    <dl class="grid grid-cols-[7rem_minmax(0,1fr)] gap-x-2 gap-y-1 text-xs text-slate-700 sm:text-right">
                        <dt class="font-semibold text-slate-500 sm:text-left">{{ __('batch_log.snapshot.batch') }}</dt>
                        <dd class="numeric">{{ $productionBatch->production_batch_number ?: __('batch_log.snapshot.no_batch_number') }}</dd>
                        <dt class="font-semibold text-slate-500 sm:text-left">{{ __('batch_log.snapshot.date_made') }}</dt>
                        <dd class="numeric">{{ $productionBatch->manufacture_date?->format('Y-m-d') ?? __('batch_log.snapshot.not_recorded') }}</dd>
                        <dt class="font-semibold text-slate-500 sm:text-left">{{ __('batch_log.snapshot.batch_basis') }}</dt>
                        <dd class="numeric">{{ $formatQuantity($productionBatch->batch_basis_value, $productionBatch->batch_basis_unit) }}</dd>
                        <dt class="font-semibold text-slate-500 sm:text-left">{{ __('batch_log.snapshot.units') }}</dt>
                        <dd class="numeric">{{ $productionBatch->units_produced }}</dd>
                    </dl>
                </div>
            </header>

            <section class="mt-4">
                <h2 class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">{{ __('batch_log.snapshot.ingredients') }}</h2>
                <table class="mt-2 w-full border-collapse text-sm">
                    <thead>
                        <tr class="border border-slate-300 bg-slate-100 text-left text-xs font-semibold uppercase tracking-[0.12em] text-slate-600">
                            <th class="px-2 py-1.5">{{ __('batch_log.columns.ingredient') }}</th>
                            <th class="px-2 py-1.5">{{ __('batch_log.columns.quantity') }}</th>
                            <th class="px-2 py-1.5">{{ __('batch_log.columns.lot') }}</th>
                            <th class="px-2 py-1.5">{{ __('batch_log.columns.cost') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($productionBatch->ingredients as $ingredient)
                            @if ($loop->first || $productionBatch->ingredients[$loop->index - 1]->phase_key !== $ingredient->phase_key)
                                <tr class="border border-slate-300 bg-slate-50">
                                    <th scope="colgroup" colspan="4" class="px-2 py-1 text-left text-xs font-semibold uppercase tracking-[0.12em] text-slate-600">{{ $ingredient->phase_name }}</th>
                                </tr>
                            @endif
                            <tr class="border border-slate-300">
                                <td class="px-2 py-1.5 font-medium">{{ $ingredient->ingredient_name }}@if ($ingredient->ingredient?->owner_type !== null)<span class="ml-1 text-slate-500" aria-label="{{ __('workbench.output.common.user_owned') }}">•</span>@endif</td>
                                <td class="numeric px-2 py-1.5">{{ $formatQuantity($ingredient->quantity, $ingredient->unit) }}</td>
                                <td class="px-2 py-1.5">{{ $ingredient->ingredient_lot_number ?: '' }}&nbsp;</td>
                                <td class="numeric px-2 py-1.5 font-medium">{{ $ingredient->price_per_kg === null ? __('batch_log.costs.not_priced') : $formatMoney($ingredient->line_cost, $productionBatch->currency) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @if ($productionBatch->ingredients->contains(fn ($row): bool => $row->ingredient?->owner_type !== null))
                    <p class="mt-2 text-[9px] leading-3 text-slate-500">• {{ __('workbench.output.common.user_owned_help') }}</p>
                @endif
            </section>

            <section class="mt-4">
                <h2 class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">{{ __('batch_log.snapshot.packaging').$sizeSuffix }}</h2>
                @if ($productionBatch->packagingItems->isNotEmpty())
                    <table class="mt-2 w-full border-collapse text-sm">
                        <thead>
                            <tr class="border border-slate-300 bg-slate-100 text-left text-xs font-semibold uppercase tracking-[0.12em] text-slate-600">
                                <th class="px-2 py-1.5">{{ __('batch_log.columns.item') }}</th>
                                <th class="px-2 py-1.5">{{ __('batch_log.columns.components_per_unit') }}</th>
                                <th class="px-2 py-1.5">{{ __('batch_log.columns.batch_cost') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($productionBatch->packagingItems as $packagingItem)
                                <tr class="border border-slate-300">
                                    <td class="px-2 py-1.5 font-medium">{{ $packagingItem->name }}</td>
                                    <td class="numeric px-2 py-1.5">{{ $formatNumber($packagingItem->components_per_unit, 3) }}</td>
                                    <td class="numeric px-2 py-1.5 font-medium">{{ $packagingItem->is_unpriced ? __('batch_log.costs.not_priced') : $formatMoney($packagingItem->line_cost, $productionBatch->currency) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @else
                    <div class="mt-2 border border-slate-300 px-3 py-2 text-sm text-slate-700">
                        {{ __('batch_log.snapshot.no_packaging_print') }}
                    </div>
                @endif
            </section>

            <section class="mt-4 break-inside-avoid">
                <h2 class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">{{ __('batch_log.costs.summary') }}</h2>
                @if ($productionBatch->has_unpriced_rows)
                    <p class="mt-1 text-xs font-medium text-slate-700">{{ __('batch_log.costs.incomplete') }}</p>
                @endif
                <table class="mt-2 w-full border-collapse text-sm">
                    <tbody>
                        <tr class="border border-slate-300">
                            <th class="w-56 bg-slate-100 px-2 py-1.5 text-left font-semibold text-slate-700">{{ __('batch_log.costs.ingredient') }}</th>
                            <td class="numeric px-2 py-1.5">{{ $formatMoney($productionBatch->ingredient_total, $productionBatch->currency) }}</td>
                        </tr>
                        <tr class="border border-slate-300">
                            <th class="bg-slate-100 px-2 py-1.5 text-left font-semibold text-slate-700">{{ __('batch_log.costs.packaging') }}</th>
                            <td class="numeric px-2 py-1.5">{{ $formatMoney($productionBatch->packaging_total, $productionBatch->currency) }}</td>
                        </tr>
                        <tr class="border border-slate-300">
                            <th class="bg-slate-100 px-2 py-1.5 text-left font-semibold text-slate-700">{{ __('batch_log.costs.total_production') }}</th>
                            <td class="numeric px-2 py-1.5 font-medium">{{ $formatMoney($productionBatch->total_cost, $productionBatch->currency) }}</td>
                        </tr>
                        <tr class="border border-slate-300">
                            <th class="bg-slate-100 px-2 py-1.5 text-left font-semibold text-slate-700">{{ __('batch_log.costs.per_unit') }}</th>
                            <td class="numeric px-2 py-1.5 font-medium">{{ $formatMoney($productionBatch->cost_per_unit, $productionBatch->currency) }}</td>
                        </tr>
                    </tbody>
                </table>
            </section>

            <section class="mt-4 break-inside-avoid">
                <h2 class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">{{ __('batch_log.fields.notes') }}</h2>
                <div class="mt-2 min-h-[8rem] whitespace-pre-line border border-slate-300 px-3 py-2 text-sm leading-6">{{ $productionBatch->production_notes ?: '' }}</div>
            </section>
        </article>
    </div>
@endsection
