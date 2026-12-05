/**
 * Switches the saved formula page between its sheet and its batches without a
 * reload, and keeps `?tab=batches` in the address so a reload, a GET form or a
 * validation redirect reopens the same tab.
 */
export function createFormulaPageTabs(initialTab, history = window.history, location = window.location) {
    return {
        formulaPageTab: initialTab === 'batches' ? 'batches' : 'sheet',

        showFormulaPageTab(tab) {
            this.formulaPageTab = tab === 'batches' ? 'batches' : 'sheet';

            const url = new URL(location.href);

            if (this.formulaPageTab === 'batches') {
                url.searchParams.set('tab', 'batches');
            } else {
                url.searchParams.delete('tab');
            }

            history.replaceState(history.state, '', url.toString());
        },
    };
}
