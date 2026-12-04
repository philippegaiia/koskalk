@php
    $isCosmeticWorkbench = $isCosmeticWorkbench ?? false;
    $isPublicCalculator = $isPublicCalculator ?? false;
@endphp

<div x-show="activeWorkbenchTab === 'output'" x-cloak role="tabpanel" aria-labelledby="tab-output" id="panel-output" class="space-y-6 pb-24">
@unless ($isPublicCalculator || ($isGuestCalculator ?? false))
 <template x-if="needsCatalogReview && hasCurrentFormula">
 <section data-catalog-review-panel class="rounded-lg border border-[var(--color-line)] bg-[var(--color-panel)] px-4 py-3" aria-labelledby="catalog-review-heading">
 <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
 <div class="min-w-0">
 <h2 id="catalog-review-heading" class="text-sm font-medium text-[var(--color-ink-strong)]">{{ __('workbench.catalog_review.title') }}</h2>
 <p x-show="catalogReview?.reviewed_at" class="mt-1 text-xs text-[var(--color-ink-soft)]" x-text="t('catalog_review.last_reviewed', { date: formatCatalogReviewDate(catalogReview?.reviewed_at) })"></p>
 </div>
 <template x-if="canMarkCatalogReviewed">
 <button type="button" data-mark-catalog-reviewed @click="markCatalogReviewed()" :disabled="!canWriteRecipe || catalogReviewSaving" class="sk-btn sk-btn-outline min-h-11 shrink-0 whitespace-nowrap py-2.5" x-text="catalogReviewSaving ? t('catalog_review.marking') : t('catalog_review.mark_reviewed')"></button>
 </template>
 </div>
 <template x-if="catalogReviewChangedIngredients.length > 0">
 <div class="mt-3">
 <p class="text-xs font-medium text-[var(--color-ink-strong)]">{{ __('workbench.catalog_review.changed_ingredients') }}</p>
 <ul class="mt-1 list-disc space-y-1 pl-5 text-sm leading-6 text-[var(--color-ink-soft)]">
 <template x-for="change in catalogReviewChangedIngredients" :key="change.ingredient_id">
 <li><span class="font-medium text-[var(--color-ink-strong)]" x-text="change.name || t('catalog_review.unnamed_ingredient')"></span> <span class="text-xs" x-text="'· ' + t('catalog_review.changed_on', { date: formatCatalogReviewDate(change.changed_at) })"></span></li>
 </template>
 </ul>
 </div>
 </template>
 <p x-show="canMarkCatalogReviewed" class="mt-3 text-xs text-[var(--color-ink-soft)]">{{ __('workbench.catalog_review.help') }}</p>
 </section>
 </template>
 <template x-if="catalogReviewStatus">
 <p role="status" class="text-sm text-[var(--color-ink-soft)]" x-text="catalogReviewStatus"></p>
 </template>
@endunless
@if ($isCosmeticWorkbench)
 <section class="sk-card p-5" aria-labelledby="output-cosmetic-heading">
 <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
 <div class="min-w-0">
 <h2 id="output-cosmetic-heading" class="sk-eyebrow">{{ __('workbench.output.cosmetic.title') }} <x-contextual-help.trigger topic="cosmetic.output_basis" :topics="$contextualHelp['topics'] ?? []" /></h2>
 <p class="mt-1 max-w-3xl text-sm text-[var(--color-ink-soft)]">{{ __('workbench.output.cosmetic.help') }}</p>
 </div>
 <div class="flex flex-col items-start gap-3 lg:items-end">
 @includeUnless(($isGuestCalculator ?? false), 'livewire.dashboard.partials.recipe-workbench.label-market-switcher')
 <span class="rounded-full border border-[var(--color-line)] bg-[var(--color-panel)] px-3 py-1.5 text-xs font-medium text-[var(--color-ink-soft)]">{{ __('workbench.output.cosmetic.basis') }}</span>
 </div>
 </div>

 <div class="mt-4 grid gap-3 md:grid-cols-3">
 <div class="sk-inset p-4">
 <p class="sk-eyebrow">{{ __('workbench.output.cosmetic.batch_quantity') }}</p>
 <p class="numeric mt-3 text-2xl font-semibold text-[var(--color-ink-strong)]" x-text="`${format(cosmeticOutputIngredientTotalWeight, 3)} ${oilUnit}`"></p>
 </div>
 <div class="sk-inset p-4">
 <p class="sk-eyebrow">{{ __('workbench.output.cosmetic.formula_total') }}</p>
 <p class="numeric mt-3 text-2xl font-semibold text-[var(--color-ink-strong)]" x-text="`${formatPercentageTotal(totalOilPercentage())}%`"></p>
 </div>
 <div class="sk-inset p-4">
 <p class="sk-eyebrow">{{ __('workbench.output.cosmetic.ingredient_rows') }}</p>
 <p class="numeric mt-3 text-2xl font-semibold text-[var(--color-ink-strong)]" x-text="cosmeticFormulaRows().length"></p>
 </div>
 </div>
 </section>

 <section class="sk-card p-5" aria-labelledby="output-cosmetic-ingredients-heading">
 <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
 <div class="min-w-0">
 <h2 id="output-cosmetic-ingredients-heading" class="sk-eyebrow">{{ __('workbench.output.cosmetic.ingredients_title') }}</h2>
 <p class="mt-1 max-w-3xl text-sm text-[var(--color-ink-soft)]">{{ __('workbench.output.cosmetic.ingredients_help') }}</p>
 </div>
 </div>

 <template x-if="cosmeticOutputIngredientRows.length > 0">
 <div class="mt-4 overflow-x-auto rounded-lg border border-[var(--color-line)] bg-white">
 <table class="min-w-full text-sm">
 <caption class="sr-only">{{ __('workbench.output.cosmetic.ingredients_title') }}</caption>
 <thead class="bg-[var(--color-field-muted)] text-left text-xs font-semibold tracking-[0.14em] text-[var(--color-ink-soft)] uppercase">
 <tr>
 <th scope="col" class="px-4 py-3">{{ __('workbench.output.common.ingredient') }}</th>
 <th scope="col" class="px-4 py-3">{{ __('workbench.output.common.phase') }}</th>
 <th scope="col" class="px-4 py-3">{{ __('workbench.output.common.formula_percent') }}</th>
 <th scope="col" class="px-4 py-3" x-text="t('output.common.weight', { unit: oilUnit })"></th>
 </tr>
 </thead>
 <tbody>
 <template x-for="(row, index) in cosmeticOutputIngredientRows" :key="row.id">
 <tr :class="index % 2 === 1 ? 'sk-row-stripe' : ''">
 <td class="px-4 py-2 align-top">
 <p class="font-medium text-[var(--color-ink-strong)]" x-text="row.label_name"></p>
 <p x-show="row.common_name && row.common_name !== row.label_name" class="mt-1 text-xs text-[var(--color-ink-soft)]" x-text="row.common_name"></p>
 </td>
 <td class="px-4 py-2 align-top text-[var(--color-ink-soft)]" x-text="row.phase"></td>
 <td class="numeric px-4 py-2 align-top font-medium text-[var(--color-ink-strong)]"><span class="sk-decimal-aligned" :style="decimalAlignmentStyle(row.percentage)" x-text="`${format(row.percentage, 2)}%`"></span></td>
 <td class="numeric px-4 py-2 align-top text-[var(--color-ink-soft)]"><span class="sk-decimal-aligned" :style="decimalAlignmentStyle(row.weight)" x-text="format(row.weight, 3)"></span></td>
 </tr>
 </template>
 <tr class="bg-[var(--color-panel)]">
 <td class="px-4 py-2 font-semibold text-[var(--color-ink-strong)]">{{ __('workbench.output.common.total') }}</td>
 <td class="px-4 py-2 text-[var(--color-ink-soft)]">{{ __('workbench.output.cosmetic.full_formula') }}</td>
 <td class="numeric px-4 py-2 font-semibold text-[var(--color-ink-strong)]"><span class="sk-decimal-aligned" :style="decimalAlignmentStyle(cosmeticOutputIngredientTotalPercent)" x-text="`${formatPercentageTotal(cosmeticOutputIngredientTotalPercent)}%`"></span></td>
 <td class="numeric px-4 py-2 text-[var(--color-ink-soft)]"><span class="sk-decimal-aligned" :style="decimalAlignmentStyle(cosmeticOutputIngredientTotalWeight)" x-text="format(cosmeticOutputIngredientTotalWeight, 3)"></span></td>
 </tr>
 </tbody>
 </table>
 </div>
 </template>
 <template x-if="cosmeticOutputIngredientRows.length === 0">
 <div class="mt-4 rounded-lg bg-[var(--color-field)] px-4 py-5 text-sm text-[var(--color-ink-soft)]">
 {{ __('workbench.output.cosmetic.empty') }}
 </div>
 </template>
 </section>

 @include('livewire.dashboard.partials.recipe-workbench.ingredient-list-preview')
 @includeUnless(($isGuestCalculator ?? false), 'livewire.dashboard.partials.recipe-workbench.restrictions-preview')
@else
 <section class="sk-card p-5" aria-labelledby="output-soap-heading">
 <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
 <div class="min-w-0">
 <h2 id="output-soap-heading" class="sk-eyebrow">{{ ($isLiquidSoapWorkbench ?? false) ? __('workbench.output.soap.liquid_title') : __('workbench.output.soap.title') }} <x-contextual-help.trigger topic="soap.output_basis" :topics="$contextualHelp['topics'] ?? []" /></h2>
 <p class="mt-1 max-w-3xl text-sm text-[var(--color-ink-soft)]">{{ ($isLiquidSoapWorkbench ?? false) ? __('workbench.output.soap.liquid_help') : __('workbench.output.soap.help') }}</p>
 </div>
 <div class="flex flex-col items-start gap-3 lg:items-end">
 @includeUnless(($isGuestCalculator ?? false), 'livewire.dashboard.partials.recipe-workbench.label-market-switcher')
 <span class="rounded-full border border-[var(--color-line)] bg-[var(--color-panel)] px-3 py-1.5 text-xs font-medium text-[var(--color-ink-soft)]">{{ ($isLiquidSoapWorkbench ?? false) ? __('workbench.output.soap.liquid_basis') : __('workbench.output.soap.basis') }}</span>
 </div>
 </div>

 <div class="mt-4" aria-labelledby="output-soap-composition-heading">
 <div class="overflow-hidden rounded-lg border border-[var(--color-line)] bg-white">
 <div class="border-b border-[var(--color-line)] bg-[var(--color-panel)] px-4 py-3">
 <h3 id="output-soap-composition-heading" class="font-medium text-[var(--color-ink-strong)]">{{ ($isLiquidSoapWorkbench ?? false) ? __('workbench.output.soap.liquid_composition') : __('workbench.output.soap.composition') }}</h3>
 <p class="mt-1 text-xs leading-5 text-[var(--color-ink-soft)]">{{ ($isLiquidSoapWorkbench ?? false) ? __('workbench.output.soap.liquid_composition_help') : __('workbench.output.soap.composition_help') }}</p>
 </div>
 @if ($isLiquidSoapWorkbench ?? false)
 <p class="border-b border-[var(--color-line)] bg-[var(--color-field)] px-4 py-3 text-xs leading-5 text-[var(--color-ink-soft)]">{{ __('workbench.output.soap.liquid_label_basis_help') }}</p>
 @else
 <p class="border-b border-[var(--color-line)] bg-[var(--color-field)] px-4 py-3 text-xs leading-5 text-[var(--color-ink-soft)]" x-text="t('output.soap.label_basis_help', { percent: curedWaterPercentageLabel })"></p>
 @endif
 <template x-if="curedSoapIngredientRows.length > 0">
 <div class="overflow-x-auto">
 <table class="w-full min-w-[52rem] table-fixed text-sm">
 <caption class="sr-only">{{ ($isLiquidSoapWorkbench ?? false) ? __('workbench.output.soap.liquid_composition') : __('workbench.output.soap.composition') }}</caption>
 <colgroup>
 <col class="w-12">
 <col class="w-2/5">
 <col>
 <col class="w-40">
 <col>
 </colgroup>
 <thead class="bg-[var(--color-field-muted)] text-left text-xs font-semibold text-[var(--color-ink-soft)]">
 <tr>
 <th scope="col" class="px-4 py-3 text-center">#</th>
 <th scope="col" class="px-4 py-3">{{ __('workbench.output.common.label') }}</th>
 <th scope="col" class="px-4 py-3">{{ __('workbench.output.common.role') }}</th>
 <th scope="col" class="px-4 py-3 text-center">{{ __('workbench.output.common.soap_percent') }}</th>
 <th scope="col" class="px-4 py-3">{{ __('workbench.output.common.sources') }}</th>
 </tr>
 </thead>
 <tbody>
 <template x-for="(row, index) in curedSoapIngredientRows" :key="row.label">
 <tr :class="index % 2 === 1 ? 'sk-row-stripe' : ''" :data-excess-lye="isExcessLyeRow(row) ? 'true' : null">
 <td class="numeric px-4 py-2 align-middle text-center text-xs text-[var(--color-ink-soft)]" x-text="index + 1"></td>
 <td class="px-4 py-2 align-middle font-medium" :class="isExcessLyeRow(row) ? 'text-[var(--color-danger-strong)]' : 'text-[var(--color-ink-strong)]'" x-text="row.display_label || row.label"></td>
 <td class="px-4 py-2 align-middle" :class="isExcessLyeRow(row) ? 'font-medium text-[var(--color-danger-strong)]' : 'text-[var(--color-ink-soft)]'" x-text="outputRowKindLabel(row)"></td>
 <td class="numeric px-4 py-2 align-middle font-medium text-[var(--color-ink-strong)]"><span class="sk-decimal-aligned block" :style="decimalAlignmentStyle(row.percent_of_cured_basis)" x-text="formatCompositionPercentage(row.percent_of_cured_basis)"></span></td>
 <td class="px-4 py-2 align-middle text-[var(--color-ink-soft)]">
     <div data-composition-sources class="truncate" :title="(row.source_ingredients ?? []).join(', ')">
         <template x-for="(source, idx) in row.source_ingredients" :key="idx">
             <span><span x-text="idx > 0 ? ', ' : ''"></span><span x-show="row.source_is_user_owned?.[idx]" class="mr-1 inline-block size-1.5 rounded-full bg-[var(--color-ink-soft)] align-middle opacity-60" title="{{ __('workbench.output.common.user_owned') }}"></span><span x-text="source"></span></span>
         </template>
     </div>
 </td>
 </tr>
 </template>
 <tr class="bg-[var(--color-panel)]">
 <td class="px-4 py-2"></td>
 <td class="px-4 py-2 font-semibold text-[var(--color-ink-strong)]">{{ __('workbench.output.common.total') }}</td>
 <td class="px-4 py-2 text-[var(--color-ink-soft)]">{{ ($isLiquidSoapWorkbench ?? false) ? __('workbench.output.soap.liquid_total_basis') : __('workbench.output.soap.cured_basis') }}</td>
 <td class="numeric px-4 py-2 font-semibold text-[var(--color-ink-strong)]"><span class="sk-decimal-aligned block" :style="decimalAlignmentStyle(curedSoapIngredientTotalPercent)" x-text="`${formatPercentageTotal(curedSoapIngredientTotalPercent)}%`"></span></td>
 <td class="px-4 py-2"></td>
 </tr>
 </tbody>
 </table>
 </div>
 </template>
 <template x-if="curedSoapExcessLyeRows.length > 0">
 <p role="alert" class="border-t border-[var(--color-danger-soft)] bg-[var(--color-danger-soft)] px-4 py-3 text-sm text-[var(--color-danger-strong)]" x-text="t('output.soap.excess_lye_warning', { percent: curedSoapExcessLyePercentLabel })"></p>
 </template>
 <template x-if="curedSoapIngredientRows.length === 0">
 <div class="px-4 py-5 text-sm text-[var(--color-ink-soft)]">
 {{ __('workbench.output.soap.empty') }}
 </div>
 </template>
 </div>
 </div>

 <details class="mt-4 rounded-lg border border-[var(--color-line)]" data-incorporated-composition>
 <summary class="cursor-pointer rounded-lg px-4 py-3 text-sm font-medium text-[var(--color-ink-strong)] hover:bg-[var(--color-panel-strong)] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--color-active)]">
 {{ __('workbench.output.soap.incorporated_composition') }}
 </summary>
 <p class="border-t border-[var(--color-line)] px-4 py-3 text-xs leading-5 text-[var(--color-ink-soft)]">{{ __('workbench.output.soap.incorporated_help') }}</p>
 <template x-if="incorporatedSoapIngredientRows.length > 0">
 <div class="overflow-x-auto">
 <table class="w-full min-w-[60rem] table-fixed text-sm">
 <caption class="sr-only">{{ __('workbench.output.soap.incorporated_composition') }}</caption>
 <colgroup>
 <col class="w-12">
 <col class="w-2/5">
 <col>
 <col class="w-40">
 <col class="w-40">
 </colgroup>
 <thead class="bg-[var(--color-field-muted)] text-left text-xs font-semibold text-[var(--color-ink-soft)]">
 <tr>
 <th scope="col" class="px-4 py-3 text-center">#</th>
 <th scope="col" class="px-4 py-3">{{ __('workbench.output.common.ingredient') }}</th>
 <th scope="col" class="px-4 py-3">{{ __('workbench.output.common.inci_name') }}</th>
 <th scope="col" class="px-4 py-3 text-center">{{ __('workbench.output.soap.percent_total_formula') }}</th>
 <th scope="col" class="px-4 py-3 text-center">{{ __('workbench.output.soap.percent_of_oils') }}</th>
 </tr>
 </thead>
 <tbody class="bg-white">
 <template x-for="(row, index) in incorporatedSoapIngredientRows" :key="row.label">
 <tr :class="index % 2 === 1 ? 'sk-row-stripe' : ''">
 <td class="numeric px-4 py-2 text-center text-xs text-[var(--color-ink-soft)]" x-text="index + 1"></td>
 <td class="px-4 py-2">
 <p class="flex items-center gap-1 font-medium text-[var(--color-ink-strong)]">
 <span x-text="outputIngredientCommonName(row) || row.display_label || row.label"></span>
 <span x-show="row.source_is_user_owned?.some(Boolean)" class="inline-block size-1.5 rounded-full bg-[var(--color-ink-soft)] opacity-60" title="{{ __('workbench.output.common.user_owned') }}"></span>
 </p>

 </td>
 <td class="px-4 py-2 break-words text-[var(--color-ink-soft)]" x-text="row.display_label || row.label"></td>
 <td class="numeric px-4 py-2 font-medium text-[var(--color-ink-strong)]"><span class="sk-decimal-aligned block" :style="decimalAlignmentStyle(row.percent_of_formula)" x-text="`${format(row.percent_of_formula, 3)}%`"></span></td>
 <td class="numeric px-4 py-2 font-medium text-[var(--color-ink-strong)]"><span class="sk-decimal-aligned block" :style="decimalAlignmentStyle(incorporatedPercentOfOils(row))" x-text="incorporatedPercentOfOils(row) === null ? '—' : `${format(incorporatedPercentOfOils(row), 2)}%`"></span></td>
 </tr>
 </template>
 <tr class="bg-[var(--color-panel)]">
 <td class="px-4 py-2"></td>
 <td colspan="2" class="px-4 py-2 font-semibold text-[var(--color-ink-strong)]">{{ __('workbench.output.common.total') }}</td>
 <td class="numeric px-4 py-2 font-semibold text-[var(--color-ink-strong)]"><span class="sk-decimal-aligned block" :style="decimalAlignmentStyle(incorporatedSoapIngredientTotalPercent)" x-text="`${formatPercentageTotal(incorporatedSoapIngredientTotalPercent)}%`"></span></td>
 <td class="px-4 py-2"></td>
 </tr>
 </tbody>
 </table>
 </div>
 </template>
 <template x-if="incorporatedSoapIngredientRows.length === 0">
 <p class="px-4 py-5 text-sm text-[var(--color-ink-soft)]">{{ __('workbench.output.soap.incorporated_empty') }}</p>
 </template>
 </details>
 </section>

 @include('livewire.dashboard.partials.recipe-workbench.ingredient-list-preview')
 @includeUnless(($isGuestCalculator ?? false), 'livewire.dashboard.partials.recipe-workbench.restrictions-preview')

 <template x-if="curedSoapIngredientRows.some(row => row.source_is_user_owned?.some(Boolean)) || (activeIngredientListVariant?.declaration_rows ?? []).some(row => row.source_is_user_owned?.some(Boolean))">
      <p class="px-1 text-[0.6875rem] leading-4 text-[var(--color-ink-soft)]">
         <span class="mr-1 inline-block size-1.5 rounded-full bg-[var(--color-ink-soft)] opacity-60"></span>
         {{ __('workbench.output.common.user_owned_help') }}
     </p>
 </template>
@endif

 @if ($isGuestCalculator ?? false)
 <x-workflow-action-bar max-width="max-w-app" data-guest-output-action-bar>
     <x-slot:leading><p class="text-xs text-[var(--color-ink-soft)]" x-text="guestStorageMessage"></p></x-slot:leading>
     <button type="button" @click="printGuestFormula()" :disabled="!guestCanPrint || guestOutputPending" class="sk-btn sk-btn-outline min-h-11 gap-2 whitespace-nowrap">
         <x-action-icon name="printer" />{{ __('formula_documents.actions.print_short') }}
     </button>
 </x-workflow-action-bar>
 @elseif (! $isPublicCalculator)
        <x-workflow-action-bar max-width="max-w-app" data-output-save-bar>
 <x-slot:leading>
 <p role="status" class="text-sm font-medium" :class="saveStatus === 'error' ? 'text-[var(--color-danger-strong)]' : 'text-[var(--color-ink-soft)]'" x-text="draftDiagnostic.value"></p>
 </x-slot:leading>
 <button type="button" @click="publish()" :disabled="!canPublishChanges" class="sk-btn sk-btn-primary disabled:bg-[var(--color-line)] disabled:text-[var(--color-ink-soft)]">
 <span x-text="isFormulaLocked ? t('header.locked') : (isSaving ? t('header.saving') : t('header.save'))"></span>
 </button>
 </x-workflow-action-bar>
 @endif
</div>
