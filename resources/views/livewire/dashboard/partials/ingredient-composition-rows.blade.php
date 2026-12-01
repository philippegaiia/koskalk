@php
    $editor = $this;
    $componentRows = is_array($editor->data['components'] ?? null) ? $editor->data['components'] : [];
    $ingredientOptions = $editor->componentIngredientOptions();
    $componentOptions = collect($ingredientOptions)
        ->map(fn (array $option, int|string $id): array => [
            'id' => (int) $id,
            'label' => $option['name'],
            'description' => filled($option['inci_name']) ? \App\Support\InciName::display($option['inci_name']) : null,
            'searchText' => $option['name'].' '.($option['inci_name'] ?? ''),
            'badge' => $option['soap_chemistry'] === null ? null : __('ingredients.editor.composition.sap_'.$option['soap_chemistry']),
            'badgeTone' => $option['soap_chemistry'],
        ])
        ->values()
        ->all();
    $total = $editor->componentPercentageTotal();
    $numberLocale = auth()->user()?->number_locale;
    $formattedTotal = \App\Support\NumberLocale::formatDecimal($total, 2, $numberLocale);
    $isBalanced = round(abs($total - 100.0), 12) <= 0.01;
    if ($isBalanced) {
        $totalStatus = __('ingredients.editor.composition.total_complete');
    } elseif ($total < 100.0) {
        $totalStatus = __('ingredients.editor.composition.total_add', [
            'remaining' => \App\Support\NumberLocale::formatDecimal(100.0 - $total, 2, $numberLocale),
        ]);
    } else {
        $totalStatus = __('ingredients.editor.composition.total_remove', [
            'excess' => \App\Support\NumberLocale::formatDecimal($total - 100.0, 2, $numberLocale),
        ]);
    }
@endphp

<section
    class="overflow-visible sk-card"
    aria-labelledby="composition-heading"
    x-data
    x-on:ingredient-composition-added.window="$nextTick(() => document.getElementById($event.detail.targetId)?.focus())"
    x-on:ingredient-composition-removed.window="$nextTick(() => document.getElementById($event.detail.targetId)?.focus())"
>
    <div class="flex flex-col gap-4 border-b border-[var(--color-line)] px-5 py-5 sm:flex-row sm:items-center sm:justify-between sm:px-6">
        <div>
            <h3 id="composition-heading" class="text-lg font-semibold text-[var(--color-ink-strong)]">{{ __('ingredients.editor.composition.section') }} <x-contextual-help.trigger topic="ingredients.composition" :topics="$editor->contextualHelp['topics']" /></h3>
            <p class="mt-1 max-w-2xl text-sm text-[var(--color-ink-soft)]">{{ __('ingredients.editor.composition.description') }}</p>
        </div>
        <p role="status" aria-live="polite" class="shrink-0 rounded-full bg-[var(--color-field-muted)] px-3 py-1.5 text-sm">
            <span class="text-[var(--color-ink-soft)]">{{ __('ingredients.editor.composition.total') }} </span>
            <span class="numeric font-medium" style="color: {{ $isBalanced ? 'var(--color-success-strong)' : 'var(--color-danger-strong)' }}">{{ $formattedTotal }}%</span>
            <span class="ml-1 text-xs font-medium" style="color: {{ $isBalanced ? 'var(--color-success-strong)' : 'var(--color-danger-strong)' }}">{{ $totalStatus }}</span>
        </p>
    </div>

    <div class="space-y-5 px-5 py-5 sm:px-6">
        <div
            class="space-y-3"
            x-data="{ creating: false }"
            x-on:component-created.window="creating = false"
        >
            <div class="flex flex-col gap-3 sm:flex-row sm:items-start">
                <div class="w-full max-w-2xl" x-on:search-combobox-selected="$wire.addComponent($event.detail.id)">
                    <x-search-combobox
                        id="composition-ingredient-search"
                        :label="__('ingredients.editor.composition.search_label')"
                        :options="$componentOptions"
                        :placeholder="__('ingredients.editor.composition.search_placeholder')"
                        :action-label="__('ingredients.editor.composition.add')"
                        :empty-message="__('ingredients.editor.composition.no_matches')"
                        :retain-selection="false"
                        option-added-event="component-created"
                        option-added-id-key="ingredientId"
                        option-added-label-key="ingredientLabel"
                    />
                </div>
                <button
                    type="button"
                    @click="creating = true; $wire.set('quickComponentName', document.getElementById('composition-ingredient-search')?.value ?? ''); $nextTick(() => $refs.quickComponentName.focus())"
                    class="sk-combobox-button shrink-0 rounded-md px-1 py-3 text-sm font-medium text-[var(--color-accent-strong)] underline"
                >
                    {{ __('ingredients.editor.composition.create_new') }}
                </button>
            </div>

            <div x-cloak x-show="creating" class="sk-inset max-w-2xl space-y-4 p-4">
                <div>
                    <p class="font-medium text-[var(--color-ink-strong)]">{{ __('ingredients.editor.composition.quick_heading') }}</p>
                    <p class="mt-1 text-sm text-[var(--color-ink-soft)]">{{ __('ingredients.editor.composition.quick_description', ['workspace' => $editor->quickComponentWorkspaceLabel()]) }}</p>
                </div>
                @error('plan')
                    <p role="alert" class="rounded-lg border border-[var(--color-danger-soft)] bg-[var(--color-danger-soft)] px-3 py-2 text-sm text-[var(--color-danger-strong)]">{{ $message }}</p>
                @enderror
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="quick-component-name" class="sk-eyebrow block">{{ __('ingredients.editor.composition.name') }}</label>
                        <input
                            x-ref="quickComponentName"
                            id="quick-component-name"
                            type="text"
                            maxlength="255"
                            wire:model="quickComponentName"
                            class="sk-input mt-1"
                            aria-invalid="{{ $errors->has('quickComponentName') ? 'true' : 'false' }}"
                            @if ($errors->has('quickComponentName')) aria-describedby="quick-component-name-error" @endif
                        />
                        @error('quickComponentName')
                            <p id="quick-component-name-error" role="alert" class="mt-1 text-xs text-[var(--color-danger-strong)]">{{ $message }}</p>
                        @enderror
                    </div>
                    <div>
                        <label for="quick-component-category" class="sk-eyebrow block">{{ __('ingredients.editor.composition.category') }}</label>
                        <select
                            id="quick-component-category"
                            wire:model="quickComponentCategory"
                            class="sk-input mt-1"
                            aria-invalid="{{ $errors->has('quickComponentCategory') ? 'true' : 'false' }}"
                            @if ($errors->has('quickComponentCategory')) aria-describedby="quick-component-category-error" @endif
                        >
                            <option value="">{{ __('ingredients.editor.composition.choose_category') }}</option>
                            @foreach (\App\Enums\IngredientCategory::workspaceAuthorableOptions() as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        @error('quickComponentCategory')
                            <p id="quick-component-category-error" role="alert" class="mt-1 text-xs text-[var(--color-danger-strong)]">{{ $message }}</p>
                        @enderror
                    </div>
                </div>
                <div class="flex flex-wrap justify-end gap-2">
                    <button
                        type="button"
                        @click="creating = false; $wire.set('quickComponentName', ''); $wire.set('quickComponentCategory', null)"
                        class="sk-btn sk-combobox-button"
                    >
                        {{ __('ingredients.editor.composition.cancel') }}
                    </button>
                    <button
                        type="button"
                        wire:click="createAndAddComponent"
                        wire:loading.attr="disabled"
                        wire:target="createAndAddComponent"
                        class="sk-btn sk-btn-primary"
                    >
                        {{ __('ingredients.editor.composition.create_and_add') }}
                    </button>
                </div>
            </div>
        </div>

        @error('data.components')
            <p role="alert" class="rounded-lg border border-[var(--color-danger-soft)] bg-[var(--color-danger-soft)] px-3 py-2 text-sm text-[var(--color-danger-strong)]">{{ $message }}</p>
        @enderror

        @if (count($componentRows) === 0)
            <div class="rounded-lg border border-dashed border-[var(--color-line)] bg-[var(--color-field-muted)] px-4 py-5 text-sm text-[var(--color-ink-soft)]">
                <p class="font-medium text-[var(--color-ink-strong)]">{{ __('ingredients.editor.composition.empty_heading') }}</p>
                <p class="mt-1">{{ __('ingredients.editor.composition.empty_description') }}</p>
            </div>
        @else
            <div class="overflow-hidden rounded-lg border border-[var(--color-line)]" aria-label="{{ __('ingredients.editor.composition.list_label') }}">
                <div class="hidden text-sm lg:grid lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_9rem_3.5rem] lg:gap-px lg:bg-[var(--color-line)]" aria-hidden="true">
                    <div class="bg-[var(--color-field-muted)] px-4 py-3 font-medium text-[var(--color-ink-strong)]">{{ __('ingredients.editor.composition.ingredient') }}</div>
                    <div class="bg-[var(--color-field-muted)] px-4 py-3 font-medium text-[var(--color-ink-strong)]">{{ __('ingredients.editor.reference.inci') }}</div>
                    <div class="bg-[var(--color-field-muted)] px-4 py-3 font-medium text-[var(--color-ink-strong)]">{{ __('ingredients.editor.composition.percentage') }}</div>
                    <div class="bg-[var(--color-field-muted)]"></div>
                </div>
                <div class="divide-y divide-[var(--color-line)] bg-white">
                    @foreach ($componentRows as $index => $row)
                        @php($component = $ingredientOptions[(int) ($row['component_ingredient_id'] ?? 0)] ?? null)
                        @php($componentLabel = $component['name'] ?? __('ingredients.editor.composition.unavailable'))
                        @php($shareField = 'data.components.'.$index.'.percentage_in_parent')
                        <div class="grid grid-cols-1 gap-3 bg-white p-3 text-sm lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_9rem_3.5rem] lg:gap-px lg:bg-[var(--color-line)] lg:p-0" wire:key="composition-row-{{ $index }}">
                            <div class="flex flex-wrap items-center gap-x-2 gap-y-1 bg-white lg:px-4 lg:py-3">
                                <p class="min-w-0 break-words font-medium text-[var(--color-ink-strong)]">{{ $componentLabel }}</p>
                                @if (($component['soap_chemistry'] ?? null) !== null)
                                    <span
                                        data-sap-status="{{ $component['soap_chemistry'] }}"
                                        title="{{ __('ingredients.editor.composition.sap_'.$component['soap_chemistry'].'_help') }}"
                                        @class([
                                            'shrink-0 rounded-full border px-2 py-0.5 text-xs font-medium',
                                            'border-[var(--color-success-soft)] bg-[var(--color-success-soft)] text-[var(--color-success-strong)]' => $component['soap_chemistry'] === 'verified',
                                            'border-[var(--color-warning-soft)] bg-[var(--color-warning-soft)] text-[var(--color-warning-strong)]' => $component['soap_chemistry'] === 'unavailable',
                                        ])
                                    >{{ __('ingredients.editor.composition.sap_'.$component['soap_chemistry']) }}<span class="sr-only">: {{ __('ingredients.editor.composition.sap_'.$component['soap_chemistry'].'_help') }}</span></span>
                                @endif
                            </div>
                            <div class="min-w-0 bg-white lg:px-4 lg:py-3">
                                <p class="sk-eyebrow lg:sr-only">{{ __('ingredients.editor.reference.inci') }}</p>
                                <p class="break-words text-[var(--color-ink-soft)]">{{ filled($component['inci_name'] ?? null) ? \App\Support\InciName::display($component['inci_name']) : __('ingredients.editor.common.not_available') }}</p>
                            </div>
                            <div class="flex flex-col gap-2 bg-white lg:px-3 lg:py-3">
                                <label for="composition-share-{{ $index }}" class="sk-eyebrow lg:sr-only">{{ __('ingredients.editor.composition.percentage_for', ['ingredient' => $componentLabel]) }}</label>
                                <div class="relative">
                                    <input id="composition-share-{{ $index }}" type="text" inputmode="decimal" wire:model.live.debounce.300ms="data.components.{{ $index }}.percentage_in_parent" aria-label="{{ __('ingredients.editor.composition.percentage_for', ['ingredient' => $componentLabel]) }}" aria-invalid="{{ $errors->has($shareField) ? 'true' : 'false' }}" @if ($errors->has($shareField)) aria-describedby="composition-share-{{ $index }}-error" @endif class="numeric w-full rounded-xl border border-[var(--color-line)] bg-[var(--color-field)] px-3 py-2 pr-9 text-right text-sm text-[var(--color-ink-strong)] transition" @error($shareField) style="border-color: var(--color-danger)" @enderror />
                                    <span class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-sm text-[var(--color-ink-soft)]">%</span>
                                </div>
                                @error($shareField)
                                    <p id="composition-share-{{ $index }}-error" role="alert" class="text-xs text-[var(--color-danger-strong)]">{{ $message }}</p>
                                @enderror
                            </div>
                            <div class="flex items-center justify-end bg-white lg:px-4 lg:py-3">
                                <button type="button" wire:click="removeComponentRow({{ $index }})" class="grid size-10 place-items-center rounded-md text-base text-[var(--color-ink-soft)] transition hover:bg-[var(--color-danger-soft)] hover:text-[var(--color-danger-strong)]" aria-label="{{ __('ingredients.editor.composition.remove', ['ingredient' => $componentLabel]) }}">×</button>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif

        <div class="border-t border-[var(--color-line)] pt-5">
            <label for="composition-source-notes" class="sk-eyebrow block">{{ __('ingredients.editor.composition.source') }}</label>
            <textarea id="composition-source-notes" wire:model="data.composition_source_notes" rows="2" class="sk-input mt-1 w-full" placeholder="{{ __('ingredients.editor.composition.source_placeholder') }}"></textarea>
        </div>
    </div>
</section>
