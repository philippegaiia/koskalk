---
paths:
  - '{resources/css/app.css,resources/views/livewire/dashboard/partials/recipe-workbench/**}'
  - '{resources/css/app.css,resources/views/livewire/dashboard/partials/recipe-workbench/costing-tab.blade.php}'
---

# Dashboard Partials Recipe Workbench

## Keep formula row spacing in shared CSS
Soap and cosmetic data rows share sk-formula-table-* vertical padding and name/INCI typography in app.css. Keep vertical padding utilities off data-row wrappers and cells, and font-size/leading utilities off name/INCI paragraphs: utilities override component rules even across breakpoints. Horizontal column padding stays in Tailwind; headers/totals/drop zones keep their separate spacing. Preserve 0px mobile handle/action padding and its desktop override. The name uses 17px leading with a 4px gap before the INCI line (mt-1) so the ink above the name matches the ink below the INCI descenders; INCI stays at the 12px text floor — open spacing, not a smaller font, fixes a cramped look. Desktop soap worksheet cells use 7px block padding (5px for the action cell), giving 54px rows: at 3px the 40px amount field filled the row and two-line names read as cramped (owner feedback 2026-12-02).

## Keep catalogue, costing and composition data rows compact
Shared sk-table body cells use 8px top/bottom padding, covering ingredients and packaging without per-table overrides. Both costing grids use 4px vertical padding on body cells with py-1.5 price inputs (42px rows, since costing names are one line), their subtotals keep 8px, and so do the Composition & labeling tables (output-tab, ingredient-list-preview, restrictions-preview) body and total cells (py-2). Keep table headings (py-3) and form-input padding independent.

## Stripe workbench data rows by index
The cured composition, ingredients-as-added, declarations, restrictions and both costing grids alternate rows with `:class="index % 2 === 1 ? 'sk-row-stripe' : ''"` on the x-for row, the same light stripe as .sk-table, under a --color-field-muted header. Do not use nth-child for these rows: the Alpine <template> counts as a child. These tables have no divide-y on the table or tbody: stripes separate rows, as in the worksheet. Each striped table must sit on white (bg-white on its container or tbody); on the card's --color-panel ground the stripe nearly disappears, which made Ingredients as added look different from Cured soap composition (owner report 2026-12-02). Costing grid cells paint their own background, so they use bg-[var(--sk-row-bg,white)] instead of bg-white; totals and subtotals keep their own fill. Costing grids have no divide-y between rows (stripes separate rows, gap-px keeps the column hairlines); the only horizontal rules mark a new phase (row.startsPhase, set in costingFormulaRows) and the subtotal. The phase label shows on the first row of each group and stays sr-only on the rest; its 12.5rem column fits "Fragrance and aromatics" on one line. Card headers put the title and its count or size on one line, with no duplicate eyebrow (owner request 2026-12-02: the costing tab read as too long).

Soap and cosmetic worksheet rows (reaction-core, post-reaction, cosmetic-formula) stripe too: the x-for row binds `'sk-formula-row-stripe': index % 2 === 1`, which paints the .sk-row-stripe tone (panel/surface 50/50; --color-panel alone was too faint on a MacBook Pro) on its direct child divs and on every .sk-formula-table-cell (the % and weight cells are nested in a wrapper, so `> div` alone misses them) (and on the row itself below lg, where the row is the card). The added-row highlight is declared after it at equal specificity and must stay that way so it still wins. These row containers have no divide-y: the stripe alone separates rows (owner decision 2026-12-02), and the vertical column hairlines from each row's gap-px grid stay to anchor the amount columns.

## Keep composition rows single-line
The cured composition table shows the INCI label alone; the Sources column already names the formula ingredients, so do not repeat them as a second line under the label. Sources render as one comma-separated, truncated line with the full list in the title tooltip, keeping the per-source user-owned dot.

## Costing tab Save is the formula Save
Costing autosaves (debounced, on field change). The costing bar's Save button saves the whole formula like the other tabs: `@click="canPublishChanges ? publish() : persistCosting()"`, disabled unless the formula has unsaved changes or a costing autosave failed (then it retries the costing save). Do not bring back an always-active costing-only Save.
