import InputError from '@/components/input-error';
import { MobileNumberInput } from '@/components/mobile-number-input';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { formatNpr } from '@/lib/currency';

type Zone = {
    id: number;
    name: string;
    fee: number;
    min_days: number | null;
    max_days: number | null;
};

type SavedAddress = {
    id: number;
    recipient_name: string;
    mobile_number: string;
    address_line: string;
    city: string;
    landmark: string | null;
    shipping_zone_id: number | null;
};

type ShippingData = {
    shipping_zone_id: number | '';
    recipient_name: string;
    primary_contact: string;
    alternate_contact: string;
    address_line: string;
    city: string;
    landmark: string;
    save_address: boolean;
};

const selectClassName =
    'flex h-9 w-full items-center justify-between rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-sm ring-offset-background focus:ring-1 focus:ring-ring focus:outline-none disabled:cursor-not-allowed disabled:opacity-50 aria-invalid:border-destructive aria-invalid:ring-destructive/20 dark:aria-invalid:ring-destructive/40';

export function ShippingSelector({
    data,
    setData,
    errors,
    zones,
    addresses,
}: {
    data: ShippingData;
    setData: (field: keyof ShippingData, value: any) => void;
    errors: Partial<Record<keyof ShippingData, string>>;
    zones: Zone[];
    addresses: SavedAddress[];
}) {
    const applySavedAddress = (id: string) => {
        const address = addresses.find((a) => a.id === Number(id));

        if (!address) {
            return;
        }

        setData('recipient_name', address.recipient_name);
        setData('alternate_contact', address.mobile_number);
        setData('address_line', address.address_line);
        setData('city', address.city);
        setData('landmark', address.landmark ?? '');

        if (address.shipping_zone_id) {
            setData('shipping_zone_id', address.shipping_zone_id);
        }
    };

    return (
        <div className="rounded-lg border bg-card p-6">
            <h2 className="mb-4 text-xl font-semibold">Shipping Address</h2>

            {addresses.length > 0 && (
                <div className="mb-4 grid gap-2">
                    <Label htmlFor="saved_address">Use a saved address</Label>
                    <select
                        id="saved_address"
                        className={selectClassName}
                        defaultValue=""
                        onChange={(e) => applySavedAddress(e.target.value)}
                    >
                        <option value="">Enter a new address</option>
                        {addresses.map((address) => (
                            <option key={address.id} value={address.id}>
                                {address.recipient_name} —{' '}
                                {address.address_line}, {address.city}
                            </option>
                        ))}
                    </select>
                </div>
            )}

            <div className="grid gap-4 sm:grid-cols-2">
                <div className="grid gap-1">
                    <Label htmlFor="recipient_name">Recipient name</Label>
                    <Input
                        id="recipient_name"
                        name="recipient_name"
                        autoComplete="shipping name"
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
                    <Label htmlFor="primary_contact">
                        Primary contact number
                    </Label>
                    <MobileNumberInput
                        id="primary_contact"
                        name="primary_contact"
                        autoComplete="tel"
                        inputMode="tel"
                        required
                        aria-invalid={Boolean(errors.primary_contact)}
                        aria-describedby={
                            errors.primary_contact
                                ? 'primary_contact-error'
                                : undefined
                        }
                        value={data.primary_contact}
                        onChange={(e) =>
                            setData('primary_contact', e.target.value)
                        }
                    />
                    <InputError
                        id="primary_contact-error"
                        message={errors.primary_contact}
                    />
                </div>

                <div className="grid gap-1 sm:col-span-2">
                    <Label htmlFor="alternate_contact">
                        Alternate contact number (optional)
                    </Label>
                    <MobileNumberInput
                        id="alternate_contact"
                        name="alternate_contact"
                        autoComplete="shipping tel"
                        inputMode="tel"
                        aria-invalid={Boolean(errors.alternate_contact)}
                        aria-describedby={
                            errors.alternate_contact
                                ? 'alternate_contact-hint alternate_contact-error'
                                : 'alternate_contact-hint'
                        }
                        value={data.alternate_contact}
                        onChange={(e) =>
                            setData('alternate_contact', e.target.value)
                        }
                    />
                    <p
                        id="alternate_contact-hint"
                        className="text-xs text-muted-foreground"
                    >
                        Shipping to someone else? Add their number. If it
                        matches your primary number we'll just use one.
                    </p>
                    <InputError
                        id="alternate_contact-error"
                        message={errors.alternate_contact}
                    />
                </div>

                <div className="grid gap-1 sm:col-span-2">
                    <Label htmlFor="address_line">Address</Label>
                    <Input
                        id="address_line"
                        name="address_line"
                        autoComplete="shipping address-line1"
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

                <div className="grid gap-1">
                    <Label htmlFor="city">City</Label>
                    <Input
                        id="city"
                        name="city"
                        autoComplete="shipping address-level2"
                        required
                        aria-invalid={Boolean(errors.city)}
                        aria-describedby={
                            errors.city ? 'city-error' : undefined
                        }
                        value={data.city}
                        onChange={(e) => setData('city', e.target.value)}
                    />
                    <InputError id="city-error" message={errors.city} />
                </div>

                <div className="grid gap-1">
                    <Label htmlFor="landmark">Landmark (optional)</Label>
                    <Input
                        id="landmark"
                        name="landmark"
                        autoComplete="shipping address-line2"
                        aria-invalid={Boolean(errors.landmark)}
                        aria-describedby={
                            errors.landmark ? 'landmark-error' : undefined
                        }
                        value={data.landmark}
                        onChange={(e) => setData('landmark', e.target.value)}
                    />
                    <InputError id="landmark-error" message={errors.landmark} />
                </div>

                <div className="grid gap-1 sm:col-span-2">
                    <Label htmlFor="shipping_zone_id">Delivery zone</Label>
                    <select
                        id="shipping_zone_id"
                        name="shipping_zone_id"
                        required
                        aria-invalid={Boolean(errors.shipping_zone_id)}
                        aria-describedby={
                            errors.shipping_zone_id
                                ? 'shipping_zone_id-error'
                                : undefined
                        }
                        className={selectClassName}
                        value={data.shipping_zone_id}
                        onChange={(e) =>
                            setData('shipping_zone_id', Number(e.target.value))
                        }
                    >
                        {zones.map((zone) => (
                            <option key={zone.id} value={zone.id}>
                                {zone.name} — {formatNpr(zone.fee)}
                                {zone.min_days && zone.max_days
                                    ? ` (${zone.min_days}–${zone.max_days} days)`
                                    : ''}
                            </option>
                        ))}
                    </select>
                    <InputError
                        id="shipping_zone_id-error"
                        message={errors.shipping_zone_id}
                    />
                </div>

                <div className="flex items-center gap-2 sm:col-span-2">
                    <Switch
                        id="save_address"
                        checked={data.save_address}
                        onCheckedChange={(checked) =>
                            setData('save_address', checked)
                        }
                    />
                    <Label htmlFor="save_address">
                        Save this address for next time
                    </Label>
                </div>
            </div>
        </div>
    );
}
