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
    const localized = new WeakMap<Control, string>();

    function clear(control: Control) {
        // Barred controls hide their validationMessage until enabled again.
        if (!control.willValidate) return;
        const message = localized.get(control);
        if (message === undefined) return;
        localized.delete(control);
        if (control.validationMessage === message)
            control.setCustomValidity('');
    }

    function localize(control: Control) {
        clear(control);
        if (!control.willValidate || control.validity.customError) return;

        const state = states.find((key) => control.validity[key]);
        if (!state) return;

        const key =
            control.getAttribute(`data-validation-${state.toLowerCase()}`) ??
            `validation.${state}`;
        const message = translate(key, { limit: limit(control, state) ?? '' });
        control.setCustomValidity(message);
        localized.set(control, message);
    }

    function clearForm(form: HTMLFormElement | null) {
        if (!form) return;
        for (const field of form.elements) {
            if (isControl(field)) clear(field);
        }
    }

    function changed({ target }: Event) {
        if (!isControl(target)) return;
        clear(target);
        // Editing one field can change another field's constraints.
        clearForm(target.form);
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
    document.addEventListener(
        'reset',
        ({ target }) => {
            if (target instanceof HTMLFormElement) clearForm(target);
        },
        true,
    );
    // A click on a submitter runs before the browser's interactive validation.
    document.addEventListener(
        'click',
        ({ target }) => {
            const submitter =
                target instanceof Element
                    ? target.closest('button, input')
                    : null;
            if (
                (submitter instanceof HTMLButtonElement &&
                    submitter.type === 'submit') ||
                (submitter instanceof HTMLInputElement &&
                    ['submit', 'image'].includes(submitter.type))
            )
                clearForm(submitter.form);
        },
        true,
    );

    // Vue can patch constraints without generating an input or change event.
    new MutationObserver((records) => {
        for (const { target } of records) {
            if (isControl(target)) clear(target);
            if (target instanceof HTMLFieldSetElement) clearForm(target.form);
        }
    }).observe(document, {
        subtree: true,
        attributeFilter: [
            'checked',
            'disabled',
            'form',
            'max',
            'maxlength',
            'min',
            'minlength',
            'multiple',
            'name',
            'pattern',
            'readonly',
            'required',
            'step',
            'type',
            'value',
        ],
    });

    return function refresh() {
        for (const control of document.querySelectorAll(
            'input, select, textarea',
        )) {
            if (isControl(control) && localized.has(control)) localize(control);
        }
    };
}
