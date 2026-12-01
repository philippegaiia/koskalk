<?php

namespace App\Http\Controllers;

use App\Http\Requests\ExpectedRecipeRevisionRequest;
use App\Http\Requests\ReleaseRecipeEditingRequest;
use App\Models\ProductFamily;
use App\Models\ProductionBatch;
use App\Models\ProductType;
use App\Models\Recipe;
use App\Models\RecipeVersion;
use App\Models\User;
use App\Policies\ProductionBatchPolicy;
use App\Services\CurrentAppUserResolver;
use App\Services\EntitlementService;
use App\Services\FormulaDocumentOptions;
use App\Services\MediaStorage;
use App\Services\ProductCreationCatalog;
use App\Services\ProductionSnapshotService;
use App\Services\RecipeControlMutationGuard;
use App\Services\RecipeCsvExporter;
use App\Services\RecipeEditingService;
use App\Services\RecipeExportDataBuilder;
use App\Services\RecipeVersionDeletionService;
use App\Services\RecipeVersionViewDataBuilder;
use App\Services\RecipeWorkbenchService;
use App\Services\RecipeWorkbookExporter;
use App\Support\NumberLocale;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RecipeController extends Controller
{
    public function releaseEditing(ReleaseRecipeEditingRequest $request, string $recipe, CurrentAppUserResolver $resolver, RecipeEditingService $editing): Response
    {
        $user = $resolver->resolve();
        abort_unless($user !== null, 403);
        $record = $this->accessibleRecipe($recipe, $resolver);
        $editing->release($record, $user, (string) $request->validated('token'));

        return response()->noContent();
    }

    public function index(): View
    {
        return view('recipes.index');
    }

    public function start(ProductCreationCatalog $productCreationCatalog): View
    {
        $this->authorize('create', Recipe::class);

        if (! config('products.quick_creation_enabled')) {
            return $this->guidedStart($productCreationCatalog);
        }

        return view('recipes.quick-create', [
            'entries' => $productCreationCatalog->entries(),
            'productTypes' => $productCreationCatalog->types(),
        ]);
    }

    public function guidedStart(ProductCreationCatalog $productCreationCatalog): View
    {
        $this->authorize('create', Recipe::class);

        return view('recipes.create-start', [
            'entries' => $productCreationCatalog->entries(),
            'guided' => true,
        ]);
    }

    public function chooseProductType(Request $request, string $entry, ProductCreationCatalog $productCreationCatalog): View
    {
        $this->authorize('create', Recipe::class);

        $entryData = $productCreationCatalog->entries()[$entry] ?? null;
        abort_if($entryData === null, 404);

        return view('recipes.product-type-selector', [
            'entry' => $entry,
            'entryData' => $entryData,
            'groupedProductTypes' => $productCreationCatalog->groupedTypes($entry),
            'guided' => $request->boolean('guided'),
        ]);
    }

    public function create(Request $request, ProductCreationCatalog $productCreationCatalog): View|RedirectResponse
    {
        $this->authorize('create', Recipe::class);

        $productFamilySlug = $request->string('family')->toString() ?: 'soap';
        $productTypeSlug = $request->string('type')->toString();
        $productFamily = ProductFamily::query()
            ->where('slug', $productFamilySlug)
            ->firstOrFail();

        abort_unless($productFamily->opensInWorkbench(), 404);

        if ($productTypeSlug === '') {
            $entry = collect($productCreationCatalog->entries())
                ->search(fn (array $entryData): bool => $entryData['family'] === $productFamily->slug);

            return redirect()->route('recipes.choose-type', [
                'entry' => $entry === false ? 'soap' : $entry,
            ]);
        }

        $productType = ProductType::query()
            ->whereHas(
                'productFamilies',
                fn (Builder $query): Builder => $query->whereKey($productFamily->id),
            )
            ->where('slug', $productTypeSlug)
            ->where('is_active', true)
            ->firstOrFail();

        return view('recipes.workbench', [
            'productFamily' => $productFamily,
            'productType' => $productType,
        ]);
    }

    public function edit(string $recipe, CurrentAppUserResolver $currentAppUserResolver): View
    {
        $recipe = $this->accessibleRecipe($recipe, $currentAppUserResolver);

        abort_unless($recipe->productFamily?->opensInWorkbench() ?? true, 404);

        return view('recipes.workbench', [
            'recipe' => $recipe,
        ]);
    }

    public function saved(
        string $recipe,
        Request $request,
        CurrentAppUserResolver $currentAppUserResolver,
        EntitlementService $entitlementService,
        RecipeVersionViewDataBuilder $recipeVersionViewDataBuilder,
        ProductionSnapshotService $productionSnapshotService,
    ): View {
        $user = $currentAppUserResolver->resolve();
        [$recipe, $currentFormula] = $this->accessibleCurrentVersion($recipe, $currentAppUserResolver);

        return $this->renderSavedVersion(
            $recipe,
            $currentFormula,
            $request,
            $user,
            $entitlementService,
            $recipeVersionViewDataBuilder,
            $productionSnapshotService,
            false,
        );
    }

    private function renderSavedVersion(
        Recipe $recipe,
        RecipeVersion $version,
        Request $request,
        ?User $user,
        EntitlementService $entitlementService,
        RecipeVersionViewDataBuilder $recipeVersionViewDataBuilder,
        ProductionSnapshotService $productionSnapshotService,
        bool $isHistorical,
    ): View {
        $viewData = $recipeVersionViewDataBuilder->build($recipe, $version, $request->query('oil_weight'), $request->query(), forSheetPage: true);
        $canUpdateRecipe = $user !== null && $user->can('update', $recipe);
        $canDuplicateRecipe = $user !== null && $user->can('create', Recipe::class);
        $canRecordProduction = $canUpdateRecipe
            && $entitlementService->canCreateProductionBatch($user);

        $batchSearch = $request->query('batch_search');
        $batchSearch = is_string($batchSearch) ? Str::limit(trim($batchSearch), 120, '') : '';
        $productionBatches = null;
        $batchDeletePermissions = [];
        if ($user !== null && $user->can('view', $recipe)) {
            $productionBatches = $recipe->productionBatches()
                ->where(function (Builder $query) use ($recipe, $user): void {
                    if ($recipe->workspace_id !== null) {
                        $query->where('workspace_id', $recipe->workspace_id);
                    } else {
                        $query->whereRaw('1 = 0');
                    }

                    $query->orWhere(function (Builder $legacyQuery) use ($user): void {
                        $legacyQuery
                            ->whereNull('workspace_id')
                            ->where('user_id', $user->id);
                    });
                })
                ->when($batchSearch !== '', fn (Builder $query): Builder => $query->where(
                    fn (Builder $matches): Builder => $matches
                        ->whereLike('recipe_name', "%{$batchSearch}%")
                        ->orWhereLike('production_batch_number', "%{$batchSearch}%"),
                ))
                ->simplePaginate(8, pageName: 'batch_page')
                ->withQueryString()
                ->fragment('production-history');

            $batchDeletePermissions = app(ProductionBatchPolicy::class)
                ->historyPermissions($user, $productionBatches->getCollection());
            $productionBatches->setCollection($productionBatches->getCollection()
                ->filter(fn (ProductionBatch $batch): bool => isset($batchDeletePermissions[$batch->id]))
                ->values());
        }

        return view('recipes.version', [
            ...$viewData,
            'isHistorical' => $isHistorical,
            'canShareFormula' => ! $isHistorical && config('workspaces.formula_sharing.enabled', false)
                && $viewData['recoverySnapshots'] !== [] && $user !== null && $user->can('share', $recipe),
            'canUpdateRecipe' => $canUpdateRecipe,
            'canRestoreVersion' => $canUpdateRecipe,
            'canDuplicateRecipe' => $canDuplicateRecipe,
            'canRecordProduction' => $canRecordProduction,
            'productionSizes' => $canRecordProduction ? $viewData['costingSizes'] : collect(),
            'productionPreview' => $canRecordProduction
                ? $this->productionPreview($recipe, $version, $user, $request, $viewData, $productionSnapshotService)
                : null,
            'productionBatches' => $productionBatches,
            'batchDeletePermissions' => $batchDeletePermissions,
            'batchSearch' => $batchSearch,
        ]);
    }

    public function duplicate(
        string $recipe,
        CurrentAppUserResolver $currentAppUserResolver,
        RecipeWorkbenchService $recipeWorkbenchService,
    ): RedirectResponse {
        $user = $currentAppUserResolver->resolve();

        abort_unless($user !== null, 403);

        $recipe = $this->accessibleRecipe($recipe, $currentAppUserResolver);
        $this->authorize('create', Recipe::class);
        $duplicateDraft = $recipeWorkbenchService->duplicateRecipe($user, $recipe);
        $duplicateRecipe = Recipe::withoutGlobalScopes()->findOrFail($duplicateDraft->recipe_id);

        return redirect()
            ->route('recipes.edit', $duplicateRecipe)
            ->with('status', __('products.status.duplicated'));
    }

    public function lock(string $recipe, CurrentAppUserResolver $currentAppUserResolver): RedirectResponse
    {
        $user = $currentAppUserResolver->resolve();

        abort_unless($user !== null, 403);

        $recipe = $this->accessibleRecipe($recipe, $currentAppUserResolver);

        $this->authorize('manageLock', $recipe);

        $expectedRevision = $this->expectedRevision();

        return app(RecipeControlMutationGuard::class)->run(
            $recipe, $user, $expectedRevision, 'manageLock',
            function (Recipe $recipe) use ($user): RedirectResponse {

                if (! $recipe->isLocked()) {
                    $recipe->update([
                        'locked_at' => now(),
                        'locked_by' => $user->id,
                    ]);
                }

                return redirect()
                    ->route('recipes.edit', $recipe)
                    ->with('status', __('products.status.locked'));
            },
            invalidateLease: true,
            allowLocked: true,
        );
    }

    public function unlock(string $recipe, CurrentAppUserResolver $currentAppUserResolver): RedirectResponse
    {
        $user = $currentAppUserResolver->resolve();

        abort_unless($user !== null, 403);

        $recipe = $this->accessibleRecipe($recipe, $currentAppUserResolver);

        $this->authorize('manageLock', $recipe);

        $expectedRevision = $this->expectedRevision();

        return app(RecipeControlMutationGuard::class)->run(
            $recipe, $user, $expectedRevision, 'manageLock',
            function (Recipe $recipe): RedirectResponse {

                if ($recipe->isLocked()) {
                    $recipe->update([
                        'locked_at' => null,
                        'locked_by' => null,
                    ]);
                }

                return redirect()
                    ->route('recipes.edit', $recipe)
                    ->with('status', __('products.status.unlocked'));
            },
            invalidateLease: true,
            allowLocked: true,
        );
    }

    public function editCurrentFormula(
        string $recipe,
        Request $request,
        CurrentAppUserResolver $currentAppUserResolver,
        RecipeWorkbenchService $recipeWorkbenchService,
    ): RedirectResponse {
        $user = $currentAppUserResolver->resolve();

        abort_unless($user !== null, 403);
        [$recipe, $savedFormula] = $this->accessibleLatestPublishedFormula($recipe, $currentAppUserResolver);

        $this->authorize('update', $recipe);

        $expectedRevision = $this->expectedRevision();

        return app(RecipeControlMutationGuard::class)->run(
            $recipe, $user, $expectedRevision, 'update',
            function (Recipe $recipe) use ($request, $recipeWorkbenchService, $user, $savedFormula): RedirectResponse {

                if (
                    $recipeWorkbenchService->currentVersionWouldBeReplacedByVersion($recipe, $savedFormula->id)
                    && ! $request->boolean('confirm_replace_current')
                ) {
                    return redirect()
                        ->route('recipes.saved', $recipe)
                        ->with('currentReplaceConfirmation', [
                            'title' => __('formula_documents.replace_confirmation.title'),
                            'body' => __('formula_documents.replace_confirmation.body_snapshot'),
                            'action_label' => __('formula_documents.replace_confirmation.action'),
                            'action_url' => route('recipes.saved.edit-current', $recipe),
                        ]);
                }

                $recipeWorkbenchService->restoreCurrentVersion($user, $recipe, $savedFormula->id);

                return redirect()
                    ->route('recipes.edit', $recipe)
                    ->with('status', 'Formula refreshed from the saved snapshot.');
            },
            invalidateLease: false,
            allowLocked: false,
        );
    }

    public function restorePublishedFormula(
        string $recipe,
        string $version,
        CurrentAppUserResolver $currentAppUserResolver,
        RecipeWorkbenchService $recipeWorkbenchService,
    ): RedirectResponse {
        $user = $currentAppUserResolver->resolve();

        abort_unless($user !== null, 403);
        [$recipe, $version] = $this->accessibleBackupVersion($recipe, $version, $currentAppUserResolver);

        $this->authorize('update', $recipe);

        $expectedRevision = $this->expectedRevision();

        return app(RecipeControlMutationGuard::class)->run(
            $recipe, $user, $expectedRevision, 'update',
            function (Recipe $recipe) use ($version, $recipeWorkbenchService, $user): RedirectResponse {

                $recipeWorkbenchService->restorePublishedFormula($user, $recipe, $version->id);

                return redirect()
                    ->route('recipes.saved', $recipe)
                    ->with('status', 'Formula restored from the selected saved backup.');
            },
            invalidateLease: false,
            allowLocked: false,
        );
    }

    public function version(
        string $recipe,
        string $version,
        Request $request,
        CurrentAppUserResolver $currentAppUserResolver,
        EntitlementService $entitlementService,
        RecipeVersionViewDataBuilder $recipeVersionViewDataBuilder,
        ProductionSnapshotService $productionSnapshotService,
    ): View {
        $user = $currentAppUserResolver->resolve();
        [$recipe, $version] = $this->accessibleBackupVersion($recipe, $version, $currentAppUserResolver);

        return $this->renderSavedVersion(
            $recipe,
            $version,
            $request,
            $user,
            $entitlementService,
            $recipeVersionViewDataBuilder,
            $productionSnapshotService,
            true,
        );
    }

    public function printSavedRecipe(
        string $recipe,
        Request $request,
        CurrentAppUserResolver $currentAppUserResolver,
        RecipeVersionViewDataBuilder $recipeVersionViewDataBuilder,
        FormulaDocumentOptions $formulaDocumentOptions,
    ): View {
        return $this->printSavedProductionSheet(
            $recipe,
            $request,
            $currentAppUserResolver,
            $recipeVersionViewDataBuilder,
            $formulaDocumentOptions,
        );
    }

    public function printSavedProductionSheet(
        string $recipe,
        Request $request,
        CurrentAppUserResolver $currentAppUserResolver,
        RecipeVersionViewDataBuilder $recipeVersionViewDataBuilder,
        FormulaDocumentOptions $formulaDocumentOptions,
    ): View {
        return $this->printSheet(
            $recipe,
            $request,
            $currentAppUserResolver,
            $recipeVersionViewDataBuilder,
            $formulaDocumentOptions,
            'production',
        );
    }

    public function printRecipe(
        string $recipe,
        string $version,
        Request $request,
        CurrentAppUserResolver $currentAppUserResolver,
        RecipeVersionViewDataBuilder $recipeVersionViewDataBuilder,
        FormulaDocumentOptions $formulaDocumentOptions,
    ): View {
        return $this->printSheet(
            $recipe,
            $request,
            $currentAppUserResolver,
            $recipeVersionViewDataBuilder,
            $formulaDocumentOptions,
            'production',
            $version,
        );
    }

    public function printSavedDetails(
        string $recipe,
        Request $request,
        CurrentAppUserResolver $currentAppUserResolver,
        RecipeVersionViewDataBuilder $recipeVersionViewDataBuilder,
        FormulaDocumentOptions $formulaDocumentOptions,
    ): View {
        return $this->printSavedTechnicalSheet(
            $recipe,
            $request,
            $currentAppUserResolver,
            $recipeVersionViewDataBuilder,
            $formulaDocumentOptions,
        );
    }

    public function printSavedTechnicalSheet(
        string $recipe,
        Request $request,
        CurrentAppUserResolver $currentAppUserResolver,
        RecipeVersionViewDataBuilder $recipeVersionViewDataBuilder,
        FormulaDocumentOptions $formulaDocumentOptions,
    ): View {
        return $this->printSheet(
            $recipe,
            $request,
            $currentAppUserResolver,
            $recipeVersionViewDataBuilder,
            $formulaDocumentOptions,
            'technical',
        );
    }

    public function printSavedCostingSheet(
        string $recipe,
        Request $request,
        CurrentAppUserResolver $currentAppUserResolver,
        RecipeVersionViewDataBuilder $recipeVersionViewDataBuilder,
        FormulaDocumentOptions $formulaDocumentOptions,
    ): View {
        return $this->printSheet(
            $recipe,
            $request,
            $currentAppUserResolver,
            $recipeVersionViewDataBuilder,
            $formulaDocumentOptions,
            'costing',
        );
    }

    public function exportSavedWorkbook(
        string $recipe,
        Request $request,
        CurrentAppUserResolver $currentAppUserResolver,
        RecipeExportDataBuilder $recipeExportDataBuilder,
        RecipeWorkbookExporter $recipeWorkbookExporter,
        RecipeVersionViewDataBuilder $recipeVersionViewDataBuilder,
    ): StreamedResponse {
        [$recipe, $savedFormula] = $this->accessibleSheetVersion($recipe, $request, $currentAppUserResolver);
        if ($request->query('kind') === 'costing') {
            $exportData = $recipeVersionViewDataBuilder->build($recipe, $savedFormula, $request->query('oil_weight'), $request->query())['costingExportData'];
            abort_unless(is_array($exportData), 404);

            return response()->streamDownload(
                fn (): int => print $recipeWorkbookExporter->exportCosting($exportData),
                $this->exportFilename($recipe, 'xlsx'),
                ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            );
        }

        $exportData = $recipeExportDataBuilder->build($recipe, $savedFormula, $request->query('oil_weight'), $request->query());
        $filename = $this->exportFilename($recipe, 'xlsx');

        return response()->streamDownload(
            fn (): int => print $recipeWorkbookExporter->export($exportData),
            $filename,
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    public function exportSavedFormulaCsv(
        string $recipe,
        Request $request,
        CurrentAppUserResolver $currentAppUserResolver,
        RecipeExportDataBuilder $recipeExportDataBuilder,
        RecipeCsvExporter $recipeCsvExporter,
    ): StreamedResponse {
        [$recipe, $savedFormula] = $this->accessibleSheetVersion($recipe, $request, $currentAppUserResolver);
        $exportData = $recipeExportDataBuilder->build($recipe, $savedFormula, $request->query('oil_weight'), $request->query());
        $filename = $this->exportFilename($recipe, 'csv');

        return response()->streamDownload(
            fn (): int => print $recipeCsvExporter->export($exportData),
            $filename,
            ['Content-Type' => 'text/csv; charset=UTF-8'],
        );
    }

    public function exportSavedComposition(
        string $recipe,
        Request $request,
        CurrentAppUserResolver $currentAppUserResolver,
        RecipeVersionViewDataBuilder $recipeVersionViewDataBuilder,
        RecipeWorkbookExporter $recipeWorkbookExporter,
    ): StreamedResponse {
        [$recipe, $version] = $this->accessibleSheetVersion($recipe, $request, $currentAppUserResolver);
        $viewData = $recipeVersionViewDataBuilder->build(
            $recipe,
            $version,
            $request->query('oil_weight'),
            $request->query(),
        );
        $filename = (Str::slug($recipe->name) ?: 'recipe').'-composition.xlsx';

        return response()->streamDownload(
            fn (): int => print $recipeWorkbookExporter->exportComposition($viewData['compositionExportData']),
            $filename,
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    public function printDetails(
        string $recipe,
        string $version,
        Request $request,
        CurrentAppUserResolver $currentAppUserResolver,
        RecipeVersionViewDataBuilder $recipeVersionViewDataBuilder,
        FormulaDocumentOptions $formulaDocumentOptions,
    ): View {
        return $this->printSheet(
            $recipe,
            $request,
            $currentAppUserResolver,
            $recipeVersionViewDataBuilder,
            $formulaDocumentOptions,
            'technical',
            $version,
        );
    }

    public function restoreCurrentVersion(
        string $recipe,
        string $version,
        Request $request,
        CurrentAppUserResolver $currentAppUserResolver,
        RecipeWorkbenchService $recipeWorkbenchService,
    ): RedirectResponse {
        $user = $currentAppUserResolver->resolve();

        abort_unless($user !== null, 403);
        [$recipe, $version] = $this->accessibleSavedVersion($recipe, $version, $currentAppUserResolver);

        $this->authorize('update', $recipe);

        $expectedRevision = $this->expectedRevision();

        return app(RecipeControlMutationGuard::class)->run(
            $recipe, $user, $expectedRevision, 'update',
            function (Recipe $recipe) use ($version, $request, $recipeWorkbenchService, $user): RedirectResponse {

                if (
                    $recipeWorkbenchService->currentVersionWouldBeReplacedByVersion($recipe, $version->id)
                    && ! $request->boolean('confirm_replace_current')
                ) {
                    return redirect()
                        ->route('recipes.saved', $recipe)
                        ->with('currentReplaceConfirmation', [
                            'title' => __('formula_documents.replace_confirmation.title'),
                            'body' => __('formula_documents.replace_confirmation.body_backup'),
                            'action_label' => __('formula_documents.replace_confirmation.action'),
                            'action_url' => route('recipes.use-version-as-current', ['recipe' => $recipe, 'version' => $version]),
                        ]);
                }

                $recipeWorkbenchService->restoreCurrentVersion($user, $recipe, $version->id);

                return redirect()
                    ->route('recipes.edit', $recipe)
                    ->with('status', 'Formula replaced with the selected saved backup.');
            },
            invalidateLease: false,
            allowLocked: false,
        );
    }

    public function destroy(
        string $recipe,
        CurrentAppUserResolver $currentAppUserResolver,
        Request $request,
    ): RedirectResponse {
        $user = $currentAppUserResolver->resolve();

        abort_unless($user !== null, 403);

        $recipe = Recipe::withoutGlobalScopes()->where('public_id', $recipe)->firstOrFail();

        $this->authorize('delete', $recipe);

        $expectedRevision = $this->expectedRevision();

        return app(RecipeControlMutationGuard::class)->run(
            $recipe, $user, $expectedRevision, 'delete',
            function (Recipe $recipe) use ($request): RedirectResponse {

                abort_unless($request->string('confirm_name')->toString() === $recipe->name, 403, __('products.validation.confirmation_mismatch'));

                if ($recipe->productionRuns()->exists()) {
                    if ($recipe->archived_at === null) {
                        return redirect()
                            ->route('recipes.index')
                            ->with('error', __('products.status.archive_required'));
                    }

                    $hasIncompleteSnapshot = $recipe->productionRuns()
                        ->where(function (Builder $query): void {
                            $query
                                ->whereNull('formula_snapshot_completed_at')
                                ->orWhereDoesntHave('formulaLines');
                        })
                        ->exists();

                    if ($hasIncompleteSnapshot) {
                        return redirect()
                            ->route('recipes.index')
                            ->with('error', __('products.status.delete_blocked_incomplete_snapshot'));
                    }
                }

                $mediaPaths = $recipe->mediaPaths();

                DB::transaction(function () use ($recipe): void {
                    $recipe->delete();
                });

                DB::afterCommit(function () use ($mediaPaths, $recipe): void {
                    $mediaPaths->each(function (string $path): void {
                        MediaStorage::deleteRecipePath($path);
                    });
                    MediaStorage::deleteRecipeDirectory($recipe);
                });

                return redirect()
                    ->route('recipes.index')
                    ->with('status', __('products.status.deleted'));
            },
            invalidateLease: false,
            allowLocked: true,
        );
    }

    public function archive(string $recipe, CurrentAppUserResolver $currentAppUserResolver): RedirectResponse
    {
        $user = $currentAppUserResolver->resolve();

        abort_unless($user !== null, 403);

        $recipe = $this->accessibleRecipe($recipe, $currentAppUserResolver);

        $this->authorize('update', $recipe);

        $expectedRevision = $this->expectedRevision();

        return app(RecipeControlMutationGuard::class)->run(
            $recipe, $user, $expectedRevision, 'update',
            function (Recipe $recipe): RedirectResponse {

                if ($recipe->archived_at === null) {
                    $recipe->update(['archived_at' => now()]);
                }

                return redirect()
                    ->route('recipes.index')
                    ->with('status', __('products.status.archived'));
            },
            invalidateLease: false,
            allowLocked: true,
        );
    }

    public function restore(string $recipe, CurrentAppUserResolver $currentAppUserResolver): RedirectResponse
    {
        $user = $currentAppUserResolver->resolve();

        abort_unless($user !== null, 403);

        $recipe = $this->accessibleRecipe($recipe, $currentAppUserResolver);

        $this->authorize('update', $recipe);

        $expectedRevision = $this->expectedRevision();

        return app(RecipeControlMutationGuard::class)->run(
            $recipe, $user, $expectedRevision, 'update',
            function (Recipe $recipe): RedirectResponse {

                if ($recipe->archived_at !== null) {
                    $recipe->update(['archived_at' => null]);
                }

                return redirect()
                    ->route('recipes.index')
                    ->with('status', __('products.status.restored'));
            },
            invalidateLease: false,
            allowLocked: true,
        );
    }

    public function destroyVersion(
        string $recipe,
        string $version,
        CurrentAppUserResolver $currentAppUserResolver,
        Request $request,
        RecipeVersionDeletionService $recipeVersionDeletionService,
    ): RedirectResponse {
        $user = $currentAppUserResolver->resolve();

        abort_unless($user !== null, 403);

        $recipe = Recipe::withoutGlobalScopes()->where('public_id', $recipe)->firstOrFail();
        $version = RecipeVersion::withoutGlobalScopes()->where('public_id', $version)->firstOrFail();

        abort_unless($version->recipe_id === $recipe->id, 404);

        $this->authorize('delete', $recipe);

        $expectedRevision = $this->expectedRevision();

        return app(RecipeControlMutationGuard::class)->run(
            $recipe, $user, $expectedRevision, 'delete',
            function (Recipe $recipe) use ($version, $request, $recipeVersionDeletionService): RedirectResponse {
                $this->authorize('delete', $version);

                if (! $version->is_current) {
                    abort_unless($request->string('confirm_name')->toString() === $version->name, 403, __('products.validation.confirmation_mismatch'));
                }

                try {
                    $deletion = $recipeVersionDeletionService->delete($recipe, $version);
                } catch (ValidationException $exception) {
                    return redirect()
                        ->route('recipes.index')
                        ->with('error', $exception->getMessage());
                }

                $status = $deletion['last_published_deleted']
                    ? __('products.status.last_version_deleted')
                    : __('products.status.version_deleted');

                return redirect()
                    ->route('recipes.index')
                    ->with('status', $status);
            },
            invalidateLease: false,
            allowLocked: false,
        );
    }

    private function accessibleRecipe(string $recipePublicId, CurrentAppUserResolver $currentAppUserResolver): Recipe
    {
        $user = $currentAppUserResolver->resolve();
        $recipe = Recipe::withoutGlobalScopes()
            ->where('public_id', $recipePublicId)
            ->firstOrFail();

        abort_unless($user !== null && $user->can('view', $recipe), 404);

        return $recipe;
    }

    private function expectedRevision(): int
    {
        return (int) app(ExpectedRecipeRevisionRequest::class)->validated('expected_revision');
    }

    /**
     * @return array{0: Recipe, 1: RecipeVersion}
     */
    private function accessibleSavedVersion(
        string $recipePublicId,
        string $versionPublicId,
        CurrentAppUserResolver $currentAppUserResolver,
    ): array {
        $recipe = $this->accessibleRecipe($recipePublicId, $currentAppUserResolver);
        $version = RecipeVersion::withoutGlobalScopes()
            ->where('recipe_id', $recipe->id)
            ->where('public_id', $versionPublicId)
            ->firstOrFail();

        return [$recipe, $version];
    }

    /**
     * @return array{0: Recipe, 1: RecipeVersion}
     */
    private function accessibleBackupVersion(
        string $recipePublicId,
        string $versionPublicId,
        CurrentAppUserResolver $currentAppUserResolver,
    ): array {
        [$recipe, $version] = $this->accessibleSavedVersion($recipePublicId, $versionPublicId, $currentAppUserResolver);

        abort_if($version->is_current, 404);

        return [$recipe, $version];
    }

    /**
     * @return array{0: Recipe, 1: RecipeVersion}
     */
    private function accessibleLatestPublishedFormula(
        string $recipePublicId,
        CurrentAppUserResolver $currentAppUserResolver,
    ): array {
        $recipe = $this->accessibleRecipe($recipePublicId, $currentAppUserResolver);
        $version = RecipeVersion::withoutGlobalScopes()
            ->where('recipe_id', $recipe->id)
            ->where('is_current', false)
            ->orderByDesc('version_number')
            ->firstOrFail();

        return [$recipe, $version];
    }

    /**
     * @return array{0: Recipe, 1: RecipeVersion}
     */
    private function accessibleSheetVersion(
        string $recipePublicId,
        Request $request,
        CurrentAppUserResolver $currentAppUserResolver,
        ?string $explicitVersionPublicId = null,
    ): array {
        if ($explicitVersionPublicId === null && ! $request->has('version')) {
            return $this->accessibleLatestPublishedFormula($recipePublicId, $currentAppUserResolver);
        }

        $requestedVersionPublicId = $explicitVersionPublicId ?? $request->string('version')->toString();

        abort_unless(Str::isUuid($requestedVersionPublicId), 404);

        return $this->accessibleBackupVersion($recipePublicId, $requestedVersionPublicId, $currentAppUserResolver);
    }

    /**
     * @param  string  $printMode  Retained while legacy print routes share the canonical working-print renderer.
     */
    private function printSheet(
        string $recipePublicId,
        Request $request,
        CurrentAppUserResolver $currentAppUserResolver,
        RecipeVersionViewDataBuilder $recipeVersionViewDataBuilder,
        FormulaDocumentOptions $formulaDocumentOptions,
        string $printMode,
        ?string $explicitVersionPublicId = null,
    ): View {
        [$recipe, $version] = $this->accessibleSheetVersion(
            $recipePublicId,
            $request,
            $currentAppUserResolver,
            $explicitVersionPublicId,
        );

        $viewData = $recipeVersionViewDataBuilder->build($recipe, $version, $request->query('oil_weight'), $request->query());
        $formulaDocument = $viewData['formulaDocument'];
        $analysis = $formulaDocument['soap_analysis'] ?? null;
        $availableSections = $formulaDocumentOptions->availableSections([
            'procedure' => $this->hasPrintableContent($formulaDocument['identity']['manufacturing_procedure'] ?? ''),
            'label' => filled($formulaDocument['label_text'] ?? null),
            'composition' => is_array($viewData['compositionExportData'] ?? null),
            'costing' => (bool) ($viewData['hasCostingData'] ?? false),
            'analysis' => is_array($analysis)
                && (filled($analysis['qualities'] ?? []) || filled($analysis['fatty_acids'] ?? [])),
        ]);
        $query = $request->query();
        $hasExplicitSectionSelection = array_key_exists('sections', $query);
        $selectedSections = $hasExplicitSectionSelection
            ? $formulaDocumentOptions->resolveSelection($query['sections'], $availableSections)
            : $formulaDocumentOptions->defaultSections($availableSections);

        if (! $hasExplicitSectionSelection && $request->boolean('include_analysis') && in_array('analysis', $availableSections, true)) {
            $selectedSections = $formulaDocumentOptions->resolveSelection(
                [...$selectedSections, 'analysis'],
                $availableSections,
            );
        }

        return view('recipes.print', [
            ...$viewData,
            'availableSections' => $availableSections,
            'selectedSections' => $selectedSections,
            'numberLocale' => NumberLocale::resolve($currentAppUserResolver->resolve()?->number_locale),
            'returnUrl' => $explicitVersionPublicId !== null || $request->has('version')
                ? route('recipes.version', ['recipe' => $recipe, 'version' => $version])
                : route('recipes.saved', ['recipe' => $recipe]),
            'isVersionSelected' => $explicitVersionPublicId !== null || $request->has('version'),
        ]);
    }

    private function hasPrintableContent(mixed $content): bool
    {
        $html = (string) $content;
        $plainText = html_entity_decode(strip_tags($html));

        return filled(preg_replace('/\s+/u', '', $plainText))
            || preg_match('/<img\b/i', $html) === 1;
    }

    /**
     * The "current formula" is whatever the user is editing right now:
     * the most recent version, whether it is a current version still being polished
     * or the latest published snapshot. The 3 older published versions
     * stay in the database as the recovery history.
     */
    private function accessibleCurrentVersion(
        string $recipePublicId,
        CurrentAppUserResolver $currentAppUserResolver,
    ): array {
        $recipe = $this->accessibleRecipe($recipePublicId, $currentAppUserResolver);
        $version = RecipeVersion::withoutGlobalScopes()
            ->where('recipe_id', $recipe->id)
            ->orderByDesc('version_number')
            ->firstOrFail();

        return [$recipe, $version];
    }

    private function exportFilename(Recipe $recipe, string $extension): string
    {
        $slug = Str::slug($recipe->name);

        return ($slug !== '' ? $slug : 'recipe').'.'.$extension;
    }

    /**
     * @param  array<string, mixed>  $viewData
     * @return array<string, mixed>
     */
    private function productionPreview(
        Recipe $recipe,
        RecipeVersion $version,
        User $user,
        Request $request,
        array $viewData,
        ProductionSnapshotService $productionSnapshotService,
    ): array {
        $savedCosting = $viewData['costingProjection'] ?? [];
        $basis = $viewData['batchContext']['batch_basis'];
        $basis = is_numeric($basis) && (float) $basis > 0 ? (float) $basis : $viewData['selectedOilWeight'];
        $requestedSize = $request->old('product_size_key', $request->query('batch_product_size'));
        $units = $request->old('units_produced', $request->query(
            'batch_units_produced',
            blank($requestedSize) && $viewData['costingSize'] === null
                ? $request->query('units_produced', $viewData['productionUnits'])
                : null,
        ));
        $units = filter_var($units, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;

        try {
            return $productionSnapshotService->preview(
                $recipe,
                $version,
                $user,
                [
                    'batch_basis' => $basis,
                    'units_produced' => $units,
                    'product_size_key' => $requestedSize,
                ],
                productionSizes: $viewData['costingSizes'],
                savedSnapshot: $viewData['savedSnapshot'],
            );
        } catch (ValidationException $exception) {
            return [
                ...$savedCosting,
                'batch_basis_value' => $basis,
                'batch_basis_unit' => $version->batch_unit ?: 'g',
                'units_produced' => $units,
                'has_unpriced_rows' => true,
                'calculation_error' => $exception->getMessage(),
                'size_selection_required' => array_key_exists('packaging', $exception->errors()),
            ];
        }
    }
}
