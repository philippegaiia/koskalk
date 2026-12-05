---
paths:
  - 'resources/views/**'
---

# Views

## Reference URLs via named routes with route()
Generate all URLs and redirects from named routes with route('name', $params); use redirect()->route(...) for redirects and {{ route('name') }} in Blade; do not use url('/path') or action([...]).

## Keep marketing and learning content in the CMS
The CMS at soapkraft.com (WordPress or Ghost) owns the homepage, blog, training, and main end-user documentation. Laravel remains at app.soapkraft.com and owns the application UI, the free soap calculator without registration, concise contextual help, and visible safety/compliance warnings. Link to the CMS for deeper material instead of duplicating it in the application.

## Alpine event names must not begin with a Blade directive name
Blade compiles any `@word` it has registered, before Alpine ever sees it. `@production-row-actions-opened.window="..."` compiles as Laravel's `@production` environment directive, so the view fails with "syntax error, unexpected end of file, expecting elseif/else/endif". Prefix the event instead (`@bench-production-row-actions-opened`); `@formula-...`, `@click`, `@scroll`, `@resize` and `@keydown` are safe because those words are not directives.

## Alpine methods read their component root from init()
Inside a method called from an event expression, Alpine resolves `this.$el` to the element the event fired on (a menu item or button), not the `x-data` root, so `this.$el.dataset` silently returns undefined. Components that keep configuration in data attributes on their root must store the root in `init()` and read it from there; `$root` is not safe when a nested `x-data` sits between. The app shell also loads `@livewireScripts` explicitly, because Livewire (and its bundled Alpine) is only auto-injected on pages that render a Livewire component.

## Print and export buttons share one look
Every print or export control is an outline button with a leading icon and a visible label: `class="sk-btn sk-btn-outline min-h-11 gap-2 whitespace-nowrap"`, `<x-action-icon name="printer" />` for anything that opens a printable document, `<x-action-icon name="download" />` for anything that produces a file, and a trailing `<x-action-icon name="chevron-down" />` only when a format menu opens. Labels are verb + object ("Print sheet", "Export costing"); on a list page that holds a single kind of record (ingredients, packaging) the bare verb "Export" is enough. Do not use icon-only buttons or a filled primary button for outputs; they sit beside the page's real primary action. Keep plain `<button>`/`<a>` markup rather than a Blade component, because `:`-prefixed Alpine bindings on a component tag are evaluated as PHP. OutputActionStyleTest enforces this.

## Recorded batch tables
On the recipe-bench batch page (`production-batches/show`), ingredient and packaging rows are vertically centred (`align-middle`), have no row dividers, sit on a white tbody and stripe with `sk-row-stripe` on even rows. Ingredient rows use 8px vertical padding with a compact lot input; the phase name shows on the first row of each phase (later rows keep it as `sr-only`) and a phase change adds a top border.
Recorded batch ingredients (screen and print) follow `RecipeWorkbenchPhaseBlueprints::costingPhaseOrder()` (oils, alkali, implicit water, alkali solution liquids, dilution/neutralization, additions, fragrance, final dilution) through the `ProductionBatch::ingredients()` relation, never alphabetical phase keys; unknown (cosmetic) phases follow in recorded order. The printout starts each phase with a phase name row.

## Costing printout precision and order
The costing document (`components/formula-document/costing`) prints percentages, quantities, line costs and totals at 2 decimals (`NumberLocale::formatDecimal`) like the workbench screen; prices per kg and packaging unit costs use 2–4 adaptive decimals. Rows come from `RecipeVersionCostPreviewBuilder`, which orders them by `RecipeWorkbenchPhaseBlueprints::costingPhaseOrder()` so alkali and water follow the oils.

## Print pages never paint unstyled
Print popups receive their sheet through document.write, which can paint before the stylesheet loads. layouts/print.blade.php keeps body[data-print-page] hidden (with a 3s CSS fallback) until app.css reveals it, and tints the screen background so the gap before the body parses is not white. The waiting popup uses showPrintPreparing (resources/js/print-popup.js) for a centred, styled status message. Keep both when adding a print flow.

## Sortable table headers show arrows
Sortable list columns render through `<x-table-sort-header field="…" :label="…" :sort-field="$sortField" :sort-direction="$sortDirection" />`, which calls the component's `sortBy($field)`, sets `aria-sort` on the th, and shows a heroicon arrow up or down on the active column and a faint up-down chevron on the others. Do not print Asc/Desc words next to the label (owner request 2026-12-04: it did not look polished). Used by the ingredients, packaging and batches lists.
