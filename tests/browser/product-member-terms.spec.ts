import { expect, test } from '@playwright/test';

const PRODUCT_WITH_MEMBER_TERMS = 'Playwright Member Terms';
const productPath = '/products/playwright-member-terms';

test('picking a variant never opens the member terms dialog', async ({
    page,
}) => {
    await page.goto(productPath);
    const annualPlan = page.getByRole('radio', { name: 'Annual Plan' });
    const monthlyPlan = page.getByRole('radio', { name: 'Monthly Plan' });
    const dialog = page.getByRole('dialog', { name: 'Members only' });

    await expect(annualPlan).toBeChecked();
    await page.getByText('Monthly Plan', { exact: true }).click();
    await expect(monthlyPlan).toBeChecked();
    await expect(page.getByText('Standard product warranty')).toBeVisible();

    // Radix moves focus a tick after keydown and only selects if the arrow is
    // still held then, as it is for a real keystroke; `press()` releases it
    // instantly.
    await monthlyPlan.focus();
    await page.keyboard.down('ArrowUp');
    await expect(annualPlan).toBeChecked();
    await page.keyboard.up('ArrowUp');
    await annualPlan.press('Space');
    await expect(page.getByText('Annual plan warranty')).toBeVisible();

    await expect(dialog).toBeHidden();
});

test('opens each variant terms from its own View terms button', async ({
    page,
}) => {
    await page.goto(productPath);
    const dialog = page.getByRole('dialog', { name: 'Members only' });
    const viewMonthlyTerms = page.getByRole('button', {
        name: 'View terms for Monthly Plan',
    });

    await viewMonthlyTerms.click();
    await expect(dialog.getByText('Standard product warranty')).toBeVisible();
    await expect(dialog.getByText(PRODUCT_WITH_MEMBER_TERMS)).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(viewMonthlyTerms).toBeFocused();
    await expect(
        page.getByRole('radio', { name: 'Annual Plan' }),
    ).toBeChecked();

    await page
        .getByRole('button', { name: 'View terms for Annual Plan' })
        .click();
    await expect(dialog.getByText('Annual plan warranty')).toBeVisible();
    await expect(
        dialog.getByText('Annual Plan', { exact: true }),
    ).toBeVisible();
    await dialog.getByRole('button', { name: 'Done' }).click();

    await page.getByRole('button', { name: 'Read before you buy' }).click();
    await expect(dialog.getByText('Annual plan warranty')).toBeVisible();
});

test.describe('on mobile', () => {
    test.use({ hasTouch: true, viewport: { width: 390, height: 844 } });

    test('tapping a variant selects it without opening the dialog', async ({
        page,
    }) => {
        await page.goto(productPath);
        await page.getByText('Monthly Plan', { exact: true }).tap();

        await expect(
            page.getByRole('radio', { name: 'Monthly Plan' }),
        ).toBeChecked();
        await expect(
            page.getByRole('dialog', { name: 'Members only' }),
        ).toBeHidden();
    });
});

test.describe('as a guest', () => {
    test.use({ storageState: { cookies: [], origins: [] } });

    test('keeps member terms and their shortcuts out of the page', async ({
        page,
    }) => {
        await page.goto(productPath);
        await expect(
            page.getByRole('heading', { name: PRODUCT_WITH_MEMBER_TERMS }),
        ).toBeVisible();
        await expect(page.getByText('Members only')).toHaveCount(0);
        await expect(
            page.getByRole('button', { name: 'Read before you buy' }),
        ).toHaveCount(0);
        await expect(
            page.getByRole('button', { name: /View terms/ }),
        ).toHaveCount(0);
    });
});
