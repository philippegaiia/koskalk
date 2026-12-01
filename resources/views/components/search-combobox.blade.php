@props([
    'id',
    'label',
    'options' => [],
    'placeholder' => 'Search',
    'actionLabel' => 'Select',
    'emptyMessage' => 'No matching items',
    'selectedId' => null,
    'selectedLabel' => null,
    'retainSelection' => true,
    'allowEmpty' => true,
    'disabled' => false,
    'inlineOptions' => false,
    'floatingOptions' => false,
    'wrapLabels' => false,
    'optionAddedEvent' => null,
    'optionAddedIdKey' => 'id',
    'optionAddedLabelKey' => 'label',
])

<div
    {{ $attributes->merge(['class' => 'relative w-full']) }}
    data-search-combobox="{{ $id }}"
    x-data="searchCombobox({
        options: @js($options),
        id: @js($id),
        selectedId: @js($selectedId),
        selectedLabel: @js($selectedLabel),
        retainSelection: @js($retainSelection),
        allowEmpty: @js($allowEmpty),
        floatingOptions: @js($floatingOptions && ! $inlineOptions),
    })"
    @if ($optionAddedEvent) x-on:{{ $optionAddedEvent }}.window="registerOption($event.detail, @js($optionAddedIdKey), @js($optionAddedLabelKey))" @endif
    @if ($wrapLabels)
        @search-combobox-selected="$nextTick(() => $refs.selectionLabel?.focus())"
    @endif
    @click.outside="if (! $refs.options?.contains($event.target)) closeOptions()"
    @if ($floatingOptions && ! $inlineOptions)
        @resize.window="repositionOptions()"
        @scroll.window.capture="repositionOptions()"
    @endif
>
    <label for="{{ $id }}" class="sr-only">{{ $label }}</label>
    <div x-ref="control" :data-has-selection="selectedId !== null && selectedId !== ''" class="sk-combobox-control flex items-center rounded-lg border border-[var(--color-line)] bg-[var(--color-field)] transition">
        @if ($wrapLabels)
            <button
                x-ref="selectionLabel"
                x-cloak
                x-show="! open && selectedLabel !== ''"
                type="button"
                @click="open = true; $nextTick(() => document.getElementById(@js($id))?.focus())"
                aria-haspopup="listbox"
                :aria-expanded="open.toString()"
                aria-controls="{{ $id }}-options"
                :aria-label="@js($label) + ': ' + selectedLabel"
                class="min-w-0 flex-1 whitespace-normal break-words px-4 py-3 text-left text-sm text-[var(--color-ink-strong)]"
                x-text="selectedLabel"
                @disabled($disabled)
            ></button>
        @endif
        <input
            x-ref="input"
            @if ($wrapLabels) x-show="open || selectedLabel === ''" @endif
            id="{{ $id }}"
            x-model="query"
            @focus="open = true"
            @input="handleInput()"
            @keydown.enter.prevent="selectActiveOption()"
            @keydown.escape.prevent="closeOptions(); @if ($wrapLabels) $nextTick(() => $refs.selectionLabel?.focus()) @endif"
            @keydown.arrow-down.prevent="open = true; moveActive(1)"
            @keydown.arrow-up.prevent="open = true; moveActive(-1)"
            type="text"
            inputmode="search"
            autocomplete="off"
            autocapitalize="none"
            spellcheck="false"
            role="combobox"
            aria-autocomplete="list"
            aria-label="{{ $label }}"
            aria-controls="{{ $id }}-options"
            :aria-activedescendant="open && activeIndex >= 0 && filteredOptions[activeIndex] ? '{{ $id }}-option-' + filteredOptions[activeIndex].id : null"
            :aria-expanded="open.toString()"
            placeholder="{{ $placeholder }}"
            class="sk-field-control min-w-0 rounded-lg px-4 py-3 text-sm placeholder:text-[var(--color-ink-soft)]"
            @disabled($disabled)
        />
        <button x-cloak x-show="query !== ''" type="button" @click="clear(); $nextTick(() => document.getElementById(@js($id))?.focus())" class="sk-combobox-button grid size-10 shrink-0 place-items-center rounded-md text-[var(--color-ink-soft)] transition hover:bg-[var(--color-field-muted)]" aria-label="Clear {{ \Illuminate\Support\Str::lower($label) }}" @disabled($disabled)>
            <x-action-icon name="close" />
        </button>
        <button type="button" @click="open = ! open; activeIndex = -1" class="sk-combobox-button grid size-10 shrink-0 place-items-center rounded-md text-[var(--color-ink-soft)] transition hover:bg-[var(--color-field-muted)]" aria-label="Toggle {{ \Illuminate\Support\Str::lower($label) }} options" @disabled($disabled)>
            <x-action-icon name="chevron-down" />
        </button>
    </div>

    @if ($floatingOptions && ! $inlineOptions)
    <template x-teleport="body" @search-combobox-selected>
    @endif
    <div
        x-ref="options"
        x-cloak
        x-show="open"
        id="{{ $id }}-options"
        role="listbox"
        @if ($floatingOptions && ! $inlineOptions)
            :style="panelStyle"
            @keydown.escape.prevent.stop="closeOptions(); $refs.input?.focus()"
        @endif
        class="{{ $inlineOptions ? 'relative mt-1.5 max-h-48' : ($floatingOptions ? 'fixed z-[90] max-h-72' : 'absolute left-0 right-0 top-[calc(100%+0.35rem)] z-30 max-h-72') }} overflow-y-auto overscroll-contain rounded-lg border border-[var(--color-line)] bg-[var(--color-panel)] p-1 shadow-[0_10px_30px_color-mix(in_oklch,var(--color-ink-strong)_14%,transparent)]"
    >
        <template x-if="filteredOptions.length === 0">
            <p class="px-3 py-2.5 text-sm text-[var(--color-ink-soft)]">{{ $emptyMessage }}</p>
        </template>
        <template x-for="(option, index) in filteredOptions" :key="option.id">
            <button
                type="button"
                role="option"
                :id="'{{ $id }}-option-' + option.id"
                :aria-selected="sameId(selectedId, option.id).toString()"
                @mousemove="activeIndex = index"
                @click="selectOption(option)"
                class="flex w-full items-center justify-between gap-3 rounded-md px-3 py-2.5 text-left text-sm transition hover:bg-[var(--color-field-muted)] focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-[var(--color-accent)]"
                :class="{ 'bg-[var(--color-field-muted)]': activeIndex === index || sameId(selectedId, option.id) }"
            >
                <span class="min-w-0">
                    <span class="flex min-w-0 items-center gap-2">
                        <span class="block min-w-0 {{ $wrapLabels ? 'whitespace-normal break-words' : 'truncate' }} font-medium text-[var(--color-ink-strong)]" x-text="option.label"></span>
                        <template x-if="option.badge">
                            <span class="shrink-0 rounded-full border px-2 py-0.5 text-xs font-medium" :class="option.badgeTone === 'unavailable' ? 'border-[var(--color-warning-soft)] bg-[var(--color-warning-soft)] text-[var(--color-warning-strong)]' : 'border-[var(--color-success-soft)] bg-[var(--color-success-soft)] text-[var(--color-success-strong)]'" x-text="option.badge"></span>
                        </template>
                    </span>
                    <span x-show="option.description" class="mt-0.5 block {{ $wrapLabels ? 'whitespace-normal break-words' : 'truncate' }} text-xs text-[var(--color-ink-soft)]" x-text="option.description"></span>
                </span>
                @unless ($wrapLabels)
                    <span class="shrink-0 text-xs font-medium text-[var(--color-accent-strong)]" x-text="sameId(selectedId, option.id) ? 'Selected' : @js($actionLabel)"></span>
                @endunless
            </button>
        </template>
    </div>
    @if ($floatingOptions && ! $inlineOptions)
    </template>
    @endif
</div>
