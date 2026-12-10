import { expect, test } from '@playwright/test';

import { decodePaginationLabel } from '../../resources/js/components/pagination-links';

test.describe('decodePaginationLabel', () => {
    test('decodes Laravel paginator entity labels to plain text', () => {
        expect(decodePaginationLabel('&laquo; Previous')).toBe('« Previous');
        expect(decodePaginationLabel('Next &raquo;')).toBe('Next »');
        expect(decodePaginationLabel('&lsaquo;')).toBe('‹');
        expect(decodePaginationLabel('&rsaquo;')).toBe('›');
        expect(decodePaginationLabel('&hellip;')).toBe('…');
    });

    test('decodes numeric character references safely', () => {
        expect(decodePaginationLabel('&#171; Prev')).toBe('« Prev');
        expect(decodePaginationLabel('Next &#xbb;')).toBe('Next »');
    });

    test('leaves plain page numbers and unknown tokens untouched', () => {
        expect(decodePaginationLabel('1')).toBe('1');
        expect(decodePaginationLabel('...')).toBe('...');
        expect(decodePaginationLabel('&unknown;')).toBe('&unknown;');
    });
});
