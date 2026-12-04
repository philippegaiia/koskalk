import assert from 'node:assert/strict';
import test from 'node:test';
import { registerInstructionsFormMorph } from '../../resources/js/recipe-workbench/instructions-form.js';

function incomingForm() {
    const attributes = new Set(['x-ignore', 'wire:ignore.self']);

    return {
        attributes,
        removeAttribute: (name) => attributes.delete(name),
    };
}

test('removes x-ignore from an already started Instructions form before Alpine clones it', () => {
    const toEl = incomingForm();
    const el = { matches: (selector) => selector === '#panel-instructions > form', hasAttribute: () => false };

    registerInstructionsFormMorph({
        hook(name, update) {
            assert.equal(name, 'morph.updating');
            update({ el, toEl });
        },
    });

    assert.deepEqual([...toEl.attributes], ['wire:ignore.self']);
});

test('preserves x-ignore before the first Instructions visit and on other forms', () => {
    for (const [matchesInstructionsForm, isIgnored] of [[true, true], [false, false]]) {
        const toEl = incomingForm();
        const el = { matches: () => matchesInstructionsForm, hasAttribute: (name) => isIgnored && name === 'x-ignore' };

        registerInstructionsFormMorph({ hook: (name, update) => update({ el, toEl }) });

        assert.deepEqual([...toEl.attributes], ['x-ignore', 'wire:ignore.self']);
    }
});
