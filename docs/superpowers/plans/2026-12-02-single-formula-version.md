# Single Formula Version (Stage 1) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Each recipe keeps exactly one `recipe_versions` row, and Save updates that row in place. No working copy, no saved copy, no pruning.

**Architecture:** The row that is now the "current" one (`is_current = true`) becomes the only row. `saved_at` (not `is_current`) records whether the formula has ever been saved. Readers that look for the saved copy (`is_current = false`) switch to "the row, if `saved_at` is set". A one-off Artisan command collapses existing data. A migration then adds a unique index on `recipe_versions.recipe_id` so the invariant holds.

**Tech Stack:** Laravel 13, Livewire, Alpine, Pest, PostgreSQL (prod), SQLite (tests).

**Spec:** the decisions agreed in chat on 2026-12-02, listed under "Decisions" below. Stage 2 (dropping `recipe_versions` and `is_current` entirely) is out of scope.

## Decisions (approved with this plan)

1. The only row keeps `is_current = true`. This means `RecipeMutationGuard`, costing autosave and the editing lease all work unchanged. `expectedVersionId` simply stops changing after a save.
2. `saved_at` is set on every Save. `version_number` goes up by 1 on every Save, so it counts saves.
3. History and restore are removed: the history list, "use as current", "restore saved", comparing versions and deleting a version. So is the `saved_formula_history` plan limit (its value is 0 on every plan today). Old `/versions/{version}` URLs redirect to the recipe-level page.
4. Production keeps its own snapshot. Runs already copy the formula when they're created (`formula_snapshot_completed_at`), and product sizes belong to the recipe (`product_sizes.recipe_id`). So no production change is needed beyond re-pointing ids.
5. During the collapse, the working copy wins, because it holds the newer costing in 25 of 38 recipes. If a recipe's working formula differs from its saved formula, it is skipped and reported, and you decide what happens to it. In `koskalk_prod_copy` that count is 0.

## Global Constraints

- Read `.ai/rules/index.md` and every matching rule file before touching a path (services, livewire, dashboard, commands, migrations, routes, tests, data, views).
- Formula writes stay inside `RecipeMutationGuard` (`.ai/rules/services.md`). Lock order: workspace → recipe → version → costing.
- Costing rows are never silently merged (`.ai/rules/services.md` "Saved formula costing is shared"). The collapse aborts for any recipe that has more than one costing row on a copy.
- Product Type becomes immutable after the first saved formula (`.ai/rules/models-services.md`). Here, "saved" means `saved_at` is not null.
- Migrations need a real `down()` (`.ai/rules/migrations.md`).
- Commands preview by default and write only with `--apply` (the same pattern as `ingredients:sync-catalog-taxonomy`).
- Don't touch the untracked `database/seeders/data/contextual-help.soap-additions-and-labels.en.json`.
- Run `vendor/bin/pint --dirty --format agent` after PHP edits, `vendor/bin/filacheck --fix` after any `app/Filament` edit, and `graphify update .` at the end.

## Review Focus

1. **Package later after a re-save.** A run created from the formula is packaged after the user saves the formula again with a size changed. Expected: packaging offers the recipe's sizes and records the run's own snapshot labels. Test in Task 2.
2. **Stale second tab.** Two tabs hold the same `expectedVersionId`, which no longer changes. The second Save must still fail on `edit_revision`. Test in Task 1.
3. **Costing edited after the last save.** It must survive the next Save unchanged (same costing id and items). Test in Task 1.
4. **Never-saved formulas** (duplicates). They have `saved_at` null, so they aren't offered to production, and Product Type stays editable until the first Save. Test in Task 2.
5. **Shares and batches created before the collapse.** After the collapse they point at the surviving row and still open. Test in Task 4.

---

### Task 1: Save in place

**Files:**
- Modify: `app/Services/RecipeVersionRecordService.php` (`fillVersion`)
- Modify: `app/Services/RecipeVersionPublisher.php` (`publish`; delete `restore` and `retainedPublishedVersionCountFor`)
- Modify: `app/Services/RecipeDraftSaver.php` (new `fillVersion` argument)
- Test: `tests/Feature/SingleFormulaVersionTest.php` (create with `php artisan make:test --pest SingleFormulaVersionTest`)

**Interfaces:**
- Produces: `RecipeVersionRecordService::fillVersion(RecipeVersion $recipeVersion, Recipe $recipe, User $user, array $normalizedPayload, bool $markSaved): void`. It always sets `is_current = true`. It sets `saved_at = $markSaved ? now() : $recipeVersion->saved_at`. It always writes `manufacturing_instructions` to the recipe (the old `$isCurrent` branch).
- Produces: `RecipeVersionPublisher::publish(...)`, same signature as today. It returns the same row it updated.

- [ ] **Step 1: Write the failing tests** in `SingleFormulaVersionTest.php`. Use the existing workbench save path that `RecipeWorkbenchPersistenceTest` uses (`RecipeWorkbenchService::publish`).
  - `it('keeps one version row when a new formula is saved')`: after the first publish, `RecipeVersion::withoutGlobalScopes()->where('recipe_id', $id)->count()` is 1, `is_current` is true, `saved_at` is not null and `version_number` is 1.
  - `it('updates the same row on every save')`: save twice, changing one oil percentage. The row id is unchanged, `version_number` is 2, the row count is 1, and the recipe items reflect the second payload.
  - `it('keeps costing edited after the last save')`: save, then `saveCosting` with a changed price, then save again. The costing id is unchanged, the price is unchanged, and `recipe_version_costings` has 1 row for the recipe.
  - `it('rejects a stale second tab after a save')`: two drafts carry the same `expectedVersionId` and `edit_revision`. The first save succeeds. The second throws a `ValidationException` with the key `edit_revision`.
  - `it('leaves a duplicated formula unsaved')`: `duplicateRecipe` gives a row with `saved_at` null.
- [ ] **Step 2: Run the tests and confirm they fail.** Run: `php artisan test --compact tests/Feature/SingleFormulaVersionTest.php`. Expected: the first three fail (2 rows, then 3 after pruning), and the stale-tab test passes or fails on the version id.
- [ ] **Step 3: Implement.**
  - In `publish()`: load the `is_current` row, or create one with `version_number = nextVersionNumber`. Otherwise increment its `version_number`.
  - Then call `fillVersion(..., markSaved: true)`, save, `structureSynchronizer->sync`, `costingSynchronizer->reconcileExistingFormulaCosting` and `sopSnapshotService->copySopMediaAssets($recipe, $version)`. Return `$version->fresh(freshWorkbenchRelations())`.
  - Remove the second row, `copyToVersion` and `pruneHiddenRecoverySnapshots`. Drop the constructor dependencies that become unused (`RecipeVersionDeletionService`, `EntitlementService`).
  - `RecipeDraftSaver` passes `markSaved: false`.
- [ ] **Step 4: Run the tests and confirm they pass.** Same command. Expected: 5 passed.
- [ ] **Step 5: Commit** with the message `refactor: save formulas in place on one version row`.

### Task 2: Point readers at the single row

**Files:**
- Modify: `app/Models/Recipe.php`. `publishedVersions()` and `latestPublishedVersion()` filter on `whereNotNull('saved_at')` instead of `is_current = false`. `hasSavedFormula()` checks that a row with `saved_at` exists. The names stay for now and are renamed in stage 2.
- Modify every `where('is_current', false)` / `! $version->is_current` reader: `app/Actions/Production/CreateProductionDraft.php`, `app/Services/Inventory/WorkspaceStockLotQuery.php`, `app/Services/Production/ProductionAvailabilityPreview.php`, `app/Services/Production/FlashProductionSimulator.php`, `app/Services/FormulaShareSnapshotBuilder.php`, `app/Http/Controllers/RecipeController.php`, `app/Services/RecipeWorkbenchVersionDataService.php`, `app/Services/RecipeWorkbenchViewDataBuilder.php`, `app/Services/RecipeVersionViewDataBuilder.php`, `app/Services/IngredientFormulaUsageService.php`, `app/Services/IngredientDataEntryService.php`, `app/Livewire/Dashboard/FormulaSharesIndex.php`, `app/Livewire/ProductionBench/Production/ProductionCreate.php`, `app/Services/ProductClassificationService.php`, `app/Models/IfraCertificate.php`, `app/Filament/Resources/IfraCertificates/**`.
- Modify: `app/Services/ProductSizeResolver.php`. Delete the `! $version->is_current` branches; every row now takes the current-row path.
- Test: `tests/Feature/SingleFormulaVersionTest.php`, `tests/Feature/PackageLaterTest.php`

**Interfaces:**
- Consumes: Task 1 (`saved_at` set on Save, one row).
- Produces: "a recipe's saved formula" means `$recipe->latestPublishedVersion`, which is the single row when `saved_at` is set and null otherwise.

- [ ] **Step 1: Write the failing tests.**
  - `SingleFormulaVersionTest`: `it('offers only saved formulas to production')`. A saved recipe appears in `ProductionCreate`'s recipe options, and a duplicated (never-saved) recipe doesn't.
  - `SingleFormulaVersionTest`: `it('locks product type after the first save only')`. Before the first save a changed `product_type_id` is stored. After it, the stored value is unchanged.
  - `PackageLaterTest`: `it('packages a run after the formula was saved again with a new size')`. Create a run, add a size to the recipe, save the formula again, then package the run. The packaged label equals the size chosen, and the run's `product_size_label_snapshot` is unchanged.
- [ ] **Step 2: Run them and confirm they fail.** Run: `php artisan test --compact --filter='offers only saved|locks product type|saved again with a new size'`.
- [ ] **Step 3: Implement** the reader changes listed above. Search with `grep -rnE "is_current', false|is_current\", false|! ?\\\$\w+->is_current" app` until it finds nothing.
- [ ] **Step 4: Run** the three tests plus `ProductionFormulaSnapshotTest`, `ProductionBenchProductionCreateTest`, `FormulaShareRoundTripTest`, `IngredientFormulaUsageServiceTest` and `ProductSizeTest`. Expected: all pass, or each failure is an assertion about two rows. Update those assertions to the single row.
- [ ] **Step 5: Commit** with the message `refactor: read the saved formula from the single version row`.

### Task 3: Remove history and restore

**Files:**
- Modify: `routes/web.php`.
  - Delete `recipes.saved.restore`, `recipes.versions.destroy` and `recipes.use-version-as-current`.
  - Replace `recipes.version` and the two `versions/{version}/print*` routes with permanent redirects to `recipes.saved`, `recipes.print.recipe` and `recipes.print.details`.
- Modify: `app/Http/Controllers/RecipeController.php`. Delete `restorePublishedFormula`, `restoreCurrentVersion`, `destroyVersion`, `accessibleBackupVersion` and their history view data.
- Modify: `app/Livewire/Dashboard/RecipeWorkbench.php`. Delete `deleteVersion`, `comparisonVersion`, `loadVersion` and `saveAsNewVersion`, and stop passing `publishedVersionHistory`.
- Modify: `app/Services/RecipeWorkbenchService.php` and `RecipeWorkbenchVersionDataService.php`. Delete `saveAsNewVersion`, `restoreCurrentVersion`, `restorePublishedFormula` and `publishedVersionHistory`.
- Modify: `app/Services/RecipeVersionDeletionService.php`. Delete `pruneHiddenRecoverySnapshots`, and keep whatever recipe deletion still calls.
- Modify: `resources/js/recipe-workbench/sections/version-section.js` and its Blade partials (`navigation.blade.php`, `formula-settings.blade.php`, `resources/views/recipes/version.blade.php`): remove the history list and the restore/delete controls.
- Modify: `app/Services/EntitlementService.php` (delete `savedFormulaHistoryLimitFor`), `app/Filament/Resources/Plans/Schemas/PlanForm.php`, `database/seeders/PlanSeeder.php`, `database/factories/PlanLimitFactory.php`, `lang/en/plans.php` and `database/seeders/data/interface-translations.json` (follow `.ai/rules/data.md`): remove `saved_formula_history`. Stored `plan_limits` rows with that key are left alone; they're removed in stage 2.
- Test: `tests/Feature/RecipeVersionPagesTest.php`, `tests/Feature/EntitlementLimitsTest.php`

**Interfaces:**
- Consumes: Task 2 (`latestPublishedVersion` is the single row).

- [ ] **Step 1: Write the failing tests** in `RecipeVersionPagesTest`:
  - `it('redirects an old version link to the saved formula')`: GET `route('recipes.version', [$recipe, $version])` gives a 301 to `route('recipes.saved', $recipe)`.
  - `it('redirects an old version print link')`: the same for `versions/{version}/print`.
  - Delete the tests for restore, use-as-current, history pruning and version deletion. These are removed features, and you approve their removal with this plan. List them in the commit message.
- [ ] **Step 2: Run** `php artisan test --compact tests/Feature/RecipeVersionPagesTest.php`. Expected: the redirect tests fail.
- [ ] **Step 3: Implement** the removals and the redirects. Run `vendor/bin/filacheck --fix`.
- [ ] **Step 4: Run** `RecipeVersionPagesTest`, `EntitlementLimitsTest`, `RecipeWorkbenchContractTest`, `RecipeWorkbenchDraftLifecycleTest` and `RecipeWorkbenchSaveStateClientTest`. Expected: all pass.
- [ ] **Step 5: Commit** with the message `refactor: remove formula history and restore`.

### Task 4: Collapse existing data and enforce one row

**Files:**
- Create: `app/Services/RecipeFormulaVersionCollapser.php` (`php artisan make:class`)
- Create: `app/Console/Commands/CollapseFormulaVersions.php`, signature `recipes:collapse-formula-versions {--apply}`
- Create: a migration `add_unique_recipe_id_to_recipe_versions`
- Test: `tests/Feature/CollapseFormulaVersionsTest.php`

**Interfaces:**
- Produces: `RecipeFormulaVersionCollapser::collapse(int $recipeId, bool $apply): array{recipe_id: int, kept_version_id: ?int, removed_version_ids: list<int>, repointed: array<string, int>, skipped_reason: ?string}`

The rules, applied per recipe inside one transaction (the recipe row is locked first):
1. **Keep:** keep the `is_current` row. If there is none, promote the newest saved row.
2. **Skip and report** (`skipped_reason`) if any copy has more than 1 costing row, or if the formula fingerprints differ. A fingerprint is the phases, the item ingredient ids and percentages, the batch settings, `water_settings` and `calculation_context`.
3. **Mark saved:** set the kept row's `saved_at` to the newest saved row's `saved_at`. Leave `version_number` alone; it's already the highest.
4. **Re-point** `production_batches.recipe_version_id`, `production_runs.recipe_version_id` and `formula_shares.source_version_id` from the removed ids to the kept id.
5. **Move costing:** if the kept row has no costing and a removed row has one, move it there (update `recipe_version_id`).
6. **Delete** `media_asset_usages` rows with `usable_type = App\Models\RecipeVersion` for the removed ids. They're polymorphic, so no foreign key cleans them up. Then delete the removed rows, and let the foreign-key cascades remove their phases, items, costings, packaging and product-size links.

- [ ] **Step 1: Write the failing tests.**
  - `it('previews without writing')`: two-row recipe, no `--apply`. The output lists the recipe and the row count is still 2.
  - `it('keeps the working copy and its newer costing')`: after `--apply` there is one row, its id is the old current id, its costing price is the working copy's price and `saved_at` equals the old saved row's.
  - `it('repoints batches, runs and shares')`: all three point at the kept id, and the share's review page still returns 200.
  - `it('leaves no orphan rows')`: 0 rows in `recipe_phases`, `recipe_items`, `recipe_version_costings`, `recipe_version_packaging_items`, `recipe_version_product_sizes` and version `media_asset_usages` for the removed id.
  - `it('skips a recipe whose working formula differs')`: the row count is still 2, and the output names the recipe and the reason.
  - `it('refuses the unique index while duplicates remain')`: running the migration with a two-row recipe throws a `RuntimeException` that mentions `recipes:collapse-formula-versions --apply`.
- [ ] **Step 2: Run** `php artisan test --compact tests/Feature/CollapseFormulaVersionsTest.php`. Expected: all fail.
- [ ] **Step 3: Implement** the service, the command (a table of outcomes plus totals) and the migration. `up()` throws if any `recipe_id` has more than one row, then adds `unique('recipe_id')`. `down()` drops it.
- [ ] **Step 4: Run** the same file. Expected: 6 passed.
- [ ] **Step 5: Commit** with the message `feat: collapse recipe versions to one row per recipe`.

### Task 5: Rehearse on production data, full suite, docs

**Files:**
- Modify: `CLAUDE.md` (principle 4 and Key Architecture) and `.ai/rules/app.md` / `.ai/rules/services.md` wherever they describe saved copies or history. The new wording: "Ingredients are versioned. A recipe has one formula row saved in place; production runs keep their own formula snapshot."
- Modify: `docs/specs/formulation-workbench.md`, only where it describes history or restore.

- [ ] **Step 1: Rehearse.**
  - Create `koskalk_collapse_rehearsal` as a copy of `koskalk_prod_copy`, and never touch either production or `koskalk_prod_copy`.
  - For every recipe, record `RecipeWorkbenchService::currentVersionSnapshot($recipe)` and the `loadCosting` payload as JSON.
  - Run `DB_DATABASE=koskalk_collapse_rehearsal php artisan recipes:collapse-formula-versions` (preview), then with `--apply`, then `migrate`.
  - Record the same JSON again and diff it. Expected: 38 kept, 0 skipped, and no differences apart from `saved_at` and the version metadata.
- [ ] **Step 2: Full suite.** Ask the user to run `php artisan test --compact`. Fix the remaining failures, which should be assertions about two rows or about removed history, in the files listed by `grep -rlE "is_current|publish\(|latestPublishedVersion" tests`.
- [ ] **Step 3: Docs and tooling.** Update the docs above, then run `vendor/bin/pint --dirty --format agent` and `graphify update .`.
- [ ] **Step 4: Commit** with the message `docs: describe single-row formula saving`.

## Deploy order (for later, not part of this branch's work)

1. Back up the production database.
2. Deploy the code.
3. `php artisan recipes:collapse-formula-versions` (preview). Review the skipped recipes.
4. `php artisan recipes:collapse-formula-versions --apply`.
5. `php artisan migrate` (adds the unique index; refuses if step 4 was skipped).
