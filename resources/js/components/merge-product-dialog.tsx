import { router, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import mergeProduct from '@/actions/App/Http/Controllers/Admin/ProductMergeController';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Combobox,
    ComboboxContent,
    ComboboxEmpty,
    ComboboxInput,
    ComboboxItem,
    ComboboxList,
} from '@/components/ui/combobox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export type MergeTarget = { id: number; label: string; type: string };

type MergeableProduct = {
    id: number;
    slug: string;
    title: string;
    type: string;
    variants?: { id: number; name: string; in_stock: boolean }[];
};

/**
 * Moves a duplicate product's variants into another product of the same type
 * under the names the admin gives them, then deletes the duplicate. The server
 * refuses a name the chosen product already uses and says whether that variant
 * is still selling.
 */
export function MergeProductDialog({
    product,
    targets,
    onClose,
}: {
    product: MergeableProduct;
    targets: MergeTarget[] | undefined;
    onClose: () => void;
}) {
    const variants = product.variants ?? [];
    /**
     * The dialog's own element, so the product list opens inside it: the
     * modal dialog blocks clicks on anything rendered outside it.
     */
    const [dialogElement, setDialogElement] = useState<HTMLElement | null>(
        null,
    );

    const form = useForm({
        target_product_id: '',
        variants: variants.map((variant) => ({
            id: variant.id,
            name: variant.name,
        })),
    });

    useEffect(() => {
        if (targets === undefined) {
            router.reload({ only: ['mergeTargets'] });
        }
    }, [targets]);

    const options = (targets ?? []).filter(
        (option) => option.type === product.type && option.id !== product.id,
    );
    const selected =
        options.find(
            (option) => String(option.id) === form.data.target_product_id,
        ) ?? null;
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (event: React.FormEvent) => {
        event.preventDefault();

        form.submit(mergeProduct(product), {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent ref={setDialogElement} className="sm:max-w-lg">
                <form onSubmit={submit} className="space-y-5">
                    <DialogHeader>
                        <DialogTitle>Merge into another product</DialogTitle>
                        <DialogDescription>
                            The variants of &ldquo;{product.title}&rdquo; move
                            to the product you choose, keeping their orders,
                            prices and supplier offers. &ldquo;{product.title}
                            &rdquo; is then deleted with its images, categories
                            and guides.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-2">
                        <Label htmlFor="merge-target">Move variants into</Label>
                        <Combobox
                            items={options}
                            value={selected}
                            onValueChange={(option: MergeTarget | null) =>
                                form.setData(
                                    'target_product_id',
                                    option ? String(option.id) : '',
                                )
                            }
                            itemToStringLabel={(option: MergeTarget) =>
                                option.label
                            }
                            isItemEqualToValue={(
                                a: MergeTarget,
                                b: MergeTarget,
                            ) => a.id === b.id}
                        >
                            <ComboboxInput
                                id="merge-target"
                                className="w-full"
                                placeholder={
                                    targets === undefined
                                        ? 'Loading products...'
                                        : 'Search products...'
                                }
                                showClear={selected !== null}
                            />
                            <ComboboxContent container={dialogElement}>
                                <ComboboxEmpty>
                                    No products found.
                                </ComboboxEmpty>
                                <ComboboxList>
                                    {(option: MergeTarget) => (
                                        <ComboboxItem
                                            key={option.id}
                                            value={option}
                                        >
                                            {option.label}
                                        </ComboboxItem>
                                    )}
                                </ComboboxList>
                            </ComboboxContent>
                        </Combobox>
                        <InputError message={errors.target_product_id} />
                    </div>

                    {form.data.variants.map((variant, index) => (
                        <div key={variant.id} className="grid gap-2">
                            <Label htmlFor={`merge-variant-${variant.id}`}>
                                {form.data.variants.length > 1
                                    ? `Variant name (now “${variants[index]?.name}”)`
                                    : 'Variant name'}
                            </Label>
                            <Input
                                id={`merge-variant-${variant.id}`}
                                value={variant.name}
                                placeholder="e.g. 1 Month, no warranty"
                                onChange={(event) =>
                                    form.setData(
                                        'variants',
                                        form.data.variants.map((item, i) =>
                                            i === index
                                                ? {
                                                      ...item,
                                                      name: event.target.value,
                                                  }
                                                : item,
                                        ),
                                    )
                                }
                            />
                            <InputError
                                message={errors[`variants.${index}.name`]}
                            />
                        </div>
                    ))}
                    <InputError message={errors.variants} />

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            disabled={
                                form.processing ||
                                form.data.target_product_id === ''
                            }
                        >
                            Merge and delete duplicate
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
