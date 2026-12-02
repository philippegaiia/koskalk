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
The product sheet's formula table and liquid-process steps (x-formula-document.table and .liquid-process, shared with the print views), its packaging plan and its production batches list alternate rows with sk-row-stripe via @class(['sk-row-stripe' => $loop->even]) and no screen dividers, matching the workbench. The shared formula-document tables keep print:divide-y because browsers usually drop background colours when printing; formula section rows carry a --color-field-muted fill and a top rule so they never read as a stripe (owner request 2026-12-02).
