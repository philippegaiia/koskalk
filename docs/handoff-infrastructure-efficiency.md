# Handoff: infrastructure efficiency (costing save, workspace lookup, payloads)

Date: 2026-12-03. Written by Claude for Codex. Philippe will ask Claude to review the result.

## Why

Most users work alone on the free plan, sometimes with two windows open. At a few thousand active users, every request that runs on a timer or after each save adds up. The goal is fewer queries, fewer row locks and smaller responses for the requests that run most often, **without changing any behaviour or weakening a guard**.

## Already done (on main, do not redo)

| Commit | What |
|---|---|
| 275a0e80 | Lease checks: no background timer for solo workspaces; 60s (formula bench) / 30s (production bench) for workspaces with members other than the owner, sent by the server as `check_interval_seconds`. Heartbeat renewal is one conditional UPDATE on the window's user + token, no locks. A window may extend its own lapsed lease while its row still carries its token (`claimLease`). Saving no longer repeats an unchanged preview. |
| 05b5883e | Costing saves record only prices that actually changed (compared at 4 decimals). |

Rules covering these: `.ai/rules/services.md` ("A window may extend its own lapsed lease", "Costing saves record only changed prices") and `.ai/rules/js-recipe-workbench.md` ("Background lease checks follow the server interval", "Skip a preview whose result is already on screen").

Measured after 275a0e80: heartbeat is 19 queries, 0 row locks (was 25 and 2), once per 60s instead of every 15s; Save sends `publish` only (was `publish` + 2 identical `previewCalculation`).

## Task 1: resolve the selected workspace once per request (highest value)

### Evidence

One costing save (`saveCosting`, measured before 275a0e80) ran **122 queries**. **16 of them are the same query**:

```sql
select "workspaces".*, (select MAX(ends_at) from "user_entitlements" where "user_id" = "workspaces"."owner_user_id" ...) ...
```

All 16 come from `User::company(fresh: true)` (`app/Models/User.php` around line 170–190, which adds `WorkspaceRetrieval::endDateSubquery()`). The callers, from debugbar backtraces:

- `EnforceWorkspaceRetrieval` middleware (line 24): once at request start.
- `WorkspaceAuthorization::role()` (line 21), via `RecipePolicy` (lines 34 and 50): **6+ times** per save.
- `RecipeEditingService` line ~114 (authorize inside the lease paths), via `RecipeMutationGuard` lines 28 and 48: twice.
- `CurrentMaterialPriceService` line 344, via `WorkspaceAuthorization`: once.
- `WorkspaceAuthorization` line 35 via `User::111` via `OwnedByCurrentTenantScope` line 40: once.
- `RecipeVersionCostingSynchronizer` line 463 via `User::196` (`defaultCurrency()` → `company()`): once.

`WorkspaceAuthorization::selectedWorkspaceWithRole()` already reuses the workspace the middleware checked (`request()->attributes` key `WorkspaceRetrieval::CHECKED_WORKSPACE`). `role()` does not: it always calls `company(fresh: true)`.

### What to do

- Make the authorization reads within one request reuse the workspace already resolved and checked for that user (the middleware's request attribute, or a request-scoped memo keyed by user id).
- **Inside a workspace write lock, authority must still be fresh.** The rule in `.ai/rules/services.md` ("Shared company authorization separates role, module and subscription") says `company()` may be cached for presentation but never used as authority, and roles are checked inside workspace-locked writes. So: reuse is fine for reads before the lock; after `WorkspaceWriteLock::acquire()` the role/subscription check must read fresh state **at least once per locked section**, not once per policy call. A simple shape: memo invalidated when `WorkspaceWriteLock::acquire()` runs, then filled once by the first fresh read inside the lock.
- Do not change what is checked, only how many times the same row is read.

### Done when

- A costing save runs that workspace query at most 2 times (once before, once inside the lock), down from 16.
- Existing authorization tests pass unchanged, including revoked-role and ended-subscription mid-request cases. Add one test proving a role revoked between the first read and the locked write is still refused.

## Task 2: costing save locks and duplicate writes

### Evidence (same save, 122 queries, 164 ms, 4 workspace row locks)

Lock/write sequence:

1. `RecipeWorkbench::mutateRecipe` (around line 342) calls `RecipeEditingService::withLockedRecipe` → `WorkspaceWriteLock::acquire` (workspace `FOR UPDATE` + on PostgreSQL an `updated_at = updated_at` touch) → recipe `FOR UPDATE`.
2. Inside it, `RecipeMutationGuard::run` (line 27) calls `withLockedRecipe` **again** → the same workspace lock + touch + recipe lock a second time, then formula row and costing `FOR UPDATE`.
3. `CurrentMaterialPriceService` (line 36, called from `RecipeVersionCostingSynchronizer` line ~902) locks the workspace a **third** time.
4. `LiveCostingPricePropagationService` (line 50) locks the workspace a **fourth** time, then updates the same `recipe_version_costing_items.price_per_kg` the synchronizer just wrote (line 898) and bumps `recipe_version_costings.edit_revision`.
5. `RecipeMutationGuard` (lines 50 and 52) bumps `recipes.edit_revision` and `recipe_version_costings.edit_revision` again.

So the costing revision is bumped twice and one costing item is written twice in one save.

### What to do

- Make nested acquisition of the same workspace lock within one transaction a no-op (for example, `WorkspaceWriteLock` remembers which workspace ids it already holds for the current transaction level and clears on commit/rollback), or pass "already locked" down explicitly. Keep the lock order workspace → recipe → formula row → costing.
- Stop `mutateRecipe` and `RecipeMutationGuard::run` both calling `withLockedRecipe` for the same recipe.
- When live price propagation runs inside a guarded save of the recipe being saved, skip re-writing rows the save itself just wrote, and bump each revision once. **Other recipes** affected by the price change must still be updated and bumped exactly as now.
- `saveCosting` returns the whole costing payload (`RecipeWorkbenchService::saveCosting`). Measure its size; if Alpine only needs revisions plus the rows it doesn't already hold, return only that. Check `resources/js/recipe-workbench/` for what the response is used for before trimming.

### Done when

- One costing save takes the workspace lock once and the recipe lock once; each revision is bumped once.
- Queries per save drop clearly (target under 60 together with Task 1). Give before/after numbers.
- Tests: concurrency/stale-revision tests for costing and price propagation still pass; add a test that a price change saved on recipe A still updates and bumps recipe B's costing.

## Task 3 (measure first, then propose): other heavy requests

Only after Tasks 1–2. Measure, then propose to Philippe before changing:

- **Production bench `pollEditing`**: 20 queries, ~15.6 KB response per poll. It now runs every 30s in team workspaces only. Check whether it can return only the revision/status state unless something changed.
- **`publish` (formula Save)**: 185 queries, 27 KB response. Likely benefits from Task 1 and 2 automatically; re-measure.
- **Workbench page load**: 827 KB HTML (119 KB gzipped), 77 queries. Probably the preloaded ingredient catalogue; it is by design (instant search), so only report size and what dominates it.

## Constraints

- Do not change behaviour or any guard; this is efficiency only. If a reduction needs a behaviour change, stop and ask Philippe.
- Read `.ai/rules/index.md` and every matching rule before editing (`services.md`, `actions-services.md`, `models-services.md`, `livewire.md`, `dashboard.md`, `js-recipe-workbench.md`, `tests.md`). Update the rules for anything new you establish.
- PHP: `vendor/bin/pint --format agent <your files>` (only your files). Tests: `LANG=en_US.UTF-8 php artisan test --compact <files>`; the narrow set first, then ask Philippe to run the full suite.
- Commit only when Philippe asks.

## How to measure

Debugbar stores each request as JSON in `storage/debugbar/`. This script prints queries, writes and `FOR UPDATE` locks per request since a Unix timestamp:

```python
import json, glob, os, sys, re
since = float(sys.argv[1]) if len(sys.argv) > 1 else 0
for f in sorted(glob.glob('storage/debugbar/*.json'), key=os.path.getmtime):
    if os.path.getmtime(f) < since: continue
    d = json.load(open(f)); q = d.get('queries', {}); st = q.get('statements', [])
    writes = sum(1 for s in st if s.get('sql', '').lstrip().lower().startswith(('insert', 'update', 'delete')))
    locks = sum(1 for s in st if 'for update' in s.get('sql', '').lower())
    print(d['__meta']['method'], d['__meta']['uri'][:40], 'q=', q.get('count'), 'w=', writes, 'lock=', locks, d.get('time', {}).get('duration_str', ''))
```

Each statement has a `backtrace` array (file and line) for finding the caller. Do a costing price change on https://koskalk.test with the local test account, run the script, and report before/after for: costing save, formula Save (`publish`), heartbeat.

## What Claude will check in review

- No guard weakened: lease, revision checks, role and subscription checked fresh inside each locked write.
- Lock order unchanged; no nested lock left that was meant to be folded; no lock dropped that protected a write.
- Price propagation still reaches other recipes.
- Before/after numbers given for each task.
- Tests cover the failure modes above; rules updated.
