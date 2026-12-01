@if ($isGuestCalculator ?? false)
<section class="sk-card p-5" aria-labelledby="guest-ingredient-list-heading">
    <h2 id="guest-ingredient-list-heading" class="sk-eyebrow" x-text="guestText(guestLabeling.incomplete ? 'label_incomplete' : 'label_draft')"></h2>
    <p class="mt-3 text-sm leading-6 text-[var(--color-ink-strong)]" x-text="guestLabeling.text || guestText('results_empty')"></p>
    <p class="mt-3 text-xs text-[var(--color-ink-soft)]">{{ __('calculators.allergens_unchecked') }}</p>
    <div x-show="guestWarnings.length" x-cloak class="mt-4 rounded-lg border border-[var(--color-line)] px-4 py-3">
        <ul class="list-inside list-disc space-y-1 text-xs leading-5 text-[var(--color-ink-soft)]">
            <template x-for="(warning, index) in guestWarnings" :key="index"><li x-text="warning"></li></template>
        </ul>
    </div>
</section>
@else
@php($isCosmeticWorkbench = $isCosmeticWorkbench ?? false)

<section class="sk-card p-5" aria-labelledby="ingredient-list-preview-heading">
 <div class="min-w-0">
 <h2 id="ingredient-list-preview-heading" class="sk-eyebrow">{{ __('workbench.output.lists.title') }}</h2>
 <p class="mt-1 max-w-3xl text-sm text-[var(--color-ink-soft)]">{{ __('workbench.output.lists.help') }}</p>
 </div>

 <template x-if="ingredientListVariants.length > 1">
 <div class="mt-4 flex flex-wrap gap-2" role="radiogroup" aria-label="{{ __('workbench.output.lists.format') }}">
 <template x-for="variant in ingredientListVariants" :key="variant.key">
 <button
 type="button"
 role="radio"
 :aria-checked="(activeIngredientListVariantKey === variant.key).toString()"
 @click="selectIngredientListVariant(variant.key)"
 :class="activeIngredientListVariantKey === variant.key
 ? 'border-[var(--color-active)] bg-[var(--color-active-soft)] text-[var(--color-active-strong)]'
 : 'border-[var(--color-line)] bg-[var(--color-panel)] text-[var(--color-ink-soft)] hover:bg-[var(--color-panel-strong)]'"
 class="rounded-full border px-4 py-2.5 text-xs font-medium transition"
 x-text="ingredientListVariantLabel(variant.key)"
 ></button>
 </template>
 </div>
 </template>

 @if ($isCosmeticWorkbench)
 <div x-cloak x-show="ingredientListUndo" role="status" aria-live="polite" class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-[var(--color-active-soft)] bg-[var(--color-active-soft)] px-4 py-3 text-sm text-[var(--color-active-strong)]">
 <span x-text="ingredientListUndo?.message"></span>
 <button type="button" @click="undoIngredientListChange()" class="sk-btn min-h-11 border border-[var(--color-active)] bg-[var(--color-panel)] text-[var(--color-active-strong)] hover:bg-[var(--color-active-soft)] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--color-active)]">
 {{ __('workbench.messages.undo') }}
 </button>
 </div>
 @else
 <div x-cloak x-show="ingredientListUndo" role="status" aria-live="polite" class="mt-4 flex items-center gap-2 rounded-lg border border-[var(--color-active-soft)] bg-[var(--color-active-soft)] px-3 py-1.5 text-sm text-[var(--color-active-strong)]">
 <span class="min-w-0 flex-1 truncate" x-text="ingredientListUndo?.message"></span>
 <button type="button" @click="undoIngredientListChange()" class="inline-flex min-h-8 shrink-0 items-center rounded-md px-2.5 font-semibold text-[var(--color-active-strong)] hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--color-active)]">
 {{ __('workbench.messages.undo') }}
 </button>
 <button type="button" @click="ingredientListUndo = null" aria-label="{{ __('navigation.actions.dismiss_notification') }}" class="grid size-8 shrink-0 place-items-center text-[var(--color-active-strong)] hover:text-[var(--color-ink-strong)] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--color-active)]">
 <x-action-icon name="close" />
 </button>
 </div>
 @endif

 <div class="mt-5 grid items-stretch gap-5 xl:grid-cols-2">
 <div class="flex flex-col gap-5">
 <section class="sk-inset flex flex-1 flex-col px-5 py-4" aria-labelledby="generated-inci-list-heading">
 <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
 <div class="min-w-0 sm:max-w-64">
 <h3 id="generated-inci-list-heading" class="text-base font-semibold text-[var(--color-ink-strong)]" x-text="ingredientDeclarationHeading">{{ __('workbench.output.lists.inci') }}</h3>
 <p x-cloak x-show="usesUsIngredientDeclaration && formulaName" class="mt-1 break-words text-sm font-medium text-[var(--color-ink-strong)]" x-text="formulaName"></p>
 <p class="mt-1 text-xs leading-5 text-[var(--color-ink-soft)]" x-text="ingredientListVariantHelperText"></p>
 </div>
 <div class="flex shrink-0 flex-nowrap items-center gap-2">
 <template x-if="curedSoapOutputListText">
 <button type="button" @click="copyIngredientList(curedSoapOutputListText, 'generated-inci')" class="sk-btn sk-btn-outline" :disabled="ingredientDeclarationMarketPending">
 {{ __('workbench.output.lists.copy') }}
 </button>
 </template>
 <template x-if="curedSoapOutputListText">
 <button type="button" @click="useGeneratedIngredientListAsFinal()" class="sk-btn sk-btn-outline" :disabled="ingredientDeclarationMarketPending">
 {{ __('workbench.output.lists.use_generated') }}
 </button>
 </template>
 <template x-if="ingredientListCopyTarget === 'generated-inci' && ingredientListCopyMessage">
 <span role="status" aria-live="polite" class="text-xs text-[var(--color-ink-soft)]" x-text="ingredientListCopyMessage"></span>
 </template>
 </div>
 </div>

 <template x-if="usesUsIngredientDeclaration && (preparedMaterialNames.length || labelingWarnings.length)">
 <div role="status" class="mt-3 space-y-2 rounded-lg bg-[var(--color-warning-soft)] px-3 py-2 text-sm text-[var(--color-warning-strong)]">
 <template x-if="preparedMaterialNames.length">
 <p x-text="t('output.lists.us_blend_review', { materials: preparedMaterialNames.join(', ') })"></p>
 </template>
 <ul x-show="labelingWarnings.length" class="list-disc space-y-1 pl-5">
 <template x-for="warning in labelingWarnings" :key="warning">
 <li x-text="warning"></li>
 </template>
 </ul>
 </div>
 </template>

 <div class="mt-4 flex-1 rounded-lg bg-[var(--color-field)] px-4 py-4">
 <template x-if="curedSoapOutputListText">
 <p class="text-sm leading-7 font-medium text-[var(--color-ink-strong)]" x-text="curedSoapOutputListText"></p>
 </template>
 <template x-if="!curedSoapOutputListText">
 <p class="text-sm text-[var(--color-ink-soft)]">{{ __('workbench.output.lists.generated_empty') }}</p>
 </template>
 </div>
 </section>

 <section class="sk-inset px-5 py-4" aria-labelledby="final-inci-list-heading">
 <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
 <h3 id="final-inci-list-heading" class="text-base font-semibold text-[var(--color-ink-strong)]">{{ __('workbench.output.lists.final_inci') }}</h3>
 <div class="flex flex-wrap items-center gap-2">
 <template x-if="finalIngredientList">
 <button type="button" @click="copyIngredientList(finalIngredientList, 'final-inci')" class="sk-btn sk-btn-outline">
 {{ __('workbench.output.lists.copy') }}
 </button>
 </template>
 <template x-if="finalIngredientList">
 <button type="button" @click="clearFinalIngredientList()" class="sk-btn sk-btn-ghost">
 {{ __('workbench.output.lists.clear') }}
 </button>
 </template>
 <template x-if="ingredientListCopyTarget === 'final-inci' && ingredientListCopyMessage">
 <span role="status" aria-live="polite" class="text-xs text-[var(--color-ink-soft)]" x-text="ingredientListCopyMessage"></span>
 </template>
 </div>
 </div>
 <template x-if="finalIngredientListIsOutdated">
 <div class="mt-3 rounded-lg border border-[var(--color-warning-soft)] bg-[var(--color-warning-soft)] px-4 py-3 text-xs font-medium text-[var(--color-warning-strong)]">
 {{ __('workbench.output.lists.outdated') }}
 </div>
 </template>
 <textarea
 x-model="finalIngredientList"
 @input="touchFinalIngredientList()"
 rows="5"
 aria-label="{{ __('workbench.output.lists.final_inci') }}"
 class="mt-3 w-full resize-y rounded-lg border border-[var(--color-line)] bg-white px-4 py-3 text-sm leading-6 text-[var(--color-ink-strong)] outline-none transition focus:border-[var(--color-line-strong)]"
 placeholder="{{ __('workbench.output.lists.final_inci') }}"
 ></textarea>
 </section>
 </div>

 <div class="flex flex-col gap-5">
 <section class="sk-inset flex flex-1 flex-col px-5 py-4" aria-labelledby="generated-plain-list-heading">
 <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
 <div class="min-w-0">
 <h3 id="generated-plain-list-heading" class="text-base font-semibold text-[var(--color-ink-strong)]">{{ __('workbench.output.lists.plain') }}</h3>
 <p class="mt-1 text-xs leading-5 text-[var(--color-ink-soft)]">{{ __('workbench.output.lists.plain_help') }}</p>
 </div>
 <div class="flex flex-wrap items-center gap-2">
 <template x-if="generatedPlainLanguageListText">
 <button type="button" @click="copyIngredientList(generatedPlainLanguageListText, 'generated-plain')" class="sk-btn sk-btn-outline">
 {{ __('workbench.output.lists.copy') }}
 </button>
 </template>
 <template x-if="generatedPlainLanguageListText">
 <button type="button" @click="useGeneratedPlainIngredientListAsFinal()" class="sk-btn sk-btn-outline">
 {{ __('workbench.output.lists.use_generated') }}
 </button>
 </template>
 <template x-if="ingredientListCopyTarget === 'generated-plain' && ingredientListCopyMessage">
 <span role="status" aria-live="polite" class="text-xs text-[var(--color-ink-soft)]" x-text="ingredientListCopyMessage"></span>
 </template>
 </div>
 </div>
 <div class="mt-4 flex-1 rounded-lg bg-[var(--color-field)] px-4 py-4">
 <template x-if="generatedPlainLanguageListText">
 <p class="text-sm leading-7 font-medium text-[var(--color-ink-strong)]" x-text="generatedPlainLanguageListText"></p>
 </template>
 <template x-if="!generatedPlainLanguageListText">
 <p class="text-sm text-[var(--color-ink-soft)]">{{ __('workbench.output.lists.plain_empty') }}</p>
 </template>
 </div>
 </section>

 <section class="sk-inset px-5 py-4" aria-labelledby="final-plain-list-heading">
 <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
 <h3 id="final-plain-list-heading" class="text-base font-semibold text-[var(--color-ink-strong)]">{{ __('workbench.output.lists.final_plain') }}</h3>
 <div class="flex flex-wrap items-center gap-2">
 <template x-if="finalPlainIngredientList">
 <button type="button" @click="copyIngredientList(finalPlainIngredientList, 'final-plain')" class="sk-btn sk-btn-outline">
 {{ __('workbench.output.lists.copy') }}
 </button>
 </template>
 <template x-if="finalPlainIngredientList">
 <button type="button" @click="clearFinalPlainIngredientList()" class="sk-btn sk-btn-ghost">
 {{ __('workbench.output.lists.clear') }}
 </button>
 </template>
 <template x-if="ingredientListCopyTarget === 'final-plain' && ingredientListCopyMessage">
 <span role="status" aria-live="polite" class="text-xs text-[var(--color-ink-soft)]" x-text="ingredientListCopyMessage"></span>
 </template>
 </div>
 </div>
 <template x-if="finalPlainIngredientListIsOutdated">
 <div class="mt-3 rounded-lg border border-[var(--color-warning-soft)] bg-[var(--color-warning-soft)] px-4 py-3 text-xs font-medium text-[var(--color-warning-strong)]">
 {{ __('workbench.output.lists.outdated') }}
 </div>
 </template>
 <textarea
 x-model="finalPlainIngredientList"
 @input="touchFinalPlainIngredientList()"
 rows="5"
 aria-label="{{ __('workbench.output.lists.final_plain') }}"
 class="mt-3 w-full resize-y rounded-lg border border-[var(--color-line)] bg-white px-4 py-3 text-sm leading-6 text-[var(--color-ink-strong)] outline-none transition focus:border-[var(--color-line-strong)]"
 placeholder="{{ __('workbench.output.lists.final_plain') }}"
 ></textarea>
 </section>
 </div>
 </div>

 <template x-if="!usesUsIngredientDeclaration && labelingWarnings.length > 0">
 <div data-labeling-review class="mt-4 rounded-lg border border-[var(--color-line)] bg-[var(--color-panel)] px-4 py-3" role="alert">
 <p class="text-sm font-medium text-[var(--color-ink-strong)]">{{ __('workbench.qualities.review_title') }}</p>
 <ul class="mt-2 list-disc space-y-1.5 pl-5 text-sm leading-6 text-[var(--color-ink-soft)]">
 <template x-for="warning in labelingWarnings" :key="warning">
 <li x-text="warning"></li>
 </template>
 </ul>
 </div>
 </template>

 <div class="mt-5 overflow-hidden sk-inset" x-data="{ overridden: null }">
 <div class="flex flex-col gap-3 border-b border-[var(--color-line)] px-4 py-3 sm:flex-row sm:items-start sm:justify-between" aria-labelledby="declaration-details-heading">
 <div class="min-w-0">
 <h3 id="declaration-details-heading" class="font-medium text-[var(--color-ink-strong)]">{{ __('workbench.output.declarations.title') }}</h3>
 @if ($isCosmeticWorkbench)
 <p class="mt-1 text-xs text-[var(--color-ink-soft)]">{{ __('workbench.output.declarations.cosmetic_help') }}</p>
 @else
 <p class="mt-1 text-xs text-[var(--color-ink-soft)]">{{ ($isLiquidSoapWorkbench ?? false) ? __('workbench.output.declarations.liquid_help') : __('workbench.output.declarations.soap_help') }}</p>
 @endif
 </div>
 <button
 type="button"
 :aria-expanded="(overridden ?? declarationRowsRequireAttention).toString()"
 aria-controls="declaration-details-body"
 @click="overridden = !(overridden ?? declarationRowsRequireAttention)"
 class="inline-flex size-8 shrink-0 items-center justify-center rounded-full border border-[var(--color-line)] bg-[var(--color-panel)] text-[var(--color-ink-soft)] transition hover:bg-[var(--color-panel-strong)]"
 >
 <svg viewBox="0 0 16 16" fill="none" class="size-4 transition-transform duration-200 motion-reduce:transition-none" :class="(overridden ?? declarationRowsRequireAttention) ? 'rotate-180' : ''" aria-hidden="true">
 <path d="M4 6l4 4 4-4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" />
 </svg>
 </button>
 </div>

 <div id="declaration-details-body" class="grid transition-[grid-template-rows,visibility] duration-300 ease-out motion-reduce:transition-none" :class="(overridden ?? declarationRowsRequireAttention) ? 'grid-rows-[1fr]' : 'grid-rows-[0fr] invisible'">
 <div class="overflow-hidden">

 <template x-if="curedSoapDeclarationRows.length > 0">
 <div class="overflow-x-auto">
 <table class="min-w-full divide-y divide-[var(--color-line)] text-sm">
 <caption class="sr-only">{{ __('workbench.output.declarations.title') }}</caption>
 <thead class="bg-[var(--color-field-muted)] text-left text-xs font-semibold tracking-[0.14em] text-[var(--color-ink-soft)] uppercase">
 <tr>
 <th scope="col" class="px-4 py-3">{{ __('workbench.output.common.label') }}</th>
 <th scope="col" class="px-4 py-3">{{ __('workbench.output.common.sources') }}</th>
 <th scope="col" class="px-4 py-3">{{ $isCosmeticWorkbench ? __('workbench.output.declarations.formula_percent') : __('workbench.output.common.soap_percent') }}</th>
 <th scope="col" class="px-4 py-3">{{ __('workbench.output.declarations.threshold') }}</th>
 <th scope="col" class="px-4 py-3">{{ __('workbench.output.common.status') }}</th>
 <th scope="col" class="px-4 py-3">{{ __('workbench.output.declarations.notes') }}</th>
 </tr>
 </thead>
 <tbody class="divide-y divide-[var(--color-line)] bg-white text-[var(--color-ink-soft)]">
 <template x-for="(row, index) in curedSoapDeclarationRows" :key="row.label">
 <tr :class="index % 2 === 1 ? 'sk-row-stripe' : ''">
 <td class="px-4 py-2 font-medium text-[var(--color-ink-strong)]" x-text="row.label"></td>
 <td class="min-w-[10rem] px-4 py-2">
 <template x-for="(source, idx) in row.source_ingredients" :key="idx">
 <span class="mr-2 inline-flex items-center gap-1"><span x-show="row.source_is_user_owned?.[idx]" class="inline-block size-1.5 rounded-full bg-[var(--color-ink-soft)] opacity-60" title="{{ __('workbench.output.common.user_owned') }}"></span><span x-text="source"></span></span>
 </template>
 </td>
 <td class="numeric px-4 py-2 font-medium text-[var(--color-ink-strong)]"><span class="sk-decimal-aligned" :style="decimalAlignmentStyle(row.percent_of_cured_basis)" x-text="`${format(row.percent_of_cured_basis, 4)}%`"></span></td>
 <td class="numeric px-4 py-2"><span class="sk-decimal-aligned" :style="decimalAlignmentStyle(row.threshold_percent)" x-text="row.threshold_percent === null || row.threshold_percent === undefined ? '—' : `${format(row.threshold_percent, 3)}%`"></span></td>
 <td class="px-4 py-2 text-center">
 <span :class="declarationStatusClasses(row)" class="inline-flex justify-center rounded-full border px-3 py-1 text-[0.6875rem] font-medium leading-5" x-text="row.status_label"></span>
 </td>
 <td class="max-w-60 px-4 py-2 text-xs leading-5 [overflow-wrap:anywhere]" x-text="row.notes"></td>
 </tr>
 </template>
 </tbody>
 </table>
 </div>
 </template>

 <template x-if="curedSoapDeclarationRows.length === 0">
 <div class="px-4 py-6 text-sm text-[var(--color-ink-soft)]">
 {{ __('workbench.output.declarations.empty') }}
 </div>
 </template>

 <p class="border-t border-[var(--color-line)] px-4 py-3 text-xs leading-5 text-[var(--color-ink-soft)]">{{ __('workbench.output.declarations.disclaimer') }}</p>
 </div>
 </div>
 </div>
</section>

@endif
