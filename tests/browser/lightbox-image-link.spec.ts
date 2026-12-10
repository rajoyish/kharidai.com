import { expect, test } from '@playwright/test';

import {
    LightboxImageAnchor,
    shouldOpenLightboxFromClick,
} from '../../resources/js/components/lightbox-image-link';

test.describe('lightbox image link', () => {
    test('renders an accessible anchor fallback for full-size images', () => {
        const anchor = LightboxImageAnchor({
            alt: 'Product preview',
            ariaLabel: 'View full-size product image',
            className: 'preview-link',
            imageClassName: 'preview-image',
            onClick: () => undefined,
            src: '/storage/products/example.jpg',
        });

        expect(anchor.type).toBe('a');
        expect(anchor.props.href).toBe('/storage/products/example.jpg');
        expect(anchor.props.target).toBe('_blank');
        expect(anchor.props.rel).toBe('noopener noreferrer');
        expect(anchor.props['aria-label']).toBe('View full-size product image');
        expect(anchor.props.className).toContain('preview-link');

        const previewImage = anchor.props.children;

        expect(previewImage.type).toBe('img');
        expect(previewImage.props.alt).toBe('Product preview');
        expect(previewImage.props.className).toBe('preview-image');
        expect(previewImage.props.fetchPriority).toBeUndefined();
    });

    test('forwards fetchPriority and explicit dimensions for LCP hero images', () => {
        const anchor = LightboxImageAnchor({
            alt: 'Product hero',
            ariaLabel: 'View main image for Product',
            src: '/storage/products/hero.jpg',
            loading: 'eager',
            fetchPriority: 'high',
            width: 1200,
            height: 630,
            onClick: () => undefined,
        });

        const previewImage = anchor.props.children;

        expect(previewImage.props.loading).toBe('eager');
        expect(previewImage.props.decoding).toBe('sync');
        expect(previewImage.props.fetchPriority).toBe('high');
        expect(previewImage.props.width).toBe(1200);
        expect(previewImage.props.height).toBe(630);
    });

    test('keeps native link behavior for modified clicks', () => {
        expect(
            shouldOpenLightboxFromClick({
                altKey: false,
                button: 0,
                ctrlKey: false,
                metaKey: false,
                shiftKey: false,
            }),
        ).toBe(true);

        expect(
            shouldOpenLightboxFromClick({
                altKey: false,
                button: 0,
                ctrlKey: true,
                metaKey: false,
                shiftKey: false,
            }),
        ).toBe(false);

        expect(
            shouldOpenLightboxFromClick({
                altKey: false,
                button: 1,
                ctrlKey: false,
                metaKey: false,
                shiftKey: false,
            }),
        ).toBe(false);
    });
});
