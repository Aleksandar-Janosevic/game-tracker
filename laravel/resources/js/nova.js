// Loaded by Nova as is (no build step). Nova exposes Vue, LaravelNovaUi and its own components globally.
// Shows the generated password once, after the "Reset password" action.
Nova.booting((app) => {
    const { h, ref, resolveComponent } = Vue;

    app.component('new-password-modal', {
        props: { show: Boolean, data: { type: Object, default: () => ({}) } },
        emits: ['close', 'confirm'],
        setup(props, { emit }) {
            const copied = ref(false);
            const input = ref(null);

            const copy = async () => {
                try {
                    await navigator.clipboard.writeText(props.data.password);
                    copied.value = true;
                } catch {
                    input.value?.select(); // Clipboard blocked: leave it selected for Ctrl+C.
                }
            };

            return () => {
                const button = (label, onClick, variant = 'solid') =>
                    h(LaravelNovaUi.Button, { type: 'button', variant, onClick }, () => label);

                return h(
                    resolveComponent('Modal'),
                    { show: props.show, size: 'md', onCloseViaEscape: () => emit('close') },
                    () =>
                        h('div', { class: 'bg-white dark:bg-gray-800 rounded-lg shadow-lg overflow-hidden' }, [
                            h(resolveComponent('ModalHeader'), () => `New password for ${props.data.name}`),
                            h('div', { class: 'px-8 py-6 space-y-3' }, [
                                h('input', {
                                    ref: input,
                                    readonly: true,
                                    value: props.data.password,
                                    'aria-label': 'New password',
                                    class: 'w-full form-control form-input form-control-bordered font-mono',
                                    onFocus: (event) => event.target.select(),
                                }),
                                h('p', 'Send it to them now. It will not be shown again.'),
                            ]),
                            h(resolveComponent('ModalFooter'), () =>
                                h('div', { class: 'flex items-center ml-auto gap-3' }, [
                                    button(copied.value ? 'Copied' : 'Copy', copy, 'ghost'),
                                    button('Done', () => emit('close')),
                                ]),
                            ),
                        ]),
                );
            };
        },
    });
});
