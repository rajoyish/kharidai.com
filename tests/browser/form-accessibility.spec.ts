import { expect, test } from '@playwright/test';

import {
    focusFirstInvalidField,
    formatErrorAnnouncement,
} from '../../resources/js/lib/form-accessibility';

test.describe('form accessibility helpers', () => {
    test('formats a single validation error for polite announcement', () => {
        expect(
            formatErrorAnnouncement({
                recipient_name: 'The recipient name field is required.',
            }),
        ).toBe('Form error: The recipient name field is required.');
    });

    test('summarizes multiple validation errors with the first message', () => {
        expect(
            formatErrorAnnouncement({
                recipient_name: 'The recipient name field is required.',
                city: 'The city field is required.',
                landmark: undefined,
            }),
        ).toBe(
            '2 form errors found. First error: The recipient name field is required.',
        );
    });

    test('returns an empty string when no errors are present', () => {
        expect(formatErrorAnnouncement({})).toBe('');
        expect(formatErrorAnnouncement({ city: undefined })).toBe('');
    });

    test('focuses the first invalid field in DOM order', () => {
        const focused: string[] = [];
        const makeControl = (name: string) => ({
            id: name,
            getAttribute: (attr: string) => (attr === 'name' ? name : null),
            focus: () => focused.push(name),
        });

        const fakeForm = {
            querySelectorAll: () => [
                makeControl('recipient_name'),
                makeControl('primary_contact'),
                makeControl('city'),
            ],
        } as unknown as HTMLFormElement;

        focusFirstInvalidField(fakeForm, {
            city: 'City is required.',
            primary_contact: 'Contact is required.',
        });

        expect(focused).toEqual(['primary_contact']);
    });
});
