# Handoff: frontend weight (CSS, Filament scripts, page-start requests)

Date: 2026-12-03. Written by Claude for Codex. Philippe will ask Claude to review the result.

## Why

The formula workbench is the page users live in. Production Lighthouse (desktop) scores between 85 and 94 depending on the run. The server side is now cheap (OPcache, Redis, lighter requests); what is left is what the browser must download and run before the page is usable. Goal: a lighter first load **with no visual or behavioural change**.

## Measure first, the same way every time

- Use **Chrome in an incognito window** (extensions off), log in inside that window, Lighthouse in **Desktop** mode, on the same workbench URL. Run it **3 times and take the median**; single runs vary by ±5–10 points.
- Do not use Comet or a profile with extensions: Philippe's 2026-12-03 production run showed three `fonts.googleapis.com` requests (Inter, Roboto, one more, ~1,180 ms) that **nothing in this codebase or Filament loads** (grep confirms). They come from an extension and distort the numbers.
- Locally, `npm run build` then compare `public/build/assets/*` sizes (raw and `gzip -c | wc -c`).

Baseline (2026-12-03, local build):

| Asset | Raw | Gzipped |
|---|---|---|
| `app-*.css` (resources/css/app.css) | 768 KB | 87.5 KB |
| `theme-*.css` (admin panel only) | 740 KB | 76 KB |
| `app-*.js` | 405 KB | 120 KB |
| Filament `rich-editor.js` (loaded on workbench) | — | 175 KB |

Production critical chain on the workbench (2026-12-03): HTML 107 KB / 525 ms → `livewire.min.js` 85 KB → `livewire/update` at 1,542 ms; Filament `support.js` 67 KB → second `livewire/update` at 1,420 ms and `rich-editor.js` 175 KB at 1,248 ms; plus `tables.js`, `schemas.js`, `notifications.js`, `actions.js`, `inter/index.css`.

## Task A: slim `resources/css/app.css` (render-blocking on every user page)

768 KB raw is several times a normal Tailwind build. Likely causes, confirm each by building and diffing:

1. `@source '../../storage/framework/views/*.php'` and `@source '../../app/**/*.php'` scan **every compiled view and PHP class, including the Filament admin panel** (`app/Filament/**`, admin compiled views). User pages then ship classes only the admin uses. The admin panel has its own theme (`resources/css/filament/admin/theme.css`), so the user bundle should not need them. Narrow the sources to what user pages render (user Livewire components, `resources/views/**` except admin-only views, the app classes that emit classes into user pages, e.g. `app/Forms/**`, `app/Livewire/**`). Do not drop a source until you have checked nothing user-facing builds classes from it (grep for class strings in PHP).
2. `@import` of **all** Filament CSS (`support`, `schemas`, `actions`, `forms`, `tables`) on every page. Keep what user pages use (forms are the public form substrate; check which pages use Filament tables/actions before removing any).
3. Anything else you find with a size breakdown.

Constraints: `.ai/rules/css.md`, `.ai/rules/dashboard-partials-recipe-workbench.md`, `.ai/rules/views.md`. `RecipeWorkbenchDesignPolishTest` pins some token strings. Fonts are self-hosted at the top of `shared/soapkraft.css`; keep them.

Done when: `app-*.css` is clearly smaller (report raw and gzipped before/after), and **screenshots before/after are identical** on: workbench (each tab: Formula, Sizes & packaging, Costing, Composition & labeling, Instructions & media, Product sheet), ingredients list and editor, packaging, Production Bench (calendar, production detail, inventory, purchasing), account/settings, the public pages and guest calculator, a formula print sheet, and the admin panel (which must be untouched).

## Task B: do not load the rich editor until it is used

`rich-editor.js` (175 KB) loads on every workbench open although it is only needed on the Instructions & media tab. Find why it loads eagerly (the editor is probably rendered in a hidden tab, so Filament's lazy component loading fires at page start). Make it load when the tab is first opened, or render that tab's editor lazily. Check the same for `tables.js`/`actions.js` on the workbench if they are unused there.

Constraints: the Instructions tab autosaves (`resources/js/recipe-content-autosave.js`, `.ai/rules/js-recipe-workbench.md`); unsaved-content guards must keep working. Done when: the workbench start no longer downloads `rich-editor.js`, the Instructions tab still loads, edits, autosaves and guards as before (tests + a manual check).

## Task C (measure, then propose before changing): the two Livewire calls at page start

On open, the workbench sends `beginEditing` and a first `previewCalculation`; both sit in the critical chain (~1.4–1.5 s on production). The page already has the saved formula; check whether the first preview result can be included in the initial page payload (rendered by the server at mount) so the browser does not ask for it again, and whether `beginEditing` can wait until after first paint without weakening the editing lease rules (`.ai/rules/services.md` "A window may extend its own lapsed lease", `.ai/rules/js-recipe-workbench.md`). **Propose to Philippe before changing either.**

## Constraints for all tasks

- No visual or behaviour change. If a saving needs one, stop and ask Philippe.
- Read `.ai/rules/index.md` and every matching rule before editing; update rules for anything new.
- Tests: `LANG=en_US.UTF-8 php artisan test --compact <files>`, narrow set first; JS client tests in `tests/Unit/*.mjs` and the `*ClientTest.php` files. Ask Philippe to run the full suite.
- Commit only when Philippe asks.
- **Uncommitted work from Claude is in the tree** (print popup fix): `resources/css/app.css` (one rule at the end, `html body[data-print-page]`), `resources/views/layouts/print.blade.php`, `resources/js/print-popup.js`, `resources/js/list-output-download.js`, `resources/js/recipe-workbench/outputs.js`, `tests/Feature/RecipeWorkbenchOutputCaptureTest.php`, `tests/Unit/list-output-download.test.mjs`, `.ai/rules/views.md`. Ask Philippe whether it has been committed; do not revert or rewrite it. If it is still uncommitted when you edit `app.css`, keep that rule.

## What Claude will check in review

- Before/after sizes and median Lighthouse scores for each task.
- Screenshot pairs show no visual change, admin panel untouched.
- The rich editor still works, autosaves and guards on the Instructions tab.
- No editing-lease or revision rule weakened if Task C goes ahead.
