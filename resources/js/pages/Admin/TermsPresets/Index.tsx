import { router, useForm } from '@inertiajs/react';
import { KeyRound, Link2, Sparkles } from 'lucide-react';
import { useMemo, useState } from 'react';

import {
    assign as assignPreset,
    destroy as destroyPreset,
    index as termsPresetsIndex,
    store as storePreset,
    update as updatePreset,
} from '@/actions/App/Http/Controllers/Admin/TermsPresetController';
import { ConfirmDialog } from '@/components/confirm-dialog';
import InputError from '@/components/input-error';
import { MembersTerms } from '@/components/members-terms';
import { PagePanel } from '@/components/page-panel';
import { SeoHead } from '@/components/seo-head';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import NovelEditor from '@/components/ui/editor/novel-editor';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { TermsPreset } from '@/lib/terms-presets';
import { describeRule, hasRule, suggestTermsPreset } from '@/lib/terms-presets';

type PresetRow = TermsPreset & { variants_count: number };

type VariantRow = {
    id: number;
    name: string;
    validity_months: number | null;
    product_title: string;
    product_has_members_details: boolean;
    terms_preset_id: number | null;
    has_own_terms: boolean;
};

type Props = {
    presets: PresetRow[];
    variants: VariantRow[];
    /** Set by `?edit={id}`, from a variant form's "Edit preset" link. */
    editPresetId: number | null;
};

const emptyForm = {
    name: '',
    body: '',
    match_validity_months: '',
    match_name_contains: '',
};

function formFor(preset: TermsPreset): typeof emptyForm {
    return {
        name: preset.name,
        body: preset.body,
        match_validity_months: preset.match_validity_months?.toString() ?? '',
        match_name_contains: preset.match_name_contains ?? '',
    };
}

export default function TermsPresetsIndex({
    presets,
    variants,
    editPresetId,
}: Props) {
    // A variant form's "Edit preset" link opens that preset straight away.
    const linkedPreset =
        presets.find((preset) => preset.id === editPresetId) ?? null;

    const [isFormOpen, setIsFormOpen] = useState(linkedPreset !== null);
    const [editingPreset, setEditingPreset] = useState<PresetRow | null>(
        linkedPreset,
    );
    const [presetToDelete, setPresetToDelete] = useState<PresetRow | null>(
        null,
    );
    const [presetToApply, setPresetToApply] = useState<PresetRow | null>(null);

    const { data, setData, post, put, processing, errors, clearErrors } =
        useForm(linkedPreset ? formFor(linkedPreset) : emptyForm);

    const openCreate = () => {
        setData(emptyForm);
        clearErrors();
        setEditingPreset(null);
        setIsFormOpen(true);
    };

    const openEdit = (preset: PresetRow) => {
        clearErrors();
        setData(formFor(preset));
        setEditingPreset(preset);
        setIsFormOpen(true);
    };

    const closeForm = () => {
        setIsFormOpen(false);
        setEditingPreset(null);
        setData(emptyForm);
    };

    const handleSubmit = (event: React.FormEvent) => {
        event.preventDefault();

        const options = { preserveScroll: true, onSuccess: closeForm };

        if (editingPreset) {
            put(updatePreset.url(editingPreset.id), options);
        } else {
            post(storePreset.url(), options);
        }
    };

    return (
        <>
            <SeoHead title="Terms presets" />

            <PagePanel
                title="Terms presets"
                description="Members-only terms you write once and use on many variants. Editing a preset updates every variant that uses it. A rule lets new variants, typed in or imported, pick a preset up on their own."
                variant="transparent"
                actions={
                    <Button onClick={openCreate} className="w-fit">
                        New preset
                    </Button>
                }
            >
                {presets.length === 0 ? (
                    <div className="flex flex-col items-center rounded-xl border border-dashed bg-card p-12 text-center shadow-sm">
                        <div className="flex size-12 items-center justify-center rounded-full bg-muted text-muted-foreground">
                            <KeyRound className="size-5" />
                        </div>
                        <h2 className="mt-4 text-lg font-semibold">
                            No terms presets yet
                        </h2>
                        <p className="mt-1 max-w-sm text-sm text-muted-foreground">
                            Save the warranty or delivery terms you keep
                            retyping, such as “Warranty covers the full 30
                            days.”
                        </p>
                        <Button onClick={openCreate} className="mt-6">
                            New preset
                        </Button>
                    </div>
                ) : (
                    <div className="flex flex-col gap-4">
                        {presets.map((preset) => (
                            <PresetCard
                                key={preset.id}
                                preset={preset}
                                onEdit={() => openEdit(preset)}
                                onApply={() => setPresetToApply(preset)}
                                onDelete={() => setPresetToDelete(preset)}
                            />
                        ))}
                    </div>
                )}
            </PagePanel>

            <Dialog
                open={isFormOpen}
                onOpenChange={(isOpen) => {
                    if (!isOpen) {
                        closeForm();
                    }
                }}
            >
                <DialogContent className="max-h-[calc(100dvh-2rem)] overflow-y-auto sm:max-w-2xl">
                    <form onSubmit={handleSubmit} className="grid gap-4">
                        <DialogHeader>
                            <DialogTitle>
                                {editingPreset ? 'Edit preset' : 'New preset'}
                            </DialogTitle>
                            <DialogDescription>
                                {editingPreset &&
                                editingPreset.variants_count > 0
                                    ? `Saving updates the terms on ${editingPreset.variants_count} ${editingPreset.variants_count === 1 ? 'variant' : 'variants'}.`
                                    : 'Only signed-in customers see these terms.'}
                            </DialogDescription>
                        </DialogHeader>

                        <div className="grid gap-2">
                            <Label htmlFor="preset_name">Name</Label>
                            <Input
                                id="preset_name"
                                value={data.name}
                                onChange={(event) =>
                                    setData('name', event.target.value)
                                }
                                placeholder="e.g. 30-day full warranty"
                                maxLength={120}
                                required
                            />
                            <p className="text-xs text-muted-foreground">
                                For you only. Customers see the terms, not the
                                name.
                            </p>
                            <InputError message={errors.name} />
                        </div>

                        <div className="grid gap-2">
                            <Label>Terms</Label>
                            <NovelEditor
                                key={editingPreset?.id ?? 'new'}
                                initialValue={data.body}
                                onChange={(html) => setData('body', html)}
                                className="min-h-40"
                                contentClassName="min-h-20"
                            />
                            <InputError message={errors.body} />
                        </div>

                        <fieldset className="grid gap-3 rounded-lg border p-4">
                            <legend className="px-1 text-sm font-medium">
                                Auto-assign rule (optional)
                            </legend>
                            <p className="text-xs text-muted-foreground">
                                A new variant with no terms of its own uses this
                                preset when it matches every part you fill in.
                                Variants of products that have their own
                                members-only details are left alone.
                            </p>
                            <div className="grid gap-4 sm:grid-cols-2">
                                <div className="grid gap-2">
                                    <Label htmlFor="preset_validity">
                                        Validity (months)
                                    </Label>
                                    <Input
                                        id="preset_validity"
                                        type="number"
                                        min="1"
                                        max="120"
                                        step="1"
                                        value={data.match_validity_months}
                                        onChange={(event) =>
                                            setData(
                                                'match_validity_months',
                                                event.target.value,
                                            )
                                        }
                                        placeholder="e.g. 1"
                                    />
                                    <InputError
                                        message={errors.match_validity_months}
                                    />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="preset_keyword">
                                        Variant name contains
                                    </Label>
                                    <Input
                                        id="preset_keyword"
                                        value={data.match_name_contains}
                                        onChange={(event) =>
                                            setData(
                                                'match_name_contains',
                                                event.target.value,
                                            )
                                        }
                                        placeholder="e.g. (Link)"
                                        maxLength={60}
                                    />
                                    <InputError
                                        message={errors.match_name_contains}
                                    />
                                </div>
                            </div>
                        </fieldset>

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={closeForm}
                            >
                                Cancel
                            </Button>
                            <Button type="submit" disabled={processing}>
                                {editingPreset ? 'Save changes' : 'Save preset'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {presetToApply && (
                <ApplyDialog
                    preset={presetToApply}
                    presets={presets}
                    variants={variants}
                    onClose={() => setPresetToApply(null)}
                />
            )}

            {presetToDelete && (
                <ConfirmDialog
                    title="Delete this preset?"
                    description={
                        presetToDelete.variants_count > 0
                            ? `The ${presetToDelete.variants_count} ${presetToDelete.variants_count === 1 ? 'variant' : 'variants'} using “${presetToDelete.name}” keep its text as their own terms, so customers see no change.`
                            : `“${presetToDelete.name}” is not used by any variant.`
                    }
                    onConfirm={() =>
                        router.delete(destroyPreset.url(presetToDelete.id), {
                            preserveScroll: true,
                        })
                    }
                    onOpenChange={() => setPresetToDelete(null)}
                />
            )}
        </>
    );
}

function PresetCard({
    preset,
    onEdit,
    onApply,
    onDelete,
}: {
    preset: PresetRow;
    onEdit: () => void;
    onApply: () => void;
    onDelete: () => void;
}) {
    const rule = describeRule(preset);

    return (
        <article className="rounded-xl border bg-card p-5 shadow-sm">
            <header className="flex flex-wrap items-start gap-3">
                <div className="min-w-0 flex-1">
                    <h2 className="text-base font-semibold">{preset.name}</h2>
                    <div className="mt-1.5 flex flex-wrap items-center gap-2">
                        <Badge
                            variant={
                                preset.variants_count > 0 ? 'info' : 'neutral'
                            }
                        >
                            <Link2 aria-hidden className="size-3" />
                            {preset.variants_count}{' '}
                            {preset.variants_count === 1
                                ? 'variant'
                                : 'variants'}
                        </Badge>
                        {rule ? (
                            <Badge variant="success">
                                <Sparkles aria-hidden className="size-3" />
                                Auto: {rule}
                            </Badge>
                        ) : (
                            <span className="text-xs text-muted-foreground">
                                Assigned by hand only
                            </span>
                        )}
                    </div>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    <Button variant="outline" size="sm" onClick={onApply}>
                        Apply to variants
                    </Button>
                    <Button variant="ghost" size="sm" onClick={onEdit}>
                        Edit
                    </Button>
                    <Button
                        variant="ghost"
                        size="sm"
                        className="text-destructive hover:bg-destructive/10 hover:text-destructive"
                        onClick={onDelete}
                    >
                        Delete
                    </Button>
                </div>
            </header>
            <MembersTerms
                terms={preset.body}
                className="mt-3 mb-0 line-clamp-4 text-sm [&>div>*:first-child]:mt-0 [&>div>*:last-child]:mb-0"
            />
        </article>
    );
}

/**
 * Pick the digital variants a preset should be linked to. Variants already
 * using it are shown but cannot be picked again.
 */
function ApplyDialog({
    preset,
    presets,
    variants,
    onClose,
}: {
    preset: PresetRow;
    presets: PresetRow[];
    variants: VariantRow[];
    onClose: () => void;
}) {
    const [selectedIds, setSelectedIds] = useState<Set<number>>(new Set());
    const [filter, setFilter] = useState('');
    const [processing, setProcessing] = useState(false);

    const presetNames = useMemo(
        () => new Map(presets.map((option) => [option.id, option.name])),
        [presets],
    );

    const query = filter.trim().toLowerCase();
    const visibleVariants = variants.filter(
        (variant) =>
            query === '' ||
            variant.name.toLowerCase().includes(query) ||
            variant.product_title.toLowerCase().includes(query),
    );
    const groups = Object.entries(
        Object.groupBy(visibleVariants, (variant) => variant.product_title),
    );

    // Variants with no terms that this preset's rule would have given them.
    const ruleMatches = hasRule(preset)
        ? variants.filter(
              (variant) =>
                  variant.terms_preset_id === null &&
                  !variant.has_own_terms &&
                  suggestTermsPreset(
                      [preset],
                      variant.name,
                      variant.validity_months,
                      variant.product_has_members_details,
                  ) !== null,
          )
        : [];

    const selected = variants.filter((variant) => selectedIds.has(variant.id));
    const replacesTerms = selected.filter(
        (variant) => variant.has_own_terms || variant.terms_preset_id !== null,
    ).length;
    const hidesProductDetails = selected.filter(
        (variant) => variant.product_has_members_details,
    ).length;

    const toggle = (id: number, isChecked: boolean) =>
        setSelectedIds((current) => {
            const next = new Set(current);

            if (isChecked) {
                next.add(id);
            } else {
                next.delete(id);
            }

            return next;
        });

    const submit = () =>
        router.post(
            assignPreset.url(preset.id),
            { variant_ids: [...selectedIds] },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
                onSuccess: onClose,
            },
        );

    const describeTerms = (variant: VariantRow): string => {
        if (variant.terms_preset_id !== null) {
            return `Uses “${presetNames.get(variant.terms_preset_id)}”`;
        }

        if (variant.has_own_terms) {
            return 'Own terms';
        }

        return variant.product_has_members_details
            ? "Shows the product's details"
            : 'No terms';
    };

    return (
        <Dialog open onOpenChange={(isOpen) => !isOpen && onClose()}>
            <DialogContent className="grid max-h-[calc(100dvh-2rem)] grid-rows-[auto_auto_minmax(0,1fr)_auto] gap-4 sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>Apply “{preset.name}”</DialogTitle>
                    <DialogDescription>
                        Each variant you pick is linked to this preset and its
                        current terms are replaced. Only variants of digital
                        products carry members-only terms.
                    </DialogDescription>
                </DialogHeader>

                <div className="flex flex-wrap items-center gap-2">
                    <Input
                        value={filter}
                        onChange={(event) => setFilter(event.target.value)}
                        placeholder="Filter by product or variant"
                        aria-label="Filter variants"
                        className="min-w-48 flex-1"
                    />
                    {ruleMatches.length > 0 && (
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() =>
                                setSelectedIds(
                                    new Set([
                                        ...selectedIds,
                                        ...ruleMatches.map(
                                            (variant) => variant.id,
                                        ),
                                    ]),
                                )
                            }
                        >
                            <Sparkles aria-hidden />
                            Select {ruleMatches.length} rule{' '}
                            {ruleMatches.length === 1 ? 'match' : 'matches'}
                        </Button>
                    )}
                </div>

                <div className="min-h-0 overflow-y-auto overscroll-contain rounded-lg border">
                    {groups.length === 0 ? (
                        <p className="p-6 text-center text-sm text-muted-foreground">
                            No variants match “{filter}”.
                        </p>
                    ) : (
                        groups.map(([productTitle, rows]) => (
                            <fieldset
                                key={productTitle}
                                className="border-b last:border-b-0"
                            >
                                <legend className="sr-only">
                                    {productTitle}
                                </legend>
                                <p
                                    aria-hidden
                                    className="sticky top-0 bg-muted px-4 py-1.5 text-xs font-semibold text-muted-foreground"
                                >
                                    {productTitle}
                                </p>
                                {rows?.map((variant) => {
                                    const isLinked =
                                        variant.terms_preset_id === preset.id;
                                    const checkboxId = `apply-variant-${variant.id}`;

                                    return (
                                        <div
                                            key={variant.id}
                                            className="flex items-center gap-3 px-4 py-2"
                                        >
                                            <Checkbox
                                                id={checkboxId}
                                                checked={
                                                    isLinked ||
                                                    selectedIds.has(variant.id)
                                                }
                                                disabled={isLinked}
                                                onCheckedChange={(checked) =>
                                                    toggle(
                                                        variant.id,
                                                        checked === true,
                                                    )
                                                }
                                            />
                                            <Label
                                                htmlFor={checkboxId}
                                                className="min-w-0 flex-1 font-normal"
                                            >
                                                <span className="block truncate">
                                                    {variant.name}
                                                </span>
                                                <span className="block text-xs text-muted-foreground">
                                                    {variant.validity_months !==
                                                        null &&
                                                        `${variant.validity_months} mo · `}
                                                    {isLinked
                                                        ? 'Already uses this preset'
                                                        : describeTerms(
                                                              variant,
                                                          )}
                                                </span>
                                            </Label>
                                        </div>
                                    );
                                })}
                            </fieldset>
                        ))
                    )}
                </div>

                <DialogFooter className="items-center gap-3 sm:justify-between">
                    <p
                        className="text-xs text-muted-foreground"
                        aria-live="polite"
                    >
                        {selected.length === 0
                            ? 'Pick at least one variant.'
                            : [
                                  `${selected.length} selected.`,
                                  replacesTerms > 0 &&
                                      `${replacesTerms} ${replacesTerms === 1 ? 'has' : 'have'} terms that will be replaced.`,
                                  hidesProductDetails > 0 &&
                                      `${hidesProductDetails} will show these terms instead of the product's own details.`,
                              ]
                                  .filter(Boolean)
                                  .join(' ')}
                    </p>
                    <div className="flex gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="button"
                            disabled={selected.length === 0 || processing}
                            onClick={submit}
                        >
                            Apply to {selected.length}{' '}
                            {selected.length === 1 ? 'variant' : 'variants'}
                        </Button>
                    </div>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

TermsPresetsIndex.layout = {
    breadcrumbs: [{ title: 'Terms presets', href: termsPresetsIndex().url }],
};
