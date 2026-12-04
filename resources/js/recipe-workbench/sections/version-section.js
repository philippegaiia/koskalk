export function createVersionSection() {
    return {
        get hasCurrentFormula() {
            return this.recipeId !== null;
        },

        get hasSavedRecipe() {
            return this.hasCurrentFormula;
        },

        get hasCurrentPublishedFormula() {
            return Boolean(this.savedRecipeUrl);
        },

        get formulaWorkbenchLabel() {
            if (this.isFormulaLocked) {
                return this.t('header.locked');
            }

            return this.hasCurrentFormula ? this.t('header.current_product') : this.t('header.new_product');
        },

        get needsCatalogReview() {
            return Boolean(this.catalogReview?.needs_review);
        },

        get canMarkCatalogReviewed() {
            return this.canEditRecipe && this.hasCurrentFormula && !this.isFormulaLocked && this.needsCatalogReview;
        },

        get catalogReviewChangedIngredients() {
            return Array.isArray(this.catalogReview?.changed_ingredients) ? this.catalogReview.changed_ingredients : [];
        },

        formatCatalogReviewDate(value) {
            const date = value ? new Date(value) : null;

            return date === null || Number.isNaN(date.getTime())
                ? String(value ?? '')
                : new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' }).format(date);
        },

        get manufacturingModeLabel() {
            return this.manufacturingMode === 'blend_only' ? this.t('cosmetic.blend_only') : 'Saponify in formula';
        },

        get exposureModeLabel() {
            return this.exposureMode === 'leave_on' ? this.t('common.leave_on') : this.t('common.rinse_off');
        },

        get selectedRegulatoryRegimeRecord() {
            return this.regulatoryRegimes.find((regime) => regime.code === this.regulatoryRegime) ?? null;
        },

        get isMarketCheckOff() {
            return this.regulatoryRegime === 'none';
        },

        get isLockedMarketPreview() {
            return this.isFormulaLocked
                && this.savedRegulatoryRegime !== null
                && this.regulatoryRegime !== this.savedRegulatoryRegime;
        },

        get savedRegulatoryRegimeLabel() {
            if (this.savedRegulatoryRegime === 'none') {
                return this.t('output.market_check.none_label');
            }

            return this.regulatoryRegimes.find((regime) => regime.code === this.savedRegulatoryRegime)?.name
                ?? String(this.savedRegulatoryRegime ?? '').toUpperCase();
        },

        get regulatoryRegimeLabel() {
            if (this.isMarketCheckOff) {
                return this.t('output.market_check.none_label');
            }

            return this.selectedRegulatoryRegimeRecord?.name ?? this.regulatoryRegime.toUpperCase();
        },

        get regulatoryRegimeCoverageLabel() {
            if (this.isMarketCheckOff) {
                return this.t('output.market_check.coverage_none');
            }

            const allergenCount = Number(this.selectedRegulatoryRegimeRecord?.allergen_rule_count ?? 0);
            const substanceCount = Number(this.selectedRegulatoryRegimeRecord?.substance_rule_count ?? 0);

            if (allergenCount <= 0 && substanceCount <= 0) {
                return this.t('cosmetic.no_screening_rules');
            }

            const labels = [];

            if (allergenCount > 0) {
                labels.push(this.t(
                    allergenCount === 1 ? 'cosmetic.allergen_singular' : 'cosmetic.allergen_plural',
                    { count: allergenCount },
                ));
            }

            if (substanceCount > 0) {
                labels.push(this.t(
                    substanceCount === 1 ? 'cosmetic.substance_singular' : 'cosmetic.substance_plural',
                    { count: substanceCount },
                ));
            }

            return labels.join(' · ');
        },

        /**
         * Expanded-list awareness for Canada: the bench only evaluates the one
         * Canadian version List (SOR/DORS-63), so the hint surfaces the two
         * applicability dates that matter.
         */
        get regulatoryRegimeMilestoneHint() {
            const milestones = this.selectedRegulatoryRegimeRecord?.milestones ?? null;

            if (!milestones) {
                return null;
            }

            const newCosmetics = milestones.new_cosmetics_required_from ?? null;
            const existingProducts = milestones.existing_products_required_from ?? null;

            if (!newCosmetics && !existingProducts) {
                return null;
            }

            return this.t('cosmetic.expanded_list_hint', {
                newFrom: newCosmetics ?? this.t('cosmetic.not_applicable'),
                existingFrom: existingProducts ?? this.t('cosmetic.not_applicable'),
            });
        },

        get hasPostReactionRows() {
            return this.additiveRows.length > 0 || this.fragranceRows.length > 0;
        },
    };
}
