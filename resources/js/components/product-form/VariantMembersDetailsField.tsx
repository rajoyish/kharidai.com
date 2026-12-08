import { CornerDownRight, Link2, Pencil, Sparkles } from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';

import { edit as editProduct } from '@/actions/App/Http/Controllers/Admin/ProductController';
import { index as termsPresetsIndex } from '@/actions/App/Http/Controllers/Admin/TermsPresetController';
import { MembersTerms } from '@/components/members-terms';
import { Button } from '@/components/ui/button';
import NovelEditor from '@/components/ui/editor/novel-editor';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectSeparator,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import type { TermsPreset } from '@/lib/terms-presets';
import { describeRule } from '@/lib/terms-presets';

const CUSTOM = 'custom';

/** The id of the product form's members-only field, to link straight to it. */
export const PRODUCT_MEMBERS_DETAILS_ANCHOR = 'members-details';

type VariantMembersDetailsFieldProps = {
    value: string;
    onChange: (html: string) => void;
    presets: TermsPreset[];
    presetId: number | null;
    onPresetChange: (presetId: number | null) => void;
    /** The product, for the link to its own members-only details. */
    productSlug: string;
    /** What a variant with no terms of its own shows: the product's details. */
    productMembersDetails: string | null;
    /** Set when the chosen preset was picked by its rule, not by the admin. */
    suggested?: boolean;
    error?: string;
};

/** Whether editor HTML holds anything a reader would see. */
function hasText(html: string): boolean {
    return (
        /<img/i.test(html) ||
        html
            .replace(/<[^>]*>/g, '')
            .replace(/&nbsp;|\s/g, '')
            .trim() !== ''
    );
}

/**
 * Members-only details for one variant of a digital product: either a linked
 * terms preset, which follows every later edit of the preset, or text written
 * for this variant alone. Left empty, the variant shows the product's own
 * members-only details, which are edited on the product.
 */
export function VariantMembersDetailsField({
    value,
    onChange,
    presets,
    presetId,
    onPresetChange,
    productSlug,
    productMembersDetails,
    suggested = false,
    error,
}: VariantMembersDetailsFieldProps) {
    // The editor reads its content once, so it is remounted to show text
    // carried over from a preset or the product.
    const [editorKey, setEditorKey] = useState(0);
    const preset = presets.find((option) => option.id === presetId) ?? null;
    const showsProductDetails =
        preset === null && !hasText(value) && productMembersDetails !== null;

    /** Unlink and start this variant's own terms from the given text. */
    const writeOwnTerms = (startingText: string) => {
        onChange(startingText);
        setEditorKey((key) => key + 1);
        onPresetChange(null);
    };

    const choose = (choice: string) => {
        if (choice !== CUSTOM) {
            onPresetChange(Number(choice));

            return;
        }

        // Start the custom text from the preset, the usual reason to override.
        if (preset) {
            writeOwnTerms(preset.body);

            return;
        }

        onPresetChange(null);
    };

    const productDetailsUrl = `${editProduct.url(productSlug)}#${PRODUCT_MEMBERS_DETAILS_ANCHOR}`;

    return (
        <div className="grid gap-2">
            <Label htmlFor="terms_preset">Members-only details</Label>
            <p className="text-sm text-muted-foreground">
                Shown to signed-in customers when they pick this variant. Use a{' '}
                <a
                    href={termsPresetsIndex.url()}
                    target="_blank"
                    rel="noreferrer"
                    className="font-medium text-primary-text underline-offset-4 hover:underline"
                >
                    terms preset
                </a>{' '}
                to keep wording in one place, or write terms for this variant
                only. Leave them empty to show the product&apos;s members-only
                details instead.
            </p>

            <Select
                value={presetId === null ? CUSTOM : String(presetId)}
                onValueChange={choose}
            >
                <SelectTrigger id="terms_preset" className="w-full sm:w-96">
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem value={CUSTOM}>
                        Write terms for this variant
                    </SelectItem>
                    {presets.length > 0 && <SelectSeparator />}
                    {presets.map((option) => (
                        <SelectItem key={option.id} value={String(option.id)}>
                            {option.name}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>

            {preset ? (
                <TermsSource
                    icon={
                        suggested ? (
                            <Sparkles
                                aria-hidden
                                className="size-3.5 text-primary-text"
                            />
                        ) : (
                            <Link2 aria-hidden className="size-3.5" />
                        )
                    }
                    label={
                        suggested
                            ? `Picked by its rule (${describeRule(preset)}). Editing the preset updates every variant that uses it.`
                            : 'From a preset. Editing the preset updates every variant that uses it.'
                    }
                    terms={preset.body}
                    actions={
                        <>
                            <Button variant="outline" size="sm" asChild>
                                <a
                                    href={termsPresetsIndex.url({
                                        query: { edit: preset.id },
                                    })}
                                    target="_blank"
                                    rel="noreferrer"
                                >
                                    <Pencil aria-hidden />
                                    Edit preset
                                </a>
                            </Button>
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                onClick={() => writeOwnTerms(preset.body)}
                            >
                                <CornerDownRight aria-hidden />
                                Customize for this variant
                            </Button>
                        </>
                    }
                />
            ) : (
                <>
                    {showsProductDetails && (
                        <TermsSource
                            icon={
                                <CornerDownRight
                                    aria-hidden
                                    className="size-3.5"
                                />
                            }
                            label="Customers see the product's members-only details, because this variant has none of its own."
                            terms={productMembersDetails}
                            actions={
                                <>
                                    <Button variant="outline" size="sm" asChild>
                                        <a
                                            href={productDetailsUrl}
                                            target="_blank"
                                            rel="noreferrer"
                                        >
                                            <Pencil aria-hidden />
                                            Edit on product
                                        </a>
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        onClick={() =>
                                            writeOwnTerms(productMembersDetails)
                                        }
                                    >
                                        <CornerDownRight aria-hidden />
                                        Override for this variant
                                    </Button>
                                </>
                            }
                        />
                    )}
                    <NovelEditor
                        key={editorKey}
                        initialValue={value}
                        onChange={onChange}
                        className="min-h-50"
                        contentClassName="min-h-25"
                    />
                    {showsProductDetails && (
                        <p className="text-xs text-muted-foreground">
                            Anything you write here replaces the product&apos;s
                            details for this variant only.
                        </p>
                    )}
                </>
            )}

            {error && (
                <div className="text-sm font-medium text-destructive">
                    {error}
                </div>
            )}
        </div>
    );
}

/**
 * A read-only view of terms that come from somewhere else (a preset or the
 * product), with the ways to change them.
 */
function TermsSource({
    icon,
    label,
    terms,
    actions,
}: {
    icon: ReactNode;
    label: string;
    terms: string;
    actions: ReactNode;
}) {
    return (
        <div className="rounded-lg border bg-muted/40">
            <div className="flex flex-wrap items-center justify-between gap-2 border-b px-4 py-2">
                <p className="flex min-w-0 flex-1 items-center gap-2 text-xs text-muted-foreground">
                    <span className="shrink-0">{icon}</span>
                    {label}
                </p>
                <div className="flex flex-wrap gap-1">{actions}</div>
            </div>
            <MembersTerms
                terms={terms}
                className="max-h-72 overflow-y-auto px-4 py-1 text-sm prose-headings:mt-3 prose-headings:mb-2 prose-h2:text-base"
            />
        </div>
    );
}
