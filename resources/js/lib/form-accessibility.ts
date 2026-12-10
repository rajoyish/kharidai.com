/**
 * Focus the first invalid control inside `form` in DOM order so assistive
 * technologies immediately announce its label and linked error description.
 */
export function focusFirstInvalidField(
    form: HTMLFormElement | null,
    errors: Record<string, string | undefined>,
): void {
    if (!form) {
        return;
    }

    const errorKeys = new Set(
        Object.entries(errors)
            .filter(([, message]) => Boolean(message))
            .map(([key]) => key),
    );

    if (errorKeys.size === 0) {
        return;
    }

    const controls = form.querySelectorAll<HTMLElement>(
        'input, select, textarea, [role="radiogroup"]',
    );

    for (const control of controls) {
        const key = control.getAttribute('name') || control.id;

        if (key && errorKeys.has(key)) {
            if (control.getAttribute('role') === 'radiogroup') {
                const focusable = control.querySelector<HTMLElement>(
                    '[role="radio"][tabindex="0"], [role="radio"], input[type="radio"]',
                );
                (focusable ?? control).focus();
            } else {
                control.focus();
            }

            return;
        }
    }
}

/**
 * Summarize form validation errors into a concise message for a polite live
 * region so submission failures are announced cleanly without interrupting.
 */
export function formatErrorAnnouncement(
    errors: Record<string, string | undefined>,
): string {
    const messages = Object.values(errors).filter(
        (message): message is string => Boolean(message),
    );

    if (messages.length === 0) {
        return '';
    }

    if (messages.length === 1) {
        return `Form error: ${messages[0]}`;
    }

    return `${messages.length} form errors found. First error: ${messages[0]}`;
}
