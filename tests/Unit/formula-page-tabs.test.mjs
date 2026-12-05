import assert from 'node:assert/strict';
import test from 'node:test';

import { createFormulaPageTabs } from '../../resources/js/formula-page-tabs.js';

function fakeHistory() {
    return {
        state: { page: 'formula' },
        urls: [],
        replaceState(state, title, url) {
            this.urls.push(url);
        },
    };
}

test('keeps the open formula page tab in the address without other query changes', () => {
    const history = fakeHistory();
    const tabs = createFormulaPageTabs('sheet', history, { href: 'https://app.test/dashboard/recipes/abc/saved?oil_weight=750' });

    tabs.showFormulaPageTab('batches');

    assert.equal(tabs.formulaPageTab, 'batches');
    assert.equal(history.urls.at(-1), 'https://app.test/dashboard/recipes/abc/saved?oil_weight=750&tab=batches');
});

test('drops the tab parameter when returning to the sheet and ignores unknown tabs', () => {
    const history = fakeHistory();
    const tabs = createFormulaPageTabs('batches', history, { href: 'https://app.test/dashboard/recipes/abc/saved?tab=batches&oil_weight=750' });

    tabs.showFormulaPageTab('sheet');

    assert.equal(tabs.formulaPageTab, 'sheet');
    assert.equal(history.urls.at(-1), 'https://app.test/dashboard/recipes/abc/saved?oil_weight=750');
    assert.equal(createFormulaPageTabs('costing', history, { href: 'https://app.test/' }).formulaPageTab, 'sheet');
});
