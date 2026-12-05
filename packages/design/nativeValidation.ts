type Control = HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement;
type Translate = (key: string, values: Record<string, string>) => string;

const states = [
    'valueMissing',
    'typeMismatch',
    'patternMismatch',
    'tooShort',
    'tooLong',
    'rangeUnderflow',
    'rangeOverflow',
    'stepMismatch',
    'badInput',
] as const;

function isControl(target: EventTarget | null): target is Control {
    return (
        target instanceof HTMLInputElement ||
        target instanceof HTMLSelectElement ||
        target instanceof HTMLTextAreaElement
    );
}

function limit(control: Control, state: (typeof states)[number]) {
    switch (state) {
        case 'tooShort':
            return control.getAttribute('minlength');
        case 'tooLong':
            return control.getAttribute('maxlength');
        case 'rangeUnderflow':
            return control.getAttribute('min');
        case 'rangeOverflow':
            return control.getAttribute('max');
        case 'stepMismatch':
            return control.getAttribute('step') || '1';
        default:
            return null;
    }
}

export function installNativeValidation(translate: Translate) {
    const localized = new WeakSet<Control>();

    function clear(control: Control) {
        if (localized.delete(control)) control.setCustomValidity('');
    }

    function localize(control: Control) {
        clear(control);
        if (!control.willValidate || control.validity.customError) return;

        const state = states.find((key) => control.validity[key]);
        if (!state) return;

        const key =
            control.getAttribute(`data-validation-${state.toLowerCase()}`) ??
            `validation.${state}`;
        control.setCustomValidity(
            translate(key, { limit: limit(control, state) ?? '' }),
        );
        localized.add(control);
    }

    function changed({ target }: Event) {
        if (!isControl(target)) return;
        clear(target);
        if (!target.form) return;
        // Editing one field can change another field's constraints.
        for (const field of target.form.elements) {
            if (isControl(field)) clear(field);
        }
    }

    // Invalid events do not bubble, and run before the browser shows its message.
    document.addEventListener(
        'invalid',
        ({ target }) => {
            if (isControl(target)) localize(target);
        },
        true,
    );
    document.addEventListener('input', changed, true);
    document.addEventListener('change', changed, true);

    return function refresh() {
        for (const control of document.querySelectorAll(
            'input, select, textarea',
        )) {
            if (isControl(control) && localized.has(control)) localize(control);
        }
    };
}
