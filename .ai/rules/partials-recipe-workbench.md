---
paths:
  - 'resources/views/livewire/dashboard/partials/recipe-workbench/**'
  - resources/views/livewire/dashboard/partials/recipe-workbench/output-actions.blade.php
---

# Partials Recipe Workbench

## Initialize the Instructions form on its first visit
The Instructions form starts with `x-ignore` so Filament does not import the editor on workbench startup. When the tab first opens, remove `x-ignore` and initialize the Alpine subtree after the attribute cleanup. Keep the form mounted across tab switches so autosave and the shared navigation guard retain the draft. Preserve `wire:ignore.self` so Livewire morphs the form fields without resetting the form's Alpine state.

After the live form starts, the `morph.updating` hook removes `x-ignore` from the incoming Instructions form before Alpine clones it. `wire:ignore.self` protects the live form's attributes. Alpine still clones the incoming form, where `x-ignore` would suppress descendant bindings and strip styles such as the media pickers' hidden state during saves.

## Keep the soap ingredient rail row-bounded
At the desktop workbench breakpoint, keep the ingredient selector and soap fatty-acid profile inside the same sticky wrapper. The wrapper is bounded by the formula grid row, so it stops with the formula content. Do not make the ingredient selector independently sticky; the fatty-acid panel will scroll underneath and overlap it.

## Keep the lye and water summary flat
Inside the soap Oils card, render the Lye & water heading beside (desktop) or above (mobile) the compact calculated-value cards. Do not wrap this summary in another sk-card or sk-inset container; preserve the individual value cards for scanability. Each card is one 44px line (label left, value right, in a dl) on an auto-fill grid, because the set grows: one or two alkali cards (dual lye), water, then one card per extra dilution liquid, whose long names truncate with a title. Owner feedback 2026-12-02: two-line cards under a separate heading took too much height for two numbers.

## Keep workbench header actions secondary
Keep saving and save status in each tab's bottom action bar. The shared workbench header contains direct secondary Lock/Unlock and Duplicate controls, with existing saved-product and workspace permission guards; do not restore a second header Save or a metadata-only overflow menu.

## Keep locked formula settings readable
Formula settings must remain expandable in read-only states, including locked formulas. Keep the disclosure outside disabled fieldsets; protect the settings fields and formula editing controls with canWriteRecipe. Show nested compliance details automatically when controls are read-only so their disabled disclosure does not conceal saved settings.

## Keep workbench output labels compact
In the workbench tab row, visible output buttons say only Print and Export (localized), as requested by the owner to leave more space for translated tabs. This is the exception to the general verb-plus-object output label convention. Preserve outline styling, icons, export format menus and active-tab context.

## Keep labeling gap warnings quiet and grouped
Render composition/labeling missing-data warnings together in one neutral bordered review panel with a compact bullet list. Keep every warning visible and accessible; do not return to separate copper-filled badges per ingredient or a saturated panel.
