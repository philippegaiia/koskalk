<section class="overflow-hidden sk-card" aria-labelledby="restrictions-preview-heading" x-data="{ overridden: null }">
 <div class="flex flex-col gap-3 border-b border-[var(--color-line)] px-5 py-4 lg:flex-row lg:items-start lg:justify-between">
 <div>
 <h2 id="restrictions-preview-heading" class="sk-eyebrow">{{ __('workbench.output.restrictions.title') }}</h2>
 <p class="mt-1 text-sm text-[var(--color-ink-soft)]" x-text="`${restrictionRegimeLabel} · ${restrictionBasisLabel}`"></p>
 </div>
 <div class="flex items-center gap-2">
 <span class="inline-flex w-fit rounded-full border px-3 py-1.5 text-xs font-semibold" :class="restrictionSummaryStyle(restrictionSummary.status)" x-text="restrictionSummaryLabel"></span>
 <button
 type="button"
 :aria-expanded="(overridden ?? restrictionsRequireAttention).toString()"
 aria-controls="restrictions-preview-body"
 @click="overridden = !(overridden ?? restrictionsRequireAttention)"
 class="inline-flex size-8 shrink-0 items-center justify-center rounded-full border border-[var(--color-line)] bg-[var(--color-panel)] text-[var(--color-ink-soft)] transition hover:bg-[var(--color-panel-strong)]"
 >
 <svg viewBox="0 0 16 16" fill="none" class="size-4 transition-transform duration-200 motion-reduce:transition-none" :class="(overridden ?? restrictionsRequireAttention) ? 'rotate-180' : ''" aria-hidden="true">
 <path d="M4 6l4 4 4-4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" />
 </svg>
 </button>
 </div>
 </div>

 <div id="restrictions-preview-body" class="grid transition-[grid-template-rows,visibility] duration-300 ease-out motion-reduce:transition-none" :class="(overridden ?? restrictionsRequireAttention) ? 'grid-rows-[1fr]' : 'grid-rows-[0fr] invisible'">
 <div class="overflow-hidden">
 <template x-if="restrictionRows.length > 0">
 <div class="overflow-x-auto">
 <table class="min-w-full divide-y divide-[var(--color-line)] text-sm">
 <caption class="sr-only">{{ __('workbench.output.restrictions.title') }}</caption>
 <thead class="bg-[var(--color-field-muted)] text-left text-xs font-semibold tracking-[0.14em] text-[var(--color-ink-soft)] uppercase">
 <tr>
 <th scope="col" class="px-5 py-3">{{ __('workbench.output.restrictions.substance') }}</th>
 <th scope="col" class="px-5 py-3">{{ __('workbench.output.restrictions.rule') }}</th>
 <th scope="col" class="px-5 py-3">{{ __('workbench.output.declarations.formula_percent') }}</th>
 <th scope="col" class="px-5 py-3">{{ __('workbench.output.restrictions.limit') }}</th>
 <th scope="col" class="px-5 py-3">{{ __('workbench.output.common.status') }}</th>
 <th scope="col" class="px-5 py-3">{{ __('workbench.output.common.sources') }}</th>
 </tr>
 </thead>
 <tbody class="divide-y divide-[var(--color-line)] bg-white">
 <template x-for="(row, index) in restrictionRows" :key="`${row.substance_id}-${row.rule_type}`">
 <tr :class="index % 2 === 1 ? 'sk-row-stripe' : ''">
 <td class="px-5 py-2 align-top">
 <p class="font-medium text-[var(--color-ink-strong)]" x-text="row.substance_name"></p>
 <p class="mt-1 text-xs text-[var(--color-ink-soft)]" x-text="row.entity_type"></p>
 </td>
 <td class="px-5 py-2 align-top text-[var(--color-ink-soft)]" x-text="row.rule_type"></td>
 <td class="numeric px-5 py-2 align-top font-medium text-[var(--color-ink-strong)]"><span class="sk-decimal-aligned" :style="decimalAlignmentStyle(row.percent_of_formula)" x-text="`${format(row.percent_of_formula, 5)}%`"></span></td>
 <td class="numeric px-5 py-2 align-top text-[var(--color-ink-soft)]"><span class="sk-decimal-aligned" :style="decimalAlignmentStyle(row.max_percent)" x-text="row.max_percent === null || row.max_percent === undefined ? '—' : `${format(row.max_percent, 5)}%`"></span></td>
 <td class="px-5 py-2 align-top">
 <span class="inline-flex rounded-full border px-2.5 py-1 text-xs font-semibold" :class="restrictionStatusStyle(row.status)" x-text="row.status_label"></span>
 </td>
 <td class="px-5 py-2 align-top text-[var(--color-ink-soft)]">
 <template x-for="(source, idx) in row.source_ingredients" :key="`${source}-${idx}`">
 <span class="mr-2 inline-flex items-center gap-1"><span x-show="row.source_is_user_owned?.[idx]" class="inline-block size-1.5 rounded-full bg-[var(--color-ink-soft)] opacity-60" title="{{ __('workbench.output.common.user_owned') }}"></span><span x-text="source"></span></span>
 </template>
 </td>
 </tr>
 </template>
 </tbody>
 </table>
 </div>
 </template>

 <template x-if="restrictionRows.length === 0 && restrictionsNotChecked">
 <div class="px-5 py-6 text-sm text-[var(--color-ink-soft)]">
 {{ __('workbench.output.restrictions.not_checked') }}
 </div>
 </template>

 <template x-if="restrictionRows.length === 0 && ! restrictionsNotChecked && ! restrictionsHaveNoRules">
 <div class="px-5 py-6 text-sm text-[var(--color-ink-soft)]">
 {{ __('workbench.output.restrictions.empty') }}
 </div>
 </template>

 <template x-if="restrictionsHaveStarterRules">
 <p class="border-t border-[var(--color-line)] px-5 py-3 text-xs leading-5 text-[var(--color-ink-soft)]">{{ __('workbench.output.restrictions.starter_rule_note') }}</p>
 </template>

 <template x-if="restrictionWarnings.length > 0">
 <div class="space-y-2 border-t border-[var(--color-line)] px-5 py-4">
 <template x-for="warning in restrictionWarnings" :key="warning">
 <p class="rounded-lg border border-[var(--color-warning-soft)] bg-[var(--color-warning-soft)] px-3 py-2 text-xs text-[var(--color-warning-strong)]" x-text="warning"></p>
 </template>
 </div>
 </template>
 </div>
 </div>
</section>
