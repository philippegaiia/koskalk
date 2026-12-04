export function registerInstructionsFormMorph(livewire) {
    livewire.hook('morph.updating', ({ el, toEl }) => {
        if (el.matches('#panel-instructions > form') && !el.hasAttribute('x-ignore')) {
            toEl.removeAttribute('x-ignore');
        }
    });
}
