# Deployment readiness after catalogue curation

Use this checklist only after the ingredient catalogue, sellable products, packaging, supplier listings, and interface translations have been reviewed in the application. It records the release work that follows curation; it does not authorize merging a branch or activating a locale.

## Before the release

- Confirm that approved catalogue and sales-data changes are committed and that the target branch has passed its focused tests and review.
- Review the production workflow with the curated data: a manufactured ingredient can be released into ingredient stock, and a finished product can be completed and released.
- Review the non-English values in `database/seeders/data/interface-translations.json` alongside their English keys. Keep the repository catalogue authoritative during the current owner-only pre-launch phase.
- Make sure Forge has the production backup configuration described in [storage-and-backups.md](./storage-and-backups.md). Do not place credentials in the repository or in this checklist.

## Release sequence

From the deployed release directory, make a recoverable backup before applying migrations, then run the migration and translation steps in this order:

```shell
php artisan backup:database
php artisan migrate --force
php artisan db:seed --class='Database\Seeders\SupportedLocaleSeeder' --force
php artisan translations:sync
php artisan translations:catalogue:import --mode=authoritative --force --no-interaction
```

Do not run the full `DatabaseSeeder` for this release, and do not use `translations:sync --prune`. The commands above add missing owned keys and import only the reviewed application-interface catalogue; they do not alter curated ingredients, products, supplier listings, media, or other business data.

When production editorial translation changes become authoritative, replace the final command with the preserve-existing mode documented in [localization.md](./localization.md). Do not activate a locale until its required interface and platform content are complete.

## Standing Forge deploy script

Since the 2026-08-21 release (IFRA amendments and product taxonomy rollout), the Forge deploy script keeps only the locale seeder and translation commands active. The reference-data seeders below shipped that release's taxonomy data once; IFRA categories, product families/areas/categories/types, and their mappings are now settled production data and must not re-run on every deploy — each run overwrites any admin-panel edits to those tables. They stay commented in the Forge script for reuse before launch: uncomment them only for a deploy that ships taxonomy, IFRA, or regulatory-regime changes, keep the exact order below (dependencies), then re-comment afterwards.

```shell
# Reference-data seeders (one-time payload of the 2026-08-21 release; settled since)
$FORGE_PHP artisan db:seed --class='Database\Seeders\ProductFamilySeeder' --force --no-interaction
$FORGE_PHP artisan db:seed --class='Database\Seeders\IfraProductCategorySeeder' --force --no-interaction
$FORGE_PHP artisan db:seed --class='Database\Seeders\IfraAmendmentSeeder' --force --no-interaction
$FORGE_PHP artisan db:seed --class='Database\Seeders\ProductTaxonomySeeder' --force --no-interaction
$FORGE_PHP artisan db:seed --class='Database\Seeders\ProductTypeIfraCategorySeeder' --force --no-interaction

# Regulatory regimes (Canada release; run once, then re-comment)
$FORGE_PHP artisan db:seed --class='Database\Seeders\RegulatoryRegimeSeeder' --force --no-interaction

# COSING functions (CosIng functions alignment; run once, then re-comment)
$FORGE_PHP artisan db:seed --class='Database\Seeders\IngredientFunctionSeeder' --force --no-interaction
```

`ProductTaxonomySeeder` requires both product families to exist first, and `ProductTypeIfraCategorySeeder` requires the IFRA categories, amendments, and product types — hence the order above. All five are idempotent (`updateOrCreate`/`upsert`), so a one-off re-run is safe, but it is a deliberate act, never part of routine deploys.

The `RegulatoryRegimeSeeder` shipped with the Canada labelling release and must also run once per environment: it expands the `canada_2026` allergen mapping to the full catalog, renames the US regime, re-points any recipe versions stored against the retired `canada_expanded_preview` regime before deleting it, and leaves EU rules untouched. It is idempotent (`updateOrCreate`), but like the taxonomy seeders it is a deliberate act — uncomment for this deploy, then re-comment afterwards. Canadian declaration names on ingredients are then provisioned through the admin panel (`market_labels`, market `ca`); they are data entry, not seeding.

The `IngredientFunctionSeeder` aligns the COSING function vocabulary with the current CosIng functions list and must run once per environment for that release. It adds the functions CosIng introduced after the 2006 list (for example `Fragrance` and the `Skin conditioning - …` and `Surfactant - …` sub-functions), moves ingredient assignments from the eight retired 2006-list functions to their CosIng successor (for example `emollient` → `skin_conditioning_emollient`, `masking` → `fragrance`), and deactivates the retired rows. It is idempotent.

Assignments made under the old mapping can still be imprecise: CosIng `FRAGRANCE` was stored as `perfuming`, and sub-functions such as `SKIN CONDITIONING - HUMECTANT` were stored as their base function. After the seeder, correct them from CosIng with the refresh command. It previews by default; review the output, then write with `--apply`:

```shell
php artisan ingredients:refresh-cosing-functions
php artisan ingredients:refresh-cosing-functions --apply
```

The command re-reads CosIng for platform ingredients that carry CosIng links and replaces only those links; manual and inherited links are kept, and no AI call is made. Limit it to specific ingredients with `--ingredient=<catalog_key>` (repeatable). Like the seeder, it is a one-off step, not part of routine deploys.

The allergen catalog is aligned with Regulation (EU) 2023/1545 by a command, not a deploy seeder: run `php artisan allergens:sync-eu-catalog` once per environment to preview, then again with `--apply`. It reads `database/seeders/data/eu_fragrance_allergens.json`, one row per labelled Annex III entry (81). Existing rows are renamed in place so ingredient compositions keep their links. Rows the regulation folds together (the damascones into `ROSE KETONES`, sweet orange into `CITRUS AURANTIUM PEEL OIL`) are merged, with concentrations added. A row the regulation does not list is deleted when unused; a used one is kept and its label rules are switched off. Missing EU and Canada label rules are created, and existing ones keep their admin settings. It is idempotent. `AllergenCatalogSeeder` runs the same alignment on fresh databases.

## Release checks

- Confirm the database backup completed and is recoverable according to the backup runbook.
- Confirm migrations completed and the production-bench translation keys exist in `language_lines`.
- In each enabled locale, trigger a production validation error and verify that its translated message is shown.
- Smoke-test one planned production through stock preparation, start, completion, and output release using curated ingredient and product data.
- Check the production log and browser errors before allowing wider access.

For the detailed backup and restore procedure, use [storage-and-backups.md](./storage-and-backups.md). For catalogue modes, locale activation, and translation recovery, use [localization.md](./localization.md).

## Contextual help rollout

Run the normal migration and supported-locale steps first. For a first installation without existing help content:

```shell
php artisan help:import database/seeders/data/contextual-help.en.json --mode=bootstrap
php artisan help:import database/seeders/data/contextual-help.en.json --mode=bootstrap --apply --force --no-interaction
```

This installs 32 **unpublished English drafts**. Bootstrap never replaces existing revisions or owner edits. Review and publish each topic from Admin → Content → Help Topics, then request translations and accept reviewed candidates as drafts. Publishing remains a separate action. Application-interface translations for panel buttons use the ordinary interface catalogue commands above.

For a replacement installation, restore a downloaded help snapshot **before bootstrap or `help:register`**; `restore-empty` requires all topic, locale, revision, and translation-request tables to be empty. Follow the recovery commands in [storage-and-backups.md](./storage-and-backups.md). Never use `migrate:fresh` on a database with content to preserve.

Help jobs share the ingredient enrichment queue (`INGREDIENT_ENRICHMENT_QUEUE`, default `enrichment`). Use the normal ingredient worker. Restart long-running workers after deployment so they load the new job classes. For the default configuration:

```shell
php artisan queue:work database --queue=enrichment --sleep=3 --timeout=2000 --tries=3
```

Help jobs retain a 120-second timeout; the shared worker allows the longer ingredient jobs. `DB_QUEUE_RETRY_AFTER` must exceed the longest job timeout (keep the existing 2100-second default if other jobs require it). Translation jobs explicitly permit one attempt; uncertain provider calls are never retried automatically. The scheduler redispatches durable pending jobs every five minutes and expires stalled translation attempts after ten minutes. A new paid attempt is requested explicitly in the editor.

Verify a manual snapshot in Admin → Content → Help imports & backups before release. Confirm the recorded snapshot checksum, private download, and an isolated restore. Help reads only published content and falls back to published English when a translation is missing or out of date. Editing English alone does not invalidate a live translation; publishing changed English does.

## Label market opt-in release

This release makes label market checks opt-in and moves soap allergen thresholds to the cured basis.

- Migrations add `workspaces.default_regulatory_regime` (default `none`) and change the PostgreSQL default of `recipe_versions.regulatory_regime` from `eu` to `none`. Existing formulas keep their stored market; existing companies start new formulas on **None** until an owner or admin picks a default in Settings → Workspace.
- No regulatory seeder needs to run. The `SubstanceSeeder` change is a refactor with no data change.
- The interface catalogue step above imports the new and reworded strings.
- After deployment, every soap formula with a saved final ingredient list is flagged once for review, because the threshold basis is part of the list hash. Tell soap users to recheck those lists; cosmetic lists are unaffected.

Import the label market help topic as an English draft, then review and publish it in Admin → Content → Help Topics:

```shell
php artisan help:import database/seeders/data/contextual-help.label-markets.en.json --mode=bootstrap
php artisan help:import database/seeders/data/contextual-help.label-markets.en.json --mode=bootstrap --apply --force --no-interaction
```

The topic appears on the workbench Composition & labeling tab and on Settings → Workspace once published. The existing **What does the guidance check?** and labeling topics still say "Check the selected label market"; bootstrap does not change them, so edit them in the admin if you want them to mention **None**.

## Company collaboration and its help content

Code deployment does not copy development plan assignments or enable collaboration automatically. A beta owner invitation always assigns the active `free-beta` plan; a company member invitation adds membership under the existing company's owner entitlement. Neither flow opens a plan selector or creates a paid subscription.

Before a production company pilot:

1. Complete the multi-user migration/preflight checks in [the rollout plan](../superpowers/plans/2026-09-25-multi-user-workspace-rollout.md).
2. Deliberately enable `WORKSPACE_COLLABORATION_ENABLED` in that environment and refresh cached configuration through the normal deployment process.
3. Review the actual owner's plan capabilities and `workspace_members` limit. To give all beta companies Team-level access while retaining the Free beta name, explicitly enable collaboration on Free beta and choose its seat allowance in App Admin → Plans. Review Production Bench eligibility separately. This changes access for existing beta companies too, so record the intended before/after values first. Individual Team assignments are separate administrative operations; the Users page currently displays entitlements read-only.
4. Keep public registration and billing closed during the invitation-only pilot. Do not rerun general seeders to upgrade plans: create-only catalogue seeding preserves every existing plan and cannot grant missing capabilities to it. Verify one invited owner and one member after deployment.

The local Asanara Team assignment is a development-only pilot grant. It is not a migration, seed default, or production entitlement.

The additional portable help package contains five English drafts for companies, roles, invitations, shared allowances and collaborative editing. Back up the target help store first, then preview and apply only this package:

```shell
php artisan help:import database/seeders/data/contextual-help.collaboration.en.json --mode=bootstrap
php artisan help:import database/seeders/data/contextual-help.collaboration.en.json --mode=bootstrap --apply --force --no-interaction
```

Bootstrap preserves existing topic content and publications. Review and publish these five topics in Admin → Content → Help Topics; local publication does not publish them in production. Translations remain separately reviewed drafts and are not automatically generated or published. Check Help on Settings → Workspace, Settings → Team, the company picker, and the saved-product workbench. Unpublished topics are intentionally absent from end-user Help.

## Goods receipt snapshot migration: if it stops

`2026_08_02_210744_extend_goods_receipts_for_direct_receipts_and_price_snapshots` gives every goods receipt a supplier and every receipt line a supplier listing and a price snapshot, derived from the purchase order the receipt was posted against. It stops on purpose, with one of these messages, when an existing row cannot be derived:

- `Unable to derive a supplier for every existing goods receipt.`
- `Unable to derive listing and price snapshots for every existing goods receipt line.`

Only databases holding receipts posted before this migration are concerned: a production database already past it, a backup restored from before 2026-08-02, or a copy of such a backup.

**What a stop leaves behind.** On PostgreSQL the whole migration runs in one transaction: a stop rolls everything back and the migration is not recorded, so the schema is exactly as before. Fix the data, then run `php artisan migrate --force` again. On a database without transactional schema changes (a SQLite copy, for example) the columns added before the check stay; restore that database from its backup instead of repairing it by hand.

**Find the rows before migrating.** On a database that has not yet run the migration, both read-only queries must return no rows:

```sql
-- Receipts whose supplier cannot be derived from their purchase order.
SELECT gr.id, gr.purchase_order_id
FROM goods_receipts gr
LEFT JOIN purchase_orders po ON po.id = gr.purchase_order_id
WHERE po.id IS NULL OR po.supplier_id IS NULL;

-- Receipt lines whose listing or price cannot be derived from their purchase order line.
SELECT grl.id, grl.goods_receipt_id, grl.purchase_order_line_id,
       pol.supplier_listing_id, pol.pack_price, pol.currency
FROM goods_receipt_lines grl
LEFT JOIN purchase_order_lines pol ON pol.id = grl.purchase_order_line_id
WHERE pol.id IS NULL OR pol.supplier_listing_id IS NULL OR pol.pack_price IS NULL OR pol.currency IS NULL;
```

**Fix the source, never invent a value.** Each row returned points to a purchase order or purchase order line that lacks its supplier, listing, pack price or currency. Take the missing value from the supplier's invoice or delivery note and record it on that purchase order line (or order), then rerun the queries. The pack price becomes the receipt's historical cost, so an estimate would falsify stock-lot costs and every costing built on them. If no source document gives the value, decide with the owner before migrating. Do not delete receipts or lines directly in SQL: they hold the stock lots and stock movements that the inventory history and costing depend on.

**Order of work.** Back up (`php artisan backup:database`), run the two queries, correct the purchase order data, run them again until both return nothing, then migrate.
