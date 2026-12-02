import {
    categoryOptions as buildCategoryOptions,
    fattyAcidLabels as buildFattyAcidLabels,
    filterIngredients as filterIngredientCatalog,
    ingredientCategoryCode as getIngredientCategoryCode,
    ingredientFattyAcidRows as buildIngredientFattyAcidRows,
    ingredientInspectorRows as buildIngredientInspectorRows,
    ingredientMonogram as getIngredientMonogram,
    normalizedIfraProductCategoryId as getNormalizedIfraProductCategoryId,
    resolveTargetPhase as resolveIngredientTargetPhase,
    selectedIfraProductCategory as findSelectedIfraProductCategory,
    targetPhaseForCategory as getTargetPhaseForCategory,
} from './catalog';
import {
    serializeDraft as buildSerializedDraft,
    serializeRow as buildSerializedRow,
} from './payload';
import {
    persistWorkbench,
    refreshCalculationPreview as refreshWorkbenchCalculationPreview,
} from './bridge';
import {
    draftStateFromDraft as buildDraftStateFromDraft,
    snapshotStateFromSnapshot as buildSnapshotStateFromSnapshot,
} from './snapshot';
import { humanizeKey as humanizeText, productSizesFromPayload, roundTo } from './utils';
import { draftSignature } from './draft-signature';
import { formatDecimalInput, resolveNumberLocale } from './number-format';
import { MASS_UNITS, convertMass } from './mass';
import { copyText } from './clipboard';
import { createFormulaSection } from './sections/formula-section';
import { createOrganizationSection } from './sections/organization-section';
import { createPackagingSection } from './sections/packaging-section';
import { createCostingSection } from './sections/costing-section';
import { createPresentationSection } from './sections/presentation-section';
import { createVersionSection } from './sections/version-section';
import { createGuestSection } from './sections/guest-section';
import { createEditingSection } from './editing';
import { createRecipeWorkbenchOutputSection } from './outputs';

const workbenchMassUnits = typeof MASS_UNITS === 'undefined' ? ['g', 'kg', 'oz', 'lb'] : MASS_UNITS;
const convertWorkbenchMass = typeof convertMass === 'undefined'
    ? (value) => Number(value) || 0
    : convertMass;

/**
 * We compose the Alpine object from descriptor-preserving sections so getters
 * keep working while responsibilities become easier to scan and maintain.
 */
function defineSection(component, section) {
    Object.defineProperties(component, Object.getOwnPropertyDescriptors(section));
}

function defaultPhaseBlueprints(productFamilySlug) {
    if (productFamilySlug === 'cosmetic') {
        return [{ key: 'phase_a', name: 'Phase A' }];
    }

    return [
        { key: 'saponified_oils', name: 'Saponified Oils' },
        { key: 'lye_water', name: 'Lye Water' },
        { key: 'additives', name: 'Additives' },
        { key: 'fragrance', name: 'Fragrance And Aromatics' },
    ];
}

function phaseItemsForBlueprints(blueprints) {
    return blueprints.reduce((items, phase) => {
        items[phase.key] = [];

        return items;
    }, {});
}

const FORMULA_DIAGNOSTICS_PREFERENCE_KEY = 'soapkraft.formulaDiagnosticsDetailsOpen';
const NUMBER_LOCALE_PREFERENCE_KEY = 'soapkraft.numberLocale';

function storedNumberLocale() {
    try {
        return window.localStorage.getItem(NUMBER_LOCALE_PREFERENCE_KEY);
    } catch (error) {
        void error;

        return null;
    }
}

function resolvedNumberLocale(preferredLocale, numberLocaleOptions) {
    const supportedLocales = Object.keys(numberLocaleOptions);

    if (typeof resolveNumberLocale !== 'function') {
        return preferredLocale ?? supportedLocales[0] ?? 'en_US';
    }

    const browserLanguages = typeof navigator === 'undefined'
        ? []
        : (navigator.languages ?? [navigator.language]);

    return resolveNumberLocale(
        preferredLocale,
        supportedLocales,
        browserLanguages,
        storedNumberLocale(),
    );
}

function preferredFormulaDiagnosticsOpen() {
    try {
        const storedPreference = window.localStorage.getItem(FORMULA_DIAGNOSTICS_PREFERENCE_KEY);

        if (storedPreference !== null) {
            return storedPreference === 'true';
        }
    } catch (error) {
        void error;
    }

    return false;
}

function rowCanDriveSoapSaponification(row) {
    if (Array.isArray(row.available_phases)) {
        return row.available_phases.includes('saponified_oils');
    }

    if (typeof row.can_add_to_saponified_oils === 'boolean') {
        return row.can_add_to_saponified_oils;
    }

    return Number(row.koh_sap_value) > 0;
}

function canMoveSoapRowToPhase(row, sourcePhaseKey, targetPhaseKey) {
    if (sourcePhaseKey === targetPhaseKey) {
        return true;
    }

    const oilAdditivePhases = ['saponified_oils', 'additives'];

    if (!row
        || !oilAdditivePhases.includes(sourcePhaseKey)
        || !oilAdditivePhases.includes(targetPhaseKey)) {
        return false;
    }

    // Trusted soap chemistry, not the category, decides: waxes such as jojoba
    // saponify too. An oil that lost its soap chemistry may still leave the
    // oil phase for Additives.
    if (targetPhaseKey === 'additives') {
        return row.category === 'lipids' || rowCanDriveSoapSaponification(row);
    }

    return rowCanDriveSoapSaponification(row);
}

/**
 * This section owns the public state keys and the boot-time watchers that keep
 * the preview in sync while the user edits the workbench.
 */
function createRecipeWorkbenchState(payload, dirtyStateRegistry) {
    const initialSnapshot = payload.savedSnapshot ?? null;
    const initialDraft = payload.savedDraft ?? initialSnapshot?.draft ?? null;
    const productFamilySlug = payload.productFamily?.slug ?? 'soap';
    const isCosmeticFormula = productFamilySlug === 'cosmetic';
    const isLiquidSoapFormula = payload.productFamily?.soap_process === 'liquid_paste';
    const phaseOrder = Array.isArray(payload.phases) && payload.phases.length > 0
        ? payload.phases
        : defaultPhaseBlueprints(productFamilySlug);
    const numberLocaleOptions = payload.numberLocaleOptions ?? {};
    const numberLocale = resolvedNumberLocale(payload.numberLocale, numberLocaleOptions);
    const defaultMassGrams = isCosmeticFormula ? 100 : 1000;
    const initialMassUnit = workbenchMassUnits.includes(payload.preferredMassUnit)
        ? payload.preferredMassUnit
        : 'g';

    return {
        translations: payload.translations ?? {},
        t(path, replacements = {}) {
            const value = path.split('.').reduce((copy, segment) => copy?.[segment], this.translations);
            const text = typeof value === 'string' ? value : path;

            return Object.entries(replacements).reduce(
                (translated, [key, replacement]) => translated.replaceAll(`:${key}`, String(replacement)),
                text,
            );
        },
        activeWorkbenchTab: window.location.hash.replace('#', '') || 'formula',
        recipeId: payload.recipe?.id ?? null,
        canPersist: Boolean(payload.canPersist ?? false),
        numberLocale,
        numberLocaleOptions,
        productFamilySlug,
        productTypes: payload.productTypes ?? [],
        initialProductType: payload.productType ?? null,
        productTypeId: payload.productType?.id === null || payload.productType?.id === undefined ? '' : String(payload.productType.id),
        hasSavedFormula: Boolean(payload.recipe?.has_saved_formula ?? false),
        currentVersionId: payload.recipe?.current_version_id ?? null,
        currentVersionNumber: payload.recipe?.version_number ?? null,
        currentVersionIsDraft: payload.recipe?.is_current ?? true,
        isFormulaLocked: Boolean(payload.recipe?.is_locked ?? false),
        formulaName: isCosmeticFormula
            ? (payload.translations?.header?.new_cosmetic ?? 'New cosmetic product')
            : (isLiquidSoapFormula
                ? (payload.translations?.header?.new_liquid_soap ?? 'New liquid soap')
                : (payload.translations?.header?.new_soap ?? 'New soap')),
        oilUnit: initialMassUnit,
        oilWeight: convertWorkbenchMass(defaultMassGrams, 'g', initialMassUnit),
        manufacturingMode: isCosmeticFormula ? 'blend_only' : 'saponify_in_formula',
        exposureMode: isCosmeticFormula ? 'leave_on' : 'rinse_off',
        regulatoryRegime: payload.defaultRegulatoryRegime ?? 'none',
        savedRegulatoryRegime: null,
        editMode: 'percentage',
        lyeType: isLiquidSoapFormula ? 'koh' : 'naoh',
        kohPurity: 90,
        dualKohPercentage: 40,
        waterMode: isCosmeticFormula ? 'percent_of_oils' : 'lye_concentration',
        waterValue: isCosmeticFormula ? 38 : (isLiquidSoapFormula ? 28 : 30),
        superfat: isLiquidSoapFormula ? 0 : 5,
        curedWaterPercentage: payload.curedWaterPercentage ?? 11,
        search: '',
        activeCategory: isCosmeticFormula ? 'all' : 'lipids',
        ingredientBrowserOpen: Boolean(payload.guestCalculator),
        isComplianceSettingsOpen: false,
        isFattyAcidDetailsOpen: false,
        isFormulaSettingsOpen: initialDraft === null,
        formulaSettingsOverflow: initialDraft === null,
        isIfraCategoryModalOpen: false,
        showAllIfraCategories: false,
        isLyeLiquidCompositionOpen: false,
        formulaDiagnosticsPreferenceKey: FORMULA_DIAGNOSTICS_PREFERENCE_KEY,
        isFormulaDiagnosticsOpen: preferredFormulaDiagnosticsOpen(),
        ifraProductCategories: payload.ifraProductCategories ?? [],
        ifraGuidance: payload.ifraGuidance ?? { amendment: null, default_category_id: null, options: [], all_categories: [], milestones: [] },
        ifraCategorySelectionMode: initialDraft?.ifraCategorySelectionMode ?? 'automatic',
        regulatoryRegimes: payload.regulatoryRegimes ?? [],
        selectedIfraProductCategoryId: payload.defaultIfraProductCategoryId === null || payload.defaultIfraProductCategoryId === undefined ? '' : String(payload.defaultIfraProductCategoryId),
        finalIngredientList: '',
        finalIngredientListBasisHash: '',
        finalPlainIngredientList: '',
        finalPlainIngredientListBasisHash: '',
        ingredientListUndo: null,
        ingredients: payload.ingredients ?? [],
        manufacturedIngredients: payload.manufacturedIngredients ?? [],
        brandId: payload.savedDraft?.brandId ?? null,
        productCollectionId: payload.savedDraft?.productCollectionId ?? null,
        organizationBrands: payload.organization?.brands ?? [],
        organizationCollections: payload.organization?.collections ?? [],
        organizationGroupName: '',
        organizationGroupType: null,
        organizationMessage: '',
        organizationStatus: null,
        productionOutputType: 'finished_product',
        outputIngredientId: '',
        readyDelayDays: '',
        productReference: '',
        nominalContentValue: '',
        nominalContentUnit: 'g',
        manufacturedIngredientName: '',
        manufacturedIngredientStatus: 'idle',
        manufacturedIngredientMessage: '',
        backendCalculation: initialSnapshot?.calculation ?? null,
        backendLabeling: initialSnapshot?.labeling ?? null,
        backendRestrictions: initialSnapshot?.restrictions ?? null,
        catalogReview: initialDraft?.catalogReview ?? null,
        selectedIngredientListVariantKey: initialSnapshot?.labeling?.default_variant_key ?? (isCosmeticFormula ? 'incorporated_ingredients' : 'saponified_with_superfat'),
        savedRecipeUrl: payload.recipe?.saved_formula_url ?? null,
        ingredientListCopyMessage: '',
        ingredientListCopyTarget: '',
        ingredientListCopyTimer: null,
        calculationPreviewMessage: '',
        calculationPreviewTimer: null,
        isPreviewingCalculation: false,
        calculationPreviewPending: false,
        draggedRowId: null,
        draggedRowPhaseKey: null,
        dropTargetPhaseKey: null,
        dropTargetRowId: null,
        rowDragScrollFrame: null,
        rowDragScrollGeneration: 0,
        rowDragScrollClientY: null,
        rowDragScrollTimestamp: null,
        rowDropTargetElement: null,
        removedFormulaRowUndo: null,
        phaseOrder,
        pendingCosmeticPhaseRemoval: null,
        pendingCosmeticPhaseRemovalTrigger: null,
        pendingProductSizeRemoval: null,
        pendingProductSizeRemovalTrigger: null,
        saveStatus: null,
        saveMessage: '',
        saveErrorMessages: [],
        isSaving: false,
        costingId: payload.costing?.settings?.id ?? null,
        costingOilWeight: payload.costing?.settings?.oilWeightForCosting ?? null,
        costingOilUnit: payload.costing?.settings?.oilUnitForCosting ?? null,
        costingUnitsProduced: payload.costing?.settings?.unitsProduced ?? null,
        costingCurrency: payload.costing?.settings?.currency ?? payload.defaultCurrency ?? 'EUR',
        persistedCostingItemPrices: payload.costing?.item_prices ?? [],
        costingAlkaliIngredients: payload.costing?.alkali_ingredients ?? {},
        costingWaterIngredient: payload.costing?.water_ingredient ?? null,
        costingPriceByRowId: {},
        productSizes: productSizesFromPayload(payload.productSizes),
        selectedProductSizeKey: productSizesFromPayload(payload.productSizes)[0]?.key ?? null,
        costingProductSizeKey: productSizesFromPayload(payload.productSizes)[0]?.key ?? null,
        packagingPlanRows: (payload.packagingItems ?? []).map((row) => ({
            id: row.id ?? `packaging-plan-${Date.now()}-${Math.random().toString(16).slice(2)}`,
            product_size_key: row.product_size_key ?? null,
            packaging_item_id: row.packaging_item_id ?? null,
            name: row.name ?? '',
            material_code: row.material_code ?? null,
            components_per_unit: row.components_per_unit ?? 1,
            notes: row.notes ?? '',
        })),
        packagingCostRows: [],
        packagingCatalog: payload.packagingCatalog ?? payload.costing?.packaging_catalog ?? [],
        packagingCatalogForm: {
            id: null,
            name: '',
            material_code: '',
            unit_cost: '',
            currency: payload.costing?.settings?.currency ?? payload.defaultCurrency ?? 'EUR',
            notes: '',
        },
        packagingCatalogModalOpen: false,
        hasLoadedCosting: Boolean(payload.costingLoaded ?? payload.costing),
        defaultCurrency: payload.defaultCurrency ?? 'EUR',
        isLoadingCosting: false,
        costingSaveTimer: null,
        costingSaveSeq: 0,
        isSavingCosting: false,
        costingSaveStatus: null,
        costingSaveMessage: '',
        packagingCatalogStatus: null,
        packagingCatalogMessage: '',
        lastCalculationPhaseSignature: null,
        dirtyBaselineSignature: null,
        dirtyStateRegistry,
        unsavedBeforeUnloadHandler: null,
        unsavedNavigateHandler: null,
        lastAddedIngredientRowId: null,
        formulaItemLimit: payload.formulaItemLimit === null || payload.formulaItemLimit === undefined
            ? null
            : Math.max(0, Number(payload.formulaItemLimit)),
        formulaItemLimitMessage: '',
        lyeLiquidRowLimit: payload.lyeLiquidRowLimit === null || payload.lyeLiquidRowLimit === undefined
            ? 4
            : Math.max(0, Number(payload.lyeLiquidRowLimit)),
        phaseItems: phaseItemsForBlueprints(phaseOrder),

        init() {
            this.applyDraft(initialDraft);
            this.applySnapshot(initialSnapshot);
            this.initializeGuestCalculator?.();
            this.isLyeLiquidCompositionOpen = (this.phaseItems.lye_water ?? []).length > 0;
            this.initializeCostingState();
            this.resetPackagingCatalogForm();
            this.refreshDirtyBaseline();
            if (this.canPersist) {
                this.installUnsavedChangesGuard();
            }

            this.$watch('isFormulaDiagnosticsOpen', (isOpen) => {
                this.persistFormulaDiagnosticsPreference(isOpen);
            });

            if (this.activeWorkbenchTab === 'costing') {
                this.ensureCostingLoaded();
            }

            this.$watch('activeWorkbenchTab', (tab) => {
                if (tab === 'costing') {
                    this.ensureCostingLoaded();
                }
            });

            this.addDefaultSoapOil();

            ['oilWeight', 'manufacturingMode', 'exposureMode', 'regulatoryRegime', 'lyeType', 'kohPurity', 'dualKohPercentage', 'waterMode', 'waterValue', 'superfat', 'selectedIfraProductCategoryId', 'ifraCategorySelectionMode'].forEach((key) => {
                this.$watch(key, () => this.scheduleCalculationPreview());
            });

            if (this.isLiquidSoapFormula) {
                this.$watch('liquidProcess', () => this.scheduleCalculationPreview());
            }

            this.$watch('phaseItems', () => {
                this.reconcileCostingPrices();
                this.schedulePhaseItemPreviews();
            });

            this.lastCalculationPhaseSignature = this.currentCalculationPhaseSignature();

            /**
             * Existing drafts already arrive with a server-rendered snapshot, so
             * we avoid repeating the same preview request on first paint.
             */
            if (!initialSnapshot) {
                this.scheduleCalculationPreview();
            }

            void this.startEditingProtection();
        },

        destroy() {
            this.destroyGuestCalculator?.();
            this.cancelDroppedRowSettling();
            this.endRowDrag();
            this.removeUnsavedChangesGuard();
            this.destroyEditingProtection();

            if (typeof this.destroyOutputSection === 'function') {
                this.destroyOutputSection();
            }
        },

        /**
         * The bench root ignores Livewire re-renders, so saved-recipe facts that
         * only the server knows arrive with save and delete responses instead.
         */
        applySavedRecipeState(recipe) {
            if (!recipe || typeof recipe !== 'object') {
                return;
            }

            this.hasSavedFormula = Boolean(recipe.has_saved_formula);
            this.savedRecipeUrl = recipe.saved_formula_url ?? null;
            this.isFormulaLocked = Boolean(recipe.is_locked);
            this.setOutputRecipe?.(recipe.public_id ?? null);
        },

        toggleFormulaDiagnostics() {
            this.isFormulaDiagnosticsOpen = !this.isFormulaDiagnosticsOpen;
        },

        toggleFormulaSettings() {
            this.isFormulaSettingsOpen = !this.isFormulaSettingsOpen;

            if (this.formulaSettingsOverflowTimer) {
                clearTimeout(this.formulaSettingsOverflowTimer);
            }

            if (! this.isFormulaSettingsOpen) {
                this.formulaSettingsOverflow = false;

                return;
            }

            this.formulaSettingsOverflow = false;
            this.formulaSettingsOverflowTimer = setTimeout(() => {
                if (this.isFormulaSettingsOpen) {
                    this.formulaSettingsOverflow = true;
                }
            }, 320);
        },

        openIfraCategoryModal() {
            this.showAllIfraCategories = false;
            this.isIfraCategoryModalOpen = true;
            this.$nextTick(() => this.$refs.ifraCategoryModalClose?.focus());
        },

        closeIfraCategoryModal() {
            this.isIfraCategoryModalOpen = false;
            this.$nextTick(() => this.$refs.ifraCategoryTrigger?.focus());
        },

        useSuggestedIfraCategory() {
            this.ifraCategorySelectionMode = 'automatic';
            this.selectedIfraProductCategoryId = this.ifraGuidance.default_category_id === null
                || this.ifraGuidance.default_category_id === undefined
                ? ''
                : String(this.ifraGuidance.default_category_id);
            this.closeIfraCategoryModal();
        },

        async changeProductType(productTypeId) {
            if (this.hasSavedFormula) {
                return;
            }

            this.productTypeId = productTypeId === null || productTypeId === undefined
                ? ''
                : String(productTypeId);

            if (this.productTypeId === '') {
                return;
            }

            const response = await this.$wire.productTypeIfraGuidance(Number(this.productTypeId));

            if (!response?.ok || !response.guidance) {
                return;
            }

            this.ifraGuidance = response.guidance;
            this.ifraProductCategories = response.guidance.all_categories ?? [];

            if (this.ifraCategorySelectionMode === 'automatic') {
                this.selectedIfraProductCategoryId = response.guidance.default_category_id === null
                    || response.guidance.default_category_id === undefined
                    ? ''
                    : String(response.guidance.default_category_id);
            }

            this.scheduleCalculationPreview();
        },

        selectIfraCategory(categoryId) {
            this.ifraCategorySelectionMode = 'manual';
            this.selectedIfraProductCategoryId = String(categoryId);
            this.closeIfraCategoryModal();
        },

        clearIfraCategory() {
            this.ifraCategorySelectionMode = 'manual';
            this.selectedIfraProductCategoryId = '';
            this.closeIfraCategoryModal();
        },

        async createManufacturedIngredient() {
            const name = this.manufacturedIngredientName.trim();

            if (name === '') {
                this.manufacturedIngredientStatus = 'error';
                this.manufacturedIngredientMessage = this.t('settings.manufactured_ingredient_name_required');

                return;
            }

            this.manufacturedIngredientStatus = 'saving';
            this.manufacturedIngredientMessage = '';

            try {
                const response = await this.queueRevisionMutation(
                    () => this.$wire.createManufacturedIngredient(name),
                );

                if (!response?.ok || !response.ingredient) {
                    this.manufacturedIngredientStatus = 'error';
                    this.manufacturedIngredientMessage = response?.message ?? this.t('settings.manufactured_ingredient_create_failed');

                    return;
                }

                const ingredient = response.ingredient;

                if (!this.manufacturedIngredients.some((item) => Number(item.id) === Number(ingredient.id))) {
                    this.manufacturedIngredients = [...this.manufacturedIngredients, ingredient]
                        .sort((first, second) => first.name.localeCompare(second.name));
                }

                this.outputIngredientId = String(ingredient.id);
                this.manufacturedIngredientName = '';
                this.manufacturedIngredientStatus = 'success';
                this.manufacturedIngredientMessage = this.t('settings.manufactured_ingredient_created');
            } catch (error) {
                void error;
                this.manufacturedIngredientStatus = 'error';
                this.manufacturedIngredientMessage = this.t('settings.manufactured_ingredient_create_failed');
            }
        },

        changeOilUnit(nextUnit) {
            if (!workbenchMassUnits.includes(nextUnit)) {
                return;
            }

            const parsedWeight = typeof this.parseDecimalInput === 'function'
                ? this.parseDecimalInput(this.oilWeight)
                : convertWorkbenchMass(this.oilWeight, this.oilUnit, this.oilUnit);
            const currentWeight = Number.isFinite(parsedWeight) ? Math.max(0, parsedWeight) : 0;

            if (nextUnit === this.oilUnit) {
                this.oilWeight = currentWeight;

                return;
            }

            const nextWeight = convertWorkbenchMass(currentWeight, this.oilUnit, nextUnit);

            this.oilWeight = Number.isFinite(nextWeight) && nextWeight >= 0 ? nextWeight : 0;
            this.oilUnit = nextUnit;
            this.scheduleCalculationPreview();
        },

        persistFormulaDiagnosticsPreference(isOpen) {
            try {
                window.localStorage.setItem(this.formulaDiagnosticsPreferenceKey, isOpen ? 'true' : 'false');
            } catch (error) {
                void error;
            }
        },

        persistNumberLocale() {
            try {
                window.localStorage.setItem(NUMBER_LOCALE_PREFERENCE_KEY, this.numberLocale);
            } catch (error) {
                void error;
            }
        },
    };
}

/**
 * Catalog concerns stay together here: filtering, ingredient badges, and the
 * phase assignment rules used when a user adds or removes ingredients.
 */
function createCatalogSection() {
    let dropSettlingGeneration = 0;
    let dropSettlingAnimation = null;
    let keyboardAddedRowId = null;

    return {
        get categoryOptions() {
            return buildCategoryOptions(this.ingredients, this.t('categories.all'));
        },

        get filteredIngredients() {
            return filterIngredientCatalog(this.ingredients, this.search, this.activeCategory);
        },

        ingredientPickerAnnouncement: '',

        navigateIngredientResults(event) {
            if (event.isComposing || !['ArrowDown', 'ArrowUp'].includes(event.key)) {
                return;
            }

            const searchInput = this.$refs.ingredientSearch;
            const fromSearch = event.target === searchInput;
            const buttons = Array.from(this.$refs.ingredientResults.querySelectorAll('[data-ingredient-picker-add]:not(:disabled)'));
            const focusedIndex = buttons.indexOf(event.target);

            if (!buttons.length || (!fromSearch && focusedIndex === -1)) {
                return;
            }

            event.preventDefault();

            if (fromSearch) {
                buttons[event.key === 'ArrowDown' ? 0 : buttons.length - 1].focus();

                return;
            }

            const nextIndex = focusedIndex + (event.key === 'ArrowDown' ? 1 : -1);
            const nextControl = nextIndex === -1 ? searchInput : buttons[nextIndex];

            nextControl?.focus();
        },

        addIngredientFromBrowser(ingredient, requestedPhase, keyboard) {
            if (!this.canWriteRecipe || (this.isSaving && !this.hasSavedRecipe)) {
                return false;
            }

            const row = this.addIngredient(ingredient, requestedPhase);

            if (!row) {
                return false;
            }

            if (keyboard) {
                keyboardAddedRowId = row.id;
                this.ingredientPickerAnnouncement = this.t('ingredients.added_to_formula', { ingredient: ingredient.name });
                this.search = '';
                this.$refs.ingredientResults.scrollTop = 0;
                this.$refs.ingredientSearch.focus({ preventScroll: true });
            }

            return true;
        },

        get selectedIfraProductCategory() {
            return findSelectedIfraProductCategory(this.ifraProductCategories, this.selectedIfraProductCategoryId);
        },

        get futureIfraMilestones() {
            const today = new Date();
            today.setHours(0, 0, 0, 0);

            return (this.ifraGuidance?.milestones ?? []).filter((milestone) => {
                const effectiveOn = new Date(`${milestone.effective_on}T00:00:00`);

                return !Number.isNaN(effectiveOn.getTime()) && effectiveOn > today;
            });
        },

        get selectedProductType() {
            const selectedId = Number(this.productTypeId);

            if (!Number.isFinite(selectedId) || selectedId <= 0) {
                return null;
            }

            return this.productTypes.find((productType) => Number(productType.id) === selectedId)
                ?? (Number(this.initialProductType?.id) === selectedId ? this.initialProductType : null);
        },

        get productTypeName() {
            return this.selectedProductType?.name ?? null;
        },

        normalizedIfraProductCategoryId() {
            return getNormalizedIfraProductCategoryId(this.selectedIfraProductCategoryId);
        },

        ingredientMonogram(ingredient) {
            return getIngredientMonogram(ingredient);
        },

        ingredientCategoryCode(ingredient) {
            return getIngredientCategoryCode(ingredient);
        },

        ingredientForRow(row) {
            return this.ingredients.find((ingredient) => Number(ingredient.id) === Number(row?.ingredient_id)) ?? null;
        },

        ingredientHasInspector(ingredient) {
            if (this.isCosmeticFormula) {
                return false;
            }

            return this.ingredientInspectorRows(ingredient).length > 0
                || this.ingredientFattyAcidRows(ingredient).length > 0;
        },

        ingredientInspectorRows(ingredient) {
            return buildIngredientInspectorRows(ingredient);
        },

        ingredientFattyAcidRows(ingredient) {
            return buildIngredientFattyAcidRows(ingredient);
        },

        categoryIngredientCount(category) {
            if (category === 'all') {
                return this.ingredients.length;
            }

            return this.ingredients.filter((ingredient) => ingredient.category === category).length;
        },

        fattyAcidLabels() {
            return buildFattyAcidLabels();
        },

        humanizeKey(value) {
            return humanizeText(value);
        },

        currentCalculationPhaseSignature() {
            if (this.isCosmeticFormula) {
                return JSON.stringify({
                    oilWeight: this.oilWeight,
                    phaseItems: this.phaseItems ?? {},
                });
            }

            return JSON.stringify({
                oils: this.phaseItems?.saponified_oils ?? [],
                lyeLiquids: this.phaseItems?.lye_water ?? [],
            });
        },

        addDefaultSoapOil() {
            if (this.isCosmeticFormula || this.phaseItems.saponified_oils.length > 0) { return; }
            const defaultOil = this.filteredIngredients.find((ingredient) => ingredient.can_add_to_saponified_oils);
            if (defaultOil) { this.addIngredient(defaultOil, 'saponified_oils', false); }
        },

        addIngredient(ingredient, requestedPhase = null, shouldAnimate = true) {
            const targetPhase = this.resolveTargetPhase(ingredient, requestedPhase);

            if (!targetPhase) {
                return;
            }

            if (!Array.isArray(this.phaseItems[targetPhase])) {
                this.phaseItems[targetPhase] = [];
            }

            const existingRow = this.phaseItems[targetPhase].find((row) => row.ingredient_id === ingredient.id);

            if (existingRow) {
                return;
            }

            if (targetPhase === 'lye_water' && this.lyeLiquidAdditionLimitReached()) {
                return;
            }

            if (this.formulaItemLimitReached()) {
                this.formulaItemLimitMessage = this.t('formula_items.limit_reached', {
                    limit: this.formulaItemLimit,
                });

                return;
            }

            const nextRow = {
                id: `${ingredient.id}-${Date.now()}-${Math.random().toString(16).slice(2)}`,
                ingredient_id: ingredient.id,
                name: ingredient.name,
                is_user_owned: Boolean(ingredient.is_user_owned),
                inci_name: ingredient.inci_name,
                category: ingredient.category,
                soap_inci_naoh_name: ingredient.soap_inci_naoh_name,
                soap_inci_koh_name: ingredient.soap_inci_koh_name,
                koh_sap_value: ingredient.koh_sap_value,
                naoh_sap_value: ingredient.naoh_sap_value,
                available_phases: Array.isArray(ingredient.available_phases)
                    ? [...ingredient.available_phases]
                    : [],
                can_add_to_saponified_oils: Boolean(ingredient.can_add_to_saponified_oils),
                can_add_to_additives: Boolean(ingredient.can_add_to_additives),
                fatty_acid_profile: ingredient.fatty_acid_profile ?? {},
                percentage: (targetPhase === 'saponified_oils' && this.phaseItems[targetPhase].length === 0)
                    || (this.isCosmeticFormula && this.cosmeticFormulaRows().length === 0)
                    ? 100
                    : 0,
                note: '',
            };

            this.phaseItems[targetPhase].push(nextRow);
            this.removedFormulaRowUndo = null;

            if (!shouldAnimate) {
                return nextRow;
            }

            this.lastAddedIngredientRowId = nextRow.id;

            if (this.isCosmeticFormula) {
                this.highlightCosmeticPhase(targetPhase, false);
            } else {
                this.highlightSoapPhase(targetPhase, false);
            }

            return nextRow;
        },

        addLyeLiquidIngredient(ingredientId) {
            if (this.lyeLiquidAdditionLimitReached()) {
                return;
            }

            const ingredient = this.ingredients.find((candidate) => Number(candidate.id) === Number(ingredientId));

            if (!ingredient || ingredient.category === 'soapmaking_alkalis') {
                return;
            }

            this.addIngredient(ingredient, 'lye_water', false);
        },

        toggleLyeLiquidComposition() {
            if (this.isLyeLiquidCompositionOpen) {
                if (this.lyeLiquidRows.length > 0 && !window.confirm(this.t('settings.lye_liquid_remove_confirm'))) {
                    return;
                }

                this.phaseItems.lye_water = [];
                this.removedFormulaRowUndo = null;
                this.isLyeLiquidCompositionOpen = false;

                return;
            }

            this.isLyeLiquidCompositionOpen = true;
        },

        prefersReducedMotion() {
            return window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        },

        canFocusAddedIngredientAmount() {
            if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') {
                return false;
            }

            const desktopPointer = window.matchMedia('(min-width: 1024px) and (hover: hover) and (pointer: fine)');
            const coarsePointer = window.matchMedia('(any-pointer: coarse)');
            const maxTouchPoints = typeof navigator === 'undefined'
                ? 0
                : Number(navigator.maxTouchPoints ?? 0);

            return desktopPointer.matches && !coarsePointer.matches && maxTouchPoints <= 0;
        },

        focusAddedIngredientAmount(element, rowId) {
            if (!element || rowId !== this.lastAddedIngredientRowId || !this.canFocusAddedIngredientAmount()) {
                return;
            }

            // Liquid soap additions only have a share input, whatever the editing mode.
            const amountInput = element.querySelector(`[data-workbench-amount-input="${this.editMode}"]`)
                ?? element.querySelector(`[data-workbench-amount-input="${this.editMode === 'weight' ? 'percentage' : 'weight'}"]`);

            if (!amountInput) {
                return;
            }

            amountInput.focus({ preventScroll: true });
            amountInput.select();
        },

        animateAddedIngredientRow(element, rowId) {
            if (!element || rowId !== this.lastAddedIngredientRowId) {
                return;
            }

            if (element.dataset.addedIngredientAnimation === rowId) {
                return;
            }

            element.dataset.addedIngredientAnimation = rowId;

            if (rowId === keyboardAddedRowId) {
                this.highlightFormulaTarget(element, false);

                return;
            }

            this.highlightFormulaTarget(element, true, 'center');

            if (typeof this.$nextTick === 'function') {
                this.$nextTick(() => this.focusAddedIngredientAmount(element, rowId));
            }
        },

        highlightSoapPhase(phaseKey, shouldScroll = true) {
            const el = document.getElementById(`soap-phase-${phaseKey}`);

            if (!el && typeof this.$nextTick === 'function') {
                this.$nextTick(() => {
                    const renderedPhase = document.getElementById(`soap-phase-${phaseKey}`);

                    this.highlightFormulaTarget(renderedPhase, shouldScroll);
                });

                return;
            }

            this.highlightFormulaTarget(el, shouldScroll);
        },

        highlightCosmeticPhase(phaseKey, shouldScroll = true) {
            const el = document.getElementById(`cosmetic-phase-${phaseKey}`);

            this.highlightFormulaTarget(el, shouldScroll);
        },

        highlightFormulaTarget(el, shouldScroll = true, scrollBlock = 'nearest') {
            if (!el) {
                return;
            }

            if (shouldScroll) {
                el.scrollIntoView({ behavior: this.prefersReducedMotion() ? 'auto' : 'smooth', block: scrollBlock });
            }

            let highlightClasses;

            if (el.classList.contains('sk-formula-table-row')) {
                highlightClasses = ['sk-added-row-highlight'];
            } else if (el.id?.startsWith('cosmetic-phase-')) {
                highlightClasses = ['sk-added-phase-highlight'];
            } else if (el.classList.contains('sk-inset')) {
                highlightClasses = ['border-[color-mix(in_oklab,var(--color-accent)_55%,transparent)]'];
            } else {
                highlightClasses = [
                    'ring-2',
                    'ring-[color-mix(in_oklab,var(--color-accent)_55%,transparent)]',
                    'ring-offset-2',
                ];
            }

            el.classList.add(...highlightClasses);
            setTimeout(() => {
                el.classList.remove(...highlightClasses);
            }, 1200);
        },

        removeIngredient(phaseKey, rowId) {
            this.phaseItems[phaseKey] = this.phaseItems[phaseKey].filter((row) => row.id !== rowId);

            if (!this.formulaItemLimitReached()) {
                this.formulaItemLimitMessage = '';
            }
        },

        removeFormulaRowWithUndo(phaseKey, rowId) {
            const phaseRows = this.phaseItems?.[phaseKey];

            if (!Array.isArray(phaseRows)) {
                return false;
            }

            const index = phaseRows.findIndex((row) => row.id === rowId);

            if (index === -1) {
                return false;
            }

            const row = phaseRows[index];

            this.removedFormulaRowUndo = {
                phaseKey,
                row,
                index,
                message: this.t('messages.ingredient_removed', { ingredient: row.name }),
            };
            this.removeIngredient(phaseKey, rowId);

            return true;
        },

        undoFormulaRowRemoval() {
            const removed = this.removedFormulaRowUndo;

            if (!removed) {
                return false;
            }

            let restored = false;

            try {
                const phaseRows = this.phaseItems?.[removed.phaseKey];

                if (!Array.isArray(phaseRows)) {
                    return false;
                }

                if (!this.isCosmeticFormula
                    && !canMoveSoapRowToPhase(removed.row, removed.phaseKey, removed.phaseKey)) {
                    return false;
                }

                if (phaseRows.some((row) => {
                    return row.id !== removed.row.id
                        && Number(row.ingredient_id) === Number(removed.row.ingredient_id);
                })) {
                    return false;
                }

                const nextRows = [...phaseRows];
                const targetIndex = Number.isFinite(Number(removed.index))
                    ? Math.trunc(Number(removed.index))
                    : 0;
                const clampedIndex = Math.min(Math.max(targetIndex, 0), nextRows.length);

                nextRows.splice(clampedIndex, 0, removed.row);
                this.phaseItems = {
                    ...this.phaseItems,
                    [removed.phaseKey]: nextRows,
                };
                restored = true;
            } finally {
                this.removedFormulaRowUndo = null;
            }

            return restored;
        },

        lyeLiquidAdditionLimitReached() {
            const rows = Array.isArray(this.phaseItems?.lye_water)
                ? this.phaseItems.lye_water
                : [];

            return this.lyeLiquidRowLimit !== null
                && rows.length >= this.lyeLiquidRowLimit;
        },

        formulaItemCount() {
            return Object.values(this.phaseItems ?? {})
                .reduce((total, rows) => total + (Array.isArray(rows) ? rows.length : 0), 0);
        },

        formulaItemLimitReached() {
            return this.formulaItemLimit !== null
                && this.formulaItemCount() >= this.formulaItemLimit;
        },

        clearRowDropTarget() {
            this.dropTargetPhaseKey = null;
            this.dropTargetRowId = null;
        },

        cancelDroppedRowSettling() {
            dropSettlingGeneration += 1;
            dropSettlingAnimation?.cancel();
            dropSettlingAnimation = null;
        },

        settleDroppedRow(rowId, root) {
            if (!root || typeof this.$nextTick !== 'function'
                || window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) {
                return;
            }
            const generation = dropSettlingGeneration;
            this.$nextTick(() => {
                if (generation !== dropSettlingGeneration || this.draggedRowId
                    || window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) {
                    return;
                }
                const row = Array.from(root.querySelectorAll('[data-workbench-row-id]'))
                    .find(element => element.dataset.workbenchRowId === rowId);
                if (typeof row?.animate !== 'function') {
                    return;
                }
                const animation = row.animate([
                    { transform: 'translateY(-4px)', opacity: 0.75 },
                    { transform: 'translateY(0)', opacity: 1 },
                ], { duration: 260, easing: 'cubic-bezier(0.25, 1, 0.5, 1)' });
                dropSettlingAnimation = animation;
                animation.onfinish = () => {
                    if (dropSettlingAnimation === animation) {
                        dropSettlingAnimation = null;
                    }
                };
            });
        },

        beginRowDrag(phaseKey, rowId, event) {
            this.cancelDroppedRowSettling();
            this.endRowDrag();
            this.draggedRowPhaseKey = phaseKey;
            this.draggedRowId = rowId;

            if (event?.dataTransfer) {
                event.dataTransfer.effectAllowed = 'move';
                event.dataTransfer.setData('text/plain', `${phaseKey}:${rowId}`);
                const row = event.currentTarget?.closest?.('[data-workbench-row-id]');
                const rect = row?.getBoundingClientRect?.();

                if (rect && typeof event.dataTransfer.setDragImage === 'function') {
                    const offsetX = Number.isFinite(event.clientX) ? event.clientX - rect.left : rect.width / 2;
                    const offsetY = Number.isFinite(event.clientY) ? event.clientY - rect.top : rect.height / 2;
                    event.dataTransfer.setDragImage(row,
                        Math.max(0, Math.min(rect.width, offsetX)),
                        Math.max(0, Math.min(rect.height, offsetY)));
                }
            }
        },

        stopRowDragScroll() {
            this.rowDragScrollGeneration += 1;
            if (this.rowDragScrollFrame !== null && typeof window !== 'undefined') {
                window.cancelAnimationFrame?.(this.rowDragScrollFrame);
            }
            this.rowDragScrollFrame = null;
            this.rowDragScrollClientY = null;
            this.rowDragScrollTimestamp = null;
        },

        endRowDrag() {
            this.stopRowDragScroll();
            this.draggedRowPhaseKey = null;
            this.draggedRowId = null;
            this.rowDropTargetElement = null;
            this.clearRowDropTarget();
        },

        leaveRowDropTarget(event) {
            if (event.currentTarget?.contains?.(event.relatedTarget)) {
                return;
            }
            if (this.rowDropTargetElement === event.currentTarget) {
                this.rowDropTargetElement = null;
                this.clearRowDropTarget();
            }
        },

        leaveRowDragDocument(event) {
            const outsideViewport = Number.isFinite(event.clientX) && Number.isFinite(event.clientY)
                && (event.clientX <= 0 || event.clientY <= 0
                    || event.clientX >= window.innerWidth || event.clientY >= window.innerHeight);
            if (event.relatedTarget === null && outsideViewport) {
                this.endRowDrag();
            }
        },

        rowDragScrollVelocity() {
            const viewportHeight = window.innerHeight || document.documentElement?.clientHeight || 0;
            const clientY = this.rowDragScrollClientY;
            if (!viewportHeight || !Number.isFinite(clientY)) {
                return 0;
            }
            const edgeSize = Math.min(120, Math.max(72, viewportHeight * 0.16));
            if (clientY < edgeSize) {
                return -600 * Math.min(1, Math.max(0, (edgeSize - clientY) / edgeSize));
            }
            if (clientY > viewportHeight - edgeSize) {
                return 600 * Math.min(1, Math.max(0, (clientY - viewportHeight + edgeSize) / edgeSize));
            }
            return 0;
        },

        autoScrollDuringRowDrag(event) {
            if (!this.draggedRowPhaseKey || !this.draggedRowId || typeof window === 'undefined') {
                return;
            }
            if (this.rowDropTargetElement && !this.rowDropTargetElement.contains?.(event.target)) {
                this.rowDropTargetElement = null;
                this.clearRowDropTarget();
            }
            this.rowDragScrollClientY = event?.clientY;
            if (!this.rowDragScrollVelocity()) {
                this.stopRowDragScroll();
                return;
            }
            if (this.rowDragScrollFrame !== null || typeof window.requestAnimationFrame !== 'function') {
                return;
            }
            const generation = this.rowDragScrollGeneration;
            const tick = (timestamp) => {
                if (generation !== this.rowDragScrollGeneration || !this.draggedRowId) {
                    return;
                }
                this.rowDragScrollFrame = null;
                const velocity = this.rowDragScrollVelocity();
                if (!velocity) {
                    this.stopRowDragScroll();
                    return;
                }
                const elapsed = this.rowDragScrollTimestamp === null ? 0 : Math.min(32, Math.max(0, timestamp - this.rowDragScrollTimestamp));
                this.rowDragScrollTimestamp = timestamp;
                if (elapsed > 0) {
                    window.scrollBy?.({ top: velocity * elapsed / 1000, behavior: 'auto' });
                }
                this.rowDragScrollFrame = window.requestAnimationFrame(tick);
            };
            this.rowDragScrollFrame = window.requestAnimationFrame(tick);
        },

        isDraggedRow(phaseKey, rowId) {
            return this.draggedRowPhaseKey === phaseKey && this.draggedRowId === rowId;
        },

        isDropTarget(phaseKey, rowId = null) {
            return this.dropTargetPhaseKey === phaseKey && this.dropTargetRowId === rowId;
        },

        rowIsLastDropTarget(phaseKey, rowId) {
            const rows = this.phaseItems[phaseKey] ?? [];

            return rows.length > 0 && rows[rows.length - 1]?.id === rowId;
        },

        resolvedDropTargetRowId(phaseKey, event, targetRowId = null) {
            if (targetRowId === null) {
                return null;
            }
            const rows = this.phaseItems[phaseKey] ?? [];
            const index = rows.findIndex((row) => row.id === targetRowId);
            const rect = event?.currentTarget?.getBoundingClientRect?.();
            if (index < 0 || !rect || !Number.isFinite(event?.clientY)) {
                return targetRowId;
            }
            return event.clientY >= rect.top + rect.height / 2
                ? rows[index + 1]?.id ?? null
                : targetRowId;
        },

        canDropRowInPhase(phaseKey) {
            if (!this.draggedRowPhaseKey || !this.draggedRowId) {
                return false;
            }

            const draggedRow = (this.phaseItems[this.draggedRowPhaseKey] ?? [])
                .find((row) => row.id === this.draggedRowId);

            if (!draggedRow) {
                return false;
            }

            if (!this.isCosmeticFormula && !canMoveSoapRowToPhase(draggedRow, this.draggedRowPhaseKey, phaseKey)) {
                return false;
            }

            return !(this.phaseItems[phaseKey] ?? []).some((row) => {
                return row.id !== draggedRow.id
                    && Number(row.ingredient_id) === Number(draggedRow.ingredient_id);
            });
        },

        formulaRowMoveTargets(sourcePhaseKey, rowId) {
            const sourceRows = this.phaseItems?.[sourcePhaseKey];

            if (!Array.isArray(sourceRows)) {
                return [];
            }

            const row = sourceRows.find((candidate) => candidate.id === rowId);

            if (!row) {
                return [];
            }

            return (this.phaseOrder ?? [])
                .filter((phase) => phase.key !== sourcePhaseKey)
                .filter((phase) => {
                    const targetRows = this.phaseItems?.[phase.key];

                    if (!Array.isArray(targetRows)) {
                        return false;
                    }

                    if (!this.isCosmeticFormula && !canMoveSoapRowToPhase(row, sourcePhaseKey, phase.key)) {
                        return false;
                    }

                    return !targetRows.some((targetRow) => {
                        return Number(targetRow.ingredient_id) === Number(row.ingredient_id);
                    });
                });
        },

        canMoveFormulaRowBy(sourcePhaseKey, rowId, direction) {
            if (!['up', 'down'].includes(direction)) {
                return false;
            }

            const rows = this.phaseItems?.[sourcePhaseKey];
            const rowIndex = Array.isArray(rows)
                ? rows.findIndex((row) => row.id === rowId)
                : -1;

            return direction === 'up'
                ? rowIndex > 0
                : rowIndex !== -1 && rowIndex < rows.length - 1;
        },

        moveFormulaRow(sourcePhaseKey, rowId, targetPhaseKey, targetIndex) {
            const sourceRows = this.phaseItems?.[sourcePhaseKey];
            const targetRows = this.phaseItems?.[targetPhaseKey];

            if (!Array.isArray(sourceRows) || !Array.isArray(targetRows)) {
                return false;
            }

            const sourceIndex = sourceRows.findIndex((row) => row.id === rowId);

            if (sourceIndex === -1) {
                return false;
            }

            const row = sourceRows[sourceIndex];

            if (!this.isCosmeticFormula && !canMoveSoapRowToPhase(row, sourcePhaseKey, targetPhaseKey)) {
                return false;
            }

            if (targetRows.some((targetRow) => {
                return row.ingredient_id != null && targetRow.id !== row.id
                    && Number(targetRow.ingredient_id) === Number(row.ingredient_id);
            })) {
                return false;
            }

            const nextSourceRows = [...sourceRows];
            nextSourceRows.splice(sourceIndex, 1);
            const nextTargetRows = sourcePhaseKey === targetPhaseKey
                ? nextSourceRows
                : [...targetRows];
            const numericTargetIndex = Number(targetIndex);
            const normalizedTargetIndex = Number.isFinite(numericTargetIndex)
                ? Math.trunc(numericTargetIndex)
                : 0;
            const clampedTargetIndex = Math.min(
                Math.max(normalizedTargetIndex, 0),
                nextTargetRows.length,
            );

            if (sourcePhaseKey === targetPhaseKey && clampedTargetIndex === sourceIndex) {
                return false;
            }

            nextTargetRows.splice(clampedTargetIndex, 0, row);

            this.phaseItems = {
                ...this.phaseItems,
                [sourcePhaseKey]: nextSourceRows,
                [targetPhaseKey]: nextTargetRows,
            };
            this.removedFormulaRowUndo = null;

            return true;
        },

        moveFormulaRowBy(sourcePhaseKey, rowId, direction) {
            if (!['up', 'down'].includes(direction)) {
                return false;
            }

            const phaseRows = this.phaseItems?.[sourcePhaseKey];

            if (!Array.isArray(phaseRows)) {
                return false;
            }

            const sourceIndex = phaseRows.findIndex((row) => row.id === rowId);

            if (sourceIndex === -1) {
                return false;
            }

            const targetIndex = direction === 'up' ? sourceIndex - 1 : sourceIndex + 1;

            if (targetIndex < 0 || targetIndex >= phaseRows.length) {
                return false;
            }

            return this.moveFormulaRow(sourcePhaseKey, rowId, sourcePhaseKey, targetIndex);
        },

        moveFormulaRowToPhase(sourcePhaseKey, rowId, targetPhaseKey) {
            const targetRows = this.phaseItems?.[targetPhaseKey];
            const targetIndex = Array.isArray(targetRows) ? targetRows.length : 0;

            return this.moveFormulaRow(sourcePhaseKey, rowId, targetPhaseKey, targetIndex);
        },

        allowPhaseDrop(phaseKey, event, targetRowId = null) {
            if (!this.canDropRowInPhase(phaseKey)) {
                this.rowDropTargetElement = null;
                this.clearRowDropTarget();
                if (event?.dataTransfer) {
                    event.dataTransfer.dropEffect = 'none';
                }
                return;
            }

            event.preventDefault();

            if (event?.dataTransfer) {
                event.dataTransfer.dropEffect = 'move';
            }

            this.rowDropTargetElement = event.currentTarget;
            this.dropTargetPhaseKey = phaseKey;
            this.dropTargetRowId = this.resolvedDropTargetRowId(phaseKey, event, targetRowId);
        },

        dropDraggedRow(phaseKey, event, targetRowId = null) {
            if (!this.canDropRowInPhase(phaseKey)) {
                this.endRowDrag();

                return;
            }

            event.preventDefault();

            const sourcePhaseKey = this.draggedRowPhaseKey;
            const rowId = this.draggedRowId;
            const resolvedTargetRowId = this.resolvedDropTargetRowId(phaseKey, event, targetRowId);

            try {
                if (!sourcePhaseKey || !rowId) {
                    return;
                }

                if (sourcePhaseKey === phaseKey && resolvedTargetRowId === rowId) {
                    return;
                }

                const sourceRows = this.phaseItems?.[sourcePhaseKey];
                const targetRows = this.phaseItems?.[phaseKey];

                if (!Array.isArray(sourceRows) || !Array.isArray(targetRows)) {
                    return;
                }

                const rowsAfterRemoval = sourcePhaseKey === phaseKey
                    ? sourceRows.filter((row) => row.id !== rowId)
                    : targetRows;
                let targetIndex = resolvedTargetRowId === null
                    ? rowsAfterRemoval.length
                    : rowsAfterRemoval.findIndex((row) => row.id === resolvedTargetRowId);

                if (targetIndex === -1) {
                    targetIndex = rowsAfterRemoval.length;
                }

                const moved = this.moveFormulaRow(sourcePhaseKey, rowId, phaseKey, targetIndex);
                if (moved) {
                    this.settleDroppedRow(rowId, this.$el?.closest?.('.sk-workbench'));
                }
            } finally {
                this.endRowDrag();
            }
        },

        resolveTargetPhase(ingredient, requestedPhase = null) {
            if (this.isCosmeticFormula) {
                return requestedPhase && Array.isArray(this.phaseItems[requestedPhase])
                    ? requestedPhase
                    : this.cosmeticDefaultPhaseKey();
            }

            return resolveIngredientTargetPhase(ingredient, requestedPhase);
        },

        targetPhaseForCategory(category) {
            return getTargetPhaseForCategory(category);
        },
    };
}

/**
 * This section keeps draft/snapshot translation and every Livewire-backed flow
 * in one place so save, preview, and comparison behavior stay consistent.
 */
/** Starting process for a new liquid soap formula; the user adjusts each. */
const LIQUID_PROCESS_DEFAULTS = Object.freeze({
    firstDilutionPercentage: 35,
    finalDilutionPercentage: 25,
    neutralizerSolutionPercentage: 20,
    measuredPasteWeight: '',
});

/**
 * Liquid soap paste state. Bar soap and cosmetic formulas keep
 * liquidProcess null, so their payloads and dirty checks are unchanged.
 * Serialization lives in payload.js and hydration in snapshot.js.
 */
function createLiquidSoapSection(payload) {
    const isLiquidSoapFormula = payload.productFamily?.soap_process === 'liquid_paste';
    let recommendationRequest = null;
    // Bumped by every manual dose edit, so a recommendation still waiting for
    // its preview never overwrites a dose typed after the click.
    let recommendationGeneration = 0;

    return {
        liquidProcess: isLiquidSoapFormula ? { ...LIQUID_PROCESS_DEFAULTS } : null,
        isApplyingLiquidNeutralizerRecommendation: false,

        get isLiquidSoapFormula() {
            return isLiquidSoapFormula;
        },

        get liquidProcessPreview() {
            return isLiquidSoapFormula ? (this.backendCalculation?.liquid_process ?? null) : null;
        },

        get liquidProcessIsReady() {
            return this.liquidProcessPreview !== null && this.liquidProcessPreview.status !== 'invalid';
        },

        get liquidNeutralizerOptions() {
            return (this.ingredients ?? []).filter((ingredient) => Boolean(ingredient.liquid_soap_neutralizer));
        },

        get liquidNeutralizerRow() {
            return this.phaseItems?.neutralization?.[0] ?? null;
        },

        get liquidNeutralizerType() {
            const row = this.liquidNeutralizerRow;

            return row === null
                ? null
                : (this.liquidNeutralizerOptions.find((ingredient) => ingredient.id === row.ingredient_id)?.liquid_soap_neutralizer ?? null);
        },

        /** Replaces the formula's single neutralizer through the shared row methods. */
        chooseLiquidNeutralizer(ingredientId) {
            (this.phaseItems?.neutralization ?? []).map((row) => row.id).forEach((rowId) => {
                this.removeIngredient('neutralization', rowId);
            });

            const ingredient = this.liquidNeutralizerOptions.find((option) => String(option.id) === String(ingredientId));

            if (ingredient) {
                this.addIngredient(ingredient, 'neutralization', false);
            }
        },

        dilutionLiquidRows(phaseKey) {
            return this.phaseItems?.[phaseKey] ?? [];
        },

        dilutionLiquidShareTotal(phaseKey) {
            return this.dilutionLiquidRows(phaseKey).reduce((total, row) => total + Math.max(0, this.number(row.percentage)), 0);
        },

        /**
         * Adds a liquid to a dilution step, up to four per step. The catalog
         * flags which ingredients qualify (Ingredient::isLiquidSoapDilutionLiquid).
         */
        addDilutionLiquid(phaseKey, ingredientId) {
            const ingredient = (this.ingredients ?? []).find((candidate) => Number(candidate.id) === Number(ingredientId));

            if (!ingredient?.can_dilute_liquid_soap || this.dilutionLiquidRows(phaseKey).length >= 4) {
                return;
            }

            this.addIngredient(ingredient, phaseKey, false);
        },

        /** A dilution liquid's weight from the server preview, 0 until it arrives. */
        dilutionLiquidWeight(phaseKey, row) {
            const liquid = (this.liquidProcessPreview?.dilution_liquids?.[phaseKey]?.liquids ?? [])
                .find((candidate) => candidate.id === row.id || Number(candidate.ingredient_id) === Number(row.ingredient_id));

            return liquid ? this.number(liquid.weight) : 0;
        },

        dilutionWaterWeight(phaseKey) {
            return this.number(this.liquidProcessPreview?.dilution_liquids?.[phaseKey]?.water_weight);
        },

        liquidNeutralizerWeight() {
            return this.liquidNeutralizerRow === null ? 0 : this.rowWeight(this.liquidNeutralizerRow);
        },

        /** Display decimals for neutralizer amounts: 2 in grams; calculations keep full precision. */
        liquidNeutralizerDecimals(value) {
            return this.massDecimals(value, 'neutralizer');
        },

        /** The full saved dose while its field is edited, so leaving the field never rounds it. */
        liquidNeutralizerEditingText() {
            return formatDecimalInput(this.liquidNeutralizerWeight(), this.numberLocale, 6);
        },

        /**
         * How to make the neutralizer solution, from the server preview: the acid,
         * the water and their total, which is the neutralization stage's addition.
         * The water is the rounded total minus the rounded acid so the amounts shown
         * add up. Null without water to add (a neat neutralizer such as a fatty acid).
         */
        liquidNeutralizerSolution() {
            const neutralizer = this.liquidProcessIsReady ? this.liquidProcessPreview.neutralizer : null;

            if (!neutralizer) {
                return null;
            }

            const total = this.number(this.liquidProcessPreview.stages?.neutralization?.add_weight);
            const decimals = this.liquidNeutralizerDecimals(total);
            const roundedTotal = roundTo(total, decimals);
            const roundedAcid = roundTo(neutralizer.weight, decimals);
            const water = roundTo(roundedTotal - roundedAcid, decimals);

            if (water <= 0) {
                return null;
            }

            return { acid: roundedAcid, water, total: roundedTotal, percentage: this.number(neutralizer.solution_percentage) };
        },

        liquidNeutralizerSolutionText() {
            const solution = this.liquidNeutralizerSolution();

            if (solution === null) {
                return '';
            }

            const decimals = this.liquidNeutralizerDecimals(solution.total);

            return this.t('liquid.solution_breakdown', {
                percentage: formatDecimalInput(solution.percentage, this.numberLocale, 2),
                acid: this.format(solution.acid, decimals),
                water: this.format(solution.water, decimals),
                total: this.format(solution.total, decimals),
                unit: this.oilUnit,
            });
        },

        /** A dose typed by the user; it cancels any pending recommendation. */
        setLiquidNeutralizerWeight(value) {
            recommendationGeneration += 1;
            this.applyLiquidNeutralizerWeight(value);
        },

        /** Neutralizer rows are stored as % of oils like every soap addition. */
        applyLiquidNeutralizerWeight(value) {
            const row = this.liquidNeutralizerRow;
            const oilWeight = this.number(this.oilWeight);
            const weight = Math.max(0, this.number(value));

            if (row === null) {
                return;
            }

            row.percentage = oilWeight > 0 ? (weight / oilWeight) * 100 : 0;
        },

        useRecommendedLiquidNeutralizer() {
            const row = this.liquidNeutralizerRow;
            const generation = ++recommendationGeneration;
            this.isApplyingLiquidNeutralizerRecommendation = true;
            const request = (async () => {
                if (!await this.refreshCalculationPreview() || row !== this.liquidNeutralizerRow || generation !== recommendationGeneration) {
                    return;
                }

                const recommended = this.liquidProcessPreview?.neutralizer?.recommended_weight;

                if (recommended !== undefined && recommended !== null) {
                    this.applyLiquidNeutralizerWeight(recommended);
                }
            })();
            recommendationRequest = request;

            return request.finally(() => {
                if (recommendationRequest === request) {
                    this.isApplyingLiquidNeutralizerRecommendation = false;
                }
            });
        },

        async flushLiquidNeutralizerRecommendation() {
            await recommendationRequest;
        },

        liquidStageRows() {
            const process = this.liquidProcessPreview;

            if (!this.liquidProcessIsReady) {
                return [];
            }

            return [
                { key: 'paste', add: null, mass: process.paste.weight, anhydrous: process.paste.anhydrous_percentage, status: 'ok' },
                { key: 'first_dilution', add: process.stages.first_dilution.add_weight, mass: process.stages.first_dilution.mass, anhydrous: process.stages.first_dilution.anhydrous_percentage, status: process.stages.first_dilution.status },
                { key: 'neutralization', add: process.stages.neutralization.add_weight, mass: process.stages.neutralization.mass, anhydrous: process.stages.neutralization.anhydrous_percentage, status: 'ok' },
                { key: 'final_dilution', add: process.stages.final_dilution.add_weight, mass: process.stages.final_dilution.mass, anhydrous: process.stages.final_dilution.anhydrous_percentage, status: process.stages.final_dilution.status },
            ];
        },

        /** Plain dilution and neutralizer-solution water from the server preview. */
        liquidDilutionWaterWeight() {
            if (!this.liquidProcessIsReady) {
                return 0;
            }

            const process = this.liquidProcessPreview;
            const neutralizer = process.neutralizer;
            const solutionWater = neutralizer ? this.number(neutralizer.solution_weight) - this.number(neutralizer.weight) : 0;

            const stepWater = (key) => {
                const split = process.dilution_liquids?.[key];

                return split ? this.number(split.water_weight) : this.number(process.stages[key].add_weight);
            };

            return stepWater('first_dilution') + stepWater('final_dilution') + Math.max(0, solutionWater);
        },

        liquidPreviewAddition(row) {
            return (this.liquidProcessPreview?.additions ?? []).find((addition) => addition.id === row.id) ?? null;
        },

        /** % of the final batch: typed this session, else as the server reports it. */
        liquidAdditionShare(row) {
            if (row.final_percentage !== undefined && row.final_percentage !== null) {
                return this.number(row.final_percentage);
            }

            return this.number(this.liquidPreviewAddition(row)?.final_percentage);
        },

        liquidAdditionWeight(row) {
            const target = this.number(this.liquidProcessPreview?.target_final_weight);

            if (row.final_percentage !== undefined && row.final_percentage !== null && target > 0) {
                return (this.number(row.final_percentage) * target) / 100;
            }

            const previewAddition = this.liquidPreviewAddition(row);

            return previewAddition ? this.number(previewAddition.weight) : this.rowWeight(row);
        },

        /**
         * Keeps the typed share and an interim % of oils for local readouts;
         * the server sizes the weight from the share at preview and save.
         */
        setLiquidAdditionShare(row, value) {
            const share = Math.max(0, this.number(value));
            const target = this.number(this.liquidProcessPreview?.target_final_weight);
            const oilWeight = this.number(this.oilWeight);

            row.final_percentage = share;

            if (target > 0 && oilWeight > 0) {
                row.percentage = (share * target) / oilWeight;
            }
        },

        liquidAdditionShareTotal() {
            return [...(this.additiveRows ?? []), ...(this.fragranceRows ?? [])]
                .reduce((total, row) => total + this.liquidAdditionShare(row), 0);
        },

        /**
         * Anhydrous soap of the final batch from the server preview, with the
         * paste's own weight when a fatty acid neutralizer turned free KOH into soap.
         */
        liquidAnhydrousSoap() {
            if (!this.liquidProcessIsReady) {
                return null;
            }

            const process = this.liquidProcessPreview;
            const finalWeight = process.final_anhydrous_soap_weight ?? process.anhydrous_soap_weight;

            return {
                percentage: process.final_anhydrous_percentage,
                weight: finalWeight,
                pasteWeight: this.number(finalWeight) === this.number(process.anhydrous_soap_weight) ? null : process.anhydrous_soap_weight,
            };
        },

        /** Final composition in reading order: the anhydrous soap parts, additions, water, then the small remainders. */
        liquidCompositionRows() {
            const composition = this.liquidProcessPreview?.composition;
            const shares = this.liquidProcessPreview?.composition_percentages;

            if (!composition || !shares) {
                return [];
            }

            return LIQUID_COMPOSITION_ORDER
                .filter((key) => this.number(composition[key]) > 0)
                .map((key) => ({ key, labelKey: key === 'excess_acid_weight' ? 'liquid.neutralizer' : `liquid.components.${key}`, weight: composition[key], share: shares[key], color: LIQUID_COMPOSITION_COLORS[key] }));
        },
    };
}

const LIQUID_COMPOSITION_ORDER = [
    'soap_salt_weight',
    'glycerine_weight',
    'unreacted_lipids_weight',
    'free_fatty_acid_weight',
    'additions_weight',
    'water_weight',
    'dilution_liquids_weight',
    'free_koh_weight',
    'koh_impurity_weight',
    'neutralization_salt_weight',
    'excess_acid_weight',
];

const LIQUID_COMPOSITION_COLORS = {
    excess_acid_weight: 'var(--color-amber)',
    soap_salt_weight: 'var(--color-chemistry)',
    glycerine_weight: 'var(--color-amber-light)',
    unreacted_lipids_weight: 'var(--color-amber)',
    free_fatty_acid_weight: 'var(--color-amber-light)',
    additions_weight: 'var(--color-sage)',
    water_weight: 'var(--color-line-strong)',
    dilution_liquids_weight: 'var(--color-info)',
    free_koh_weight: 'var(--color-reference-heading)',
    koh_impurity_weight: 'var(--color-reference-heading)',
    neutralization_salt_weight: 'var(--color-reference-heading)',
};

function createPersistenceSection() {
    let previewRequest = null;

    return {
        schedulePhaseItemPreviews() {
            const nextCalculationSignature = this.currentCalculationPhaseSignature();
            const shouldRefreshCalculation = nextCalculationSignature !== this.lastCalculationPhaseSignature;

            this.lastCalculationPhaseSignature = nextCalculationSignature;

            if (shouldRefreshCalculation) {
                this.scheduleCalculationPreview();

                return;
            }

            this.scheduleLabelingPreview();
        },

        applySnapshot(snapshot, options = {}) {
            const nextState = buildSnapshotStateFromSnapshot(snapshot, this, options);

            if (!nextState) {
                return;
            }

            Object.assign(this, nextState);
            this.reconcilePackagingCosts();
            this.lastCalculationPhaseSignature = this.currentCalculationPhaseSignature();
            this.reconcileCostingPrices();
            this.syncIngredientListVariantSelection();
            this.removedFormulaRowUndo = null;
            this.ingredientListUndo = null;
        },

        applyDraft(draft) {
            const nextState = buildDraftStateFromDraft(draft, this);

            if (!nextState) {
                return;
            }

            Object.assign(this, nextState);
            this.reconcilePackagingCosts();
            this.lastCalculationPhaseSignature = this.currentCalculationPhaseSignature();
            this.reconcileCostingPrices();
            this.syncIngredientListVariantSelection();
            this.removedFormulaRowUndo = null;
            this.ingredientListUndo = null;
        },

        scheduleCalculationPreview(resetBaseline = false) {
            if (this.calculationPreviewTimer) {
                clearTimeout(this.calculationPreviewTimer);
            }

            if (this.isPreviewingCalculation) {
                this.calculationPreviewTimer = null;
                this.calculationPreviewPending = true;

                return;
            }

            this.calculationPreviewTimer = setTimeout(() => {
                this.calculationPreviewTimer = null;
                this.isPreviewingCalculation = true;
                this.refreshCalculationPreview(resetBaseline);
            }, this.isGuestCalculator ? Math.max(1000, (this.guestPreviewRetryAt ?? 0) - Date.now()) : 500);
        },

        async refreshCalculationPreview(resetBaseline = false) {
            void resetBaseline;

            while (previewRequest !== null) {
                await previewRequest;
            }

            clearTimeout(this.calculationPreviewTimer);
            this.calculationPreviewTimer = null;
            this.calculationPreviewPending = false;
            this.isPreviewingCalculation = true;
            previewRequest = refreshWorkbenchCalculationPreview(this);

            try {
                return await previewRequest;
            } finally {
                previewRequest = null;
            }
        },

        scheduleLabelingPreview(resetBaseline = false) {
            this.scheduleCalculationPreview(resetBaseline);
        },

        releasePendingPreview() {
            if (this.calculationPreviewPending) {
                this.calculationPreviewPending = false;
                this.scheduleCalculationPreview();
            }
        },

        async copyIngredientList(text, target) {
            this.ingredientListCopyTarget = target;
            this.ingredientListCopyMessage = await copyText(text) ? 'Copied' : 'Copy failed';

            clearTimeout(this.ingredientListCopyTimer);
            this.ingredientListCopyTimer = setTimeout(() => {
                this.ingredientListCopyMessage = '';
                this.ingredientListCopyTarget = '';
                this.ingredientListCopyTimer = null;
            }, 1600);
        },

        serializeDraft() {
            return buildSerializedDraft(this);
        },

        serializeDraftJson() {
            return JSON.stringify(this.serializeDraft());
        },

        currentDirtySignature() {
            const draft = this.serializeDraft();

            // A locked formula previews other label markets without editing it.
            if (this.isFormulaLocked && this.savedRegulatoryRegime !== null) {
                draft.regulatory_regime = this.savedRegulatoryRegime;
            }

            return draftSignature(draft);
        },

        refreshDirtyBaseline() {
            this.savedRegulatoryRegime = this.regulatoryRegime;
            this.dirtyBaselineSignature = this.currentDirtySignature();
        },

        hasUnsavedWorkbenchChanges() {
            return this.dirtyBaselineSignature !== null
                && this.currentDirtySignature() !== this.dirtyBaselineSignature;
        },

        get hasFormulaChangesToSave() {
            return !this.hasSavedFormula || this.hasUnsavedWorkbenchChanges();
        },

        get canPublishChanges() {
            return this.canWriteRecipe && this.canSaveRecipe && !this.isSaving && this.hasFormulaChangesToSave;
        },

        blocksNavigation() {
            return this.hasUnsavedWorkbenchChanges()
                || this.isSaving
                || this.isSavingCosting
                || this.costingSaveTimer !== null
                || this.costingSaveStatus === 'error'
                || this.saveStatus === 'error'
                || this.dirtyStateRegistry.blocksNavigation();
        },

        installUnsavedChangesGuard() {
            if (this.unsavedBeforeUnloadHandler || this.unsavedNavigateHandler) {
                return;
            }

            this.unsavedBeforeUnloadHandler = (event) => {
                if (!this.blocksNavigation()) {
                    return;
                }

                event.preventDefault();
                event.returnValue = '';

                return '';
            };

            this.unsavedNavigateHandler = (event) => {
                if (!this.blocksNavigation()) {
                    return;
                }

                if (!window.confirm(this.t('instructions.leave_warning'))) {
                    event.preventDefault();
                }
            };

            window.addEventListener('beforeunload', this.unsavedBeforeUnloadHandler);
            document.addEventListener('livewire:navigate', this.unsavedNavigateHandler);
        },

        removeUnsavedChangesGuard() {
            if (this.unsavedBeforeUnloadHandler) {
                window.removeEventListener('beforeunload', this.unsavedBeforeUnloadHandler);
                this.unsavedBeforeUnloadHandler = null;
            }

            if (this.unsavedNavigateHandler) {
                document.removeEventListener('livewire:navigate', this.unsavedNavigateHandler);
                this.unsavedNavigateHandler = null;
            }
        },

        serializeRow(row) {
            return buildSerializedRow(this, row);
        },

        async save() {
            await this.persist('save');
        },

        async publish() {
            if (!this.canPublishChanges) {
                return;
            }

            await this.persist('publish');
        },

        async duplicateFormula() {
            // A locked formula is duplicated as saved, not with a previewed label market.
            if (this.isLockedMarketPreview) {
                this.regulatoryRegime = this.savedRegulatoryRegime;
            }

            await this.persist('duplicateFormula', {
                allowLocked: true,
                allowWithoutLease: true,
            });
        },

        async persist(method, queueOptions = {}) {
            if (this.isLiquidSoapFormula) {
                await this.flushLiquidNeutralizerRecommendation();
            }

            if (!await this.flushCostingSave()) {
                return;
            }

            const response = await this.queueRevisionMutation(
                () => persistWorkbench(this, method),
                queueOptions,
            );

            if (method === 'save' || method === 'publish') {
                await this.activateSavedRecipeEditing(response);
            }

            if (this.saveStatus === 'success') {
                this.removedFormulaRowUndo = null;
                this.ingredientListUndo = null;
            }
        },
    };
}

export function createRecipeWorkbench(payload, createRegistry = null) {
    const component = {};
    const dirtyStateRegistry = typeof createRegistry === 'function'
        ? createRegistry()
        : {
            set() {},
            remove() {},
            blocksNavigation: () => false,
        };

    [
        createRecipeWorkbenchState(payload, dirtyStateRegistry),
        createEditingSection(payload),
        createCatalogSection(),
        createPersistenceSection(),
        createFormulaSection(),
        createPackagingSection(),
        createCostingSection(payload),
        createVersionSection(payload),
        createPresentationSection(),
        createLiquidSoapSection(payload),
    ].forEach((section) => defineSection(component, section));

    if (payload.guestCalculator) {
        defineSection(component, createGuestSection(payload));
    }

    if (typeof createOrganizationSection === 'function') {
        defineSection(component, createOrganizationSection());
    }

    if (typeof createRecipeWorkbenchOutputSection === 'function') {
        defineSection(component, createRecipeWorkbenchOutputSection(payload.output ?? null));
    }

    return component;
}
