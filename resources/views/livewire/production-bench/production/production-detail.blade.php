<x-production-bench.page active="production">
    @if (! $isBenchActive && ! $isReadOnly)
        <section class="sk-card p-8 text-center">
            <h1 class="text-3xl font-semibold text-[var(--color-ink-strong)]">{{ __('production_bench.common.inactive') }}</h1>
            <a href="{{ route('production-bench.home') }}" wire:navigate class="mt-4 inline-block text-sm font-medium text-[var(--color-accent)]">{{ __('production_bench.title') }}</a>
        </section>
    @endif

    @if ($isBenchActive || $isReadOnly)
        @php
            $mutationLocked = $isReadOnly || ! $canMutate;
            $identity = $productionDetail['identity'];
            $primaryAction = $productionDetail['primary_action'];
            $release = $productionDetail['release'];
            $output = $productionDetail['output'];
        @endphp

        <div
            x-data="productionEditing(@js($editingPayload))"
            x-on:early-start-confirmation-requested.window="if (window.confirm($event.detail.message)) { runCommand('confirmEarlyStart'); }"
            x-on:early-release-confirmation-requested.window="if (window.confirm($event.detail.message)) { runCommand('confirmEarlyRelease'); }"
            class="space-y-6"
        >
            @if ($isReadOnly)
                <p role="status" class="rounded-xl bg-[var(--color-warning-soft)] px-4 py-3 text-sm text-[var(--color-warning-strong)]">{{ __('production_bench.common.read_only') }}</p>
            @endif

            <script type="application/json" data-contextual-help-scope>{!! \Illuminate\Support\Js::encode($contextualHelp) !!}</script>

            <x-production-bench.editing-status />

            <header class="sk-card space-y-5 p-5 sm:p-6" data-testid="production-header">
                <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                    <div class="min-w-0 flex-1">
                        <a href="{{ route('production-bench.production.index') }}" wire:navigate class="text-sm font-medium text-[var(--color-accent-strong)] hover:underline">← {{ __('production_bench.production.back_to_list') }}</a>
                        <div data-testid="production-title-row" class="mt-3 flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end sm:gap-x-8">
                            <div data-contextual-help-heading class="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1">
                                <h1 class="break-words text-3xl font-semibold text-[var(--color-ink-strong)]">{{ $identity['product_name'] }}</h1>
                                @if ($production->organizationLabel())
                                    <p class="mt-1 text-sm text-[var(--color-ink-soft)]">{{ $production->organizationLabel() }}</p>
                                @endif
                                <x-contextual-help.index-button :help="$contextualHelp" tab="production" />
                            </div>
                            <dl class="max-w-full" data-testid="production-main-identity">
                                <dt class="text-sm text-[var(--color-ink-soft)]">{{ $production->batch_number ? __('production_bench.production.batch_number') : __('production_bench.production.planning_reference') }}</dt>
                                <dd class="break-all font-mono text-2xl font-semibold tabular-nums text-[var(--color-ink-strong)]">{{ $identity['identifier'] }}</dd>
                            </dl>
                        </div>
                    </div>

                    <div class="flex shrink-0 flex-col items-stretch gap-2 sm:items-end">
                        @if ($production->status !== \App\Enums\ProductionRunStatus::Cancelled)
                            <a data-testid="production-print" href="{{ route('production-bench.production.print', ['productionRun' => $production, 'workspace' => $workspace->public_id]) }}" target="_blank" rel="noopener" class="sk-btn sk-btn-outline min-h-11 gap-2 whitespace-nowrap"><x-action-icon name="printer" />{{ __('production_bench.run_print.'.(in_array($production->status, [\App\Enums\ProductionRunStatus::Completed, \App\Enums\ProductionRunStatus::Aborted], true) ? 'print_record' : 'print_sheet')) }}</a>
                        @endif


                        @if ($primaryAction === 'schedule')
                            <div class="flex flex-col gap-1 sm:flex-row sm:items-start">
                                <div class="min-w-48">{{ $this->planningDateForm }}</div>
                                <button type="button" data-testid="primary-production-action" @click="runCommand('scheduleProduction', [], 'planning')"  :disabled="!canWrite || busy || @js($mutationLocked)" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-btn sk-btn-primary">{{ __('production_bench.production.schedule') }}</button>
                            </div>
                            @error('scheduleDate') <p role="alert" class="text-xs text-[var(--color-danger-strong)]">{{ $message }}</p> @enderror
                        @elseif ($primaryAction === 'prepare_stock')
                            <a data-testid="primary-production-action" href="{{ route('production-bench.production.prepare', $production) }}" wire:navigate class="sk-btn sk-btn-primary">{{ __('production_bench.production.prepare_stock') }}</a>
                        @elseif ($primaryAction === 'assign_batch_number')
                            <button type="button" data-testid="primary-production-action" @click="runCommand('assignBatchNumber', [], null, @js(__('production_bench.production.assign_batch_number_confirm')))"   :disabled="!canWrite || busy || @js($mutationLocked)" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-btn sk-btn-primary">{{ __('production_bench.production.assign_batch_number') }}</button>
                        @elseif ($primaryAction === 'start')
                            <button type="button" data-testid="primary-production-action" @click="runCommand('start', [], null)"  :disabled="!canWrite || busy || @js($mutationLocked)" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-btn sk-btn-primary">{{ __('production_bench.production.start') }}</button>
                        @elseif ($primaryAction === 'complete')
                            <a data-testid="primary-production-action" href="#completion-section" class="sk-btn sk-btn-primary">{{ __('production_bench.production.complete') }}</a>
                        @elseif ($primaryAction === 'release_batch')
                            <button type="button" data-testid="primary-production-action" @click="runCommand('releaseOutput', [], null)"  :disabled="!canWrite || busy || @js($mutationLocked || ! $release['tasks_complete'])" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-btn sk-btn-primary">{{ __('production_bench.production.release_batch') }}</button>
                        @endif
                    </div>
                </div>

                <dl data-testid="production-summary" class="grid grid-cols-2 gap-x-6 gap-y-3 border-t border-[var(--color-line)] pt-4 lg:grid-cols-4">
                    @if ($identity['planned_for'])
                        <div class="min-w-0">
                            <dt class="text-sm text-[var(--color-ink-soft)]">{{ __('production_bench.production.production_date') }}</dt>
                            <dd class="mt-1 break-words font-mono tabular-nums text-[var(--color-ink-strong)]">{{ $identity['planned_for'] }}</dd>
                        </div>
                    @endif
                    <div class="min-w-0">
                        <dt class="text-sm text-[var(--color-ink-soft)]">{{ __('production_bench.settings.batch_size') }}</dt>
                        <dd class="mt-1 break-words font-mono tabular-nums text-[var(--color-ink-strong)]">{{ $identity['basis'] }}</dd>
                    </div>
                    <div class="min-w-0">
                        <dt class="text-sm text-[var(--color-ink-soft)]">{{ __($production->package_later ? 'production_bench.production.output_kind' : 'production_bench.settings.expected_units') }}</dt>
                        <dd class="mt-1 font-mono tabular-nums text-[var(--color-ink-strong)]">{{ $production->package_later ? __('production_bench.packaging.bulk_output') : $identity['expected_units'] }}</dd>
                    </div>
                    @if (filled($production->product_size_label_snapshot))
                        <div class="min-w-0">
                            <dt class="text-sm text-[var(--color-ink-soft)]">{{ __('batch_log.fields.product_size') }}</dt>
                            <dd class="mt-1 break-words text-[var(--color-ink-strong)]">{{ $production->product_size_label_snapshot }}</dd>
                        </div>
                    @endif
                    @if ($production->batch_number && filled($production->planning_batch_number))
                        <div class="min-w-0" data-testid="production-planning-reference">
                            <dt class="text-sm text-[var(--color-ink-soft)]">{{ __('production_bench.production.planning_reference') }}</dt>
                            <dd class="mt-1 break-all font-mono text-[var(--color-ink-strong)]">{{ $production->planning_batch_number }}</dd>
                        </div>
                    @endif
                </dl>

                <ol data-testid="production-lifecycle" class="flex flex-wrap items-start gap-2 border-t border-[var(--color-line)] pt-5 sm:flex-nowrap sm:gap-0">
                    @foreach ($productionDetail['lifecycle'] as $step)
                        <li data-state="{{ $step['state'] }}" class="flex min-w-[6.5rem] flex-1 items-start gap-2 text-xs sm:min-w-0 sm:flex-col sm:items-center sm:text-center">
                            <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full border text-xs font-semibold
                                @if ($step['state'] === 'completed') border-[var(--color-success)] bg-[var(--color-success-soft)] text-[var(--color-success-strong)]
                                @elseif ($step['state'] === 'current') border-[var(--color-accent)] bg-[var(--color-accent-soft)] text-[var(--color-accent-strong)]
                                @elseif ($step['state'] === 'terminal') border-[var(--color-danger)] bg-[var(--color-danger-soft)] text-[var(--color-danger-strong)]
                                @else border-[var(--color-line-strong)] bg-[var(--color-surface-muted)] text-[var(--color-ink-muted)] @endif
                            ">{{ $step['state'] === 'completed' ? '✓' : $loop->iteration }}</span>
                            <span class="pt-1 font-medium
                                @if ($step['state'] === 'current') text-[var(--color-accent-strong)]
                                @elseif ($step['state'] === 'terminal') text-[var(--color-danger-strong)]
                                @else text-[var(--color-ink-soft)] @endif
                            ">{{ $step['label'] }}</span>
                        </li>
                    @endforeach
                </ol>
            </header>

            @error('production_bench')
                <p role="alert" class="rounded-xl bg-[var(--color-danger-soft)] px-4 py-3 text-sm text-[var(--color-danger-strong)]">{{ $message }}</p>
            @enderror

            @if ($capacityWarnings)
                <div role="status" data-testid="production-capacity-warning" class="rounded-xl bg-[var(--color-warning-soft)] px-4 py-3 text-sm text-[var(--color-warning-strong)]">
                    <p class="font-medium">{{ __('locations.capacity_warning') }}</p>
                    @foreach ($capacityWarnings as $warning)
                        <p class="mt-1">{{ $warning['label'] }}: <span class="font-mono tabular-nums">{{ $warning['count'] }} / {{ $warning['limit'] }}</span></p>
                    @endforeach
                </div>
            @endif

            @if (in_array($production->status, [\App\Enums\ProductionRunStatus::Scheduled, \App\Enums\ProductionRunStatus::Reserved], true))
                <section data-testid="production-stock-preparation-section" class="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-[var(--color-accent)] bg-[var(--color-accent-soft)] p-4">
                    <div>
                        <p class="font-semibold text-[var(--color-ink-strong)]">{{ __('production_bench.production.stock_preparation') }}</p>
                        <p class="mt-1 text-sm text-[var(--color-ink-soft)]">{{ __('production_bench.production.prepare_stock_help_short') }}</p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        @if ($productionDetail['has_active_reservations'])
                            <button type="button" @click="runCommand('releaseStock', [], null)"  :disabled="!canWrite || busy || @js($mutationLocked)" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-btn sk-btn-ghost">{{ __('production_bench.production.release_stock') }}</button>
                        @endif
                        @if ($primaryAction !== 'prepare_stock')
                            <a href="{{ route('production-bench.production.prepare', $production) }}" wire:navigate class="sk-btn sk-btn-outline">{{ __('production_bench.production.prepare_stock') }}</a>
                        @endif
                    </div>
                </section>
                @error('production') <p role="alert" class="rounded-xl bg-[var(--color-danger-soft)] px-4 py-3 text-sm text-[var(--color-danger-strong)]">{{ $message }}</p> @enderror
            @endif

            @if (in_array($production->status, [\App\Enums\ProductionRunStatus::Scheduled, \App\Enums\ProductionRunStatus::Reserved], true))
                <section data-testid="production-date-section" class="sk-card p-5 sm:p-6">
                    <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
                        <div class="w-full sm:w-64" data-production-date-field>{{ $this->planningDateForm }}</div>
                        <button type="button" data-production-save-date @click="runCommand('rescheduleProduction', [], 'planning')"  :disabled="!canWrite || busy || @js($mutationLocked)" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-btn sk-btn-secondary whitespace-nowrap">{{ __('production_bench.production.save_date') }}</button>
                    </div>
                    @error('scheduleDate') <span role="alert" class="mt-1 block text-xs text-[var(--color-danger-strong)]">{{ $message }}</span> @enderror
                </section>
            @endif

            @if ($workspace->uses_production_locations)
                <section aria-labelledby="production-location-heading" data-testid="production-location-section" class="sk-card space-y-4 p-5 sm:p-6">
                    <div>
                        <h2 id="production-location-heading" class="text-xl font-semibold text-[var(--color-ink-strong)]">{{ __('locations.production_location') }}</h2>
                        <p class="mt-1 text-sm text-[var(--color-ink-soft)]">{{ __('locations.production_location_help') }}</p>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-1 text-sm">
                            <p class="font-medium">{{ __('locations.current_production_location') }}</p>
                            <p class="text-[var(--color-ink-soft)]">
                                @if ($production->productionLocation)
                                    {{ $production->productionLocation->name }}
                                    @if (! $production->productionLocation->is_active)
                                        <span class="text-xs">({{ __('locations.archived') }})</span>
                                    @endif
                                @else
                                    {{ __('production_bench.production.unassigned') }}
                                @endif
                            </p>
                        </div>

                        @if (in_array($production->status, [\App\Enums\ProductionRunStatus::Draft, \App\Enums\ProductionRunStatus::Scheduled, \App\Enums\ProductionRunStatus::Reserved], true))
                            <div class="space-y-2">
                                <label class="block text-sm font-medium" for="production-detail-location">{{ __('locations.assign_production_location') }}</label>
                                <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                                    <select id="production-detail-location" wire:ignore :value="value('location', 'productionLocationId')" @input="field('location', 'productionLocationId', $event.target.value)" :disabled="!canWrite || @js($mutationLocked)" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-input h-10 w-full py-2">
                                        <option value="">{{ __('locations.no_production_location') }}</option>
                                        @if ($production->productionLocation && ! $production->productionLocation->is_active)
                                            <option value="{{ $production->productionLocation->id }}">{{ $production->productionLocation->name }} ({{ __('locations.archived') }})</option>
                                        @endif
                                        @foreach ($productionLocations as $location)
                                            <option value="{{ $location->id }}">{{ $location->name }}</option>
                                        @endforeach
                                    </select>
                                    <button type="button" @click="runCommand('assignProductionLocation', [], 'location')"  :disabled="!canWrite || busy || @js($mutationLocked)" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-btn sk-btn-secondary whitespace-nowrap">{{ __('locations.save_assignment') }}</button>
                                </div>
                                @error('productionLocationId') <span role="alert" class="block text-xs text-[var(--color-danger-strong)]">{{ $message }}</span> @enderror
                                @error('production') <span role="alert" class="block text-xs text-[var(--color-danger-strong)]">{{ $message }}</span> @enderror
                            </div>
                        @endif
                    </div>

                </section>
            @endif

            <section data-testid="batch-materials-table" aria-labelledby="batch-materials-heading" class="sk-card overflow-hidden">
                <div class="border-b border-[var(--color-line)] p-5 sm:p-6">
                    <h2 id="batch-materials-heading" class="text-xl font-semibold text-[var(--color-ink-strong)]">{{ __('production_bench.production.batch_materials') }} <x-contextual-help.trigger topic="production.start_and_actuals" :topics="$contextualHelp['topics']" /></h2>
                    <span class="sr-only">{{ __('production_bench.production.formula.title') }}</span>
                    <p class="mt-1 text-sm text-[var(--color-ink-soft)]">{{ __('production_bench.production.batch_materials_help') }}</p>
                </div>
                @error('actuals') <p role="alert" class="border-b border-[var(--color-line)] px-5 py-3 text-sm text-[var(--color-danger-strong)] sm:px-6">{{ $message }}</p> @enderror
                <x-sticky-table-scroll>
                    <table class="w-full min-w-[900px] text-sm">
                        <thead wire:ignore.self data-sticky-table-header class="relative z-20 whitespace-nowrap bg-[var(--color-surface-muted)] text-left text-xs uppercase tracking-wide text-[var(--color-ink-muted)] shadow-[0_1px_0_0_var(--color-line)]">
                            <tr>
                                <th class="px-5 py-3 font-medium sm:px-6">{{ __('production_bench.production.material') }}</th>
                                <th class="px-5 py-3 text-right font-medium sm:px-6">{{ __('production_bench.production.planned') }}</th>
                                <th class="px-5 py-3 font-medium sm:px-6">{{ __('production_bench.production.reserved_lots') }}</th>
                                <th class="px-5 py-3 font-medium sm:px-6">{{ __('production_bench.production.actual_used') }}</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white">
                            @php
                                $lastGroup = null;
                                $groupRowIndex = 0;
                            @endphp
                            @forelse ($productionDetail['materials'] as $material)
                                @if ($lastGroup !== $material['group_key'])
                                    <tr class="border-t border-[var(--color-line)] first:border-t-0">
                                        <th colspan="4" class="bg-[var(--color-surface-muted)] px-5 py-2 text-left text-xs uppercase tracking-wide text-[var(--color-ink-muted)] sm:px-6">{{ $material['group_name'] }}</th>
                                    </tr>
                                    @php
                                        $lastGroup = $material['group_key'];
                                        $groupRowIndex = 0;
                                    @endphp
                                @endif
                                <tr data-testid="material-row" data-material-key="{{ $material['key'] }}" @class(['align-middle', 'sk-row-stripe' => $groupRowIndex++ % 2 === 1])>
                                    <td class="px-5 py-2 sm:px-6">
                                        <p class="font-medium text-[var(--color-ink-strong)]">
                                            {{ $material['material_name'] }}
                                            @if ($material['percentage'])
                                                <span class="ml-1 font-mono text-xs font-normal text-[var(--color-ink-soft)]">({{ $material['percentage'] }})</span>
                                            @endif
                                        </p>
                                        @if ($material['material_code'])
                                            <p class="mt-1 font-mono text-xs font-medium text-[var(--color-ink-soft)]">{{ $material['material_code'] }}</p>
                                        @endif
                                        @if ($material['note'])
                                            <p class="mt-1 text-xs text-[var(--color-ink-soft)]">{{ $material['note'] }}</p>
                                        @endif
                                    </td>
                                    <td class="whitespace-nowrap px-5 py-2 text-right font-mono tabular-nums text-[var(--color-ink-strong)] sm:px-6">{{ $material['planned']['quantity'] }} {{ $material['planned']['unit'] }}</td>
                                    <td class="px-5 py-2 text-[var(--color-ink-soft)] sm:px-6">
                                        @if ($material['reservation']['tracked'])
                                            <p class="font-mono tabular-nums text-[var(--color-ink-strong)]">{{ $material['reservation']['total'] }} {{ $material['planned']['unit'] }}</p>
                                            @if ($material['reservation']['lots'])
                                                <div class="mt-1 flex flex-wrap gap-1.5">
                                                    @foreach ($material['reservation']['lots'] as $lot)
                                                        <span class="rounded-md bg-[var(--color-surface-muted)] px-2 py-1 font-mono text-xs tabular-nums">{{ $lot['code'] }} · {{ $lot['quantity'] }}</span>
                                                    @endforeach
                                                </div>
                                            @else
                                                <span class="text-xs">—</span>
                                            @endif
                                        @else
                                            <span class="text-xs">{{ __('production_bench.production.actuals_not_stock_tracked') }}</span>
                                        @endif
                                    </td>
                                    <td class="min-w-[14rem] px-5 py-2 sm:px-6">
                                        @if ($material['actual']['mode'] === 'hidden')
                                            <span class="text-[var(--color-ink-muted)]">—</span>
                                        @else
                                            <div class="space-y-2">
                                                @forelse ($material['actual']['rows'] as $actualRow)
                                                    <div class="flex flex-wrap items-center gap-2">
                                                        @if (str_starts_with($actualRow['state_key'], 'actualRows.'))
                                                            <input type="number" inputmode="decimal" min="0" step="any" wire:ignore :value="value('actuals', @js($actualRow['state_key'].'.quantity'))" @input="field('actuals', @js($actualRow['state_key'].'.quantity'), $event.target.value)" aria-label="{{ __('production_bench.production.actuals_quantity', ['name' => $material['material_name']]) }}" :disabled="!canWrite || @js($mutationLocked || $material['actual']['mode'] !== 'editable')" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-input w-32 text-right font-mono">
                                                            <input type="text" wire:ignore :value="value('actuals', @js($actualRow['state_key'].'.note'))" @input="field('actuals', @js($actualRow['state_key'].'.note'), $event.target.value)" placeholder="{{ __('production_bench.production.actuals_note_placeholder') }}" aria-label="{{ __('production_bench.production.actuals_note_placeholder') }}" :disabled="!canWrite || @js($mutationLocked || $material['actual']['mode'] !== 'editable')" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-input min-w-32 flex-1 text-sm">
                                                        @else
                                                            <input type="number" inputmode="decimal" min="0" step="any" wire:ignore :value="value('actuals', @js($actualRow['state_key'].'.actual_mass_grams'))" @input="field('actuals', @js($actualRow['state_key'].'.actual_mass_grams'), $event.target.value)" aria-label="{{ __('production_bench.production.actuals_quantity', ['name' => $material['material_name']]) }}" :disabled="!canWrite || @js($mutationLocked || $material['actual']['mode'] !== 'editable')" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-input w-32 text-right font-mono">
                                                            <span class="font-mono text-xs text-[var(--color-ink-soft)]">g</span>
                                                        @endif
                                                    </div>
                                                @empty
                                                    <span class="text-[var(--color-ink-muted)]">—</span>
                                                @endforelse
                                            </div>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="p-8 text-center text-sm text-[var(--color-ink-soft)]">{{ __('production_bench.production.no_requirements') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </x-sticky-table-scroll>
                @if ($production->status === \App\Enums\ProductionRunStatus::InProduction)
                    <span class="sr-only">{{ __('production_bench.production.actuals_title') }}</span>
                    <div class="flex items-center justify-end gap-3 border-t border-[var(--color-line)] p-4 sm:px-6">
                        <span x-cloak x-show="dirty && draft.isDirty('actuals')" class="text-xs text-[var(--color-ink-soft)]">{{ __('production_bench.production.actuals_unsaved') }}</span>
                        <button type="button" @click="runCommand('saveActuals', [], 'actuals')"  :disabled="!canWrite || busy || @js($mutationLocked)" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-btn sk-btn-primary">{{ __('production_bench.production.actuals_save') }}</button>
                    </div>
                @elseif ($production->status === \App\Enums\ProductionRunStatus::Completed)
                    <p class="border-t border-[var(--color-line)] px-5 py-3 text-xs text-[var(--color-ink-soft)] sm:px-6">{{ __('production_bench.production.actuals_posted_readonly') }}</p>
                @endif
            </section>

            @if ($production->status === \App\Enums\ProductionRunStatus::InProduction)
                <section aria-labelledby="readiness-heading" class="sk-card overflow-hidden">
                    <div class="border-b border-[var(--color-line)] p-5 sm:p-6"><h2 id="readiness-heading" class="text-xl font-semibold text-[var(--color-ink-strong)]">{{ __('production_bench.production.readiness_title') }} <x-contextual-help.trigger :topic="$production->package_later && isset($contextualHelp['topics']['production.package_later']) ? 'production.package_later' : 'production.completion'" :topics="$contextualHelp['topics']" /></h2></div>
                    <ul class="divide-y divide-[var(--color-line)] text-sm">
                        @foreach ([
                            'actuals' => 'readiness_actuals',
                            'coverage' => 'readiness_coverage',
                            'output' => 'readiness_output',
                            'date' => 'readiness_date',
                            'number' => 'readiness_number',
                            'costs' => 'readiness_costs',
                        ] as $readinessKey => $readinessLabel)
                            <li class="flex items-start gap-3 px-5 py-3 sm:px-6">
                                <span class="mt-0.5">{{ $completionReadiness[$readinessKey]['ok'] ? '✓' : '✗' }}</span>
                                <span>{{ __('production_bench.production.'.$readinessLabel) }}{{ $completionReadiness[$readinessKey]['message'] ? ': '.$completionReadiness[$readinessKey]['message'] : '' }}</span>
                            </li>
                        @endforeach
                    </ul>
                </section>

                <section id="completion-section" aria-labelledby="completion-heading" class="sk-card space-y-4 p-5 sm:p-6">
                    <div>
                        <h2 id="completion-heading" class="text-xl font-semibold text-[var(--color-ink-strong)]">{{ __('production_bench.production.complete_title') }} <x-contextual-help.trigger topic="production.completion" :topics="$contextualHelp['topics']" /></h2>
                        <p class="mt-1 text-sm text-[var(--color-ink-soft)]">{{ __('production_bench.production.complete_help') }}</p>
                    </div>
                    @error('production') <p role="alert" class="rounded-xl bg-[var(--color-danger-soft)] px-4 py-3 text-sm text-[var(--color-danger-strong)]">{{ $message }}</p> @enderror
                    <div class="grid gap-4 sm:grid-cols-2">
                        @if ($production->production_output_type === null)
                            <label class="block text-sm"><span class="font-medium">{{ __('production_bench.production.output_kind') }}</span><select wire:ignore :value="value('completion', 'outputMode')" @input="field('completion', 'outputMode', $event.target.value)" :disabled="!canWrite || @js($mutationLocked)" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-input mt-1 w-full"><option value="units">{{ __('production_bench.production.output_units') }}</option><option value="intermediate">{{ __('production_bench.production.output_intermediate') }}</option></select></label>
                        @elseif ($production->package_later)
                            <div class="block text-sm"><span class="font-medium">{{ __('production_bench.production.output_kind') }}</span><p class="mt-1 sk-input bg-[var(--color-panel-muted)]">{{ __('production_bench.packaging.bulk_output') }}</p></div>
                        @else
                            <div class="block text-sm"><span class="font-medium">{{ __('production_bench.production.output_kind') }}</span><p class="mt-1 sk-input bg-[var(--color-panel-muted)]">{{ $production->production_output_type->value === 'manufactured_ingredient' ? __('production_bench.production.output_intermediate').' · '.$production->outputIngredient?->display_name : __('production_bench.production.output_units') }}</p></div>
                        @endif
                        <label class="block text-sm"><span class="font-medium">{{ __($production->package_later ? 'production_bench.packaging.bulk_grams' : 'production_bench.production.output_quantity') }}</span><input type="number" inputmode="decimal" min="0" step="any" wire:ignore :value="value('completion', 'actualOutputQuantity')" @input="field('completion', 'actualOutputQuantity', $event.target.value)" :disabled="!canWrite || @js($mutationLocked)" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-input mt-1 w-full font-mono"></label>
                        @if ($production->production_output_type === null)
                            <label data-production-intermediate-ingredient x-cloak x-show="value('completion', 'outputMode') === 'intermediate'" class="block text-sm"><span class="font-medium">{{ __('production_bench.production.output_intermediate_ingredient') }}</span><select wire:ignore :value="value('completion', 'outputIngredientId')" @input="field('completion', 'outputIngredientId', $event.target.value)" :disabled="!canWrite || @js($mutationLocked)" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-input mt-1 w-full"><option value="">{{ __('production_bench.production.choose_intermediate') }}</option>@foreach ($intermediateIngredients as $ingredient)<option value="{{ $ingredient->id }}">{{ $ingredient->display_name }}</option>@endforeach</select></label>
                        @endif
                        {{ $this->completionDatesForm->getComponent('manufactureDate') }}
                        {{ $this->completionDatesForm->getComponent('estimatedReadyOn') }}
                    </div>
                    @error('actual_output_quantity') <p role="alert" class="text-sm text-[var(--color-danger-strong)]">{{ $message }}</p> @enderror
                    @error('manufacture_date') <p role="alert" class="text-sm text-[var(--color-danger-strong)]">{{ $message }}</p> @enderror
                    @error('estimated_ready_on') <p role="alert" class="text-sm text-[var(--color-danger-strong)]">{{ $message }}</p> @enderror
                    @error('output_ingredient_id') <p role="alert" class="text-sm text-[var(--color-danger-strong)]">{{ $message }}</p> @enderror
                    <div class="flex justify-end"><button type="button" @click="runCommand('complete', [], 'completion', @js(__('production_bench.production.complete_confirm')))"   :disabled="!canWrite || busy || @js($mutationLocked)" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-btn sk-btn-primary">{{ __('production_bench.production.complete') }}</button></div>
                </section>

                <section aria-labelledby="abort-heading" class="sk-card space-y-4 p-5 sm:p-6">
                    <div><h2 id="abort-heading" class="text-xl font-semibold text-[var(--color-ink-strong)]">{{ __('production_bench.production.abort_title') }} <x-contextual-help.trigger topic="production.cancel_abort" :topics="$contextualHelp['topics']" /></h2><p class="mt-1 text-sm text-[var(--color-ink-soft)]">{{ __('production_bench.production.abort_help') }}</p></div>
                    <label class="block text-sm"><span class="font-medium">{{ __('production_bench.production.abort_reason') }}</span><textarea wire:ignore :value="value('abort', 'abortReason')" @input="field('abort', 'abortReason', $event.target.value)" rows="2" maxlength="2000" required :disabled="!canWrite || @js($mutationLocked)" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-input mt-1 w-full"></textarea></label>
                    @error('abort_reason') <p role="alert" class="text-sm text-[var(--color-danger-strong)]">{{ $message }}</p> @enderror
                    <div class="flex justify-end"><button type="button" @click="runCommand('abort', [], 'abort', @js(__('production_bench.production.abort_confirm')))"   :disabled="!canWrite || busy || @js($mutationLocked)" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-btn sk-btn-danger">{{ __('production_bench.production.abort') }}</button></div>
                </section>
            @endif

            @if ($production->outputLot !== null)
                <section id="output-lot-section" aria-labelledby="output-lot-heading" class="sk-card overflow-hidden">
                    <div class="border-b border-[var(--color-line)] p-5 sm:p-6">
                        <div class="flex flex-wrap items-center justify-between gap-2"><h2 id="output-lot-heading" class="text-xl font-semibold text-[var(--color-ink-strong)]">{{ __('production_bench.production.output_lot') }} <x-contextual-help.trigger topic="production.output_lot" :topics="$contextualHelp['topics']" /></h2><span class="font-mono text-sm font-semibold text-[var(--color-ink-strong)]">{{ $production->outputLot->internal_lot_code }}</span></div>
                        <p class="mt-1 text-sm text-[var(--color-ink-soft)]">{{ $production->outputLot->subjectName() }} · {{ $production->outputLot->status->value === 'quarantined' ? __('production_bench.production.output_awaiting_release') : __('production_bench.production.output_released_label') }}@if ($production->outputLot->estimated_ready_on) · {{ __('production_bench.production.output_estimated_ready', ['date' => $production->outputLot->estimated_ready_on->format('Y-m-d')]) }} @endif</p>
                        @if ($output['actual'] !== null)
                            <div class="mt-4 grid gap-3 border-t border-[var(--color-line)] pt-4 text-sm sm:grid-cols-4">
                                <div><p class="text-xs uppercase tracking-wide text-[var(--color-ink-muted)]">{{ __('production_bench.production.output_planned') }}</p><p class="mt-1 font-mono tabular-nums text-[var(--color-ink-strong)]">{{ $output['planned'] }} {{ $output['unit'] }}</p></div>
                                <div><p class="text-xs uppercase tracking-wide text-[var(--color-ink-muted)]">{{ __('production_bench.production.output_actual') }}</p><p class="mt-1 font-mono tabular-nums text-[var(--color-ink-strong)]">{{ $output['actual'] }} {{ $output['unit'] }}</p></div>
                                <div><p class="text-xs uppercase tracking-wide text-[var(--color-ink-muted)]">{{ __('production_bench.production.output_variance') }}</p><p class="mt-1 font-mono tabular-nums text-[var(--color-ink-strong)]">{{ $output['variance'] }} {{ $output['unit'] }}</p></div>
                                <div><p class="text-xs uppercase tracking-wide text-[var(--color-ink-muted)]">{{ __('production_bench.production.output_variance_percentage') }}</p><p class="mt-1 font-mono tabular-nums text-[var(--color-ink-strong)]">{{ $output['variance_percentage'] !== null ? $output['variance_percentage'].'%' : '—' }}</p></div>
                            </div>
                        @endif
                    </div>
                    @error('output') <p role="alert" class="border-b border-[var(--color-line)] px-5 py-3 text-sm text-[var(--color-danger-strong)] sm:px-6">{{ $message }}</p> @enderror
                    @if ($production->outputLot->status->value === 'quarantined')
                        <div class="space-y-2 p-5 sm:p-6">
                            <p class="text-sm text-[var(--color-ink-soft)]">{{ __('production_bench.production.output_release_help') }}</p>
                            @if (! $release['ready'])
                                <ul class="list-disc space-y-1 pl-5 text-xs text-[var(--color-warning-strong)]">
                                    @if (! $release['ready_date_reached']) <li>{{ __('production_bench.production.release_early_warning', ['date' => $release['estimated_ready_on']]) }}</li> @endif
                                    @if (! $release['tasks_complete']) <li>{{ __('production_bench.production.release_tasks_incomplete', ['count' => count($release['incomplete_tasks'])]) }}</li> @endif
                                </ul>
                            @endif
                        </div>
                    @endif
                    @php($issuablePackedLots = $production->packagedLots->filter(fn ($lot) => $lot->packed_balance > 0 && $lot->status === \App\Enums\StockLotStatus::Released))
                    @if ($production->outputLot->status === \App\Enums\StockLotStatus::Released || $issuablePackedLots->isNotEmpty())
                        <div class="space-y-4 p-5 sm:p-6">
                            <div class="grid gap-4 sm:grid-cols-4">
                                @if ($production->package_later && $issuablePackedLots->isNotEmpty())
                                    <label class="block text-sm sm:col-span-4">
                                        <span class="font-medium">{{ __('production_bench.production.output_lot') }}</span>
                                        <select :value="value('issue', 'issueLotId')" @input="field('issue', 'issueLotId', $event.target.value); if (!$event.target.value && value('issue', 'issueKind') === 'shipment') field('issue', 'issueKind', 'damaged')" :disabled="!canWrite || busy || @js($mutationLocked)" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-input mt-1 w-full">
                                            <option value="" @disabled($production->outputLot->status !== \App\Enums\StockLotStatus::Released)>{{ $production->outputLot->internal_lot_code }} · {{ __('production_bench.packaging.bulk_output') }}</option>
                                            @foreach ($issuablePackedLots as $lot)
                                                <option value="{{ $lot->id }}">{{ $lot->internal_lot_code }} · {{ $lot->product_size_label_snapshot }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                @endif
                                <label class="block text-sm"><span class="font-medium">{{ __('production_bench.production.issue_kind') }}</span><select wire:ignore :value="value('issue', 'issueKind')" @input="field('issue', 'issueKind', $event.target.value)" :disabled="!canWrite || @js($mutationLocked)" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-input mt-1 w-full"><option value="shipment" :disabled="@js($production->package_later) && !value('issue', 'issueLotId')">{{ __('production_bench.production.issue_shipment') }}</option><option value="sample">{{ __('production_bench.production.issue_sample') }}</option><option value="damaged">{{ __('production_bench.production.issue_damaged') }}</option><option value="internal_use">{{ __('production_bench.production.issue_internal_use') }}</option></select></label>
                                <label class="block text-sm"><span class="font-medium">{{ __('production_bench.production.issue_quantity') }}</span><input type="number" inputmode="decimal" min="0" step="any" wire:ignore :value="value('issue', 'issueQuantity')" @input="field('issue', 'issueQuantity', $event.target.value)" :disabled="!canWrite || @js($mutationLocked)" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-input mt-1 w-full font-mono"></label>
                                <label class="block text-sm sm:col-span-2"><span class="font-medium">{{ __('production_bench.production.issue_note') }}</span><input type="text" wire:ignore :value="value('issue', 'issueNote')" @input="field('issue', 'issueNote', $event.target.value)" :disabled="!canWrite || @js($mutationLocked)" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-input mt-1 w-full"></label>
                            </div>
                            <div class="flex justify-end"><button type="button" @click="runCommand('issueFinishedGoods', [], 'issue')"  :disabled="!canWrite || busy || @js($mutationLocked)" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-btn sk-btn-primary">{{ __('production_bench.production.issue') }}</button></div>
                        </div>
                    @endif
                </section>
            @endif

            @if ($production->package_later && $production->outputLot !== null)
                @include('livewire.production-bench.production.package-bulk')
            @endif

            <section aria-labelledby="tasks-detail-heading" class="sk-card overflow-hidden">
                <div class="border-b border-[var(--color-line)] p-5 sm:p-6"><h2 id="tasks-detail-heading" class="text-xl font-semibold text-[var(--color-ink-strong)]">{{ __('production_bench.production.tasks') }} <x-contextual-help.trigger topic="production.tasks" :topics="$contextualHelp['topics']" /></h2></div>
                @error('task_task') <div role="alert" class="border-b border-[var(--color-line)] px-5 py-3 text-sm text-[var(--color-danger-strong)] sm:px-6">{{ $message }}</div> @enderror
                <div class="divide-y divide-[var(--color-line)]">
                    @forelse ($production->tasks as $task)
                        <div data-testid="production-task-row" class="space-y-3 px-5 py-4 sm:px-6">
                            <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                                <p class="font-medium text-[var(--color-ink-strong)]">{{ $task->name_snapshot }}</p>
                                @if ($task->completed_at) <span class="text-xs text-[var(--color-success-strong)]">{{ __('production_bench.production.completed_task') }}</span> @endif
                            </div>
                            <div data-testid="production-task-controls" class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_12rem_auto] xl:items-end">
                                <label class="min-w-0 space-y-1 text-sm">
                                    <span class="block font-medium text-[var(--color-ink-soft)]">{{ __('production_bench.production.choose_department') }}</span>
                                    <select aria-label="{{ __('production_bench.production.choose_department') }}" @change="runCommand('assignTaskDepartment', [{{ $task->id }}, $event.target.value], null)" class="sk-input min-h-11 w-full text-sm" :disabled="!canWrite || busy || @js($mutationLocked || in_array($production->status->value, ['completed', 'cancelled', 'aborted'], true))" @disabled(! $editingOwnsLease || $mutationLocked)><option value="">{{ __('production_bench.production.unassigned') }}</option>@foreach ($departments as $department)<option value="{{ $department->id }}" @selected($task->department_id === $department->id)>{{ $department->name }}</option>@endforeach</select>
                                </label>
                                <label class="min-w-0 space-y-1 text-sm">
                                    <span class="block font-medium text-[var(--color-ink-soft)]">{{ __('production_bench.production.choose_employee') }}</span>
                                    <select aria-label="{{ __('production_bench.production.choose_employee') }}" @change="runCommand('assignTask', [{{ $task->id }}, $event.target.value], null)" class="sk-input min-h-11 w-full text-sm" :disabled="!canWrite || busy || @js($mutationLocked || in_array($production->status->value, ['completed', 'cancelled', 'aborted'], true))" @disabled(! $editingOwnsLease || $mutationLocked)><option value="">{{ __('production_bench.production.unassigned') }}</option>@foreach ($employees as $employee)<option value="{{ $employee->id }}" @selected($task->employee_id === $employee->id)>{{ $employee->first_name }} {{ $employee->last_name }}</option>@endforeach</select>
                                </label>
                                <div class="min-w-0 space-y-1 text-sm">
                                    <span class="block font-medium text-[var(--color-ink-soft)]">{{ __('production_bench.production.task_date') }}</span>
                                    <div class="flex min-h-11 items-center [&>div]:w-full">
                                        @if ($task->completed_at === null && ! in_array($production->status->value, ['in_production', 'completed', 'cancelled', 'aborted'], true))
                                            {{ $this->taskDatesForm->getComponent("task_date_{$task->id}") }}
                                        @else
                                            <p class="font-mono tabular-nums text-[var(--color-ink-strong)]">{{ $task->scheduled_for->format('Y-m-d') }}</p>
                                        @endif
                                    </div>
                                </div>
                                @if (! in_array($production->status->value, ['cancelled', 'aborted'], true))
                                    <button type="button" @click="runCommand('toggleTask', [{{ $task->id }}], null)"  :disabled="!canWrite || busy || @js($mutationLocked)" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-btn sk-btn-outline min-h-11 self-end text-sm xl:whitespace-nowrap">{{ $task->completed_at ? __('production_bench.production.reopen_task') : __('production_bench.production.mark_complete') }}</button>
                                @endif
                            </div>
                        </div>
                    @empty
                        <p class="p-8 text-center text-sm text-[var(--color-ink-soft)]">{{ __('production_bench.production.no_tasks') }}</p>
                    @endforelse
                </div>
            </section>

            <section aria-labelledby="journal-heading" class="sk-card overflow-hidden">
                <div class="border-b border-[var(--color-line)] p-5 sm:p-6"><h2 id="journal-heading" class="text-xl font-semibold text-[var(--color-ink-strong)]">{{ __('production_bench.production.journal') }} <x-contextual-help.trigger topic="production.journal" :topics="$contextualHelp['topics']" /></h2></div>
                <div class="divide-y divide-[var(--color-line)]">
                    @forelse ($production->journalEntries as $entry)
                        <div class="px-5 py-4 sm:px-6"><p class="whitespace-pre-line text-sm text-[var(--color-ink-strong)]">{{ $entry->body }}</p><p class="mt-2 text-xs text-[var(--color-ink-soft)]">{{ $entry->created_at?->format('Y-m-d H:i') }} · {{ $entry->createdBy?->name ?? __('production_bench.production.journal_unknown_author') }}</p></div>
                    @empty
                        <p class="p-8 text-center text-sm text-[var(--color-ink-soft)]">{{ __('production_bench.production.journal_empty') }}</p>
                    @endforelse
                </div>
                @if ($production->documents->isNotEmpty())
                    <ul class="divide-y divide-[var(--color-line)] border-t border-[var(--color-line)]">
                        @foreach ($production->documents as $document)
                            <li class="flex flex-col gap-2 px-5 py-3 text-sm sm:flex-row sm:items-center sm:justify-between sm:px-6">
                                <div class="min-w-0">
                                    <a href="{{ route('media.download', $document->mediaAsset) }}" class="break-all font-medium text-[var(--color-accent-strong)] hover:underline">{{ $document->mediaAsset->original_filename }}</a>
                                    @if ($document->note)<p class="mt-0.5 text-xs text-[var(--color-ink-soft)]">{{ $document->note }}</p>@endif
                                </div>
                                @if ($canDetachDocuments)
                                    <button type="button" @click="runCommand('detachJournalDocument', [{{ $document->id }}], null, @js(__('production_bench.production.journal_document_detach_confirm')))" :disabled="!canWrite || busy" @disabled(! $editingOwnsLease || $mutationLocked) class="shrink-0 self-start text-xs font-medium text-[var(--color-danger-strong)] hover:underline">{{ __('production_bench.production.journal_document_detach') }}</button>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
                @if ($canMutate && ! in_array($production->status->value, ['completed', 'aborted', 'cancelled'], true))
                    <form @submit.prevent="runCommand('attachJournalDocument', [], 'document')" class="space-y-3 border-t border-[var(--color-line)] p-5 sm:p-6">
                        <label class="block text-sm">
                            <span class="font-medium">{{ __('production_bench.production.journal_document') }}</span>
                            <input type="file" data-production-document-input wire:model="journalDocumentUpload" x-on:livewire-upload-start="uploadStarted()" x-on:livewire-upload-finish="uploadFinished()" x-on:livewire-upload-error="uploadErrored()" x-on:livewire-upload-cancel="uploadCancelled()" :disabled="!canWrite || busy || uploading" @disabled(! $editingOwnsLease || $mutationLocked) accept=".pdf,.jpg,.jpeg,.png,.webp,.heic,.heif" class="sk-input mt-1 w-full file:mr-4 file:rounded-lg file:border-0 file:bg-[var(--color-field-muted)] file:px-3 file:py-2 file:text-sm file:font-medium file:text-[var(--color-ink)]" />
                            <span class="mt-1 block text-xs leading-5 text-[var(--color-ink-soft)]">{{ __('media_library.picker.document_upload_requirements', ['formats' => 'PDF, JPG, PNG, WebP, HEIC, HEIF', 'max' => (int) ceil(config('media.asset_uploads.max_size_kb', 10240) / 1024), 'pdfMax' => config('media.asset_uploads.pdf.max_size_kb', 180)]) }}</span>
                            @error('journalDocumentUpload')<span x-cloak x-show="documentErrors.length || uploadFailed" class="mt-1 block text-xs text-[var(--color-danger-strong)]">{{ $message }}</span>@enderror
                        </label>
                        <label class="block text-sm">
                            <span class="font-medium">{{ __('production_bench.production.journal_document_note') }}</span>
                            <textarea wire:ignore :value="value('document', 'journalDocumentNote')" @input="field('document', 'journalDocumentNote', $event.target.value)" rows="2" maxlength="1000" :disabled="!canWrite" @disabled(! $editingOwnsLease) class="sk-input mt-1 w-full"></textarea>
                        </label>
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div data-production-upload-state aria-live="polite" class="text-sm text-[var(--color-ink-soft)]">
                                <span x-cloak x-show="uploading">{{ __('production_bench.production.uploading') }}</span>
                                <span x-cloak x-show="!uploading && !uploadFailed && !attaching && !documentAttached && !documentErrors.length && $wire.journalDocumentUpload">{{ __('production_bench.production.upload_ready') }}</span>
                                <span x-cloak x-show="attaching">{{ __('production_bench.production.attaching') }}</span>
                                <span data-production-document-attached x-cloak x-show="documentAttached" class="text-[var(--color-success-strong)]">{{ __('production_bench.production.journal_document_attached') }}</span>
                                <p data-production-document-errors x-cloak x-show="documentErrors.length" role="alert" x-text="documentErrors.join(' ')" class="text-[var(--color-danger-strong)]"></p>
                                <span x-cloak x-show="uploadFailed" class="text-[var(--color-danger-strong)]">{{ __('production_bench.production.upload_failed') }}</span>
                            </div>
                            <div class="flex items-center gap-2">
                                <button type="button" data-production-clear-document x-cloak x-show="uploadedDocument || uploadFailed || documentErrors.length" @click="clearDocument()" :disabled="busy || uploading" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-btn sk-btn-ghost">{{ __('production_bench.common.clear') }}</button>
                                <button type="submit" data-production-attach-document :disabled="!canAttach" @disabled(! $editingOwnsLease) class="sk-btn sk-btn-primary">{{ __('production_bench.production.journal_document_attach') }}</button>
                            </div>
                        </div>
                    </form>
                @endif
                @if (! $mutationLocked && ! in_array($production->status->value, ['completed', 'aborted', 'cancelled'], true))
                    <div class="space-y-3 border-t border-[var(--color-line)] p-5 sm:p-6">
                        <textarea wire:ignore :value="value('journal', 'journalBody')" @input="field('journal', 'journalBody', $event.target.value)" rows="3" maxlength="20000" :disabled="!canWrite || @js($mutationLocked)" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-input mt-1 w-full" placeholder="{{ __('production_bench.production.journal_placeholder') }}"></textarea>
                        <div class="flex justify-end"><button type="button" @click="runCommand('saveJournalEntry', [], 'journal')"  :disabled="!canWrite || busy || @js($mutationLocked)" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-btn sk-btn-primary">{{ __('production_bench.production.journal_add') }}</button></div>
                    </div>
                @endif
            </section>

            @if (in_array($production->status->value, ['draft', 'scheduled', 'reserved'], true))
                <section aria-labelledby="cancel-production-heading" class="sk-card space-y-4 p-5 sm:p-6">
                    <div><h2 id="cancel-production-heading" class="text-xl font-semibold text-[var(--color-ink-strong)]">{{ __('production_bench.production.cancel') }} <x-contextual-help.trigger topic="production.cancel_abort" :topics="$contextualHelp['topics']" /></h2><p class="mt-1 text-sm text-[var(--color-ink-soft)]">{{ __('production_bench.production.cancel_help') }}</p></div>
                    <form @submit.prevent="runCommand('cancel', [], 'cancellation')" class="space-y-3"><label class="block text-sm"><span class="font-medium">{{ __('production_bench.production.cancel_reason') }}</span><textarea wire:ignore :value="value('cancellation', 'cancellationReason')" @input="field('cancellation', 'cancellationReason', $event.target.value)" rows="2" required :disabled="!canWrite || @js($mutationLocked)" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-input mt-1 w-full"></textarea>@error('cancellationReason')<span class="mt-1 block text-xs text-[var(--color-danger-strong)]">{{ $message }}</span>@enderror</label><button type="submit"  :disabled="!canWrite || busy || @js($mutationLocked)" @disabled(! $editingOwnsLease || $mutationLocked) class="sk-btn sk-btn-danger">{{ __('production_bench.production.cancel') }}</button></form>
                </section>
            @endif
        </div>
    @endif
</x-production-bench.page>
