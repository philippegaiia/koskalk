---
paths:
  - 'app/Http/Controllers/RecipeController.php'
  - 'resources/views/recipes/**'
  - 'resources/js/product-creation-selector.js'
  - 'resources/js/sticky-table-header.js'
---

# Js

## Keep quick and guided product creation paths
The default new-product entry is the searchable Product Type selector. Keep the existing guided family → grouped Product Type flow available at recipes.start.guided. PRODUCT_QUICK_CREATION_ENABLED=false must restore the guided flow globally without changing stored data.

## Use a fixed overlay for page-sticky table headers
Do not move the live thead vertically on each scroll frame; compositor-driven wheel scrolling will outrun that transform and visibly shake. Keep the original header in table layout and show a fixed, aria-hidden clone while its table crosses the viewport top. Synchronize column widths on resize and horizontal position on the table wrapper's own scroll event.

## Stripe product sheet tables on screen, rule them in print
The product sheet's formula table and liquid-process steps (x-formula-document.table and .liquid-process, shared with the print views), and its batch records list alternate rows with sk-row-stripe via @class(['sk-row-stripe' => $loop->even]) and no screen dividers, matching the workbench. The shared formula-document tables keep print:divide-y because browsers usually drop background colours when printing; formula section rows carry a --color-field-muted fill and a top rule so they never read as a stripe (owner request 2026-12-02).

## The formula page has a sheet tab and a batches tab
`recipes.saved` is the saved formula's document page. The Formula sheet tab holds the read-only sheet; the Batches tab holds "Record a batch" and the formula's batch records. Batch size and the product-size cost-per-unit line sit in a side column shared by both tabs, because a batch record uses the scaled quantity. `?tab=batches` opens the Batches tab; every GET form, batch page link, batch delete and rejected batch save must land back on it. Batch records stay available to every plan, Production Bench workspaces included: they suit trials and batches kept out of production and never touch stock. Do not move costing tables or the packaging plan back onto this page; they live in the workbench Costing and Packaging tabs. The workspace-wide list of batch records is `production-batches.index` (sidebar "Batches"); production runs keep their own list in the Production Bench.
