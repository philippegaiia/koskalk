@php
    $isCosmeticWorkbench = $isCosmeticWorkbench ?? false;
    $ingredientActionClasses = 'grid size-8 shrink-0 place-items-center rounded-lg text-[var(--color-ink-soft)] transition-colors hover:text-[var(--color-ink-strong)] focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-[var(--color-accent)] disabled:cursor-not-allowed disabled:opacity-40! any-pointer-coarse:size-11 pointer-fine:opacity-0 pointer-fine:group-hover:opacity-100 pointer-fine:group-focus-within:opacity-100 pointer-fine:aria-expanded:opacity-100';
    $ingredientAddClasses = 'grid size-8 shrink-0 place-items-center rounded-full group/add focus-visible:outline-2 focus-visible:outline-offset-0 focus-visible:outline-[var(--color-accent)] disabled:cursor-not-allowed disabled:opacity-40! any-pointer-coarse:size-11 pointer-fine:opacity-0 pointer-fine:group-hover:opacity-100 pointer-fine:group-focus-within:opacity-100 pointer-fine:aria-expanded:opacity-100';
    $ingredientAddGlyphClasses = 'grid size-7 place-items-center rounded-full bg-[var(--color-button-primary)] text-[var(--color-on-accent)] transition-colors group-hover/add:bg-[var(--color-button-primary-hover)]';
@endphp

<aside class="space-y-4">
 <div class="overflow-visible sk-card sk-zone-rail sk-tone-catalog">
 <div class="sk-section-header flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 px-4 pt-4">
 <h3 class="text-lg font-semibold text-[var(--color-ink-strong)]">{{ __('workbench.ingredients.title') }}</h3>
 <p role="status" class="text-xs tabular-nums text-[var(--color-ink-soft)]" x-text="filteredIngredients.length === 1 ? t('ingredients.count_singular') : t('ingredients.count_plural', { count: filteredIngredients.length })"></p>
 </div>
 <p role="status" class="sr-only" x-text="ingredientPickerAnnouncement"></p>

 <div class="sk-zone-rail-band relative z-20 space-y-3 border-b border-[var(--color-line)] px-4 py-4">
 <input x-ref="ingredientSearch" autocomplete="off" x-model="search" @input="ingredientPickerAnnouncement = ''" @keydown="navigateIngredientResults($event)" aria-controls="ingredient-picker-results" type="search" placeholder="{{ __('workbench.ingredients.search_placeholder') }}" aria-label="{{ __('workbench.ingredients.search_label') }}" class="sk-ingredient-filter-control w-full px-4 py-3 text-sm text-[var(--color-ink-strong)] placeholder:text-[var(--color-ink-soft)]" />

 <x-search-combobox
 id="ingredient-category-search"
 :wrap-labels="true"
 class="sk-combobox-reference"
 :label="__('workbench.accessibility.filter_category')"
 :options="[]"
 :placeholder="__('workbench.accessibility.filter_category')"
 x-init="replaceOptions(categoryOptions.map((option) => ({ id: option.value, label: `${option.label} (${option.count})`, description: option.description || '', searchText: option.searchText || option.label }))); syncSelection(activeCategory)"
 x-effect="replaceOptions(categoryOptions.map((option) => ({ id: option.value, label: `${option.label} (${option.count})`, description: option.description || '', searchText: option.searchText || option.label })))"
 x-on:search-combobox-selected="activeCategory = String($event.detail.id)"
 x-on:search-combobox-cleared="activeCategory = 'all'; syncSelection('all')"
 />
 </div>

 <div id="ingredient-picker-results" x-ref="ingredientResults" @keydown="navigateIngredientResults($event)" class="relative z-10 max-h-[18rem] overflow-y-auto py-2 pr-3 pl-2 md:max-h-[22rem] lg:max-h-[24rem] xl:max-h-[600px]" role="region" aria-label="{{ __('workbench.accessibility.ingredient_list') }}">
 <template x-for="ingredient in filteredIngredients" :key="ingredient.id">
 <div x-id="['ingredient-picker-name', 'ingredient-picker-phases']" class="group flex min-h-10 items-center gap-2 rounded-lg px-2 transition hover:bg-[var(--color-panel-muted)] focus-within:bg-[var(--color-panel-muted)] any-pointer-coarse:min-h-11">
 <span class="sk-ingredient-category-glyph" aria-hidden="true">
 <img x-show="ingredient.fallback_image_url" :src="ingredient.fallback_image_url" alt="" loading="lazy" decoding="async" />
 </span>
 <p class="flex min-w-0 flex-1 items-center gap-1.5 py-1.5 text-sm font-medium leading-5 text-[var(--color-ink-strong)]" :title="ingredient.name">
 <span :id="$id('ingredient-picker-name')" class="line-clamp-2" x-text="ingredient.name"></span>
 <span x-show="ingredient.is_user_owned" class="inline-block size-1.5 shrink-0 rounded-full bg-[var(--color-ink-soft)] opacity-60" role="img" aria-label="{{ __('workbench.accessibility.user_owned') }}" title="{{ __('workbench.accessibility.user_owned') }}"></span>
 </p>

 <div class="flex shrink-0 items-center">
 <div x-data="{
 open: false,
 panelStyle: '',
 reposition() {
 this.$nextTick(() => {
 const panelWidth = 256;
 const gutter = 16;
 const rect = this.$refs.trigger.getBoundingClientRect();
 const panelHeight = this.$refs.ingredientInspectorPanel?.offsetHeight ?? 0;
 const left = Math.max(gutter, Math.min(window.innerWidth - panelWidth - gutter, rect.right - panelWidth));
 const belowTop = rect.bottom + 8;
 const aboveTop = rect.top - panelHeight - 8;
 const top = belowTop + panelHeight > window.innerHeight - gutter
 ? Math.max(gutter, aboveTop)
 : belowTop;

 this.panelStyle = `position: fixed; top: ${top}px; left: ${left}px; width: ${panelWidth}px;`;
 });
 },
 }"
 class="relative shrink-0"
 x-cloak>
 <template x-if="ingredientHasInspector(ingredient)">
 <button type="button"
 x-ref="trigger"
 @mouseenter="open = true; reposition()"
 @mouseleave="open = false"
 @focus="if ($el.matches(':focus-visible')) { open = true; reposition(); }"
 @blur="open = false"
 @click.prevent="open = !open; if (open) { reposition(); }"
	 class="{{ $ingredientActionClasses }}" aria-label="{{ __('workbench.accessibility.show_ingredient_details') }}" :aria-describedby="$id('ingredient-picker-name')" aria-haspopup="dialog" :aria-expanded="open.toString()">
 <x-action-icon name="info" />
 </button>
 </template>
 <template x-teleport="body">
 <div x-show="open"
 x-transition.opacity
 @mouseenter="open = true"
 @mouseleave="open = false"
	 @click.outside="open = false"
	 @keydown.escape.window="open = false"
	 @scroll.window="if (open) { reposition(); }"
 @resize.window="if (open) { reposition(); }"
 :style="panelStyle"
 x-ref="ingredientInspectorPanel"
 role="dialog"
 aria-label="{{ __('workbench.accessibility.ingredient_details') }}"
 class="sk-ingredient-info-popover z-[80] max-h-[calc(100dvh-2rem)] overflow-y-auto border border-[var(--color-line)] bg-[var(--color-field)] p-3">
 <p class="sk-eyebrow">{{ __('workbench.common.ingredient') }}</p>
 <div class="mt-2.5 rounded-xl bg-[var(--color-panel)] px-3 py-2">
 <p class="text-sm font-semibold leading-snug text-[var(--color-ink-strong)]" x-text="ingredient.name"></p>
 <p class="mt-1 text-xs leading-4 text-[var(--color-ink-soft)]" x-text="ingredient.inci_name || 'INCI not entered yet'"></p>
 </div>
 <p class="mt-3 sk-eyebrow">{{ __('workbench.ingredients.properties') }}</p>
 <div class="mt-2.5 space-y-1.5 text-xs text-[var(--color-ink-soft)]">
 <template x-for="row in ingredientInspectorRows(ingredient)" :key="row.label">
 <div class="flex items-center justify-between gap-3 rounded-xl bg-[var(--color-panel)] px-3 py-2">
 <span x-text="row.label"></span>
 <span class="numeric font-medium text-[var(--color-ink-strong)]" x-text="row.value"></span>
 </div>
 </template>
 </div>
 <template x-if="ingredientFattyAcidRows(ingredient).length > 0">
 <div class="mt-3">
 <p class="sk-eyebrow">{{ __('workbench.common.fatty_acids') }}</p>
 <div class="mt-2 max-h-40 space-y-1 overflow-y-auto pr-1 text-xs text-[var(--color-ink-soft)]">
 <template x-for="row in ingredientFattyAcidRows(ingredient)" :key="row.key">
 <div class="flex items-center justify-between gap-3 rounded-xl border border-[var(--color-line)] px-3 py-2">
 <span x-text="row.label"></span>
 <span class="numeric font-medium text-[var(--color-ink-strong)]" x-text="`${format(row.value, 1)}%`"></span>
 </div>
 </template>
 </div>
 </div>
 </template>
 </div>
 </template>
 </div>
 <div class="flex justify-end">
 @if ($isCosmeticWorkbench)
 <template x-if="phaseOrder.length <= 1">
 <button type="button" data-ingredient-picker-add @click.stop="addIngredientFromBrowser(ingredient, cosmeticDefaultPhaseKey(), $event.detail === 0)" :disabled="formulaItemLimitReached()" :aria-disabled="formulaItemLimitReached().toString()" class="{{ $ingredientAddClasses }}" aria-label="{{ __('workbench.accessibility.add_ingredient') }}" :aria-describedby="$id('ingredient-picker-name')">
 <span class="{{ $ingredientAddGlyphClasses }}"><x-action-icon name="plus" class="stroke-2" /></span>
 </button>
 </template>
 <template x-if="phaseOrder.length > 1">
 <div x-data="{
 open: false,
 panelStyle: '',
 toggle(event) {
 if (this.open) {
 this.close();
 return;
 }

 this.$dispatch('phase-chooser-opened', { ingredientId: ingredient.id });
 this.open = true;
 this.reposition();

 if (event.detail === 0) {
 this.$nextTick(() => {
 if (this.open) {
 this.$refs.phaseOptions?.querySelector('button:not(:disabled)')?.focus();
 }
 });
 }
 },
 close(restoreFocus = false) {
 this.open = false;

 if (restoreFocus) {
 this.$refs.trigger.focus({ preventScroll: true });
 }
 },
 choose(phaseKey, event) {
 const keyboard = event.detail === 0;
 const added = this.addIngredientFromBrowser(ingredient, phaseKey, keyboard);
 this.close(keyboard && !added);
 },
 moveFocus(event, offset) {
 const options = Array.from(this.$refs.phaseOptions.querySelectorAll('button:not(:disabled)'));
 const nextIndex = options.indexOf(event.target) + offset;
 options[nextIndex]?.focus();
 },
 reposition() {
 this.$nextTick(() => {
 const panelWidth = this.$refs.phaseOptions?.offsetWidth ?? 192;
 const panelHeight = this.$refs.phaseOptions?.offsetHeight ?? 0;
 const gutter = 16;
 const rect = this.$refs.trigger.getBoundingClientRect();
 const left = Math.max(gutter, Math.min(window.innerWidth - panelWidth - gutter, rect.right - panelWidth));
 const belowTop = rect.bottom + 8;
 const aboveTop = rect.top - panelHeight - 8;
 const top = belowTop + panelHeight > window.innerHeight - gutter
 ? Math.max(gutter, aboveTop)
 : belowTop;

 this.panelStyle = `position: fixed; top: ${top}px; left: ${left}px; width: ${panelWidth}px;`;
 });
 },
 }" @phase-chooser-opened.window="if ($event.detail.ingredientId !== ingredient.id) { close(); }" class="relative">
 <button type="button" x-ref="trigger" data-ingredient-picker-add @click.stop="toggle($event)" :disabled="formulaItemLimitReached()" :aria-disabled="formulaItemLimitReached().toString()" class="{{ $ingredientAddClasses }}" aria-label="{{ __('workbench.accessibility.choose_phase') }}" :aria-describedby="$id('ingredient-picker-name')" :aria-controls="$id('ingredient-picker-phases')" :aria-expanded="open.toString()">
 <span class="{{ $ingredientAddGlyphClasses }}"><x-action-icon name="plus" class="stroke-2" /></span>
 </button>
 <template x-teleport="body">
 <div x-show="open"
 x-transition.opacity
 x-cloak
 x-ref="phaseOptions"
 :id="$id('ingredient-picker-phases')"
 role="group"
 aria-label="{{ __('workbench.accessibility.choose_phase') }}"
 @click.outside="close()"
 @keydown.escape.window="if (open) { close(true); }"
 @keydown.arrow-down.prevent="moveFocus($event, 1)"
 @keydown.arrow-up.prevent="moveFocus($event, -1)"
 @keydown.tab="close(true)"
 @scroll.window="if (open) { reposition(); }"
 @resize.window="if (open) { reposition(); }"
 :style="panelStyle"
 class="fixed z-[90] max-h-[min(16rem,calc(100vh-2rem))] w-48 overflow-y-auto rounded-lg border border-[var(--color-line)] bg-[var(--color-field)] p-1 shadow-lg">
 <template x-for="phase in phaseOrder" :key="`${ingredient.id}-${phase.key}-add-option`">
 <button type="button" @click.stop="choose(phase.key, $event)" :disabled="formulaItemLimitReached()" :aria-disabled="formulaItemLimitReached().toString()" :class="formulaItemLimitReached() ? 'cursor-not-allowed opacity-40' : ''" class="flex min-h-8 w-full items-center justify-between gap-3 rounded-md px-3 py-2 text-left text-xs font-medium text-[var(--color-ink-strong)] transition hover:bg-[var(--color-active-soft)] focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-[var(--color-accent)] any-pointer-coarse:min-h-11">
 <span class="truncate" x-text="t('cosmetic.add_to_phase', { phase: phase.name || humanizeKey(phase.key) })"></span>
 <span class="numeric text-[var(--color-ink-soft)]" x-text="`${format(cosmeticPhasePercentageTotal(phase.key), 1)}%`"></span>
 </button>
 </template>
 </div>
 </template>
 </div>
 </template>
 @else
 <button type="button" data-ingredient-picker-add @click.stop="addIngredientFromBrowser(ingredient, null, $event.detail === 0)" :disabled="formulaItemLimitReached()" :aria-disabled="formulaItemLimitReached().toString()" class="{{ $ingredientAddClasses }}" aria-label="{{ __('workbench.accessibility.add_ingredient') }}" :aria-describedby="$id('ingredient-picker-name')">
 <span class="{{ $ingredientAddGlyphClasses }}"><x-action-icon name="plus" class="stroke-2" /></span>
 </button>
 @endif
 </div>
 </div>
 </div>
 </template>
 </div>
 <template x-if="ingredients.some(ingredient => ingredient.is_user_owned)">
 <div class="border-t border-[var(--color-line)] px-5 py-2.5 text-[0.625rem] leading-4 text-[var(--color-ink-soft)]">
 <span class="mr-1 inline-block size-1.5 rounded-full bg-[var(--color-ink-soft)] opacity-60"></span>
 {{ __('workbench.ingredients.ownership_note') }}
 </div>
 </template>
 </div>

 @if ($isGuestCalculator ?? false)
 <details class="sk-card sk-tone-catalog overflow-hidden" data-guest-custom-ingredient>
     <summary class="cursor-pointer px-4 py-3 text-sm font-semibold text-[var(--color-ink-strong)] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--color-accent)]">{{ __('calculators.temporary') }}</summary>
 <form @submit.prevent="addGuestTemporaryIngredient()" class="space-y-3 border-t border-[var(--color-line)] px-4 py-4">
     <label class="block text-xs font-medium text-[var(--color-ink-soft)]">
         {{ __('calculators.temporary_name') }}
         <input x-model="guestTemporaryName" type="text" maxlength="160" class="mt-2 w-full rounded-lg border border-[var(--color-line)] bg-[var(--color-field)] px-3 py-2 text-sm text-[var(--color-ink-strong)]">
     </label>
     <label class="block text-xs font-medium text-[var(--color-ink-soft)]">
         {{ __('workbench.cosmetic.phase') }}
         <select x-model="guestTemporaryPhase" class="mt-2 w-full rounded-lg border border-[var(--color-line)] bg-[var(--color-field)] px-3 py-2 text-sm text-[var(--color-ink-strong)]">
             @if ($isCosmeticWorkbench)
                 <template x-for="phase in phaseOrder" :key="phase.key"><option :value="phase.key" x-text="phase.name || humanizeKey(phase.key)"></option></template>
             @else
                 <option value="additives">{{ __('workbench.common.additives') }}</option>
                 <option value="fragrance">{{ __('workbench.common.fragrance') }}</option>
             @endif
         </select>
     </label>
     <button type="submit" :disabled="!guestTemporaryName.trim() || formulaItemLimitReached()" class="sk-btn sk-btn-outline w-full">{{ __('calculators.add_temporary') }}</button>
     <p class="text-xs leading-5 text-[var(--color-ink-soft)]">{{ __('calculators.temporary_hint') }}</p>
 </form>
 </details>
 @endif

</aside>
