import { router, useForm } from '@inertiajs/react';
import { Pin, PinOff, Trash2 } from 'lucide-react';
import { useState } from 'react';
import {
    destroy as destroyOffer,
    pin as pinOffer,
    store as storeOffer,
    unpin as unpinOffer,
    update as updateOffer,
} from '@/actions/App/Http/Controllers/Admin/SupplierOfferController';
import { ConfirmDialog } from '@/components/confirm-dialog';
import { COMPACT_TABLE } from '@/components/procurement/compact-table';
import { FormField } from '@/components/procurement/form-field';
import type { SupplierSummary } from '@/components/procurement/supplier-form-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatCredits } from '@/lib/wallet-credits';

export type SupplierOffer = {
    id: number;
    supplier_id: number;
    supplier_name: string;
    supplier_item_name: string;
    cost_credits: string;
    in_stock: boolean;
    is_pinned: boolean;
    is_active: boolean;
    last_seen_at: string | null;
};

/**
 * Every supplier's offer for one variant, side by side. The variant buys from
 * the cheapest one in stock unless an offer is pinned. Changing an offer never
 * changes the selling price: reprice with the calculator.
 */
export function SupplierOffersCard({
    productSlug,
    variantId,
    offers,
    suppliers,
}: {
    productSlug: string;
    variantId: number;
    offers: SupplierOffer[];
    suppliers: SupplierSummary[];
}) {
    const route = { product: productSlug, variant: variantId };
    const [offerToRemove, setOfferToRemove] = useState<SupplierOffer | null>(
        null,
    );
    const hasPin = offers.some((offer) => offer.is_pinned);

    const addForm = useForm({
        supplier_id: '',
        supplier_item_name: '',
        cost_credits: '',
        in_stock: true,
    });

    const visit = { preserveScroll: true };

    const toggleStock = (offer: SupplierOffer) =>
        router.patch(
            updateOffer.url({ ...route, supplierOffer: offer.id }),
            {
                supplier_id: offer.supplier_id,
                supplier_item_name: offer.supplier_item_name,
                cost_credits: offer.cost_credits,
                in_stock: !offer.in_stock,
            },
            visit,
        );

    return (
        <Card>
            <CardHeader>
                <CardTitle>Supplier offers</CardTitle>
                <CardDescription>
                    The variant buys from the cheapest offer in stock, unless
                    you pin one. Changing an offer never changes the selling
                    price.
                </CardDescription>
            </CardHeader>
            <CardContent className="flex flex-col gap-6">
                {offers.length > 0 ? (
                    <Table className={COMPACT_TABLE}>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Supplier</TableHead>
                                <TableHead>Their name</TableHead>
                                <TableHead className="text-right">
                                    Credits
                                </TableHead>
                                <TableHead>In stock</TableHead>
                                <TableHead>Status</TableHead>
                                <TableHead className="text-right">
                                    Actions
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {offers.map((offer) => (
                                <TableRow key={offer.id}>
                                    <TableCell className="font-medium">
                                        {offer.supplier_name}
                                    </TableCell>
                                    <TableCell>
                                        {offer.supplier_item_name}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {formatCredits(offer.cost_credits)}
                                    </TableCell>
                                    <TableCell>
                                        <Switch
                                            checked={offer.in_stock}
                                            onCheckedChange={() =>
                                                toggleStock(offer)
                                            }
                                            aria-label={`${offer.supplier_name} has it in stock`}
                                        />
                                    </TableCell>
                                    <TableCell>
                                        <div className="flex gap-1">
                                            {offer.is_active && (
                                                <Badge variant="success">
                                                    Buying from
                                                </Badge>
                                            )}
                                            {offer.is_pinned && (
                                                <Badge variant="info">
                                                    Pinned
                                                </Badge>
                                            )}
                                        </div>
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <div className="flex justify-end gap-1">
                                            {offer.is_pinned ? (
                                                <Button
                                                    size="sm"
                                                    variant="ghost"
                                                    onClick={() =>
                                                        router.delete(
                                                            unpinOffer.url(
                                                                route,
                                                            ),
                                                            visit,
                                                        )
                                                    }
                                                >
                                                    <PinOff aria-hidden />
                                                    Unpin
                                                </Button>
                                            ) : (
                                                <Button
                                                    size="sm"
                                                    variant="ghost"
                                                    onClick={() =>
                                                        router.put(
                                                            pinOffer.url({
                                                                ...route,
                                                                supplierOffer:
                                                                    offer.id,
                                                            }),
                                                            {},
                                                            visit,
                                                        )
                                                    }
                                                >
                                                    <Pin aria-hidden />
                                                    {hasPin
                                                        ? 'Pin instead'
                                                        : 'Pin'}
                                                </Button>
                                            )}
                                            <Button
                                                size="sm"
                                                variant="ghost"
                                                aria-label={`Remove ${offer.supplier_name}'s offer`}
                                                onClick={() =>
                                                    setOfferToRemove(offer)
                                                }
                                            >
                                                <Trash2 aria-hidden />
                                            </Button>
                                        </div>
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                ) : (
                    <p className="text-sm text-muted-foreground">
                        No offers yet. Add one below, or link one from an
                        import.
                    </p>
                )}

                <form
                    className="grid items-end gap-4 sm:grid-cols-[1fr_1fr_8rem_auto_auto]"
                    onSubmit={(event) => {
                        event.preventDefault();
                        addForm.post(storeOffer.url(route), {
                            ...visit,
                            onSuccess: () => addForm.reset(),
                        });
                    }}
                >
                    <FormField
                        id="offer_supplier_id"
                        label="Supplier"
                        error={addForm.errors.supplier_id}
                    >
                        <Select
                            value={addForm.data.supplier_id}
                            onValueChange={(value) =>
                                addForm.setData('supplier_id', value)
                            }
                        >
                            <SelectTrigger id="offer_supplier_id">
                                <SelectValue placeholder="Choose a supplier" />
                            </SelectTrigger>
                            <SelectContent>
                                {suppliers.map((option) => (
                                    <SelectItem
                                        key={option.id}
                                        value={String(option.id)}
                                    >
                                        {option.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </FormField>
                    <FormField
                        id="offer_supplier_item_name"
                        label="Their product name"
                        error={addForm.errors.supplier_item_name}
                    >
                        <Input
                            id="offer_supplier_item_name"
                            value={addForm.data.supplier_item_name}
                            onChange={(event) =>
                                addForm.setData(
                                    'supplier_item_name',
                                    event.target.value,
                                )
                            }
                        />
                    </FormField>
                    <FormField
                        id="offer_cost_credits"
                        label="Credits"
                        error={addForm.errors.cost_credits}
                    >
                        <Input
                            id="offer_cost_credits"
                            inputMode="decimal"
                            value={addForm.data.cost_credits}
                            onChange={(event) =>
                                addForm.setData(
                                    'cost_credits',
                                    event.target.value,
                                )
                            }
                        />
                    </FormField>
                    <FormField id="offer_in_stock" label="In stock">
                        <Switch
                            id="offer_in_stock"
                            checked={addForm.data.in_stock}
                            onCheckedChange={(checked) =>
                                addForm.setData('in_stock', checked)
                            }
                            className="my-2"
                        />
                    </FormField>
                    <Button
                        type="submit"
                        className="w-fit"
                        disabled={addForm.processing}
                    >
                        Add offer
                    </Button>
                </form>
            </CardContent>

            {offerToRemove && (
                <ConfirmDialog
                    title="Remove this offer?"
                    description={`${offerToRemove.supplier_name}'s offer is removed, and the variant moves to the next cheapest offer in stock.`}
                    confirmLabel="Remove offer"
                    onOpenChange={(open) => !open && setOfferToRemove(null)}
                    onConfirm={() =>
                        router.delete(
                            destroyOffer.url({
                                ...route,
                                supplierOffer: offerToRemove.id,
                            }),
                            {
                                ...visit,
                                onFinish: () => setOfferToRemove(null),
                            },
                        )
                    }
                />
            )}
        </Card>
    );
}
