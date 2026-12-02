# Single Formula Version (Stage 1) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Each recipe keeps exactly one `recipe_versions` row, and Save updates that row in place. No working copy, no saved copy, no history, no pruning, no visible Save numbers.

**Architecture:** The row that is now the "current" one (`is_current = true`) becomes the only row. `saved_at` (not `is_current`) records whether the formula has been saved. Readers that look for the saved copy (`is_current = false`) switch to "the row, if `saved_at` is set". A one-off Artisan command collapses existing data. A migration then adds a unique index on `recipe_versions.recipe_id` so the invariant holds. The table and its row id stay for this release, so the foreign keys don't move at the same time.

**Tech Stack:** Laravel 13, Livewire, Alpine, Pest, PostgreSQL (prod), SQLite (tests).

**Spec:** the decisions agreed in chat on 2026-12-02, revised after the Codex review, listed under "Decisions" below. Stage 2 (dropping `recipe_versions`, `is_current` and `version_number` from the schema) is out of scope.

## Decisions (approved with this plan)

1. The only row keeps `is_current = true`. This means `RecipeMutationGuard`, costing autosave and the editing lease all work unchanged. `expectedVersionId` simply stops changing after a save, and the existing `edit_revision` rejects stale tabs.
2. `saved_at` records the last successful Save. It decides whether the formula is offered to production and sharing. A duplicate stays a draft, with an editable Product Type, until its first Save.
3. `version_number` is retired from use. Save no longer changes it, and it's removed from the UI and exports. The collapse uses it only to pick the newest saved row. The column is dropped in stage 2.
4. History and restore are removed: the history list, "use as current", "restore saved", comparing versions and deleting a version. So is the `saved_formula_history` plan limit (its value is 0 on every plan today). Old `/versions/{version}` URLs redirect to the recipe-level page.
5. Snapshots stay where they record a real event. Production runs copy the formula when they're created, workbench batches keep their own ingredient and packaging rows, and formula shares keep `snapshot`. Production Bench has no live data, so nothing is backfilled. Product sizes belong to the recipe (`product_sizes.recipe_id`).
6. During the collapse, the working copy wins, because it holds the newer costing in 25 of 38 recipes. If a recipe's working formula differs from its saved formula, it is skipped and reported, and you decide what happens to it. In `koskalk_prod_copy` that count is 0.
7. Edits are paused during the cutover until the collapse and the unique index are verified.
8. The Instructions tab keeps its autosave, at most once every 2 minutes (`recipe-content-autosave.js`). The procedure and its media are live working text, like the product description. Autosave writes them to the single row through `RecipeSopSnapshotService::syncCurrentVersion` without touching `saved_at` or the formula. Saved formulas fix the *composition* only (`.ai/rules/app.md`). Production runs and sent shares already copy the procedure when they're created. Don't move the procedure onto the Save path.

## Global Constraints

- Read `.ai/rules/index.md` and every matching rule file before touching a path (services, livewire, dashboard, commands, migrations, routes, tests, data, views).
- Formula writes stay inside `RecipeMutationGuard` (`.ai/rules/services.md`). Lock order: workspace → recipe → version → costing.
- Costing rows are never silently merged (`.ai/rules/services.md` "Saved formula costing is shared"). The collapse aborts for any recipe that has more than one costing row on a copy.
- Product Type becomes immutable after the first saved formula (`.ai/rules/models-services.md`). Here, "saved" means `saved_at` is not null.
- Migrations need a real `down()` (`.ai/rules/migrations.md`).
- Commands preview by default and write only with `--apply` (the same pattern as `ingredients:sync-catalog-taxonomy`).
- Never connect to production or modify `koskalk_prod_copy`. Rehearse only on a fresh `koskalk_collapse_rehearsal` copy.
- Don't touch or commit the untracked `database/seeders/data/contextual-help.soap-additions-and-labels.en.json`. Don't push.
- If the data or code contradicts this plan, stop and report instead of improvising.
- Run `vendor/bin/pint --dirty --format agent` after PHP edits, `vendor/bin/filacheck --fix` after any `app/Filament` edit, and `graphify update .` at the end.

## Review Focus

1. **Package later after a re-save.** A run is created from the formula and packaged after the user saves the formula again with a size changed. Expected: packaging offers the recipe's sizes and keeps the run's own snapshot labels. Test in Task 2.
2. **Stale second tab.** Two tabs hold the same `expectedVersionId`, which no longer changes. The second Save must still fail on `edit_revision`. Test in Task 2.
3. **Costing edited after the last save.** Keep the costing record, matching item IDs and entered prices through Save. A price edit should keep the existing costing rows. Test in Task 2.
4. **Never-saved formulas** (duplicates). They have `saved_at` null, so they aren't offered to production or sharing, and Product Type stays editable until the first Save. Test in Task 2.
5. **Shares and batches created before the collapse.** After the collapse they point at the surviving row and still open. Test in Task 3.
6. **An incomplete draft over a saved formula.** The draft `save` action must not overwrite a saved formula, because production and sharing would treat the incomplete formula as saved. Test in Task 2.

---

### Task 1: Remove history and restore, together with their callers

The publisher still creates the saved copy during this task. Only the history features and their callers go.

**Files:**
- Modify: `routes/web.php`.
  - Delete `recipes.saved.restore`, `recipes.versions.destroy` and `recipes.use-version-as-current`.
  - Replace `recipes.version` and the two `versions/{version}/print*` routes with permanent redirects to `recipes.saved`, `recipes.print.recipe` and `recipes.print.details`.
  - Delete `recipes.saved.edit-current` too. Today it calls `restoreCurrentVersion()` to replace the working copy with the saved one. With one row there is nothing to replace, so the saved formula page's Edit action becomes a plain link to `route('recipes.edit', $recipe)`.
- Modify: `app/Http/Controllers/RecipeController.php`. Delete `restorePublishedFormula`, `restoreCurrentVersion`, `destroyVersion`, `editCurrentFormula`, `accessibleBackupVersion`, the `currentReplaceConfirmation` view data and the other history view data.
- Modify: `app/Livewire/Dashboard/RecipeWorkbench.php`. Delete `deleteVersion`, `comparisonVersion`, `loadVersion` and `saveAsNewVersion`, and stop passing `publishedVersionHistory`.
- Modify: `app/Services/RecipeWorkbenchService.php` and `RecipeWorkbenchVersionDataService.php`. Delete `saveAsNewVersion`, `restoreCurrentVersion`, `restorePublishedFormula` and `publishedVersionHistory`.
- Modify: `app/Services/RecipeVersionPublisher.php`. Delete `restore()`. `retainedPublishedVersionCountFor` returns `1` (today's behaviour, since every plan's limit is 0) until Task 2 removes pruning.
- Modify: `resources/js/recipe-workbench/sections/version-section.js` and its Blade partials (`navigation.blade.php`, `formula-settings.blade.php`, `resources/views/recipes/version.blade.php`): remove the history list, the restore/delete controls and every displayed version or Save number.
- Modify: wherever exports print `version_number`. Find them with `grep -rn "version_number" app/Services/*Export* app/Services/*Exporter.php resources/views`. Remove the column or label from the output.
- Modify: `app/Services/EntitlementService.php` (delete `savedFormulaHistoryLimitFor`), `app/Filament/Resources/Plans/Schemas/PlanForm.php`, `database/seeders/PlanSeeder.php`, `database/factories/PlanLimitFactory.php`, `lang/en/plans.php` and `database/seeders/data/interface-translations.json` (follow `.ai/rules/data.md`): remove `saved_formula_history`. Stored `plan_limits` rows with that key are left alone; they're removed in stage 2.
- Test: `tests/Feature/RecipeVersionPagesTest.php`, `tests/Feature/EntitlementLimitsTest.php`

- [ ] **Step 1: Write the failing tests** in `RecipeVersionPagesTest`:
  - `it('redirects an old version link to the saved formula')`: GET `route('recipes.version', [$recipe, $version])` gives a 301 to `route('recipes.saved', $recipe)`.
  - `it('redirects an old version print link')`: the same for `versions/{version}/print`.
  - `it('shows no version number on the saved formula page')`: the response doesn't contain the version label or number (`assertDontSee`).
  - `it('links the saved formula page straight to the workbench')`: the saved page contains `route('recipes.edit', $recipe)`, shows no replace-working-copy confirmation, and `Route::has('recipes.saved.edit-current')` is false.
  - Delete the tests for restore, use-as-current, history pruning, version comparison and version deletion. These are removed features, and the user approved their removal with this plan. List them in the commit message.
- [ ] **Step 2: Run** `php artisan test --compact tests/Feature/RecipeVersionPagesTest.php`. Expected: the new tests fail.
- [ ] **Step 3: Implement** the removals and the redirects. Run `vendor/bin/filacheck --fix`.
- [ ] **Step 4: Run** `RecipeVersionPagesTest`, `EntitlementLimitsTest`, `RecipeWorkbenchContractTest`, `RecipeWorkbenchDraftLifecycleTest` and `RecipeWorkbenchSaveStateClientTest`. Expected: all pass.
- [ ] **Step 5: Commit** with the message `refactor: remove formula history and restore`.

### Task 2: Save in place and switch the readers together

**Files:**
- Modify: `app/Services/RecipeVersionRecordService.php` (`fillVersion`)
- Modify: `app/Services/RecipeVersionPublisher.php` (`publish`; delete `retainedPublishedVersionCountFor`)
- Modify: `app/Services/RecipeDraftSaver.php` (new `fillVersion` argument)
- Modify: `app/Services/RecipeWorkbenchService.php` (`save`). The draft path may create a new formula (duplicates, first draft) or update a formula that has never been saved. If `$recipe?->hasSavedFormula()` is true, it throws `ValidationException::withMessages(['formula' => __('workbench.validation.saved_formula_requires_save')])`, with a new lang key in `lang/en/workbench.php` (follow `.ai/rules/lang.md` and `.ai/rules/data.md`). Every write to a saved formula goes through `publish()`, which validates completeness (`normalize(..., true, ...)`).
- Check: the Alpine `save()` calls in `resources/js/recipe-workbench/component.js` and `instructions-media.blade.php`. If any UI path can call the Livewire `save` action on a saved formula, switch it to `publish`.
- Modify: `app/Services/RecipeVersionDeletionService.php`. Delete `pruneHiddenRecoverySnapshots`, and keep whatever recipe deletion still calls.
- Modify: `app/Models/Recipe.php`. `publishedVersions()` and `latestPublishedVersion()` filter on `whereNotNull('saved_at')` instead of `is_current = false`. `hasSavedFormula()` checks that a row with `saved_at` exists. The names stay for now and are renamed in stage 2.
- Modify every `where('is_current', false)` / `! $version->is_current` reader: `app/Actions/Production/CreateProductionDraft.php`, `app/Services/Inventory/WorkspaceStockLotQuery.php`, `app/Services/Production/ProductionAvailabilityPreview.php`, `app/Services/Production/FlashProductionSimulator.php`, `app/Services/FormulaShareSnapshotBuilder.php`, `app/Http/Controllers/RecipeController.php`, `app/Services/RecipeWorkbenchVersionDataService.php`, `app/Services/RecipeWorkbenchViewDataBuilder.php`, `app/Services/RecipeVersionViewDataBuilder.php`, `app/Services/IngredientFormulaUsageService.php`, `app/Services/IngredientDataEntryService.php`, `app/Livewire/Dashboard/FormulaSharesIndex.php`, `app/Livewire/ProductionBench/Production/ProductionCreate.php`, `app/Services/ProductClassificationService.php`. (`IfraCertificate.is_current` is the certificate's own flag. Leave it.)
- Modify: `app/Services/ProductSizeResolver.php`. Delete the `! $version->is_current` branches; every row now takes the current-row path.
- Test: `tests/Feature/SingleFormulaVersionTest.php` (create with `php artisan make:test --pest SingleFormulaVersionTest`), `tests/Feature/PackageLaterTest.php`

**Interfaces:**
- Produces: `RecipeVersionRecordService::fillVersion(RecipeVersion $recipeVersion, Recipe $recipe, User $user, array $normalizedPayload, bool $markSaved): void`. It always sets `is_current = true`. It sets `saved_at = $markSaved ? now() : $recipeVersion->saved_at`. It always writes `manufacturing_instructions` to the recipe (the old `$isCurrent` branch).
- Produces: `RecipeVersionPublisher::publish(...)`, same signature as today. It returns the same row it updated.
- Produces: "a recipe's saved formula" means `$recipe->latestPublishedVersion`, which is the single row when `saved_at` is set and null otherwise.

- [ ] **Step 1: Write the failing tests.** Use the save path that `RecipeWorkbenchPersistenceTest` uses (`RecipeWorkbenchService::publish`).
  - `it('keeps one version row when a new formula is saved')`: after the first publish, `RecipeVersion::withoutGlobalScopes()->where('recipe_id', $id)->count()` is 1, `is_current` is true and `saved_at` is not null.
  - `it('updates the same row on every save')`: save twice, changing one oil percentage. The row id and `version_number` are unchanged, the row count is 1, `saved_at` moved forward and the recipe items reflect the second payload.
  - `it('keeps costing edited after the last save')`: save, then `saveCosting` with a changed price, then save again. The `recipe_version_costings` row id is unchanged, it's the only costing row for the recipe, and each ingredient's price matches what was entered. Matching costing item IDs stay the same.
  - `it('updates one price without replacing ingredient or packaging costing rows')`: change one ingredient price and verify the ingredient IDs, unchanged prices and packaging rows are preserved.
  - `it('rejects a stale second tab after a save')`: two drafts carry the same `expectedVersionId` and `edit_revision`. The first save succeeds. The second throws a `ValidationException` with the key `edit_revision`.
  - `it('keeps a duplicated formula as a draft')`: `duplicateRecipe` gives a row with `saved_at` null. The recipe is missing from `ProductionCreate`'s recipe options and can't be shared.
  - `it('refuses an incomplete draft over a saved formula')`: save a complete cosmetic formula, then call the Livewire `save` action with a 90% draft. The response is not ok, the row's items are unchanged and `saved_at` is unchanged.
  - `it('still saves a draft for a formula that was never saved')`: after `duplicateRecipe`, the Livewire `save` action with a 90% cosmetic draft succeeds and `saved_at` stays null.
  - `it('autosaves the procedure without touching the saved formula')`: save a formula, then call `saveRecipeContent` with new instructions. The row's `manufacturing_instructions` has the new text, `saved_at`, the items and `edit_revision`-guarded formula fields are unchanged, and a production run created before the autosave keeps its old procedure snapshot.
  - `it('locks product type after the first save only')`: before the first save a changed `product_type_id` is stored. After it, the stored value is unchanged.
  - `PackageLaterTest`: `it('packages a run after the formula was saved again with a new size')`. Create a run, add a size to the recipe, save the formula again, then package the run. The packaged label equals the size chosen, and the run's `product_size_label_snapshot` is unchanged.
- [ ] **Step 2: Run the tests and confirm they fail.** Run: `php artisan test --compact tests/Feature/SingleFormulaVersionTest.php` and `php artisan test --compact --filter='saved again with a new size'`.
- [ ] **Step 3: Implement Save in place.**
  - In `publish()`: load the `is_current` row, or create one with `version_number = nextVersionNumber`.
  - Then call `fillVersion(..., markSaved: true)`, save, `structureSynchronizer->sync`, `costingSynchronizer->reconcileExistingFormulaCosting` and `sopSnapshotService->copySopMediaAssets($recipe, $version)`. Return `$version->fresh(freshWorkbenchRelations())`.
  - Remove the second row, `copyToVersion` and the pruning. Drop the constructor dependencies that become unused.
  - `RecipeDraftSaver` passes `markSaved: false`.
- Reconcile costing items by ingredient, phase and position. Keep packaging costing rows in place when the submitted order and identities match. Preserve existing price propagation.
- [ ] **Step 4: Implement the reader changes** listed above. Search with `grep -rnE "is_current', false|is_current\", false|! ?\\\$\w+->is_current" app` until only `IfraCertificate` matches.
- [ ] **Step 5: Run** the new tests plus `ProductionFormulaSnapshotTest`, `ProductionBenchProductionCreateTest`, `FormulaShareRoundTripTest`, `IngredientFormulaUsageServiceTest`, `ProductSizeTest`, `RecipeEditingServiceTest` and `RecipeWorkbenchPersistenceTest`. Expected: all pass, or each failure is an assertion about two rows. Update those assertions to the single row.
- [ ] **Step 6: Commit** with the message `refactor: save formulas in place on one version row`.

### Task 3: Collapse existing data and enforce one row

**Files:**
- Create: `app/Services/RecipeFormulaVersionCollapser.php` (`php artisan make:class`)
- Create: `app/Console/Commands/CollapseFormulaVersions.php`, signature `recipes:collapse-formula-versions {--apply}`
- Create: a migration `add_unique_recipe_id_to_recipe_versions`
- Test: `tests/Feature/CollapseFormulaVersionsTest.php`

**Interfaces:**
- Produces: `RecipeFormulaVersionCollapser::collapse(int $recipeId, bool $apply): array{recipe_id: int, kept_version_id: ?int, removed_version_ids: list<int>, repointed: array<string, int>, skipped_reason: ?string}`

The rules, applied per recipe inside one transaction (the recipe row is locked first):
1. **Keep:** keep the `is_current` row. If there is none, promote the saved row with the highest `version_number`.
2. **Skip and report** (`skipped_reason`) if any copy has more than 1 costing row, or if the formula fingerprints differ. A fingerprint is the phases, the item ingredient ids and percentages, the batch settings, `water_settings` and `calculation_context`. Leave `manufacturing_instructions` out: autosave already makes the working copy's procedure differ from the saved one, and under decision 8 the working copy's procedure is the one to keep.
3. **Mark saved:** set the kept row's `saved_at` to the newest saved row's `saved_at`.
4. **Re-point** `production_batches.recipe_version_id`, `production_runs.recipe_version_id` and `formula_shares.source_version_id` from the removed ids to the kept id.
5. **Move costing:** if the kept row has no costing and a removed row has one, move it there (update `recipe_version_id`).
6. **Delete** `media_asset_usages` rows with `usable_type = App\Models\RecipeVersion` for the removed ids. They're polymorphic, so no foreign key cleans them up. Then delete the removed rows, and let the foreign-key cascades remove their phases, items, costings, packaging and product-size links.

- [ ] **Step 1: Write the failing tests.**
  - `it('previews without writing')`: two-row recipe, no `--apply`. The output lists the recipe and the row count is still 2.
  - `it('keeps the working copy and its newer costing')`: after `--apply` there is one row, its id is the old current id, its costing price is the working copy's price and `saved_at` equals the old saved row's.
  - `it('repoints batches, runs and shares')`: all three point at the kept id. The batch page and the share review page still return 200.
  - `it('leaves no orphan rows')`: 0 rows in `recipe_phases`, `recipe_items`, `recipe_version_costings`, `recipe_version_packaging_items`, `recipe_version_product_sizes` and version `media_asset_usages` for the removed id.
  - `it('skips a recipe whose working formula differs')`: the row count is still 2, and the output names the recipe and the reason.
  - `it('refuses the unique index while duplicates remain')`: running the migration with a two-row recipe throws a `RuntimeException` that mentions `recipes:collapse-formula-versions --apply`.
- [ ] **Step 2: Run** `php artisan test --compact tests/Feature/CollapseFormulaVersionsTest.php`. Expected: all fail.
- [ ] **Step 3: Implement** the service, the command (a table of outcomes plus totals) and the migration. `up()` throws if any `recipe_id` has more than one row, then adds `unique('recipe_id')`. `down()` drops it.
- [ ] **Step 4: Run** the same file. Expected: 6 passed.
- [ ] **Step 5: Commit** with the message `feat: collapse recipe versions to one row per recipe`.

### Task 4: Rehearse on production data, full suite, docs

**Files:**
- Modify: `CLAUDE.md` (principle 4 and Key Architecture) and `.ai/rules/app.md` / `.ai/rules/services.md` wherever they describe saved copies or history. The new wording: "Ingredients are versioned. A recipe has one formula row saved in place; production runs, batches and sent shares keep their own snapshots."
- Modify: `docs/specs/formulation-workbench.md`, only where it describes history or restore.

- [ ] **Step 1: Rehearse.**
  - Create `koskalk_collapse_rehearsal` as a copy of `koskalk_prod_copy`, and never touch either production or `koskalk_prod_copy`.
  - Before the collapse, record per recipe as JSON:
    - `RecipeWorkbenchService::currentVersionSnapshot($recipe)`: formula, procedure and settings;
    - the packaging items and product-size links;
    - the `loadCosting` payload;
    - the batch ids that point at the recipe.
  - Run `DB_DATABASE=koskalk_collapse_rehearsal php artisan recipes:collapse-formula-versions` (preview), then with `--apply`, then `migrate`.
  - Record the same JSON again and diff it. Expected: 38 kept, 0 skipped, and no difference apart from `saved_at`, the version metadata and the size usage change described in Step 1a.
  - **Stop and report on any other difference** or any skipped recipe. Don't adjust the data or the command to make the diff pass.
- [ ] **Step 1a: Retire the "saved versions" reason for keeping a size** (decided after the first rehearsal, 2026-12-02).
  - **Why:** `ProductSizeResolver` marked a size as in use when another formula row used it (`saved_versions`). That other row was always the duplicate saved copy. After the collapse, 24 sizes across 23 recipes lose that flag. This is intended: removing such a size from the formula now deletes it instead of retiring it.
  - **Code:** remove the `saved_versions` counter, the `versionPairs` query and the matching `packaging.sizes.removal.usage.saved_versions` line. That means `ProductSizeResolver.php`, `packaging-section.js`, `lang/en/*.php` and `interface-translations.json` (follow `.ai/rules/data.md`). `in_use` stays true for a SKU, production runs, batches and stock lots.
  - **Tests** (in `ProductSizeTest`):
    - `it('lets a size used only by its own formula be deleted')`: the size is referenced only by the formula's packaging and costing yields, and `in_use` is false.
    - `it('keeps protecting sizes with a SKU, run, batch or stock lot')`: one size per reason, and each has `in_use` true.
  - **Rehearsal:** re-run Step 1. The only size difference allowed is those 24 sizes losing `in_use`, each with `saved_versions` as its only former reason. Any size that loses a SKU, run, batch or stock-lot reason is a stop.
  - Commit with `refactor: stop counting duplicate formula rows as size usage`.
- [ ] **Step 2: Full suite.** Ask the user to run `php artisan test --compact`. Fix the remaining failures, which should be assertions about two rows or about removed history, in the files listed by `grep -rlE "is_current|publish\(|latestPublishedVersion|version_number" tests`.
- [ ] **Step 3: Docs and tooling.** Update the docs above, then run `vendor/bin/pint --dirty --format agent` and `graphify update .`.
- [ ] **Step 4: Commit** with the message `docs: describe single-row formula saving`.

## Cutover order (for later, not part of this branch's work)

1. Pause edits: no one uses the workbench until step 6.
2. Back up the production database.
3. Deploy the code. If the platform runs migrations automatically, the new migration refuses on purpose. Run steps 4–5, then migrate.
4. `php artisan recipes:collapse-formula-versions` (preview). Review the skipped recipes.
5. `php artisan recipes:collapse-formula-versions --apply`.
6. `php artisan migrate`. Check that every recipe has one row and that the unique index exists, then resume edits.
