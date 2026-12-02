<section id="soap-phase-saponified_oils" class="overflow-hidden sk-card sk-soap-worksheet sk-zone-work sk-phase-core sk-tone-chemistry transition-shadow duration-300" aria-labelledby="reaction-core-heading">
 <div class="sk-section-header sk-section-header-formula border-b border-[var(--color-line)] px-5 py-4 lg:py-3">
 <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
 <h3 id="reaction-core-heading" class="text-lg font-semibold text-[var(--color-ink-strong)]">{{ __('workbench.saponification.title') }} <x-contextual-help.trigger topic="soap.reaction_core" :topics="$contextualHelp['topics'] ?? []" /></h3>
 <div data-formula-balance-status aria-live="polite" :class="oilPercentageIsBalanced ? 'text-[var(--color-success-strong)]' : 'text-[var(--color-danger-strong)]'" class="inline-flex items-baseline gap-2 text-sm font-medium transition-colors">
 <span class="numeric font-semibold" x-text="`${formatPercentageTotal(totalOilPercentage())}%`"></span>
 <span x-text="oilPercentageStatusLabel"></span>
 </div>
 </div>
 </div>
 <div class="p-5">
 <div class="relative lg:-mx-5 lg:-mt-5">
 <div class="overflow-hidden rounded-lg border border-[var(--color-line)] lg:rounded-none lg:border-x-0 lg:border-t-0">
	 <div class="hidden touch-pan-x lg:grid lg:grid-cols-[2.75rem_minmax(0,1.8fr)_8.5rem_8.5rem_2.75rem] lg:gap-px lg:bg-[var(--color-line)] text-sm">
 <div class="bg-[var(--color-field-muted)] px-3 py-2.5 sk-formula-table-y"></div>
 <div class="bg-[var(--color-field-muted)] px-4 py-2.5 sk-formula-table-y font-medium text-[var(--color-ink-strong)]">{{ __('workbench.common.oil') }}</div>
 <div class="bg-[var(--color-field-muted)] px-4 py-2.5 sk-formula-table-y font-medium text-center text-[var(--color-ink-strong)]">{{ __('workbench.settings.soap_percentage_entry_label') }}</div>
 <div class="bg-[var(--color-field-muted)] px-4 py-2.5 sk-formula-table-y font-medium text-center text-[var(--color-ink-strong)]" x-text="t('soap.weight_with_unit', { unit: oilUnit })"></div>
 <div class="bg-[var(--color-field-muted)] px-4 py-2.5 sk-formula-table-y"></div>
 </div>

 <div class="bg-white">
 <template x-for="(row, index) in oilRows" :key="row.id">
 <div @dragover="allowPhaseDrop('saponified_oils', $event, row.id)"
 @drop="dropDraggedRow('saponified_oils', $event, row.id)"
 @dragleave="leaveRowDropTarget($event)"
 :class="{
 'sk-formula-insertion-before': isDropTarget('saponified_oils', row.id),
 'sk-formula-insertion-after': isDropTarget('saponified_oils') && rowIsLastDropTarget('saponified_oils', row.id),
 'opacity-75': isDraggedRow('saponified_oils', row.id),
 'sk-formula-row-stripe': index % 2 === 1,
 }"
 :data-workbench-row-id="row.id"
 x-effect="animateAddedIngredientRow($el, row.id)"
	 class="grid grid-cols-2 gap-3 bg-white px-2.5 text-sm sk-formula-table-row transition-[background-color,box-shadow] duration-300 motion-reduce:transition-none lg:grid-cols-[2.75rem_minmax(0,1.8fr)_8.5rem_8.5rem_2.75rem] lg:gap-px lg:bg-[var(--color-line)] lg:px-0">
		 <div class="col-start-1 row-start-1 flex items-center justify-start bg-white sk-formula-table-handle-cell lg:col-start-1 lg:justify-center lg:row-start-auto">
 <button type="button"
 draggable="true"
 @dragstart="beginRowDrag('saponified_oils', row.id, $event)"
 @dragend="endRowDrag()"
	 class="sk-formula-row-control grid size-10 shrink-0 cursor-grab place-items-center rounded-md text-[var(--color-ink-soft)] active:cursor-grabbing"
 aria-label="Drag to reorder or move this oil">
 <x-action-icon name="drag" :prominent="true" />
 </button>
 </div>
		 <div class="col-span-2 row-start-2 flex items-center bg-white sk-formula-table-cell lg:col-span-1 lg:col-start-2 lg:px-4 lg:row-start-auto">
 <div class="flex w-full items-center justify-between gap-3">
 <div class="min-w-0 flex-1">
 <p class="sk-formula-table-name flex items-center gap-1.5 font-medium text-[var(--color-ink-strong)]"><span x-text="row.name"></span><span x-show="row.is_user_owned" class="inline-block size-1.5 rounded-full bg-[var(--color-ink-soft)] opacity-60" title="User-created or user-modified ingredient"></span></p>
 <p class="sk-formula-table-inci mt-1 text-[var(--color-ink-soft)]" x-text="row.inci_name"></p>
 </div>
 <div x-data="{
 open: false,
 panelStyle: '',
 reposition() {
 const panelWidth = 256;
 const gutter = 16;
 const rect = this.$refs.trigger.getBoundingClientRect();
 const left = Math.max(gutter, Math.min(window.innerWidth - panelWidth - gutter, rect.right - panelWidth));
 const top = Math.min(window.innerHeight - gutter, rect.bottom + 8);

 this.panelStyle = `position: fixed; top: ${top}px; left: ${left}px; width: ${panelWidth}px;`;
 },
 }"
 class="relative ml-auto shrink-0"
 x-cloak>
 <template x-if="ingredientHasInspector(row)">
 <button type="button"
 x-ref="trigger"
 @mouseenter="open = true; reposition()"
 @mouseleave="open = false"
 @focus="open = true; reposition()"
 @blur="open = false"
 @click.prevent="open = !open; if (open) { reposition(); }"
	 class="grid size-9 place-items-center rounded-full text-[var(--color-ink-soft)] transition hover:bg-[var(--color-field-muted)] hover:text-[var(--color-ink-strong)] focus-visible:bg-[var(--color-field-muted)]" aria-label="Show ingredient details" aria-haspopup="dialog" :aria-expanded="open.toString()">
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
 class="sk-ingredient-info-popover z-[80] border border-[var(--color-line)] bg-white p-3">
 <p class="sk-eyebrow">{{ __('workbench.ingredients.properties') }}</p>
 <div class="mt-2.5 space-y-1.5 text-xs text-[var(--color-ink-soft)]">
 <template x-for="detail in ingredientInspectorRows(row)" :key="detail.label">
 <div class="flex items-center justify-between gap-3 rounded-xl bg-[var(--color-panel)] px-3 py-2">
 <span x-text="detail.label"></span>
 <span class="numeric font-medium text-[var(--color-ink-strong)]" x-text="detail.value"></span>
 </div>
 </template>

 </div>
 <template x-if="ingredientFattyAcidRows(row).length > 0">
 <div class="mt-3">
 <p class="sk-eyebrow">{{ __('workbench.common.fatty_acids') }}</p>
 <div class="mt-2 max-h-40 space-y-1 overflow-y-auto pr-1 text-xs text-[var(--color-ink-soft)]">
 <template x-for="fattyAcid in ingredientFattyAcidRows(row)" :key="fattyAcid.key">
 <div class="flex items-center justify-between gap-3 rounded-xl border border-[var(--color-line)] px-3 py-2">
 <span x-text="fattyAcid.label"></span>
 <span class="numeric font-medium text-[var(--color-ink-strong)]" x-text="`${format(fattyAcid.value, 1)}%`"></span>
 </div>
 </template>
 </div>
 </div>
 </template>
 </div>
 </template>
 </div>
 </div>
 </div>
 <div class="col-span-full row-start-3 grid grid-cols-2 gap-3 lg:contents">
		 <div class="flex flex-col gap-2 bg-white sk-formula-table-cell lg:flex-row lg:items-center lg:px-3">
	 <span class="sk-eyebrow text-center lg:hidden">{{ __('workbench.settings.soap_percentage_entry_label') }}</span>
 <template x-if="editMode === 'percentage'">
 <input x-model="row.percentage" x-effect="syncFormattedInput($el, row.percentage, 2)" @blur="normalizeDecimalBlur($event); row.percentage = format(clampPercentage($event.target.value), 2)" type="text" inputmode="decimal" data-workbench-amount-input="percentage" :aria-label="t('cosmetic.percentage_for', { ingredient: row.name })" :style="decimalAlignmentStyle(row.percentage)" class="numeric sk-decimal-aligned w-full rounded-xl border border-[var(--color-line)] bg-[var(--color-field)] py-2 lg:py-[5px] text-sm text-[var(--color-ink-strong)] transition" />
 </template>
 <template x-if="editMode !== 'percentage'">
 <span class="numeric sk-decimal-aligned inline-flex min-h-10 items-center text-sm text-[var(--color-ink-soft)]" :style="decimalAlignmentStyle(row.percentage)" x-text="`${format(row.percentage, 2)}%`"></span>
 </template>
 </div>
		 <div class="flex flex-col gap-2 bg-white sk-formula-table-cell text-sm text-[var(--color-ink-soft)] lg:flex-row lg:items-center lg:px-3">
	 <span class="sk-eyebrow text-center lg:hidden" x-text="t('soap.weight_with_unit', { unit: oilUnit })"></span>
 <template x-if="editMode === 'weight'">
 <input x-effect="syncFormattedInput($el, rowWeight(row), oilWeightDecimals(rowWeight(row)))" @input="updateOilPercentagesFromWeights(row, $event.target.value)" @blur="normalizeDecimalBlur($event); $el.value = format(rowWeight(row), oilWeightDecimals(rowWeight(row)))" type="text" inputmode="decimal" data-workbench-amount-input="weight" :aria-label="t('cosmetic.weight_for', { ingredient: row.name })" :style="decimalAlignmentStyle(rowWeight(row))" class="numeric sk-decimal-aligned w-full rounded-xl border border-[var(--color-line)] bg-[var(--color-field)] py-2 lg:py-[5px] text-sm text-[var(--color-ink-strong)] transition" />
 </template>
 <template x-if="editMode !== 'weight'">
 <span class="numeric sk-decimal-aligned inline-flex min-h-10 items-center" :style="decimalAlignmentStyle(rowWeight(row))" x-text="`${format(rowWeight(row), oilWeightDecimals(rowWeight(row)))}`"></span>
 </template>
 </div>
 </div>
		 <div class="col-start-2 row-start-1 flex items-center justify-end bg-white sk-formula-table-cell sk-formula-table-action-cell lg:col-start-5 lg:justify-center lg:row-start-auto">
 <x-recipe-workbench.formula-row-actions phase-key="saponified_oils" />
 </div>
 </div>
 </template>

 <template x-if="oilRows.length === 0">
 <div @dragover="allowPhaseDrop('saponified_oils', $event)"
 @drop="dropDraggedRow('saponified_oils', $event)"
 @dragleave="leaveRowDropTarget($event)"
 :class="isDropTarget('saponified_oils') ? 'sk-formula-drop-zone-active sk-formula-insertion-before' : 'text-[var(--color-ink-soft)]'"
	 class="px-4 py-2.5 sk-formula-table-y text-center text-xs font-medium transition">
 {{ __('workbench.saponification.empty') }}
 </div>
 </template>
 </div>

	 <div class="grid grid-cols-1 gap-2 bg-[var(--color-line)] p-3 text-sm lg:grid-cols-[2.75rem_minmax(0,1.8fr)_8.5rem_8.5rem_2.75rem] lg:gap-px lg:p-0">
			 <div :class="oilPercentageIsBalanced ? 'bg-[var(--color-field-muted)]' : 'text-[var(--color-danger-strong)] bg-[var(--color-danger-soft)]'" class="hidden px-3 py-2.5 sk-formula-table-y lg:block"></div>
			 <div :class="oilPercentageIsBalanced ? 'bg-[var(--color-field-muted)] text-[var(--color-ink-strong)]' : 'bg-[var(--color-danger-soft)] text-[var(--color-danger-strong)]'" class="flex items-center px-4 py-2.5 sk-formula-table-y font-medium">{{ __('workbench.saponification.total_oils') }}</div>
 <div class="col-span-full grid grid-cols-2 gap-3 lg:contents">
			 <div :class="oilPercentageIsBalanced ? 'bg-[var(--color-field-muted)] text-[var(--color-ink-strong)]' : 'bg-[var(--color-danger-soft)] text-[var(--color-danger-strong)]'" :style="decimalAlignmentStyle(totalOilPercentage())" class="numeric sk-decimal-aligned flex items-center py-2.5 sk-formula-table-y font-medium lg:flex" x-text="`${formatPercentageTotal(totalOilPercentage())}%`"></div>
			 <div :class="oilPercentageIsBalanced ? 'bg-[var(--color-field-muted)] text-[var(--color-ink-strong)]' : 'bg-[var(--color-danger-soft)] text-[var(--color-danger-strong)]'" :style="decimalAlignmentStyle(oilWeightTotal())" class="numeric sk-decimal-aligned flex items-center py-2.5 sk-formula-table-y font-medium lg:flex" x-text="`${format(oilWeightTotal(), oilWeightDecimals(oilWeightTotal()))}`"></div>
 </div>
			 <div :class="oilPercentageIsBalanced ? 'bg-[var(--color-field-muted)]' : 'text-[var(--color-danger-strong)] bg-[var(--color-danger-soft)]'" class="hidden px-4 py-2.5 sk-formula-table-y lg:block"></div>
 </div>
 </div>
 </div>

 <section class="mt-4 grid gap-2 lg:grid-cols-[auto_minmax(0,1fr)] lg:items-start lg:gap-4" aria-labelledby="lye-water-summary-heading">
 <h4 id="lye-water-summary-heading" class="text-sm font-semibold text-[var(--color-ink-strong)] lg:flex lg:min-h-11 lg:items-center">{{ __('workbench.saponification.lye_water') }}</h4>

 <dl class="grid grid-cols-[repeat(auto-fill,minmax(min(100%,11rem),1fr))] gap-2">
 <template x-for="card in lyeSummaryCards" :key="`${lyeType}-${card.id}`">
 <div class="sk-inset flex min-h-11 min-w-0 items-center justify-between gap-3 px-3 py-2">
 <dt class="min-w-0 truncate text-xs font-medium text-[var(--color-ink-soft)]" :title="card.label" x-text="card.label"></dt>
 <dd class="numeric whitespace-nowrap text-lg font-semibold text-[var(--color-ink-strong)]" x-text="formatLyeSummaryCardValue(card)"></dd>
 </div>
 </template>
 </dl>
 </section>
 </div>
</section>
