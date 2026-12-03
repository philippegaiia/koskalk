---
paths:
  - 'app/Services/**'
  - app/Services/IngredientIdentitySynchronizer.php
  - 'app/Services/{IngredientDeclarationNameResolver,InciGenerationService}.php'
  - app/Services/IngredientCatalogConsolidationService.php
  - app/Services/SoapCalculationService.php
  - app/Services/EntitlementService.php
  - 'app/Services/*Exporter.php'
  - 'app/Services/FormulaShare*.php'
  - app/Services/IngredientFileExporter.php
---

# Services

## Enforce via authorize() calls, soft checks via can()
Enforce with the throwing authorize() call — $this->authorize('update', $recipe) in controllers and Livewire, Gate::forUser($user)->authorize('update', $recipe) in services (services receive the User as a parameter). Reserve $user->can(...) for non-throwing checks and @can for Blade buttons.

## Services are container-resolved capability objects
Implement Services as plain classes in app/Services with constructor-injected readonly dependencies and instance methods named for the capability. Resolve them from the container (method injection into Livewire/controllers, constructor injection into Actions) — never instantiate with new.

## Compute money and mass with bcmath on decimal strings
Compute money and mass with bcmath on canonical decimal strings, never floats. Normalize user input via NumberLocale::normalizeDecimalString/parseDecimalInput, display via NumberLocale/DecimalStringFormatter, and convert units through MassConverter.

## Preserve identifier evidence during reconciliation
Reconcile ingredient identifiers by scheme plus normalized value so unchanged identifier rows keep their IDs and source evidence. Delete only identifiers removed from the submitted state. Replace evidence only when explicit identifier evidence is supplied; an Admin form save without evidence state must preserve existing provenance.

## Live previews tolerate missing INCI
Workbench EU previews may explicitly fall back to an ingredient display name when canonical INCI is missing, without showing a user warning, so calculation panels stay available. Strict declaration resolution without the preview fallback must continue to reject missing market declarations.

## Legacy output fields must round-trip invisibly
readyDelayDays, productReference, and nominalContentValue are no longer editable in the workbench UI but MUST stay in RecipeWorkbenchVersionPayloadMapper (emit), resources/js/recipe-workbench/snapshot.js (hydrate), and RecipeWorkbenchDraftPayloadMapper (save) so existing DB values survive edits. Do not drop them until a deliberate cleanup ships a replacement product-details experience. Keep the browser serialization and hydration path intact when changing these fields; existing persistence coverage protects the PHP round-trip, while browser draft coverage asserts productReference and nominalContentValue.

## KOH purity is a closed authored choice
Soap formula authoring accepts only KOH 90% or KOH 100%; reject other values at the Recipe Workbench payload boundary. Costing and production snapshots must display and use the selected purity. Do not add fractional-purity or legacy compatibility without a new product decision.

## Reconcile workspace material codes during catalogue merges
When merging platform ingredients, transfer a source-only workspace material code to the target. Preserve a target-only code, delete an identical duplicate assignment, and abort transactionally when one workspace assigned different codes to source and target. Ingredient deletion may still cascade because production history uses frozen snapshots.

## Keep material codes optional and snapshot-backed
Internal material codes are optional, workspace-authored mnemonic references and are never generated. Ingredient and packaging code namespaces remain separate; supplier_sku stays owned by each supplier listing. Production requirements and procurement lines must use creation-time material-code snapshots for historical output.

## Calibrate soap qualities from fatty acids and preserve DOS
Use fatty-acid composition, never oil names, for quality calibration. Preserve the documented anchors: quick acids ~24–25% at 5% superfat near cleansing 40, reference coconut at 0% near 100 and 20% near 42. Hardness means approximately four weeks and differs from longevity; total dilution liquid is the process proxy. Keep DOS unchanged until material-specific additive dose data supports protection factors. See docs/developer/soap-quality-calibration.md for the empirical contract and limitations.

## Keep ingredient lot numbering independent and transaction-bound
Ingredient internal lot settings and per-period counters are separate from production run batch numbering. Allocate ingredient numbers inside the acquisition transaction while holding the workspace lock; manual entries reserve their code without advancing the automatic counter. Stock-lot codes share a workspace namespace with packaging, so legacy SK-date sequence scans must match numeric serials only and compare numerically, never lexicographically or by a four-character suffix.

## Workspace capabilities require an explicit owner entitlement
Resolve feature grants from the workspace actual owner's current active entitlement, never from a member's personal plan or the default-plan fallback. Null feature flags deny; unlimited limits do not grant features. Production Bench plan eligibility creates missing grants only and must preserve existing active/cancelled states.

## Saved formula costing is shared within the workspace
Workspace-owned saved formulas have one canonical costing shared by all authorized members. User identity records authorship, not separate costing selection. Preserve conflicting historical costing rows for explicit reconciliation; do not silently choose or delete them. The one-time `recipes:collapse-formula-versions` collapse is the exception: it keeps the working copy's costing and drops older saved copies' costing, listing every affected recipe in its output. Keep receipt/manual-price precedence and immutable production snapshots unchanged.

## Costing reads project defaults without writes
Loading costing or previewing production must not create, reconcile or delete costing rows. Project missing defaults in memory; explicit saves persist them. Preserve saved zero prices, duplicate packaging occurrences and saved currency. Saved formula/print/export outputs retain empty-costing behavior when no costing exists.

## Serialize formula writes and current-price propagation with editing revisions
Browser formula writes must enter RecipeMutationGuard (tab lease plus expected recipe/version/costing revisions); read-page control mutations use RecipeControlMutationGuard. Lock workspace → recipe → formula row → costing, recheck fresh authority, and never rebase a stale submitted draft automatically. Background current-price propagation locks the workspace and bumps affected canonical costing revisions without changing human editor attribution. Temporary edit reservations are separate from permanent formula locks.

## Shared company authorization separates role, module and subscription
Use WorkspaceAuthorization for operational access: fresh selected workspace, live role, and actual-owner collaboration entitlement for nonowners. company() may be cached for presentation; never use that cache as authority. Native policies own fixed roles; future per-member module assignments are a separate gate, never permission overrides. Owner alone manages Admins; Admin manages Editor/Viewer. Check roles inside workspace-locked writes, including material services.

RecipeMutationGuard resolves the selection again after acquiring the workspace lock. Policy calls may reuse that selection within the guarded callback and must read the live membership and collaboration grant. Refresh paid access and reauthorize before advancing revisions. Share the held WorkspaceWriteLock with costing and price propagation inside the transaction so each retry acquires its own lock.

## Do not infer legacy batch ownership from current membership
Production batches now carry nullable durable workspace_id; new shared snapshots always set it and retain it after source or author deletion. Historical null-workspace rows stay actor-private; reconcile only unambiguous surviving source provenance with the preview-first production-batches:backfill-workspaces command. Never count all current members' old batches as company usage; unresolved owner batches conservatively count toward the selected company allowance. Production Bench runs retain their separate workspace/entitlement model.

## Keep member invitations separate from owner onboarding
Workspace member invitations create or reuse a verified user and add membership only; never provision an owned workspace or entitlement. Serialize invitation and membership writes on the workspace row; when also updating an existing user, lock user before workspace. Count actual Owner once plus members and valid pending recipient invitations against the actual owner's configured workspace_members limit. Missing limits deny extra seats; explicit null is unlimited only with collaboration capability. Invitation acceptance rechecks inviter authority in the target company independently of their selected company.

## Discover switchable workspaces independently of active selection
WorkspaceSelectionService lists only actual-owned workspaces or genuine Admin/Editor/Viewer memberships with the actual owner's latest active collaboration entitlement; never reuse selected-workspace scopes for discovery. Its shared access predicate powers the WorkspacePolicy select ability, rechecked under user→workspace locks. Only explicit CSRF POST selection changes active_workspace_id; GET discovery/search is read-only. Selection is user-wide across tabs, uses a full dashboard reload, and must not bypass the existing original-workspace guards on mounted forms or enable workspace creation.

## Bulk material changes must respect formula editing guards
Ingredient replacement/removal and packaging removal can mutate multiple formulas indirectly. Under the material workspace transaction, FormulaMaterialMutationGuard locks affected recipes → formula rows → costings, rechecks fresh access, rejects permanent locks and any active editing reservation (no browser tab token is supplied), and advances recipe/costing revisions atomically. Do not rely on RecipePolicy::update alone: it deliberately does not enforce permanent locks.

## Write spreadsheet text explicitly with OpenSpout
Use explicit StringCell for user-entered text: OpenSpout 4.32 Cell::fromValue treats leading '=' as a formula, and its reader can reconstruct even inline-string cells as FormulaCell. Verify formula-like text in the generated XLSX XML rather than trusting that reader classification. Pass six-digit RGB to styles; OpenSpout adds the ARGB alpha prefix itself.

## Preserve tiny float values at decimal boundaries
NumberLocale::normalizeDecimalString rejects scientific notation, which PHP can produce when stringifying small floats. At a calculation/output boundary, convert finite float inputs to fixed decimal strings before normalization, following LyeLiquidAllocationService::decimal(); otherwise a valid small dose can silently become zero. Keep unrounded source values through arithmetic and format only for display.

## Allow member accounts to become first-time company owners
Beta owner invitations may target an existing member account that owns no company. Require the matching verified login to accept; preserve its password, identity and other memberships. Recheck ownership while locking user before invitation; at most one owned company remains the launch policy. A member invitation must still never provision ownership or an entitlement.

## Advance workspace MVCC versions for coherent sharing writes
Workspace row locks alone do not refresh PostgreSQL REPEATABLE READ snapshots. Sharing write transactions must acquire WorkspaceWriteLock in the outer retrying transaction before quota or mapping checks; the common quota and locked-Product paths use the same lock. Its no-op updated_at update advances MVCC without changing business timestamps or emitting model events. Set REPEATABLE READ before the first query only in an outer PostgreSQL transaction, reload records on retries, and lock relevant membership rows before reauthorizing Admins.

## Require coherent existing isolation for nested formula sharing
Nested PostgreSQL formula-sharing calls may run only inside REPEATABLE READ or SERIALIZABLE transactions. Reject READ COMMITTED and other unsupported parent isolation before reading actor/source records; never change an existing parent transaction’s isolation. SQLite test transactions retain their normal semantics.

## Validate received roles and effective IFRA selection before acceptance
Formula sharing preview must validate the union of persisted formula roles, including dilution liquids through LyeLiquidIngredientValidator. Bind the preview to the normalizer’s actual live IFRA selection and only its effective reference/control dependencies; unrelated Product-type mappings and manual-mode default switches must not invalidate it. Ingredient resolution memoizes current facts only within one resolve attempt and counts distinct local dependency IDs, while valid explicit/remembered choices precede unselected candidate enumeration.

## Validate shared phase roles by stable slug and classification
Persisted soap phase_type is reaction_core/reaction_medium/post_reaction, not its slug. Validate slug/classification consistency at capture and review, derive oil/dilution roles from the stable slug, and preserve every supported phase row through normal publication. Cosmetic custom phase slugs remain supported under cosmetic_phase.

## Preserve independently rounded shared formulation quantities before validation
Shared formula storage has independent percentage/weight decimals. Restore server-captured pairs through a separate formulation callback before normal total/access/calculation/publish validation, with finite canonical rounding-interval checks, original calculation-context batch scale and freshly recomputed totals. Browser payload flags never activate it. Recalculate dilution-liquid weights from actual selected chemistry and normal conserved allocation; only its percentages are formulation inputs. Omitted optional text must remain null.

## Recipient email identifies a verified owner’s workspace
Sharing accepts an exact Workspace UUID or a trimmed, case-insensitive verified owner email. Resolve owned Workspaces, never the owner’s selected Workspace or arbitrary team memberships. Several owned Workspaces require the exact UUID; unknown/unverified/self recipients fail. Apply recipient lookup rate limits and re-resolve immediately before sending against the recipient-bound preview.

## Label markets fail closed to none, never to EU
A blank, missing, unknown, retired or out-of-date market code resolves to `RegulatoryRegime::NONE_CODE` for evaluation; never default a payload key to `eu`. EU is not built in: it is checked against its regulatory_regimes row like any market. Keep a saved formula's stored code when its regime is gone so output reports `unavailable` instead of unchecked. Only `pass` may render as a pass; `no_rules`, `not_checked` and `unverified` must not.

## Keep ingredient exports as a reduced price book
User ingredient CSV/XLSX is a reduced price book. Omit Export generated, Search filter, Ownership filter, Sorted by, Sort direction, Recorded INCI and Subcategory, including XLSX context metadata. Keep Price recorded; preserve the selected workspace, current filters and ordering.

## Apply export precision at the presentation boundary
Ingredient price-book CSV/XLSX prices per kg/lb show exactly 2 decimals; packaging catalogue unit prices use 2–4. Inventory mass uses 2 decimals and counts 0, chosen per row in mixed tables. Costing workbook kg prices use 2 decimals and other costing values 2–8 to retain small costs. CSV uses canonical decimal-string rounding; XLSX stores original numeric values with display formats. Keep technical formula/composition exports at full precision.

## Oils added after the reaction stay as added at non-negative superfat
For bar soap with a superfat of zero or more, oils added after the reaction stay at their full weight. At negative superfat, the base oils react first and the remaining alkali is allocated to verified added oils in proportion to their SAP demand. The cured composition shows the soap salt and the remaining free oil separately. The as-added list keeps the original addition. Effective superfat still uses the total SAP demand of the base and verified added oils.

## Costing saves record only changed prices
`RecipeVersionCostingSynchronizer` compares submitted ingredient and packaging prices (at four decimals, in the costing currency) with the workspace's current prices and calls `CurrentMaterialPriceService::remember*` only for new or different prices. Re-recording an unchanged price re-stamps its source as manual costing, which hides a receipt source so a receipt reversal cannot roll it back, and costs a workspace lock plus a cross-costing scan per row.

Price propagation excludes the costing that the save already wrote. Batch revisions for other affected costings within the save transaction so each advances once even when several of its material prices changed.

## A window may extend its own lapsed lease
Solo workspaces run no background lease timer, so leases lapse between saves. Heartbeats and guarded writes call claimLease, which extends the lease only while its row still carries this window's user and token, even after expiry; another window's lease, active or lapsed and re-acquired, and a released (deleted) row refuse. The cheap path is one conditional UPDATE on user and token with no workspace lock; anything else falls back to the locked path. Revision checks, not the lease, refuse stale content.
