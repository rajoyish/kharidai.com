import { useForm } from '@inertiajs/react';
import { useState } from 'react';

import { index as productsIndex } from '@/actions/App/Http/Controllers/Admin/ProductController';
import { store as storeVariant } from '@/actions/App/Http/Controllers/Admin/ProductVariantController';
import { quoteNew } from '@/actions/App/Http/Controllers/Admin/VariantPricingController';
import { PagePanel } from '@/components/page-panel';
import {
    CalculatorFields,
    QuoteBreakdown,
    SupplierFields,
    usePriceCalculator,
} from '@/components/procurement/price-calculator';
import type {
    CalculatorDefaults,
    Option,
} from '@/components/procurement/price-calculator';
import type { SupplierSummary } from '@/components/procurement/supplier-form-dialog';
import { PhysicalVariantFields } from '@/components/product-form/PhysicalVariantFields';
import {
    getProductTypeTheme,
    supportsAdvancePayment,
    supportsValidity,
} from '@/components/product-form/product-type-theme';
import { VariantMembersDetailsField } from '@/components/product-form/VariantMembersDetailsField';
import { SeoHead } from '@/components/seo-head';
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
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { formatNpr } from '@/lib/currency';
import { suggestTermsPreset } from '@/lib/terms-presets';
import type { TermsPreset } from '@/lib/terms-presets';
import { cn } from '@/lib/utils';

type Product = {
    id: number;
    title: string;
    slug: string;
    type?: string;
};

type PricingMode = 'calculator' | 'manual';

type Props = {
    product: Product;
    suppliers: SupplierSummary[];
    defaults: CalculatorDefaults;
    costBases: Option[];
    roundings: Option[];
    termsPresets: TermsPreset[];
    productHasMembersDetails: boolean;
    productMembersDetails: string | null;
};

export default function CreateVariant({
    product,
    suppliers,
    defaults,
    costBases,
    roundings,
    termsPresets,
    productHasMembersDetails,
    productMembersDetails,
}: Props) {
    const [hasValidity, setHasValidity] = useState(false);
    // Once the admin picks the terms themselves, rules stop choosing for them.
    const [termsChosenByHand, setTermsChosenByHand] = useState(false);
    const [pricingMode, setPricingMode] = useState<PricingMode>('calculator');

    const { calculator, quote, supplier } = usePriceCalculator({
        quoteUrl: quoteNew.url(product),
        defaults,
        suppliers,
    });

    const { data, setData, post, transform, processing, errors } = useForm({
        name: '',
        details: '',
        hidden_description: '',
        terms_preset_id: null as number | null,
        price_npr: '',
        purchase_price_npr: '',
        show_pricing: product.type !== 'service',
        in_stock: true,
        validity_months: '',
        colors: [] as string[],
        sizes: [] as string[],
        weight_kg: '',
        ships_individually: false,
        advance_payment_percent: '',
    });

    const isPhysical = product.type === 'physical';
    const isDigital = product.type === 'digital';
    const showValidity = supportsValidity(product.type);
    const showAdvancePayment = supportsAdvancePayment(product.type);
    const theme = getProductTypeTheme(product.type);

    const suggestedPreset = termsChosenByHand
        ? null
        : suggestTermsPreset(
              termsPresets,
              data.name,
              data.validity_months === '' ? null : Number(data.validity_months),
              productHasMembersDetails,
          );
    const termsPresetId = termsChosenByHand
        ? data.terms_preset_id
        : (suggestedPreset?.id ?? null);

    const isCalculated = pricingMode === 'calculator';
    const calculatorErrors = {
        ...calculator.errors,
        ...errors,
    } as Record<string, string | undefined>;

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        transform((formData) => {
            const variantData = {
                ...formData,
                terms_preset_id: isDigital ? termsPresetId : null,
            };

            return isCalculated
                ? {
                      ...variantData,
                      ...calculator.data,
                      price_npr: '',
                      purchase_price_npr: '',
                      pricing_mode: pricingMode,
                  }
                : { ...variantData, pricing_mode: pricingMode };
        });
        post(storeVariant.url(product));
    };

    return (
        <>
            <SeoHead title={`Create Variant - ${product.title}`} />

            <PagePanel
                eyebrow="Create Variant"
                title={product.title}
                variant="transparent"
            >
                <Card className={cn('transition-colors', theme.card)}>
                    <CardHeader>
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <CardTitle>Variant Details</CardTitle>
                            <Badge className={cn('gap-1.5', theme.badge)}>
                                <theme.Icon
                                    className="size-3.5"
                                    aria-hidden="true"
                                />
                                {theme.label}
                            </Badge>
                        </div>
                        <CardDescription>
                            Add a new pricing or options variant for this
                            product.
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <form onSubmit={submit} className="flex flex-col gap-6">
                            <div className="grid gap-2">
                                <Label htmlFor="name">Name</Label>
                                <Input
                                    id="name"
                                    value={data.name}
                                    onChange={(e) =>
                                        setData('name', e.target.value)
                                    }
                                    required
                                    placeholder={theme.variantNamePlaceholder}
                                />
                                {errors.name && (
                                    <div className="text-sm text-destructive">
                                        {errors.name}
                                    </div>
                                )}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="details">Details</Label>
                                <Textarea
                                    id="details"
                                    value={data.details}
                                    onChange={(e) =>
                                        setData('details', e.target.value)
                                    }
                                    placeholder="Variant details or description"
                                    className="h-32"
                                />
                                {errors.details && (
                                    <div className="text-sm text-destructive">
                                        {errors.details}
                                    </div>
                                )}
                            </div>

                            {isDigital && (
                                <VariantMembersDetailsField
                                    value={data.hidden_description}
                                    onChange={(html) =>
                                        setData('hidden_description', html)
                                    }
                                    presets={termsPresets}
                                    productSlug={product.slug}
                                    productMembersDetails={
                                        productMembersDetails
                                    }
                                    presetId={termsPresetId}
                                    onPresetChange={(presetId) => {
                                        setTermsChosenByHand(true);
                                        setData('terms_preset_id', presetId);
                                    }}
                                    suggested={suggestedPreset !== null}
                                    error={
                                        errors.hidden_description ??
                                        errors.terms_preset_id
                                    }
                                />
                            )}

                            <div className="grid gap-3">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <Label>Price</Label>
                                    <ToggleGroup
                                        type="single"
                                        variant="outline"
                                        value={pricingMode}
                                        onValueChange={(value) =>
                                            value &&
                                            setPricingMode(value as PricingMode)
                                        }
                                        aria-label="How to set the price"
                                    >
                                        <ToggleGroupItem
                                            value="calculator"
                                            className="px-3"
                                        >
                                            Price calculator
                                        </ToggleGroupItem>
                                        <ToggleGroupItem
                                            value="manual"
                                            className="px-3"
                                        >
                                            Type a price
                                        </ToggleGroupItem>
                                    </ToggleGroup>
                                </div>

                                {isCalculated ? (
                                    <div className="grid gap-6 rounded-md border p-4 lg:grid-cols-5">
                                        <div className="grid content-start gap-5 sm:grid-cols-2 lg:col-span-3">
                                            <SupplierFields
                                                calculator={calculator}
                                                suppliers={suppliers}
                                                errors={calculatorErrors}
                                            />
                                            <CalculatorFields
                                                calculator={calculator}
                                                quote={quote}
                                                supplier={supplier}
                                                suppliers={suppliers}
                                                costBases={costBases}
                                                roundings={roundings}
                                                errors={calculatorErrors}
                                            />
                                        </div>
                                        <div className="flex flex-col gap-4 lg:col-span-2">
                                            <div className="flex items-center justify-between gap-2 text-sm font-medium">
                                                Result for 1 unit
                                                {calculator.processing && (
                                                    <Badge variant="neutral">
                                                        Updating…
                                                    </Badge>
                                                )}
                                            </div>
                                            {quote ? (
                                                <QuoteBreakdown
                                                    quote={quote}
                                                    costBasis={
                                                        calculator.data
                                                            .cost_basis
                                                    }
                                                    costBases={costBases}
                                                />
                                            ) : (
                                                <p className="text-sm text-muted-foreground">
                                                    {suppliers.length === 0 &&
                                                    calculator.data
                                                        .cost_basis !== 'manual'
                                                        ? 'No supplier yet. Pick "Type my own" as the credit rate.'
                                                        : 'Enter the supplier price in credits.'}
                                                </p>
                                            )}
                                        </div>
                                    </div>
                                ) : (
                                    <div className="grid grid-cols-1 gap-6 md:grid-cols-2">
                                        <div className="grid gap-2">
                                            <Label htmlFor="price_npr">
                                                Selling Price (NPR)
                                            </Label>
                                            <Input
                                                id="price_npr"
                                                type="number"
                                                step="0.01"
                                                value={data.price_npr}
                                                onChange={(e) =>
                                                    setData(
                                                        'price_npr',
                                                        e.target.value,
                                                    )
                                                }
                                                required
                                                placeholder="2100"
                                            />
                                            {errors.price_npr && (
                                                <div className="text-sm text-destructive">
                                                    {errors.price_npr}
                                                </div>
                                            )}
                                        </div>
                                        <div className="grid gap-2">
                                            <Label htmlFor="purchase_price_npr">
                                                Purchase Price (NPR)
                                            </Label>
                                            <Input
                                                id="purchase_price_npr"
                                                type="number"
                                                step="0.01"
                                                value={data.purchase_price_npr}
                                                onChange={(e) =>
                                                    setData(
                                                        'purchase_price_npr',
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder="1800"
                                            />
                                            {errors.purchase_price_npr && (
                                                <div className="text-sm text-destructive">
                                                    {errors.purchase_price_npr}
                                                </div>
                                            )}
                                        </div>
                                    </div>
                                )}
                            </div>

                            <div className="grid gap-2">
                                <div className="flex items-center space-x-2">
                                    <Switch
                                        id="in_stock"
                                        checked={data.in_stock}
                                        onCheckedChange={(checked) =>
                                            setData('in_stock', checked)
                                        }
                                    />
                                    <Label htmlFor="in_stock">In stock</Label>
                                </div>
                                <p className="text-xs text-muted-foreground">
                                    An out-of-stock variant is hidden from the
                                    storefront. The product is unlisted once
                                    every variant is out.
                                </p>
                                {errors.in_stock && (
                                    <div className="text-sm text-destructive">
                                        {errors.in_stock}
                                    </div>
                                )}
                            </div>

                            <div className="grid gap-2">
                                <div className="flex items-center space-x-2">
                                    <Switch
                                        id="show_pricing"
                                        checked={data.show_pricing}
                                        onCheckedChange={(checked) =>
                                            setData('show_pricing', checked)
                                        }
                                    />
                                    <Label htmlFor="show_pricing">
                                        Show pricing on storefront
                                    </Label>
                                </div>
                                <p className="text-xs text-muted-foreground">
                                    {product.type === 'service'
                                        ? "Services are priced after the work is scoped, so their price is hidden by default. Turn this on to show this variant's price publicly."
                                        : 'Turn this off to sell the variant as price on request: the storefront shows no price for it and leaves it out of the starting price.'}
                                </p>
                            </div>

                            {showAdvancePayment && (
                                <div className="grid gap-2">
                                    <Label htmlFor="advance_payment_percent">
                                        Advance Payment (%)
                                    </Label>
                                    <Input
                                        id="advance_payment_percent"
                                        type="number"
                                        min="0"
                                        max="100"
                                        step="1"
                                        value={data.advance_payment_percent}
                                        onChange={(e) =>
                                            setData(
                                                'advance_payment_percent',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="e.g. 30"
                                    />
                                    <p className="text-xs text-muted-foreground">
                                        Portion of this variant's price
                                        collected up front at checkout. Leave
                                        blank for none.
                                    </p>
                                    {errors.advance_payment_percent && (
                                        <div className="text-sm text-destructive">
                                            {errors.advance_payment_percent}
                                        </div>
                                    )}
                                </div>
                            )}

                            {showValidity && (
                                <div className="grid gap-2">
                                    <div className="flex items-center space-x-2">
                                        <Switch
                                            id="has_validity"
                                            checked={hasValidity}
                                            onCheckedChange={(checked) => {
                                                setHasValidity(checked);
                                                setData('validity_months', '');
                                            }}
                                        />
                                        <Label htmlFor="has_validity">
                                            Enable validity
                                        </Label>
                                    </div>

                                    {hasValidity && (
                                        <div className="mt-2 grid gap-2">
                                            <Label htmlFor="validity_months">
                                                Validity (months)
                                            </Label>
                                            <Input
                                                id="validity_months"
                                                type="number"
                                                min="1"
                                                max="120"
                                                step="1"
                                                value={data.validity_months}
                                                onChange={(e) =>
                                                    setData(
                                                        'validity_months',
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder="12"
                                            />
                                            <div className="text-sm text-muted-foreground">
                                                Leave this blank for lifetime or
                                                one-time purchase products. Fill
                                                it only for timed subscriptions.
                                            </div>
                                            {errors.validity_months && (
                                                <div className="text-sm text-destructive">
                                                    {errors.validity_months}
                                                </div>
                                            )}
                                        </div>
                                    )}
                                </div>
                            )}

                            {isPhysical && (
                                <PhysicalVariantFields
                                    theme={theme}
                                    data={data}
                                    setData={setData}
                                    errors={errors}
                                />
                            )}

                            <Button
                                type="submit"
                                disabled={
                                    processing ||
                                    (isCalculated &&
                                        (calculator.processing ||
                                            quote?.selling_price_npr == null))
                                }
                                className="mt-2 mr-auto"
                            >
                                Create Variant
                                {isCalculated &&
                                    quote?.selling_price_npr != null &&
                                    ` at ${formatNpr(quote.selling_price_npr)}`}
                            </Button>
                        </form>
                    </CardContent>
                </Card>
            </PagePanel>
        </>
    );
}

CreateVariant.layout = {
    breadcrumbs: [
        { title: 'Products', href: productsIndex().url },
        { title: 'Variants', href: '#' },
    ],
};
