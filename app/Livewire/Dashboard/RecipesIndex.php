<?php

namespace App\Livewire\Dashboard;

use App\Models\Brand;
use App\Models\ProductArea;
use App\Models\ProductCategory;
use App\Models\ProductCollection;
use App\Models\ProductType;
use App\Models\Recipe;
use App\Models\Scopes\OwnedByCurrentTenantScope;
use App\Services\ContextualHelp\ApplicationHelpTopics;
use App\Services\CurrentAppUserResolver;
use App\Services\WorkspaceAuthorization;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class RecipesIndex extends Component
{
    use WithPagination;

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'area')]
    public string $productAreaFilter = '';

    #[Url(as: 'category')]
    public string $productCategoryFilter = '';

    #[Url(as: 'type')]
    public string $productTypeFilter = '';

    #[Url(as: 'archived')]
    public string $archivedFilter = 'active';

    #[Url(as: 'brand')]
    public string $brandFilter = '';

    #[Url(as: 'collection')]
    public string $collectionFilter = '';

    #[Url(as: 'view', except: 'cards')]
    public string $viewMode = 'cards';

    public int $perPage = 25;

    public function mount(): void
    {
        $preferredView = request()->query('view', session('products.view', 'cards'));
        $this->viewMode = in_array($preferredView, ['cards', 'list'], true) ? $preferredView : 'cards';
    }

    public function setViewMode(string $view): void
    {
        if (! in_array($view, ['cards', 'list'], true)) {
            return;
        }

        $this->viewMode = $view;
        session(['products.view' => $view]);
        $this->resetPage();
    }

    public function render(ApplicationHelpTopics $helpTopics): View
    {
        $currentUser = app(CurrentAppUserResolver::class)->resolve();
        $recipes = collect();
        $recipeCount = 0;
        $canCreateRecipe = false;
        $canUpdateRecipes = [];
        $canDeleteRecipes = [];
        $canManageRecipeLocks = [];
        $searchTerm = trim($this->search);
        $selectedProductArea = trim($this->productAreaFilter);
        $selectedProductCategory = trim($this->productCategoryFilter);
        $selectedProductType = trim($this->productTypeFilter);
        $productAreaOptions = collect();
        $productCategoryOptions = collect();
        $productTypeOptions = collect();
        $brandOptions = collect();
        $collectionOptions = collect();

        if ($currentUser !== null) {
            $workspaceId = app(WorkspaceAuthorization::class)->selectedWorkspace($currentUser)?->id;
            if ($workspaceId !== null) {
                $brandOptions = Brand::query()->where('workspace_id', $workspaceId)->orderBy('name')->pluck('name', 'id');
                $collectionOptions = ProductCollection::query()->with('brand')->where('workspace_id', $workspaceId)
                    ->when($this->brandFilter !== '', fn (Builder $query) => $query->where('brand_id', ctype_digit($this->brandFilter) ? (int) $this->brandFilter : -1))
                    ->orderBy('name')->get()
                    ->mapWithKeys(fn (ProductCollection $collection): array => [$collection->id => $this->brandFilter === '' ? $collection->brand->name.' · '.$collection->name : $collection->name]);
            }
            $canCreateRecipe = $currentUser->can('create', Recipe::class);
            // Use the same freshly scoped Products for pagination and filter options.
            $visibleRecipes = Recipe::query()->applyScopes()->withoutGlobalScope(OwnedByCurrentTenantScope::class);
            $recipesQuery = (clone $visibleRecipes)
                ->with([
                    'productFamily',
                    'brand',
                    'productCollection',
                    'mediaAssetUsages.mediaAsset',
                ])
                ->withExists('publishedVersions as has_saved_formula')
                ->withCount('productionRuns');

            $this->scopeArchiveState($recipesQuery);

            if ($this->brandFilter !== '') {
                $recipesQuery->where('brand_id', ctype_digit($this->brandFilter) ? (int) $this->brandFilter : -1);
            }
            if ($this->collectionFilter !== '') {
                $recipesQuery->where('product_collection_id', ctype_digit($this->collectionFilter) ? (int) $this->collectionFilter : -1);
            }

            if ($selectedProductArea !== '') {
                $recipesQuery->whereHas(
                    'productType.productCategory.productArea',
                    fn (Builder $areaQuery) => $areaQuery->where('slug', $selectedProductArea),
                );
            }

            if ($selectedProductCategory !== '') {
                $recipesQuery->whereHas(
                    'productType.productCategory',
                    fn (Builder $categoryQuery) => $categoryQuery->where('slug', $selectedProductCategory),
                );
            }

            if ($selectedProductType !== '') {
                $recipesQuery->whereHas(
                    'productType',
                    fn (Builder $typeQuery) => $typeQuery->where('slug', $selectedProductType),
                );
            }

            if ($searchTerm !== '') {
                $searchOperator = $recipesQuery->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
                $searchValue = '%'.$searchTerm.'%';

                $recipesQuery->where(function (Builder $query) use ($searchOperator, $searchValue): void {
                    $query
                        ->where('name', $searchOperator, $searchValue)
                        ->orWhereHas('brand', fn (Builder $brandQuery) => $brandQuery->where('name', $searchOperator, $searchValue))
                        ->orWhereHas('productCollection', fn (Builder $collectionQuery) => $collectionQuery->where('name', $searchOperator, $searchValue))
                        ->orWhereHas('productType', fn (Builder $typeQuery) => $typeQuery->where('name', $searchOperator, $searchValue))
                        ->orWhereHas('productType.productCategory', fn (Builder $categoryQuery) => $categoryQuery->where('name', $searchOperator, $searchValue))
                        ->orWhereHas('productType.productCategory.productArea', fn (Builder $areaQuery) => $areaQuery->where('name', $searchOperator, $searchValue));
                });
            }

            $listPageSize = in_array($this->perPage, [10, 25, 50, 100], true) ? $this->perPage : 25;
            $recipes = $recipesQuery
                ->latest()
                ->orderByDesc('id')
                ->paginate($this->viewMode === 'list' ? $listPageSize : 12);

            $pageProductTypeIds = $recipes->getCollection()->pluck('product_type_id')->filter()->unique()->all();
            $availableProductTypes = ProductType::query()
                ->with('productCategory.productArea')
                ->where(fn (Builder $query) => $query
                    ->whereIn('id', (clone $visibleRecipes)->select('product_type_id'))
                    ->orWhereIntegerInRaw('id', $pageProductTypeIds))
                ->get();
            $productAreaOptions = $this->productAreaOptions($availableProductTypes);
            $productCategoryOptions = $this->productCategoryOptions($availableProductTypes, $selectedProductArea);
            $productTypeOptions = $this->productTypeOptions($availableProductTypes, $selectedProductArea, $selectedProductCategory);
            $productTypesById = $availableProductTypes->keyBy('id');

            $recipeCount = $recipes->total();
            $workspacePermissions = [];
            foreach ($recipes as $recipe) {
                $recipe->setRelation('productType', $productTypesById->get($recipe->product_type_id));
                $permissionKey = $recipe->workspace_id === null
                    ? 'recipe:'.$recipe->id
                    : 'workspace:'.$recipe->workspace_id;
                $workspacePermissions[$permissionKey] ??= [
                    'update' => $currentUser->can('update', $recipe),
                    'delete' => $currentUser->can('delete', $recipe),
                    'manageLock' => $currentUser->can('manageLock', $recipe),
                ];
                $canUpdateRecipes[$recipe->id] = $workspacePermissions[$permissionKey]['update'];
                $canDeleteRecipes[$recipe->id] = $workspacePermissions[$permissionKey]['delete'];
                $canManageRecipeLocks[$recipe->id] = $workspacePermissions[$permissionKey]['manageLock'];
            }
        }

        return view('livewire.dashboard.recipes-index', [
            'contextualHelp' => $helpTopics->resolve('products', app()->getLocale()),
            'currentUser' => $currentUser,
            'canCreateRecipe' => $canCreateRecipe,
            'canUpdateRecipes' => $canUpdateRecipes,
            'canDeleteRecipes' => $canDeleteRecipes,
            'recipeCount' => $recipeCount,
            'productAreaOptions' => $productAreaOptions,
            'productCategoryOptions' => $productCategoryOptions,
            'productTypeOptions' => $productTypeOptions,
            'brandOptions' => $brandOptions,
            'collectionOptions' => $collectionOptions,
            'selectedProductArea' => $selectedProductArea,
            'selectedProductCategory' => $selectedProductCategory,
            'selectedProductType' => $selectedProductType,
            'recipes' => $recipes,
            'canManageRecipeLocks' => $canManageRecipeLocks,
            'searchTerm' => $searchTerm,
            'archivedFilter' => $this->archivedFilter,
        ]);
    }

    private function scopeArchiveState(Builder $query): void
    {
        match ($this->archivedFilter) {
            'archived' => $query->whereNotNull('archived_at'),
            'active' => $query->whereNull('archived_at'),
            default => null,
        };
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'archivedFilter', 'productAreaFilter', 'productCategoryFilter', 'productTypeFilter', 'brandFilter', 'collectionFilter', 'perPage'], true)) {
            $this->resetPage();
        }
    }

    public function updatedProductAreaFilter(): void
    {
        $this->productCategoryFilter = '';
        $this->productTypeFilter = '';
    }

    public function updatedProductCategoryFilter(): void
    {
        $this->productTypeFilter = '';
    }

    public function updatedBrandFilter(): void
    {
        $this->collectionFilter = '';
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->productAreaFilter = '';
        $this->productCategoryFilter = '';
        $this->productTypeFilter = '';
        $this->brandFilter = '';
        $this->collectionFilter = '';
        $this->archivedFilter = 'active';
        $this->resetPage();
    }

    /**
     * @param  Collection<int, ProductType>  $productTypes
     * @return Collection<string, string>
     */
    private function productAreaOptions(Collection $productTypes): Collection
    {
        return $productTypes
            ->map(fn (ProductType $productType): ?ProductArea => $productType->productCategory?->productArea)
            ->filter()
            ->unique('slug')
            ->sortBy(fn (ProductArea $productArea): array => [$productArea->sort_order, $productArea->localizedName()])
            ->mapWithKeys(fn (ProductArea $productArea): array => [$productArea->slug => $productArea->localizedName()]);
    }

    /**
     * @param  Collection<int, ProductType>  $productTypes
     * @return Collection<string, string>
     */
    private function productCategoryOptions(Collection $productTypes, string $selectedProductArea): Collection
    {
        return $productTypes
            ->filter(fn (ProductType $productType): bool => $selectedProductArea === '' || $productType->productCategory?->productArea?->slug === $selectedProductArea)
            ->map(fn (ProductType $productType): ?ProductCategory => $productType->productCategory)
            ->filter()
            ->unique('slug')
            ->sortBy(fn (ProductCategory $productCategory): array => [$productCategory->sort_order, $productCategory->localizedName()])
            ->mapWithKeys(fn (ProductCategory $productCategory): array => [$productCategory->slug => $productCategory->localizedName()]);
    }

    /**
     * @param  Collection<int, ProductType>  $productTypes
     * @return Collection<string, string>
     */
    private function productTypeOptions(Collection $productTypes, string $selectedProductArea, string $selectedProductCategory): Collection
    {
        return $productTypes
            ->filter(fn (ProductType $productType): bool => $selectedProductArea === '' || $productType->productCategory?->productArea?->slug === $selectedProductArea)
            ->filter(fn (ProductType $productType): bool => $selectedProductCategory === '' || $productType->productCategory?->slug === $selectedProductCategory)
            ->filter()
            ->unique('slug')
            ->sortBy('sort_order')
            ->mapWithKeys(fn (ProductType $productType): array => [$productType->slug => $productType->localizedName()]);
    }
}
