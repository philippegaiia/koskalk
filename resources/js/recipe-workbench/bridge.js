import { serializeCosting, serializeDraft } from './payload';
import { draftSignature } from './draft-signature';

/**
 * Editing-lease conflicts already have their own recovery banner, so only the
 * remaining reasons are listed in the save error dialog.
 */
export function saveErrorMessages(response) {
    const errors = response?.errors;

    if (errors && typeof errors === 'object') {
        return Object.entries(errors)
            .filter(([key]) => key !== 'editing_lease')
            .flatMap(([, messages]) => (Array.isArray(messages) ? messages : [messages]))
            .filter((message) => typeof message === 'string' && message !== '');
    }

    return response?.message ? [response.message] : [];
}

/**
 * Preview calls are best-effort for incomplete drafts, but validation failures
 * returned by the server are surfaced so reachable controls do not silently
 * remove calculated outputs.
 */
export async function refreshCalculationPreview(workbench) {
    try {
        const draft = serializeDraft(workbench);
        const measuredPasteWeight = workbench.liquidProcess?.measuredPasteWeight;

        // The weighed paste belongs to this batch only: it reaches the preview,
        // never the saved formula or its dirty signature.
        if (draft.liquid_process && measuredPasteWeight !== '' && measuredPasteWeight !== null && measuredPasteWeight !== undefined) {
            draft.liquid_process = { ...draft.liquid_process, measured_paste_weight: measuredPasteWeight };
        }

        const submittedSignature = draftSignature(serializeDraft(workbench));
        const previewKey = `${submittedSignature}|${measuredPasteWeight ?? ''}`;

        // Saving re-applies the saved formula, which wakes the field watchers
        // with an unchanged draft: the result on screen is already current.
        if (!workbench.isGuestCalculator && workbench.backendCalculation && workbench.lastPreviewKey === previewKey) {
            return true;
        }

        const response = workbench.isGuestCalculator
            ? await workbench.previewGuestCalculation(draft)
            : await workbench.$wire.previewCalculation(draft);

        if (submittedSignature !== draftSignature(serializeDraft(workbench))
            || measuredPasteWeight !== workbench.liquidProcess?.measuredPasteWeight) {
            workbench.calculationPreviewPending = true;

            return false;
        }

        if (workbench.isGuestCalculator) {
            workbench.applyGuestPreview(response);
        }

        workbench.lastPreviewKey = response?.ok ? previewKey : null;

        if (response?.ok) {
            workbench.backendCalculation = response.calculation ?? null;
            workbench.backendLabeling = response.labeling ?? null;
            workbench.backendRestrictions = response.restrictions ?? null;
            workbench.syncIngredientListVariantSelection();
            workbench.ingredientListCopyMessage = '';
            workbench.ingredientListCopyTarget = '';
            workbench.calculationPreviewMessage = '';
        } else {
            workbench.backendCalculation = null;
            workbench.backendLabeling = null;
            workbench.backendRestrictions = null;
            workbench.calculationPreviewMessage = response?.message ?? 'The live calculation preview is not available for these inputs.';
        }

        return response?.ok === true;
    } catch (error) {
        workbench.lastPreviewKey = null;
        workbench.applyGuestPreview?.({ ok: false });
        workbench.backendCalculation = null;
        workbench.backendLabeling = null;
        workbench.backendRestrictions = null;
        workbench.calculationPreviewMessage = 'The live calculation preview is not available for these inputs.';

        return false;
    } finally {
        workbench.isPreviewingCalculation = false;
        workbench.calculationPreviewTimer = null;
        workbench.releasePendingPreview();
    }
}

/**
 * Save flows all share the same request contract: send the serialized draft,
 * apply an optional returned snapshot, and open a newly created formula.
 */
export async function persistWorkbench(workbench, method) {
    const opensNewRecipe = workbench.recipeId == null || method === 'duplicateFormula';
    workbench.isSaving = true;
    workbench.saveStatus = null;
    workbench.saveMessage = '';
    const draft = serializeDraft(workbench);
    const submittedSignature = draftSignature(draft);
    const submittedContent = JSON.stringify(workbench.$wire?.data ?? null);
    const submittedCostingSequence = workbench.costingSaveSeq;

    try {
        const response = await workbench.$wire[method](draft);

        if (!response?.ok) {
            workbench.saveStatus = 'error';
            workbench.saveMessage = response?.message ?? 'The formula could not be saved.';
            workbench.saveErrorMessages = saveErrorMessages(response);

            return response;
        }

        workbench.saveStatus = 'success';
        workbench.saveMessage = response.message ?? 'Formula saved.';
        workbench.applySavedRecipeState?.(response.recipe);

        // Server-side changes, such as liquid soap additions resized to a new
        // final batch, arrive in the snapshot; only browser edits made while
        // the request ran keep the formula unsaved.
        const changedDuringSave = draftSignature(serializeDraft(workbench)) !== submittedSignature
            || workbench.isApplyingLiquidNeutralizerRecommendation === true
            || JSON.stringify(workbench.$wire?.data ?? null) !== submittedContent
            || workbench.costingSaveSeq !== submittedCostingSequence;

        if (response.snapshot && !changedDuringSave) {
            workbench.applySnapshot(response.snapshot);
        }

        if (response.saved_formula_url) {
            workbench.hasSavedFormula = true;
            workbench.savedRecipeUrl = response.saved_formula_url;
        }

        if (changedDuringSave) {
            workbench.dirtyBaselineSignature = submittedSignature;
        } else {
            workbench.hasLoadedCosting = false;
            workbench.refreshDirtyBaseline();
            workbench.dirtyStateRegistry.set('recipe-content', 'saved');
        }
        workbench.recordEditingMutation?.(response);

        const savedMessage = workbench.saveMessage;
        const notifySaved = method === 'publish' && !changedDuringSave
            ? () => window.dispatchEvent(new CustomEvent('app-notification', {
                detail: { type: 'success', message: savedMessage },
            }))
            : null;

        if (response.redirect && !changedDuringSave && opensNewRecipe) {
            const hash = workbench.activeWorkbenchTab ? `#${workbench.activeWorkbenchTab}` : '';
            const target = response.redirect + hash;

            workbench.isSaving = false;

            if (window.Livewire?.navigate) {
                if (notifySaved) {
                    document.addEventListener('livewire:navigated', notifySaved, { once: true });
                }
                window.Livewire.navigate(target);

                return response;
            }

            window.location.assign(target);
        } else {
            notifySaved?.();
        }

        return response;
    } catch (error) {
        workbench.saveStatus = 'error';
        workbench.saveMessage = 'The formula could not be saved.';
        workbench.saveErrorMessages = [workbench.saveMessage];

        return { ok: false, message: workbench.saveMessage };
    } finally {
        workbench.isSaving = false;
    }
}

/**
 * Persist the current costing state (settings, ingredient prices, packaging rows)
 * to the backend. On success, the returned payload is applied to reconcile local
 * state with the server's view. Runs on a 350ms debounce from the costing tab.
 * The seq parameter guards against stale responses from out-of-order saves.
 */
export async function persistCosting(workbench, seq) {
    workbench.isSavingCosting = true;
    workbench.costingSaveStatus = null;

    try {
        const response = await workbench.$wire.saveCosting(serializeCosting(workbench));

        if (!response?.ok) {
            workbench.costingSaveStatus = 'error';
            workbench.costingSaveMessage = response?.message ?? workbench.t('costing.messages.save_failed');

            return response;
        }

        if (seq === workbench.costingSaveSeq) {
            workbench.applyCostingPayload(response.costing ?? null);
            workbench.costingSaveStatus = 'success';
            workbench.costingSaveMessage = response.message ?? workbench.t('costing.messages.saved');
        }

        return response;
    } catch (error) {
        workbench.costingSaveStatus = 'error';
        workbench.costingSaveMessage = workbench.t('costing.messages.save_failed');

        return { ok: false, message: workbench.costingSaveMessage };
    } finally {
        workbench.isSavingCosting = false;
    }
}

/**
 * Create or update a reusable packaging catalog item. On success, the updated
 * catalog is applied and the saved item is returned so the caller can optionally
 * add it to the current costing rows.
 */
export async function persistPackagingCatalogItem(workbench, payload) {
    workbench.packagingCatalogStatus = 'saving';
    workbench.packagingCatalogMessage = '';

    try {
        const response = await workbench.$wire.savePackagingCatalogItem(payload);

        if (!response?.ok) {
            workbench.packagingCatalogStatus = 'error';
            workbench.packagingCatalogMessage = saveErrorMessages(response).join(' ') || workbench.t('packaging.messages.save_failed');

            return false;
        }

        workbench.packagingCatalog = response.packaging_catalog ?? [];
        workbench.packagingCatalogStatus = 'success';
        workbench.packagingCatalogMessage = response.message ?? workbench.t('packaging.messages.saved');

        return response.packaging_item ?? null;
    } catch (error) {
        workbench.packagingCatalogStatus = 'error';
        workbench.packagingCatalogMessage = workbench.t('packaging.messages.save_failed');

        return false;
    }
}
