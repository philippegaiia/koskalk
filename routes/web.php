<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\BetaInviteAcceptanceController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FileExportController;
use App\Http\Controllers\FormulaShareController;
use App\Http\Controllers\HelpContentExportDownloadController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\IngredientController;
use App\Http\Controllers\IngredientExportController;
use App\Http\Controllers\InventoryOutputController;
use App\Http\Controllers\LocalePreferenceController;
use App\Http\Controllers\MediaAssetController;
use App\Http\Controllers\MediaAssetDownloadController;
use App\Http\Controllers\MediaAssetPickerMutationController;
use App\Http\Controllers\MediaAssetStatusController;
use App\Http\Controllers\MediaLibraryController;
use App\Http\Controllers\PackagingExportController;
use App\Http\Controllers\PackagingItemController;
use App\Http\Controllers\ProcurementDocumentController;
use App\Http\Controllers\ProductionBatchController;
use App\Http\Controllers\ProductionEditingController;
use App\Http\Controllers\ProductionPickingPrintController;
use App\Http\Controllers\ProductionRunPrintController;
use App\Http\Controllers\ProductOrganizationController;
use App\Http\Controllers\PublicCalculatorController;
use App\Http\Controllers\RecipeController;
use App\Http\Controllers\RecipeMediaController;
use App\Http\Controllers\RecipeWorkbenchOutputController;
use App\Http\Controllers\UserMediaController;
use App\Http\Controllers\WorkspaceInvitationAcceptanceController;
use App\Http\Controllers\WorkspaceRetrievalController;
use App\Http\Controllers\WorkspaceSelectionController;
use Illuminate\Support\Facades\Route;

Route::get('/', [HomeController::class, 'index'])->name('home');
Route::post('/language', LocalePreferenceController::class)->name('language.update');

Route::get('/calculators', [PublicCalculatorController::class, 'index'])->name('calculators.index');
Route::prefix('/calculators/{calculator}')
    ->whereIn('calculator', ['solid-soap', 'liquid-soap', 'cosmetics'])
    ->name('calculators.')
    ->group(function (): void {
        Route::get('/', [PublicCalculatorController::class, 'show'])->middleware('throttle:30,1,calculator-page')->name('show');
        Route::post('/preview', [PublicCalculatorController::class, 'preview'])->middleware('throttle:calculator-preview')->name('preview');
        Route::post('/print', [PublicCalculatorController::class, 'print'])->middleware('throttle:10,1,calculator-print')->name('print');
    });

Route::get('/workspace-invitations/{token}', [WorkspaceInvitationAcceptanceController::class, 'show'])
    ->middleware('throttle:20,1')
    ->name('workspace-invitations.show');
Route::post('/workspace-invitations/{token}', [WorkspaceInvitationAcceptanceController::class, 'accept'])
    ->middleware('throttle:10,1')
    ->name('workspace-invitations.accept');

Route::get('/invite/{token}', [BetaInviteAcceptanceController::class, 'show'])
    ->middleware('throttle:20,1')
    ->name('beta-invites.show');
Route::post('/invite/{token}', [BetaInviteAcceptanceController::class, 'accept'])
    ->middleware('throttle:beta-invite-accept')
    ->name('beta-invites.accept');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])
        ->middleware('throttle:5,1');
});

Route::middleware('auth')->group(function (): void {
    Route::get('/admin/help-content-exports/{helpContentExport}/download', HelpContentExportDownloadController::class)
        ->whereUuid('helpContentExport')
        ->middleware('throttle:20,1')
        ->name('help-content-exports.download');
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
    Route::view('/email/verify', 'auth.verify-email')->name('verification.notice');
});

Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::get('/workspace-selection', [WorkspaceSelectionController::class, 'index'])
        ->middleware('throttle:60,1')
        ->name('workspace-selection.index');
    Route::post('/workspace-selection', [WorkspaceSelectionController::class, 'update'])
        ->middleware('throttle:30,1')
        ->name('workspace-selection.update');
    Route::post('/dashboard/formula-outputs/print', [RecipeWorkbenchOutputController::class, 'print'])
        ->middleware('throttle:workspace-prints')
        ->name('recipes.workbench.print');
    Route::get('/dashboard/file-exports/{fileExport}', [FileExportController::class, 'status'])
        ->middleware('throttle:120,1')->name('file-exports.status');
    Route::get('/dashboard/file-exports/{fileExport}/download', [FileExportController::class, 'download'])
        ->middleware('throttle:30,1')->name('file-exports.download');

    Route::post('/dashboard/formula-outputs/export', [RecipeWorkbenchOutputController::class, 'export'])
        ->middleware('throttle:workspace-exports')
        ->name('recipes.workbench.export');
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/dashboard/workspace-retrieval', [WorkspaceRetrievalController::class, 'show'])->name('workspace-retrieval.show');
    Route::post('/dashboard/workspace-retrieval/exports', [WorkspaceRetrievalController::class, 'store'])
        ->middleware('throttle:workspace-exports')->name('workspace-retrieval.exports.store');
    Route::get('/dashboard/account', [AccountController::class, 'show'])->name('account');
    Route::patch('/dashboard/account/profile', [AccountController::class, 'updateProfile'])->name('account.profile.update');
    Route::patch('/dashboard/account/password', [AccountController::class, 'updatePassword'])
        ->middleware('throttle:5,1')
        ->name('account.password.update');
    Route::get('/dashboard/billing/checkout/{plan}', [BillingController::class, 'checkout'])->name('billing.checkout');
    Route::post('/dashboard/billing/payment-method', [BillingController::class, 'updatePaymentMethod'])->name('billing.payment-method.update');
    Route::get('/dashboard/media', [MediaLibraryController::class, 'index'])->name('media.index');
    Route::get('/dashboard/media/picker/assets', [MediaAssetPickerMutationController::class, 'index'])
        ->middleware('throttle:120,1')
        ->name('media.picker-assets');
    Route::get('/dashboard/media/{mediaAsset}/status', MediaAssetStatusController::class)
        ->whereUuid('mediaAsset')
        ->middleware('throttle:120,1')
        ->name('media.status');
    Route::post('/dashboard/media/{mediaAsset}/retry', [MediaAssetPickerMutationController::class, 'retry'])
        ->whereUuid('mediaAsset')
        ->middleware('throttle:20,1')
        ->name('media.retry');
    Route::delete('/dashboard/media/{mediaAsset}', [MediaAssetPickerMutationController::class, 'remove'])
        ->whereUuid('mediaAsset')
        ->middleware('throttle:20,1')
        ->name('media.remove');
    Route::get('/dashboard/media/{mediaAsset}/download', MediaAssetDownloadController::class)
        ->whereUuid('mediaAsset')
        ->middleware('throttle:120,1')
        ->name('media.download');
    Route::get('/dashboard/media/{mediaAsset}/{conversion}', MediaAssetController::class)
        ->whereUuid('mediaAsset')
        ->middleware('throttle:240,1')
        ->name('media.show');

    Route::get('/dashboard/formula-shares', [FormulaShareController::class, 'index'])->name('formula-shares.index');
    Route::get('/dashboard/recipes/{recipe}/share', [FormulaShareController::class, 'create'])->whereUuid('recipe')->name('formula-shares.create');
    Route::get('/dashboard/formula-shares/{share}', [FormulaShareController::class, 'show'])->whereUuid('share')->name('formula-shares.show');

    Route::controller(RecipeController::class)
        ->prefix('/dashboard/recipes')
        ->name('recipes.')
        ->whereUuid('recipe')
        ->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('/start', 'start')->name('start');
            Route::get('/start/guided', 'guidedStart')->name('start.guided');
            Route::get('/start/{entry}', 'chooseProductType')->name('choose-type');
            Route::get('/new', 'create')->name('create');
            Route::delete('/{recipe}', 'destroy')->name('destroy');
            Route::get('/{recipe}/saved', 'saved')->name('saved');
            Route::post('/{recipe}/duplicate', 'duplicate')->name('duplicate');
            Route::post('/{recipe}/editing/release', 'releaseEditing')->middleware('throttle:60,1')->name('editing.release');
            Route::post('/{recipe}/lock', 'lock')->name('lock');
            Route::post('/{recipe}/unlock', 'unlock')->name('unlock');
            Route::post('/{recipe}/archive', 'archive')->name('archive');
            Route::post('/{recipe}/restore', 'restore')->name('restore');
            Route::post('/{recipe}/production-batches', [ProductionBatchController::class, 'store'])
                ->middleware('throttle:30,1')
                ->name('production-batches.store');
            Route::get('/{recipe}/print', 'printSavedRecipe')->middleware('throttle:workspace-prints')->name('print.recipe');
            Route::get('/{recipe}/print/production', 'printSavedProductionSheet')->middleware('throttle:workspace-prints')->name('print.production');
            Route::get('/{recipe}/print/details', 'printSavedDetails')->middleware('throttle:workspace-prints')->name('print.details');
            Route::get('/{recipe}/print/technical', 'printSavedTechnicalSheet')->middleware('throttle:workspace-prints')->name('print.technical');
            Route::get('/{recipe}/print/costing', 'printSavedCostingSheet')->middleware('throttle:workspace-prints')->name('print.costing');
            Route::get('/{recipe}/export.xlsx', 'exportSavedWorkbook')->middleware('throttle:workspace-exports')->name('export.xlsx');
            Route::get('/{recipe}/export.csv', 'exportSavedFormulaCsv')->middleware('throttle:workspace-exports')->name('export.csv');
            Route::get('/{recipe}/export.composition', 'exportSavedComposition')->middleware('throttle:workspace-exports')->name('export.composition');
            Route::get('/{recipe}/media/{path}', [RecipeMediaController::class, 'show'])
                ->where('path', '.*')
                ->middleware('throttle:120,1')
                ->name('media');
            Route::get('/{recipe}/versions/{version}', 'version')->name('version');
            Route::get('/{recipe}/versions/{version}/print', 'printRecipe')->middleware('throttle:workspace-prints')->name('legacy.print.recipe');
            Route::get('/{recipe}/versions/{version}/print/details', 'printDetails')->middleware('throttle:workspace-prints')->name('legacy.print.details');
            Route::get('/{recipe}', 'edit')->name('edit');
        });

    Route::controller(ProductionBatchController::class)
        ->prefix('/dashboard/production-batches')
        ->name('production-batches.')
        ->whereUuid('productionBatch')
        ->group(function (): void {
            Route::view('/', 'production-batches.index')->name('index');
            Route::get('/{productionBatch}', 'show')->name('show');
            Route::patch('/{productionBatch}', 'update')->name('update');
            Route::get('/{productionBatch}/print', 'print')->middleware('throttle:workspace-prints')->name('print');
            Route::delete('/{productionBatch}', 'destroy')->name('destroy');
        });

    Route::controller(IngredientController::class)
        ->prefix('/dashboard/ingredients')
        ->name('ingredients.')
        ->whereUuid('ingredient')
        ->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/export', IngredientExportController::class)
                ->middleware('throttle:workspace-exports')
                ->name('export');
            Route::get('/new', 'create')->name('create');
            Route::post('/update-price', 'updatePrice')->name('update-price');
            Route::get('/search-platform', 'searchPlatform')->name('search-platform');
            Route::post('/duplicate', 'duplicate')->name('duplicate');
            Route::get('/{ingredient}/media/{path}', [UserMediaController::class, 'ingredient'])
                ->where('path', '.*')
                ->middleware('throttle:120,1')
                ->name('media');
            Route::get('/{ingredient}', 'edit')->name('edit');
        });

    Route::controller(PackagingItemController::class)
        ->prefix('/dashboard/packaging-items')
        ->name('packaging-items.')
        ->whereUuid('packagingItem')
        ->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('/new', 'create')->name('create');
            Route::post('/export', PackagingExportController::class)->middleware('throttle:workspace-exports')->name('export');
            Route::get('/{packagingItem}/media/{path}', [UserMediaController::class, 'packagingItem'])
                ->where('path', '.*')
                ->middleware('throttle:120,1')
                ->name('media');
            Route::get('/{packagingItem}', 'edit')->name('edit');
        });

    Route::get('/dashboard/brands-and-collections', ProductOrganizationController::class)->name('product-organization.index');

    Route::view('/dashboard/settings', 'settings')->name('settings');

    Route::prefix('/dashboard/production-bench')
        ->name('production-bench.')
        ->group(function (): void {
            Route::view('/', 'production-bench.home')->name('home');
            Route::view('/inventory', 'production-bench.inventory')->name('inventory');
            Route::view('/inventory/finished-products', 'production-bench.inventory-finished-products')->name('inventory.finished-products');
            Route::view('/inventory/stock', 'production-bench.inventory-stock')->name('inventory.stock');
            Route::post('/inventory/materials/export', [InventoryOutputController::class, 'exportMaterials'])
                ->middleware('throttle:workspace-exports')
                ->name('inventory.materials.export');
            Route::post('/inventory/stock-lots/export', [InventoryOutputController::class, 'exportStockLots'])
                ->middleware('throttle:workspace-exports')
                ->name('inventory.stock-lots.export');
            Route::get('/inventory/count/print', [InventoryOutputController::class, 'printCount'])
                ->middleware('throttle:workspace-prints')
                ->name('inventory.count.print');
            Route::view('/inventory/materials/ingredients/{ingredient}', 'production-bench.inventory-material-detail', ['subjectType' => 'ingredient'])->whereUuid('ingredient')->name('inventory.material.ingredient');
            Route::view('/inventory/materials/packaging/{packagingItem}', 'production-bench.inventory-material-detail', ['subjectType' => 'packaging'])->whereUuid('packagingItem')->name('inventory.material.packaging');
            // Materials now covers both demanded and listed-only materials, so
            // the requirements page is gone. The URL survives as a redirect so
            // bookmarks and older links still land somewhere useful.
            Route::redirect('/inventory/requirements', '/dashboard/production-bench/inventory')->name('inventory.requirements');
            Route::view('/production', 'production-bench.production.index')->name('production.index');
            Route::view('/production/new', 'production-bench.production.create')->name('production.create');
            // The tab lands on Numbering now, not on the page that rendered every
            // section at once. The old URL is kept as a redirect so bookmarks and
            // any link that predates the change still resolve.
            Route::redirect('/production/settings', '/dashboard/production-bench/production/settings/numbering')->name('production.settings');
            Route::view('/production/settings/numbering', 'production-bench.production.numbering')->name('production.settings.numbering');
            Route::view('/production/settings/planning', 'production-bench.production.planning-preferences')->name('production.settings.planning');
            Route::view('/production/settings/batch-sizes/new', 'production-bench.production.batch-size-create')->name('production.settings.presets.create');
            Route::view('/production/settings/batch-sizes/{preset}/edit', 'production-bench.production.batch-size-edit')->name('production.settings.presets.edit');
            Route::view('/production/settings/batch-sizes', 'production-bench.production.batch-size-index')->name('production.settings.presets');
            Route::view('/production/settings/task-sets/new', 'production-bench.production.task-set-create')->name('production.settings.task-sets.create');
            Route::view('/production/settings/task-sets/{taskSet}/edit', 'production-bench.production.task-set-edit')->name('production.settings.task-sets.edit');
            Route::view('/production/settings/task-sets', 'production-bench.production.task-set-index')->name('production.settings.task-sets');
            // Each settings route declares the one section it shows, so the
            // component never has to guess from the request and no section can
            // be reached by two spellings.
            Route::view('/production/settings/departments', 'production-bench.production.settings', ['section' => 'departments'])->name('production.settings.departments');
            Route::view('/production/settings/employees', 'production-bench.production.settings', ['section' => 'employees'])->name('production.settings.employees');
            Route::view('/production/settings/tasks', 'production-bench.production.settings', ['section' => 'task-types'])->name('production.settings.task-types');
            Route::view('/production/settings/calendar', 'production-bench.production.settings', ['section' => 'calendar'])->name('production.settings.calendar');
            // Ready dates used to live only on the page that rendered every
            // section at once. It is the workspace default behind every
            // production run's estimated ready date, so it gets its own page.
            Route::view('/production/settings/ready-dates', 'production-bench.production.settings', ['section' => 'ready-dates'])->name('production.settings.ready-dates');
            Route::view('/production/prepare-stock/{productionRun?}', 'production-bench.production.prepare-stock')->name('production.prepare');
            Route::view('/production/flash', 'production-bench.production.flash')->name('production.flash');
            Route::view('/production/calendar', 'production-bench.production.calendar')->name('production.calendar');
            Route::view('/production/tasks', 'production-bench.production.task-index')->name('production.tasks');
            Route::post('/production/picking/print', ProductionPickingPrintController::class)->middleware('throttle:workspace-prints')->name('production.picking.print');
            Route::get('/production/{productionRun}/print', ProductionRunPrintController::class)->middleware('throttle:workspace-prints')->name('production.print');
            Route::post('/production/editing/release', [ProductionEditingController::class, 'release'])->middleware('throttle:60,1')->name('production.editing.release');
            Route::post('/production/editing/poll', [ProductionEditingController::class, 'poll'])->name('production.editing.poll');
            Route::view('/production/{productionRun}', 'production-bench.production.show')->name('production.show');
            Route::redirect('/purchasing', '/dashboard/production-bench/purchasing/suppliers')->name('purchasing');
            Route::view('/purchasing/suppliers', 'production-bench.purchasing.suppliers')->name('purchasing.suppliers');
            Route::view('/purchasing/suppliers/new', 'production-bench.purchasing.supplier-create')->name('purchasing.suppliers.create');
            Route::view('/purchasing/suppliers/{supplier}/listings/new', 'production-bench.purchasing.supplier-listing-create')->name('purchasing.suppliers.listings.create');
            Route::view('/purchasing/suppliers/{supplier}/edit', 'production-bench.purchasing.supplier-edit')->name('purchasing.suppliers.edit');
            Route::view('/purchasing/suppliers/{supplier}', 'production-bench.purchasing.supplier')->name('purchasing.supplier');
            Route::view('/purchasing/listings/new', 'production-bench.purchasing.supplier-listing-create')->name('purchasing.listings.create');
            Route::view('/purchasing/listings/{listing}/edit', 'production-bench.purchasing.supplier-listing-create')->name('purchasing.listings.edit');
            Route::view('/purchasing/listings', 'production-bench.purchasing.listings')->name('purchasing.listings');
            Route::view('/purchasing/quotation-requests', 'production-bench.purchasing.quotations')->name('purchasing.quotations');
            Route::view('/purchasing/quotation-requests/new', 'production-bench.purchasing.quotation-create')->name('purchasing.quotations.create');
            Route::view('/purchasing/purchase-orders', 'production-bench.purchasing.orders')->name('purchasing.orders');
            Route::view('/purchasing/purchase-orders/new', 'production-bench.purchasing.order-create')->name('purchasing.orders.create');
            Route::view('/purchasing/receipts', 'production-bench.purchasing.receipts')->name('purchasing.receipts');
            Route::view('/purchasing/receipts/new', 'production-bench.purchasing.receipt-create')->name('purchasing.receipts.create');
            Route::view('/purchasing/receipts/{goodsReceipt}', 'production-bench.purchasing.receipt-detail')->name('purchasing.receipts.show');
            Route::view('/purchasing/procurement/{purchaseOrder}', 'production-bench.purchasing.procurement-detail')->name('purchasing.procurement.show');
            Route::get('/purchasing/documents/{purchaseOrder}/print', [ProcurementDocumentController::class, 'show'])
                ->middleware('throttle:workspace-prints')
                ->name('purchasing.documents.print');
        });
});
