export type TermsPreset = {
    id: number;
    name: string;
    body: string;
    match_validity_months: number | null;
    match_name_contains: string | null;
};

export function hasRule(preset: TermsPreset): boolean {
    return (
        preset.match_validity_months !== null || !!preset.match_name_contains
    );
}

/** A short description of a preset's rule, such as "12 months · “(Link)”". */
export function describeRule(preset: TermsPreset): string | null {
    const parts = [
        preset.match_validity_months !== null
            ? `${preset.match_validity_months} ${preset.match_validity_months === 1 ? 'month' : 'months'}`
            : null,
        preset.match_name_contains
            ? `name has “${preset.match_name_contains}”`
            : null,
    ].filter(Boolean);

    return parts.length > 0 ? parts.join(' · ') : null;
}

function matches(
    preset: TermsPreset,
    variantName: string,
    validityMonths: number | null,
): boolean {
    if (!hasRule(preset)) {
        return false;
    }

    if (
        preset.match_validity_months !== null &&
        preset.match_validity_months !== validityMonths
    ) {
        return false;
    }

    return (
        !preset.match_name_contains ||
        variantName
            .toLowerCase()
            .includes(preset.match_name_contains.toLowerCase())
    );
}

/**
 * The preset whose rule fits a variant, as the server picks it for imports
 * (TermsPreset::suggestFor): the rule with more parts wins, then the oldest.
 * A product with its own members-only details gets none, because a variant's
 * terms replace the product's on the storefront.
 */
export function suggestTermsPreset(
    presets: TermsPreset[],
    variantName: string,
    validityMonths: number | null,
    productHasMembersDetails: boolean,
): TermsPreset | null {
    if (productHasMembersDetails || variantName.trim() === '') {
        return null;
    }

    const specificity = (preset: TermsPreset) =>
        (preset.match_validity_months !== null ? 1 : 0) +
        (preset.match_name_contains ? 1 : 0);

    return (
        presets
            .filter((preset) => matches(preset, variantName, validityMonths))
            .sort(
                (a, b) => specificity(b) - specificity(a) || a.id - b.id,
            )[0] ?? null
    );
}
