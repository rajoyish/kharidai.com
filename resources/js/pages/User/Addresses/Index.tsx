import { router, useForm } from '@inertiajs/react';
import { MapPin, Pencil, Star, Trash2 } from 'lucide-react';
import { useRef, useState } from 'react';

import {
    destroy,
    index as addressesIndex,
    setDefault,
    update,
} from '@/actions/App/Http/Controllers/User/AddressController';
import InputError from '@/components/input-error';
import { MobileNumberInput } from '@/components/mobile-number-input';
import { PagePanel } from '@/components/page-panel';
import { SeoHead } from '@/components/seo-head';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    focusFirstInvalidField,
    formatErrorAnnouncement,
} from '@/lib/form-accessibility';
import { home } from '@/routes';

type Address = {
    id: number;
    recipient_name: string;
    mobile_number: string;
    address_line: string;
    city: string;
    landmark: string | null;
    shipping_zone_id: number | null;
    is_default: boolean;
};

type Zone = {
    id: number;
    name: string;
};

const selectClassName =
    'flex h-9 w-full items-center justify-between rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-sm ring-offset-background focus:ring-1 focus:ring-ring focus:outline-none disabled:cursor-not-allowed disabled:opacity-50 aria-invalid:border-destructive aria-invalid:ring-destructive/20 dark:aria-invalid:ring-destructive/40';

const breadcrumbs = [
    { title: 'Home', href: home() },
    { title: 'My Addresses', href: addressesIndex() },
];

export default function AddressIndex({
    addresses,
    zones,
}: {
    addresses: Address[];
    zones: Zone[];
}) {
    const [editing, setEditing] = useState<Address | null>(null);
    const [errorAnnouncement, setErrorAnnouncement] = useState('');
    const formRef = useRef<HTMLFormElement>(null);

    const { data, setData, put, processing, errors, reset, clearErrors } =
        useForm({
            recipient_name: '',
            mobile_number: '',
            address_line: '',
            city: '',
            landmark: '',
            shipping_zone_id: '' as number | '',
        });

    const openEditor = (address: Address) => {
        clearErrors();
        setErrorAnnouncement('');
        setData({
            recipient_name: address.recipient_name,
            mobile_number: address.mobile_number,
            address_line: address.address_line,
            city: address.city,
            landmark: address.landmark ?? '',
            shipping_zone_id: address.shipping_zone_id ?? '',
        });
        setEditing(address);
    };

    const closeEditor = () => {
        setEditing(null);
        setErrorAnnouncement('');
        reset();
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();

        if (!editing) {
            return;
        }

        setErrorAnnouncement('');
        put(update.url(editing), {
            preserveScroll: true,
            onSuccess: () => closeEditor(),
            onError: (validationErrors) => {
                setErrorAnnouncement(formatErrorAnnouncement(validationErrors));
                requestAnimationFrame(() =>
                    focusFirstInvalidField(formRef.current, validationErrors),
                );
            },
        });
    };

    return (
        <>
            <SeoHead title="My Addresses" />

            <PagePanel title="My Addresses" variant="transparent">
                {addresses.length === 0 ? (
                    <div className="p-8 text-center text-muted-foreground">
                        You have no saved addresses yet. They appear here after
                        you save one at checkout.
                    </div>
                ) : (
                    <div className="grid gap-4 sm:grid-cols-2">
                        {addresses.map((address) => (
                            <div
                                key={address.id}
                                className="flex flex-col gap-3 rounded-lg border bg-card p-4 text-card-foreground"
                            >
                                <div className="flex items-start justify-between gap-2">
                                    <div className="flex items-center gap-2 font-semibold">
                                        <MapPin className="size-4 text-muted-foreground" />
                                        {address.recipient_name}
                                    </div>
                                    {address.is_default && (
                                        <span className="inline-flex items-center gap-1 rounded-full bg-primary/10 px-2 py-0.5 text-xs font-medium text-primary">
                                            <Star className="size-3" /> Default
                                        </span>
                                    )}
                                </div>

                                <div className="text-sm text-muted-foreground">
                                    <p>{address.address_line}</p>
                                    <p>{address.city}</p>
                                    {address.landmark && (
                                        <p>Landmark: {address.landmark}</p>
                                    )}
                                    <p>{address.mobile_number}</p>
                                </div>

                                <div className="mt-auto flex flex-wrap gap-2 pt-2">
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() => openEditor(address)}
                                    >
                                        <Pencil className="size-4" /> Edit
                                    </Button>
                                    {!address.is_default && (
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            onClick={() =>
                                                router.patch(
                                                    setDefault.url(address),
                                                    {},
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            <Star className="size-4" /> Set
                                            default
                                        </Button>
                                    )}
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        className="text-destructive hover:text-destructive"
                                        onClick={() =>
                                            router.delete(
                                                destroy.url(address),
                                                {
                                                    preserveScroll: true,
                                                },
                                            )
                                        }
                                    >
                                        <Trash2 className="size-4" /> Delete
                                    </Button>
                                </div>
                            </div>
                        ))}
                    </div>
                )}
            </PagePanel>

            <Dialog
                open={editing !== null}
                onOpenChange={(open) => !open && closeEditor()}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Edit address</DialogTitle>
                    </DialogHeader>

                    <form
                        ref={formRef}
                        onSubmit={submit}
                        className="grid gap-4"
                    >
                        <div
                            role="status"
                            aria-live="polite"
                            aria-atomic="true"
                            className="sr-only"
                        >
                            {errorAnnouncement}
                        </div>

                        <div className="grid gap-1">
                            <Label htmlFor="recipient_name">
                                Recipient name
                            </Label>
                            <Input
                                id="recipient_name"
                                name="recipient_name"
                                autoComplete="name"
                                required
                                aria-invalid={Boolean(errors.recipient_name)}
                                aria-describedby={
                                    errors.recipient_name
                                        ? 'recipient_name-error'
                                        : undefined
                                }
                                value={data.recipient_name}
                                onChange={(e) =>
                                    setData('recipient_name', e.target.value)
                                }
                            />
                            <InputError
                                id="recipient_name-error"
                                message={errors.recipient_name}
                            />
                        </div>

                        <div className="grid gap-1">
                            <Label htmlFor="mobile_number">Mobile number</Label>
                            <MobileNumberInput
                                id="mobile_number"
                                name="mobile_number"
                                autoComplete="tel"
                                inputMode="tel"
                                required
                                aria-invalid={Boolean(errors.mobile_number)}
                                aria-describedby={
                                    errors.mobile_number
                                        ? 'mobile_number-error'
                                        : undefined
                                }
                                value={data.mobile_number}
                                onChange={(e) =>
                                    setData('mobile_number', e.target.value)
                                }
                            />
                            <InputError
                                id="mobile_number-error"
                                message={errors.mobile_number}
                            />
                        </div>

                        <div className="grid gap-1">
                            <Label htmlFor="address_line">Address</Label>
                            <Input
                                id="address_line"
                                name="address_line"
                                autoComplete="address-line1"
                                required
                                aria-invalid={Boolean(errors.address_line)}
                                aria-describedby={
                                    errors.address_line
                                        ? 'address_line-error'
                                        : undefined
                                }
                                value={data.address_line}
                                onChange={(e) =>
                                    setData('address_line', e.target.value)
                                }
                            />
                            <InputError
                                id="address_line-error"
                                message={errors.address_line}
                            />
                        </div>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="grid gap-1">
                                <Label htmlFor="city">City</Label>
                                <Input
                                    id="city"
                                    name="city"
                                    autoComplete="address-level2"
                                    required
                                    aria-invalid={Boolean(errors.city)}
                                    aria-describedby={
                                        errors.city ? 'city-error' : undefined
                                    }
                                    value={data.city}
                                    onChange={(e) =>
                                        setData('city', e.target.value)
                                    }
                                />
                                <InputError
                                    id="city-error"
                                    message={errors.city}
                                />
                            </div>
                            <div className="grid gap-1">
                                <Label htmlFor="landmark">
                                    Landmark (optional)
                                </Label>
                                <Input
                                    id="landmark"
                                    name="landmark"
                                    autoComplete="address-line2"
                                    aria-invalid={Boolean(errors.landmark)}
                                    aria-describedby={
                                        errors.landmark
                                            ? 'landmark-error'
                                            : undefined
                                    }
                                    value={data.landmark}
                                    onChange={(e) =>
                                        setData('landmark', e.target.value)
                                    }
                                />
                                <InputError
                                    id="landmark-error"
                                    message={errors.landmark}
                                />
                            </div>
                        </div>

                        <div className="grid gap-1">
                            <Label htmlFor="shipping_zone_id">
                                Delivery zone
                            </Label>
                            <select
                                id="shipping_zone_id"
                                name="shipping_zone_id"
                                aria-invalid={Boolean(errors.shipping_zone_id)}
                                aria-describedby={
                                    errors.shipping_zone_id
                                        ? 'shipping_zone_id-error'
                                        : undefined
                                }
                                className={selectClassName}
                                value={data.shipping_zone_id}
                                onChange={(e) =>
                                    setData(
                                        'shipping_zone_id',
                                        e.target.value
                                            ? Number(e.target.value)
                                            : '',
                                    )
                                }
                            >
                                <option value="">No zone selected</option>
                                {zones.map((zone) => (
                                    <option key={zone.id} value={zone.id}>
                                        {zone.name}
                                    </option>
                                ))}
                            </select>
                            <InputError
                                id="shipping_zone_id-error"
                                message={errors.shipping_zone_id}
                            />
                        </div>

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={closeEditor}
                            >
                                Cancel
                            </Button>
                            <Button type="submit" disabled={processing}>
                                Save changes
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}

AddressIndex.layout = {
    breadcrumbs: breadcrumbs,
};
