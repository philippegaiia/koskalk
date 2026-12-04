<?php

namespace App\Models;

use App\Casts\OriginalFilename;
use App\Enums\IngredientCategory;
use App\Enums\IngredientSubcategory;
use App\Enums\LiquidSoapNeutralizer;
use App\Enums\MediaAssetUsageRole;
use App\Enums\OwnerType;
use App\Enums\Visibility;
use App\Models\Concerns\HasMediaAssetUsages;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\HasTenantOwnership;
use App\Models\Concerns\RefreshesIngredientOutputFingerprint;
use App\Services\CanonicalSoapWaterResolver;
use App\Services\MediaStorage;
use App\Services\WorkspaceAuthorization;
use App\Support\InciName;
use Database\Factories\IngredientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'public_id',
    'catalog_key',
    'category',
    'subcategory',
    'taxonomy_source',
    'taxonomy_reviewed_at',
    'taxonomy_reviewed_by_user_id',
    'cosing_reference',
    'display_name',
    'inci_name',
    'soap_inci_naoh_name',
    'soap_inci_koh_name',
    'saponification_name',
    'notes',
    'unit',
    'owner_type',
    'owner_id',
    'workspace_id',
    'visibility',
    'is_soap_saponification_trusted',
    'liquid_soap_neutralizer',
    'requires_aromatic_compliance',
    'requires_admin_review',
    'catalog_reviewed_at',
    'catalog_reviewed_by_user_id',
    'is_active',
    'is_manufactured',
    'source_data',
    'info_markdown',
    'composition_source_notes',
    'allergen_source_notes',
    'featured_image_path',
    'featured_image_original_name',
    'icon_image_path',
    'icon_image_original_name',
])]
#[Hidden(['share_lineage_key'])]
class Ingredient extends Model
{
    use RefreshesIngredientOutputFingerprint;

    /**
     * Catalogue keys of the platform materials that soap math and costing
     * resolve by identity: NaOH (CH1), plain water (CH2) and KOH (CH3).
     *
     * @var list<string>
     */
    public const array CANONICAL_SOAP_CATALOG_KEYS = ['CH1', 'CH2', 'CH3'];

    /** @use HasFactory<IngredientFactory> */
    use HasFactory;

    use HasMediaAssetUsages;
    use HasPublicId;
    use HasTenantOwnership {
        isAccessibleBy as tenantIsAccessibleBy;
    }

    protected static function booted(): void
    {
        static::saving(function (self $ingredient): void {
            $ingredient->syncCatalogReviewSignOff();
        });
    }

    /**
     * Keep the sign-off date and reviewer in step with the Needs review flag on platform records,
     * whichever path (editor toggle, sign-off action, or an applied AI change) moved it.
     */
    private function syncCatalogReviewSignOff(): void
    {
        if (! $this->isDirty('requires_admin_review') || ! $this->isPlatformCatalogRecord()) {
            return;
        }

        if ($this->requires_admin_review) {
            $this->catalog_reviewed_at = null;
            $this->catalog_reviewed_by_user_id = null;

            return;
        }

        if (! $this->isDirty('catalog_reviewed_at')) {
            $this->catalog_reviewed_at = now();
            $this->catalog_reviewed_by_user_id = auth()->id();
        }
    }

    public function outputFingerprintIngredientId(): ?int
    {
        return $this->getKey() === null ? null : (int) $this->getKey();
    }

    public function isPlatformCatalogRecord(): bool
    {
        return $this->owner_type === null && $this->owner_id === null && $this->workspace_id === null;
    }

    public function scopeAvailableAsProductionOutput(Builder $query, int $workspaceId): Builder
    {
        return $query->where(fn (Builder $ingredients): Builder => $ingredients
            ->whereNull(['owner_type', 'owner_id', 'workspace_id'])
            ->orWhere('workspace_id', $workspaceId));
    }

    public function catalogReviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'catalog_reviewed_by_user_id');
    }

    public function sharingLineageKey(): ?string
    {
        $isPlatform = $this->owner_type === null && $this->owner_id === null && $this->workspace_id === null;

        return $isPlatform ? null : ($this->share_lineage_key ?? $this->public_id);
    }

    public function sapProfile(): HasOne
    {
        return $this->hasOne(IngredientSapProfile::class);
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function components(): HasMany
    {
        return $this->hasMany(IngredientComponent::class)
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function translations(): HasMany
    {
        return $this->hasMany(IngredientTranslation::class);
    }

    public function identifiers(): HasMany
    {
        return $this->hasMany(IngredientIdentifier::class)
            ->orderByDesc('is_primary')
            ->orderBy('scheme')
            ->orderBy('id');
    }

    public function aliases(): HasMany
    {
        return $this->hasMany(IngredientAlias::class)
            ->orderBy('locale')
            ->orderBy('id');
    }

    public function marketLabels(): HasMany
    {
        return $this->hasMany(IngredientMarketLabel::class)
            ->orderBy('market_code')
            ->orderByDesc('effective_from')
            ->orderBy('id');
    }

    public function localizedDisplayName(?string $locale = null): ?string
    {
        return $this->localizedPlatformValue('display_name', $locale, $this->display_name);
    }

    /**
     * French display name used for bilingual (English/French) Canadian
     * plain-language labelling. Falls back to the base display name.
     */
    public function frenchDisplayName(): ?string
    {
        $frenchName = $this->localizedPlatformValue('display_name', 'fr', null);

        return filled($frenchName) ? $frenchName : $this->display_name;
    }

    /**
     * INCI in the sentence-case form dense views render.
     *
     * Presentation only: the stored `inci_name` is left exactly as curated, so
     * `InciName::normalize()` dedupe and CosIng/FDA matching stay unaffected.
     */
    public function displayInciName(): ?string
    {
        return filled($this->inci_name) ? InciName::display($this->inci_name) : null;
    }

    public function localizedSaponificationName(?string $locale = null): ?string
    {
        return $this->localizedPlatformValue('saponification_name', $locale, $this->saponification_name);
    }

    public function localizedInfoMarkdown(?string $locale = null): ?string
    {
        return $this->localizedPlatformValue('info_markdown', $locale, $this->info_markdown);
    }

    /**
     * @return array<int, string>
     */
    public static function translationLocaleCandidates(?string $locale = null): array
    {
        $locale ??= app()->getLocale();
        $locale = trim($locale);
        $normalizedLocale = str_replace('-', '_', $locale);
        $baseLocale = explode('_', $normalizedLocale)[0];

        if ($baseLocale === 'en') {
            return [];
        }

        return array_values(array_unique(array_filter([
            $locale,
            $normalizedLocale,
            $baseLocale,
        ])));
    }

    public function recipeItems(): HasMany
    {
        return $this->hasMany(RecipeItem::class);
    }

    public function fattyAcidEntries(): HasMany
    {
        return $this->hasMany(IngredientFattyAcid::class);
    }

    public function allergenEntries(): HasMany
    {
        return $this->hasMany(IngredientAllergenEntry::class);
    }

    public function substanceEntries(): HasMany
    {
        return $this->hasMany(IngredientSubstanceEntry::class);
    }

    public function functions(): BelongsToMany
    {
        return $this->belongsToMany(IngredientFunction::class, 'ingredient_function_ingredient')
            ->withPivot([
                'source',
                'source_reference',
                'source_checked_at',
                'source_tier',
                'confidence',
                'source_version',
                'source_updated_at',
                'assigned_by_user_id',
            ])
            ->withTimestamps()
            ->orderBy('ingredient_functions.sort_order')
            ->orderBy('ingredient_functions.name');
    }

    public function ifraCertificates(): HasMany
    {
        return $this->hasMany(IfraCertificate::class);
    }

    public function currentPrices(): HasMany
    {
        return $this->hasMany(CurrentMaterialPrice::class);
    }

    public function workspaceSettings(): HasMany
    {
        return $this->hasMany(WorkspaceMaterialSetting::class);
    }

    public function workspaceCodes(): HasMany
    {
        return $this->hasMany(WorkspaceIngredientCode::class);
    }

    public function workspaceGuidances(): HasMany
    {
        return $this->hasMany(WorkspaceIngredientGuidance::class);
    }

    protected function userPricePerKg(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->currentPrices->first()?->price_per_canonical_unit === null
                ? null
                : bcmul($this->currentPrices->first()->price_per_canonical_unit, '1000', 12),
            set: fn () => [],
        );
    }

    public function costingItems(): HasMany
    {
        return $this->hasMany(RecipeVersionCostingItem::class);
    }

    public function featuredImageUrl(bool $verifyExistence = true): ?string
    {
        $mediaAsset = $this->mediaAssetForRole(MediaAssetUsageRole::IngredientMain);

        if ($mediaAsset instanceof MediaAsset) {
            return route('media.show', [$mediaAsset, 'catalog']);
        }

        return $this->owner_type === null
            ? ($verifyExistence ? MediaStorage::publicUrl($this->featured_image_path) : MediaStorage::publicUrlWithoutExistenceCheck($this->featured_image_path))
            : MediaStorage::ingredientUrl($this, $this->featured_image_path);
    }

    public function iconImageUrl(bool $verifyExistence = true): ?string
    {
        $mediaAsset = $this->mediaAssetForRole(MediaAssetUsageRole::IngredientIconOverride)
            ?? $this->mediaAssetForRole(MediaAssetUsageRole::IngredientMain);

        if ($mediaAsset instanceof MediaAsset) {
            return route('media.show', [$mediaAsset, 'icon']);
        }

        return $this->owner_type === null
            ? ($verifyExistence ? MediaStorage::publicUrl($this->icon_image_path) : MediaStorage::publicUrlWithoutExistenceCheck($this->icon_image_path))
            : MediaStorage::ingredientUrl($this, $this->icon_image_path);
    }

    public function pickerImageUrl(bool $verifyExistence = true): ?string
    {
        return $this->iconImageUrl($verifyExistence) ?? $this->featuredImageUrl($verifyExistence);
    }

    public function categoryFallbackImageUrl(): string
    {
        return ($this->category ?? IngredientCategory::Other)->fallbackIconUrl();
    }

    /**
     * @return array<string, float>
     */
    public function normalizedFattyAcidProfile(): array
    {
        $fattyAcidEntries = $this->relationLoaded('fattyAcidEntries')
            ? $this->fattyAcidEntries->loadMissing('fattyAcid:id,key,display_order')
            : $this->fattyAcidEntries()
                ->with('fattyAcid:id,key,display_order')
                ->get();

        $profile = $fattyAcidEntries
            ->sortBy(fn (IngredientFattyAcid $entry): int => $entry->fattyAcid?->display_order ?? PHP_INT_MAX)
            ->mapWithKeys(function (IngredientFattyAcid $entry): array {
                $key = $entry->fattyAcid?->key;

                return $key === null ? [] : [$key => round((float) $entry->percentage, 5)];
            })
            ->all();

        if ($profile !== []) {
            return $profile;
        }

        return [];
    }

    public function isAvailableForInitialSoapCalculation(): bool
    {
        return $this->canDriveSoapSaponification();
    }

    private function localizedPlatformValue(string $field, ?string $locale, ?string $fallback): ?string
    {
        $locale ??= app()->getLocale();
        $localeCandidates = self::translationLocaleCandidates($locale);

        if ($this->owner_type !== null || $localeCandidates === []) {
            return $fallback;
        }

        $translations = $this->relationLoaded('translations')
            ? $this->translations
            : $this->translations()
                ->whereIn('locale', $localeCandidates)
                ->get();

        foreach ($localeCandidates as $localeCandidate) {
            $value = $translations
                ->firstWhere('locale', $localeCandidate)
                ?->getAttribute($field);

            if (is_string($value) && filled(trim($value))) {
                return $value;
            }
        }

        return $fallback;
    }

    public function canDriveSoapSaponification(): bool
    {
        return $this->is_soap_saponification_trusted
            && $this->sapProfile?->koh_sap_value !== null;
    }

    /**
     * Whether this material may hold soap chemistry (KOH SAP and fatty
     * acids) at all. Oils and fats saponify, waxes such as jojoba, beeswax
     * and carnauba carry a residual SAP value, and a fatty acid neutralizer
     * needs its KOH SAP. Whether the chemistry actually drives soap math is
     * decided by canDriveSoapSaponification(), never by the category.
     */
    public function mayCarrySoapChemistry(): bool
    {
        return self::categoryMayCarrySoapChemistry($this->category, $this->subcategory);
    }

    public static function categoryMayCarrySoapChemistry(
        IngredientCategory|string|null $category,
        IngredientSubcategory|string|null $subcategory = null,
    ): bool {
        $category = $category instanceof IngredientCategory ? $category : IngredientCategory::tryFrom((string) $category);
        $subcategory = $subcategory instanceof IngredientSubcategory ? $subcategory : IngredientSubcategory::tryFrom((string) $subcategory);

        return in_array($category, [IngredientCategory::Lipids, IngredientCategory::Waxes], true)
            || $subcategory === IngredientSubcategory::FattyAcids;
    }

    /**
     * Whether this is a canonical soap material whose category and
     * subcategory stay fixed, so admin edits cannot drift the classification
     * the soap calculation and costing rely on.
     */
    public function hasLockedClassification(): bool
    {
        return $this->owner_type === null
            && $this->workspace_id === null
            && in_array($this->catalog_key, self::CANONICAL_SOAP_CATALOG_KEYS, true);
    }

    /**
     * Liquids a liquid soap paste may be diluted with: solvents and carriers
     * other than plain water (the step remainder), humectants such as
     * glycerine, hydrosols and aqueous extracts, and Other, which holds milks
     * and juices until the taxonomy has a class for them. Neutralizers belong
     * to the neutralization step.
     */
    public function isLiquidSoapDilutionLiquid(): bool
    {
        // The canonical water is the step remainder whatever its classification says.
        if ($this->liquid_soap_neutralizer !== null || $this->catalog_key === CanonicalSoapWaterResolver::CATALOG_KEY) {
            return false;
        }

        return match ($this->category) {
            IngredientCategory::WaterSolventsCarriers => $this->subcategory !== IngredientSubcategory::Water,
            IngredientCategory::HumectantsPolyols, IngredientCategory::Other => true,
            IngredientCategory::BotanicalsExtracts => in_array($this->subcategory, [
                IngredientSubcategory::Hydrosols,
                IngredientSubcategory::AqueousGlycerinatedExtracts,
            ], true),
            default => false,
        };
    }

    /**
     * The neutralizer kind the liquid soap bench may use this material as.
     * Only platform materials qualify, and a fatty acid also needs trusted
     * soap chemistry because its KOH SAP sets how much KOH it takes up.
     */
    public function liquidSoapNeutralizer(): ?LiquidSoapNeutralizer
    {
        $neutralizer = $this->liquid_soap_neutralizer;

        $isPlatform = $this->owner_type === null && $this->owner_id === null && $this->workspace_id === null;

        if (! $neutralizer instanceof LiquidSoapNeutralizer || ! $isPlatform) {
            return null;
        }

        if ($neutralizer->formsSoap() && ! $this->canDriveSoapSaponification()) {
            return null;
        }

        return $neutralizer;
    }

    public function isPublicCatalog(): bool
    {
        return $this->visibility === Visibility::Public || $this->owner_type === null;
    }

    public function requiresAromaticCompliance(): bool
    {
        return $this->requires_aromatic_compliance;
    }

    /**
     * @return array<int, string>
     */
    public function availableWorkbenchPhases(): array
    {
        if ($this->requiresAromaticCompliance()) {
            return ['fragrance'];
        }

        if ($this->canDriveSoapSaponification()) {
            return ['saponified_oils', 'additives'];
        }

        if ($this->category === IngredientCategory::SoapmakingAlkalis) {
            return [];
        }

        return ['additives'];
    }

    public function preferredWorkbenchPhase(): ?string
    {
        return $this->availableWorkbenchPhases()[0] ?? null;
    }

    public function isAccessibleBy(User $user): bool
    {
        return $this->isPublicCatalog() || $this->tenantIsAccessibleBy($user);
    }

    public function isEditableBy(User $user): bool
    {
        if ($this->isOwnedBy($user)) {
            return true;
        }

        $workspaceId = $this->tenantWorkspaceId();

        if ($workspaceId === null) {
            return false;
        }

        return app(WorkspaceAuthorization::class)->canEdit($user, $workspaceId);
    }

    public function scopeAccessibleTo(Builder $query, ?User $user): Builder
    {
        return $query->where(function (Builder $accessibleQuery) use ($user): void {
            $accessibleQuery->where('visibility', Visibility::Public->value)
                ->orWhereNull('owner_type');

            if (! $user instanceof User) {
                return;
            }

            $accessibleQuery->orWhere(function (Builder $ownedQuery) use ($user): void {
                $ownedQuery
                    ->whereNull('workspace_id')
                    ->where('owner_type', OwnerType::User->value)
                    ->where('owner_id', $user->id);
            });

            $workspaceIds = $user->accessibleWorkspaceIds();

            if ($workspaceIds !== []) {
                $accessibleQuery->orWhere(function (Builder $workspaceQuery) use ($workspaceIds): void {
                    $workspaceQuery
                        ->where('owner_type', OwnerType::Workspace->value)
                        ->whereIn('owner_id', $workspaceIds);
                })->orWhereIn('workspace_id', $workspaceIds);
            }
        });
    }

    public function scopeOwnedByUser(Builder $query, User $user): Builder
    {
        return $query
            ->where('owner_type', OwnerType::User->value)
            ->where('owner_id', $user->id);
    }

    protected function casts(): array
    {
        return [
            'category' => IngredientCategory::class,
            'subcategory' => IngredientSubcategory::class,
            'taxonomy_reviewed_at' => 'datetime',
            'owner_type' => OwnerType::class,
            'visibility' => Visibility::class,
            'is_soap_saponification_trusted' => 'bool',
            'liquid_soap_neutralizer' => LiquidSoapNeutralizer::class,
            'requires_aromatic_compliance' => 'bool',
            'requires_admin_review' => 'bool',
            'catalog_reviewed_at' => 'datetime',
            'output_changed_at' => 'datetime',
            'is_active' => 'bool',
            'is_manufactured' => 'bool',
            'source_data' => 'array',
            'share_lineage_key' => 'string',
            'featured_image_original_name' => OriginalFilename::class,
            'icon_image_original_name' => OriginalFilename::class,
        ];
    }
}
