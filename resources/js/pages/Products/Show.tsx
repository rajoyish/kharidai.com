import { Link, useForm, usePage } from '@inertiajs/react';
import {
    BadgeCheck,
    Clock,
    KeyRound,
    RefreshCw,
    Truck,
    Weight,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { lazy, Suspense, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';

import { add as addToCart } from '@/actions/App/Http/Controllers/CartController';
import { AdminEditLink } from '@/components/admin-edit-link';
import { CategoryPill } from '@/components/category-pill';
import { whatsappHref } from '@/components/floating-contact-actions';
import { GlowCard } from '@/components/glow-card';
import { ImagePlaceholder } from '@/components/image-placeholder';
import {
    LightboxImageAnchor,
    shouldOpenLightboxFromClick,
} from '@/components/lightbox-image-link';
import { MembersTerms } from '@/components/members-terms';
import { ProductDescription } from '@/components/product-description';
import { SeoHead } from '@/components/seo-head';
import { ServiceBriefForm } from '@/components/service-brief-form';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { ValidityBadge } from '@/components/validity-badge';
import { VariantOptionSelector } from '@/components/variant-option-selector';
import { StorefrontLayout } from '@/layouts/storefront-layout';
import { formatNpr, formatNprAmount } from '@/lib/currency';
import { login } from '@/routes';
import { edit as editProduct } from '@/routes/admin/products';
import {
    edit as editVariant,
    index as variantIndex,
} from '@/routes/admin/products/variants';
import { show as showCategory } from '@/routes/categories';
import type { PageProps } from '@/types';

const ImageLightbox = lazy(() => import('@/components/image-lightbox'));

/** Price with a small muted "Rs." and a large bold amount, matching the variant header. */
function VariantPrice({ value }: { value: string }) {
    return (
        <div className="flex items-baseline gap-1 leading-none">
            <span className="text-base font-medium text-muted-foreground">
                Rs.
            </span>
            <span className="text-3xl font-bold tracking-tight">
                {formatNprAmount(value)}
            </span>
        </div>
    );
}

type Variant = {
    id: number;
    name: string;
    details: string | null;
    /**
     * Absent when `show_pricing` is false — the server withholds the amount for
     * quote-on-request variants instead of sending it for the UI to hide.
     */
    price_npr?: string;
    show_pricing?: boolean;
    colors?: string[] | null;
    sizes?: string[] | null;
    /**
     * This variant's own members-only details, sent only to signed-in
     * viewers. Null when it has none, which means the product's apply.
     */
    hidden_description?: string | null;
    /** How long a subscription bought on this variant lasts; null for none. */
    validity_months?: number | null;
    /** Out-of-stock variants stay listed but cannot be added to the cart. */
    in_stock?: boolean;
};

type ProductGallery = {
    id: number;
    image_path: string;
    sort_order: number;
};

type Product = {
    id: number;
    title: string;
    slug: string;
    description: string | null;
    /**
     * Members-only content. Absent for guests — the server strips it from the
     * payload entirely, so it can never leak to bots or SEO scrapers. Present
     * (possibly null) only for authenticated viewers.
     */
    hidden_description?: string | null;
    image: string | null;
    image_alt: string | null;
    type: string;
    /**
     * Absent for digital products viewed by a guest — those visitors receive
     * only `startingPrice` so protected per-variant pricing never leaves the
     * server. Always present for physical and service products.
     */
    variants?: Variant[];
    galleries?: ProductGallery[];
    categories?: {
        id: number;
        name: string;
        slug: string;
    }[];
    physical_detail?: {
        weight_kg: string | null;
        free_shipping: boolean;
    } | null;
    service_detail?: {
        delivery_days: number | null;
        revisions: number | null;
        requires_brief: boolean;
    } | null;
};

type ProductTypeStat = {
    icon: LucideIcon;
    label: string;
    value: string;
};

/**
 * The tinted "Service Item" / "Physical Item" detail card. Rendered twice — in
 * the mobile header and in the desktop column — so the stats and styling live
 * in one place. Renders nothing for product types without extra details.
 */
function ProductTypeDetails({
    product,
    className,
}: {
    product: Product;
    className?: string;
}) {
    let title: string;
    const stats: ProductTypeStat[] = [];

    if (product.type === 'service' && product.service_detail) {
        title = 'Service Item';

        const { delivery_days: deliveryDays, revisions } =
            product.service_detail;

        if (deliveryDays) {
            stats.push({
                icon: Clock,
                label: 'Delivery time',
                value: `Within ${deliveryDays} ${deliveryDays === 1 ? 'day' : 'days'}`,
            });
        }

        if (revisions !== null) {
            stats.push({
                icon: RefreshCw,
                label: 'Revisions',
                value: `${revisions} included`,
            });
        }
    } else if (product.type === 'physical' && product.physical_detail) {
        title = 'Physical Item';

        const { weight_kg: weightKg, free_shipping: freeShipping } =
            product.physical_detail;

        if (weightKg !== null) {
            stats.push({
                icon: Weight,
                label: 'Weight',
                value: `${weightKg} kg`,
            });
        }

        if (freeShipping) {
            stats.push({ icon: Truck, label: 'Shipping', value: 'Free' });
        }
    } else {
        return null;
    }

    return (
        <div className={className}>
            <div className="mb-4 flex items-center gap-2">
                <BadgeCheck
                    className="size-4 text-primary"
                    aria-hidden="true"
                />
                <p className="text-xs font-semibold tracking-widest text-foreground uppercase">
                    {title}
                </p>
            </div>
            <dl className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                {stats.map(({ icon: Icon, label, value }) => (
                    <div
                        key={label}
                        className="flex items-center gap-3 rounded-lg border border-primary/10 bg-white/70 p-3"
                    >
                        <span className="flex size-10 shrink-0 items-center justify-center rounded-full bg-primary/10 text-primary">
                            <Icon className="size-5" aria-hidden="true" />
                        </span>
                        <div>
                            <dt className="text-xs font-medium text-muted-foreground">
                                {label}
                            </dt>
                            <dd className="text-sm font-semibold text-foreground">
                                {value}
                            </dd>
                        </div>
                    </div>
                ))}
            </dl>
        </div>
    );
}

export default function Show({
    product,
    canViewVariants,
    startingPrice,
}: {
    product: Product;
    canViewVariants: boolean;
    startingPrice: number | null;
}) {
    const { auth } = usePage<PageProps>().props;
    const variants = product.variants ?? [];
    const [selectedVariant, setSelectedVariant] = useState<Variant | null>(
        variants.find((variant) => variant.in_stock !== false) ??
            variants[0] ??
            null,
    );
    const selectedVariantIsOutOfStock = selectedVariant?.in_stock === false;
    // A hidden price on anything but a service means the shopper asks for a
    // quote instead of buying online; the cart refuses such a variant too.
    const isPriceOnRequest = (variant: Variant | null) =>
        product.type !== 'service' && variant?.show_pricing === false;
    const selectedVariantIsOnRequest = isPriceOnRequest(selectedVariant);
    const [membersDialogOpen, setMembersDialogOpen] = useState(false);
    const [membersDialogVariant, setMembersDialogVariant] =
        useState<Variant | null>(null);
    const membersDialogTrigger = useRef<HTMLButtonElement>(null);
    const membersDialogTitle = useRef<HTMLHeadingElement>(null);

    // Pre-select an option only when there is exactly one, so a real choice
    // (multiple colors/sizes) is always made deliberately by the shopper.
    const soleOption = (options?: string[] | null): string | null =>
        options && options.length === 1 ? options[0] : null;

    const [selectedColor, setSelectedColor] = useState<string | null>(() =>
        soleOption(selectedVariant?.colors),
    );
    const [selectedSize, setSelectedSize] = useState<string | null>(() =>
        soleOption(selectedVariant?.sizes),
    );

    // A variant without its own members-only details shows the product's.
    const membersDetails =
        selectedVariant?.hidden_description || product.hidden_description;
    const canReadMembersDetails = Boolean(auth.user && membersDetails);

    const canReadVariantDetails = (variant: Variant) =>
        Boolean(
            auth.user &&
            (variant.hidden_description || product.hidden_description),
        );
    const canReadAnyMembersDetails = Boolean(
        auth.user &&
        (product.hidden_description ||
            variants.some((variant) => variant.hidden_description)),
    );

    // The dialog shows the variant whose "View terms" was pressed, or the
    // selected one when opened from "Read before you buy".
    const dialogVariant = membersDialogVariant ?? selectedVariant;
    const dialogMembersDetails =
        dialogVariant?.hidden_description || product.hidden_description;
    const dialogSubtitle = dialogVariant?.hidden_description
        ? dialogVariant.name
        : product.title;

    const openMembersDialog = (
        trigger: HTMLButtonElement,
        variant: Variant | null = null,
    ) => {
        membersDialogTrigger.current = trigger;
        setMembersDialogVariant(variant);
        setMembersDialogOpen(true);
    };

    const variantColors = selectedVariant?.colors ?? [];
    const variantSizes = selectedVariant?.sizes ?? [];
    const needsColor = variantColors.length > 0 && !selectedColor;
    const needsSize = variantSizes.length > 0 && !selectedSize;

    const galleryImages = useMemo(() => {
        return (product.galleries ?? []).map(
            (img) => `/storage/${img.image_path}`,
        );
    }, [product.galleries]);

    const allImages = useMemo(() => {
        return product.image
            ? [`/storage/${product.image}`, ...galleryImages]
            : galleryImages;
    }, [product.image, galleryImages]);

    const [mainImageIndex, setMainImageIndex] = useState(0);
    const [lightboxOpen, setLightboxOpen] = useState(false);

    const requiresBrief =
        product.type === 'service' && !!product.service_detail?.requires_brief;

    // A service is priced after the work is scoped, so its default unit carries
    // no upfront price: show it as "price on request" and skip the single-option
    // variant picker. Multi-package services still let the customer choose.
    const showVariantSelector =
        product.type === 'service' ? variants.length > 1 : variants.length > 0;
    // Services hide their price by default; an admin opts a variant in via its
    // "Show pricing" toggle. Any variant still needs a real (non-zero) price.
    const hasVisiblePrice = (variant: Variant | null) =>
        !!variant &&
        variant.show_pricing !== false &&
        Number(variant.price_npr) > 0;
    const showPrice = hasVisiblePrice(selectedVariant);

    // Guests never see digital variant details; instead they get a database-
    // computed "Starting at" price so they still know the entry point cost.
    const showStartingPrice =
        !canViewVariants && startingPrice !== null && startingPrice > 0;

    const { data, setData, post, processing, transform } = useForm({
        product_variant_id: selectedVariant?.id,
        quantity: 1,
        brief: '',
    });

    // Only submit the brief for services that require it; otherwise send null.
    // Attach the chosen color/size so the server records the exact line item.
    transform((formData) => {
        const selectedOptions: Record<string, string> = {};

        if (variantColors.length > 0 && selectedColor) {
            selectedOptions.color = selectedColor;
        }

        if (variantSizes.length > 0 && selectedSize) {
            selectedOptions.size = selectedSize;
        }

        return {
            ...formData,
            brief: requiresBrief ? formData.brief : null,
            selected_options: selectedOptions,
        };
    });

    const handleAddToCart = () => {
        if (!selectedVariant) {
            return;
        }

        if (requiresBrief && !data.brief.trim()) {
            toast.error(
                'Please provide brief information before adding to cart.',
            );

            return;
        }

        if (needsColor) {
            toast.error('Please select a color.');

            return;
        }

        if (needsSize) {
            toast.error('Please select a size.');

            return;
        }

        // The server flashes the toast for both outcomes: a product pulled
        // since this page loaded redirects without validation errors, so an
        // onSuccess toast here would claim success for a refused add.
        post(addToCart.url());
    };

    // Update form data when variant changes, resetting option choices to the
    // new variant's own options (auto-picking when only one is available).
    const handleVariantChange = (variant: Variant) => {
        setSelectedVariant(variant);
        setData('product_variant_id', variant.id);
        setSelectedColor(soleOption(variant.colors));
        setSelectedSize(soleOption(variant.sizes));
    };

    return (
        <>
            <SeoHead />
            <main className="container mx-auto flex-1 px-4 py-8">
                <div className="flex flex-wrap gap-2 empty:hidden">
                    <AdminEditLink
                        href={editProduct.url(product)}
                        label="Edit product"
                    />
                    <AdminEditLink
                        href={variantIndex.url(product)}
                        label="Manage variants"
                    />
                </div>
                <div className="my-8 grid grid-cols-1 gap-8 md:grid-cols-2 lg:my-12 lg:gap-20">
                    <div className="order-1 flex flex-col gap-8 md:order-2">
                        {/* Mobile Title & Price (Hidden on Desktop) */}
                        <div className="flex flex-col md:hidden">
                            <h1 className="mb-4 text-4xl leading-[1.2] font-extrabold tracking-tight text-balance sm:text-5xl lg:mb-6 lg:text-6xl">
                                {product.title}
                            </h1>
                            {product.categories &&
                                product.categories.length > 0 && (
                                    <div className="mb-4 flex flex-wrap gap-2">
                                        {product.categories.map((category) => (
                                            <CategoryPill
                                                key={category.id}
                                                name={category.name}
                                                href={showCategory(category)}
                                            />
                                        ))}
                                    </div>
                                )}

                            {canViewVariants &&
                                showPrice &&
                                !showVariantSelector && (
                                    <div className="text-2xl font-semibold text-primary">
                                        {formatNpr(
                                            selectedVariant?.price_npr ?? 0,
                                        )}
                                    </div>
                                )}

                            <ProductTypeDetails
                                product={product}
                                className="mt-6"
                            />
                        </div>

                        {/* Main Image */}
                        {product.image || galleryImages.length > 0 ? (
                            <LightboxImageAnchor
                                src={
                                    product.image
                                        ? `/storage/${product.image}`
                                        : galleryImages[0]
                                }
                                alt={product.image_alt ?? product.title}
                                ariaLabel={`View main image for ${product.title}`}
                                loading="eager"
                                fetchPriority="high"
                                width={1200}
                                height={630}
                                className="aspect-1200/630 w-full overflow-hidden rounded-lg border bg-muted"
                                imageClassName="h-full w-full object-cover transition-opacity hover:opacity-90"
                                onClick={(event) => {
                                    if (!shouldOpenLightboxFromClick(event)) {
                                        return;
                                    }

                                    event.preventDefault();
                                    setMainImageIndex(0);
                                    setLightboxOpen(true);
                                }}
                            />
                        ) : (
                            <ImagePlaceholder
                                title={product.title}
                                className="aspect-1200/630 w-full rounded-lg border text-4xl tracking-tight md:text-6xl"
                            />
                        )}

                        {/* Lightbox */}
                        {lightboxOpen && (
                            <Suspense fallback={null}>
                                <ImageLightbox
                                    open={lightboxOpen}
                                    close={() => setLightboxOpen(false)}
                                    slides={allImages.map((src) => ({ src }))}
                                    index={mainImageIndex}
                                />
                            </Suspense>
                        )}

                        {/* Variants Selection */}
                        {canViewVariants && showVariantSelector && (
                            <div>
                                <div className="mb-3 flex items-baseline justify-between gap-4">
                                    <h3 className="text-sm font-medium tracking-wider text-muted-foreground uppercase">
                                        Select Variant
                                    </h3>
                                    {showPrice &&
                                        selectedVariant?.price_npr && (
                                            <VariantPrice
                                                value={
                                                    selectedVariant.price_npr
                                                }
                                            />
                                        )}
                                </div>
                                <RadioGroup
                                    value={selectedVariant?.id.toString()}
                                    onValueChange={(value) => {
                                        const variant = variants.find(
                                            (v) => v.id.toString() === value,
                                        );

                                        if (variant) {
                                            handleVariantChange(variant);
                                        }
                                    }}
                                    className="grid gap-4"
                                >
                                    {variants.map((variant) => (
                                        <div
                                            key={variant.id}
                                            className="group/variant flex flex-col rounded-md border-2 border-muted bg-popover hover:bg-accent-surface hover:text-foreground [&:has([data-state=checked])]:border-primary"
                                        >
                                            <Label
                                                htmlFor={`variant-${variant.id}`}
                                                className="flex cursor-pointer flex-col p-4"
                                            >
                                                <div className="flex w-full items-center justify-between gap-3">
                                                    <span className="text-base font-semibold">
                                                        {variant.name}
                                                    </span>
                                                    <div className="flex shrink-0 items-center gap-3">
                                                        {variant.in_stock ===
                                                            false && (
                                                            <span className="inline-flex rounded-full bg-danger-surface px-2 py-0.5 text-xs font-semibold text-danger">
                                                                Out of stock
                                                            </span>
                                                        )}
                                                        {variant.in_stock !==
                                                            false &&
                                                            isPriceOnRequest(
                                                                variant,
                                                            ) && (
                                                                <span className="inline-flex rounded-full bg-muted px-2 py-0.5 text-xs font-semibold text-muted-foreground">
                                                                    Price on
                                                                    request
                                                                </span>
                                                            )}
                                                        <ValidityBadge
                                                            months={
                                                                variant.validity_months
                                                            }
                                                            className="group-has-[[data-state=checked]]/variant:border-primary/30 group-has-[[data-state=checked]]/variant:bg-primary-surface group-has-[[data-state=checked]]/variant:text-primary-text"
                                                        />
                                                        <RadioGroupItem
                                                            value={variant.id.toString()}
                                                            id={`variant-${variant.id}`}
                                                        />
                                                    </div>
                                                </div>
                                                {hasVisiblePrice(variant) && (
                                                    <span className="mt-1 text-sm font-semibold text-primary-text tabular-nums">
                                                        {formatNpr(
                                                            variant.price_npr ??
                                                                0,
                                                        )}
                                                    </span>
                                                )}
                                                {variant.details && (
                                                    <span className="mt-1 text-sm font-normal text-muted-foreground">
                                                        {variant.details}
                                                    </span>
                                                )}
                                            </Label>
                                            <div className="-mt-2 flex flex-wrap items-center gap-2 pr-4 empty:hidden">
                                                {canReadVariantDetails(
                                                    variant,
                                                ) && (
                                                    <Button
                                                        type="button"
                                                        variant="link"
                                                        className="min-h-11 w-fit px-4 text-primary-text"
                                                        aria-haspopup="dialog"
                                                        aria-label={`View terms for ${variant.name}`}
                                                        onClick={(event) =>
                                                            openMembersDialog(
                                                                event.currentTarget,
                                                                variant,
                                                            )
                                                        }
                                                    >
                                                        <KeyRound aria-hidden />
                                                        View terms
                                                    </Button>
                                                )}
                                                <AdminEditLink
                                                    href={editVariant.url({
                                                        product,
                                                        variant,
                                                    })}
                                                    ariaLabel={`Edit variant ${variant.name}`}
                                                    className="mb-3 ml-auto"
                                                />
                                            </div>
                                        </div>
                                    ))}
                                </RadioGroup>
                            </div>
                        )}

                        {/* Color / Size selection for the chosen variant */}
                        {canViewVariants && variantColors.length > 0 && (
                            <VariantOptionSelector
                                id="color"
                                label="Color"
                                options={variantColors}
                                value={selectedColor}
                                onChange={setSelectedColor}
                                withSwatch
                            />
                        )}
                        {canViewVariants && variantSizes.length > 0 && (
                            <VariantOptionSelector
                                id="size"
                                label="Size"
                                options={variantSizes}
                                value={selectedSize}
                                onChange={setSelectedSize}
                            />
                        )}

                        {/* Guest fallback for digital products: no variant
                            selector, just the database-computed entry price,
                            shown in the same slot as the variant price above. */}
                        {showStartingPrice && (
                            <div>
                                <h3 className="mb-3 text-sm font-medium tracking-wider text-muted-foreground uppercase">
                                    Starting at
                                </h3>
                                <VariantPrice value={String(startingPrice)} />
                            </div>
                        )}

                        {auth.user &&
                            product.type === 'service' &&
                            product.service_detail?.requires_brief && (
                                <ServiceBriefForm
                                    brief={data.brief}
                                    setBrief={(val) => setData('brief', val)}
                                />
                            )}

                        {/* Add to Cart Actions */}
                        <div className="mt-2 flex flex-col gap-4">
                            {canReadMembersDetails && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    className="min-h-11 w-fit text-primary-text"
                                    aria-haspopup="dialog"
                                    onClick={(event) =>
                                        openMembersDialog(event.currentTarget)
                                    }
                                >
                                    <KeyRound aria-hidden />
                                    Read before you buy
                                </Button>
                            )}
                            <Button
                                size="lg"
                                className="h-14 w-fit text-lg"
                                onClick={handleAddToCart}
                                disabled={
                                    processing ||
                                    !selectedVariant ||
                                    selectedVariantIsOutOfStock ||
                                    selectedVariantIsOnRequest ||
                                    !auth.user ||
                                    needsColor ||
                                    needsSize
                                }
                            >
                                {selectedVariantIsOutOfStock
                                    ? 'Out of stock'
                                    : selectedVariantIsOnRequest
                                      ? 'Price on request'
                                      : auth.user
                                        ? 'Add to Cart'
                                        : 'Log in to Add to Cart'}
                            </Button>
                            {selectedVariantIsOnRequest &&
                                !selectedVariantIsOutOfStock &&
                                selectedVariant && (
                                    <div className="flex flex-col gap-2">
                                        <p className="text-sm text-muted-foreground">
                                            This option is sold on request.
                                            Message us for its price and we will
                                            set up your order.
                                        </p>
                                        <Button
                                            asChild
                                            variant="outline"
                                            className="min-h-11 w-fit"
                                        >
                                            <a
                                                href={`${whatsappHref}?text=${encodeURIComponent(`Hi, what is the price of ${product.title} (${selectedVariant.name})?`)}`}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                            >
                                                Ask for the price on WhatsApp
                                            </a>
                                        </Button>
                                    </div>
                                )}
                            {!auth.user && (
                                <p className="text-sm text-muted-foreground">
                                    You must{' '}
                                    <Link
                                        href={login()}
                                        className="text-foreground underline underline-offset-4"
                                    >
                                        log in
                                    </Link>{' '}
                                    to purchase this product.
                                </p>
                            )}
                        </div>
                    </div>

                    <div className="order-2 flex flex-col md:order-1">
                        {/* Desktop Title & Price (Hidden on Mobile) */}
                        <div className="hidden md:block">
                            <h1 className="mb-4 text-4xl leading-[1.2] font-extrabold tracking-tight text-balance sm:text-5xl lg:mb-6 lg:text-6xl">
                                {product.title}
                            </h1>
                            {product.categories &&
                                product.categories.length > 0 && (
                                    <div className="mb-8 flex flex-wrap gap-2 lg:mb-12">
                                        {product.categories.map((category) => (
                                            <CategoryPill
                                                key={category.id}
                                                name={category.name}
                                                href={showCategory(category)}
                                            />
                                        ))}
                                    </div>
                                )}

                            {canViewVariants &&
                                showPrice &&
                                !showVariantSelector && (
                                    <div className="mb-6 text-2xl font-semibold text-primary">
                                        {formatNpr(
                                            selectedVariant?.price_npr ?? 0,
                                        )}
                                    </div>
                                )}

                            <ProductTypeDetails
                                product={product}
                                className="mb-6"
                            />
                        </div>

                        {/* Product Gallery (Below Price) */}
                        {galleryImages.length > 0 && (
                            <div className="mb-8 grid grid-cols-2 gap-4 md:grid-cols-3">
                                {galleryImages.map((imgSrc, idx) => (
                                    <LightboxImageAnchor
                                        key={idx}
                                        src={imgSrc}
                                        alt={`${product.title} — image ${idx + 1} of ${galleryImages.length}`}
                                        ariaLabel={`View gallery image ${idx + 1} for ${product.title}`}
                                        width={400}
                                        height={400}
                                        className="aspect-square overflow-hidden rounded-md border-2 border-transparent transition-colors hover:border-primary/50"
                                        imageClassName="h-full w-full object-cover"
                                        onClick={(event) => {
                                            if (
                                                !shouldOpenLightboxFromClick(
                                                    event,
                                                )
                                            ) {
                                                return;
                                            }

                                            event.preventDefault();
                                            setMainImageIndex(
                                                product.image ? idx + 1 : idx,
                                            );
                                            setLightboxOpen(true);
                                        }}
                                    />
                                ))}
                            </div>
                        )}

                        <ProductDescription description={product.description} />

                        {/* Members-only description — the guard also keeps the
                            wrapper out of the DOM when the field is empty. */}
                        {membersDetails && (
                            <GlowCard
                                className="mb-8"
                                contentClassName="bg-linear-to-b from-primary-surface/70 to-card"
                            >
                                <div
                                    aria-hidden
                                    className="absolute inset-x-8 top-0 h-px bg-linear-to-r from-transparent via-primary/60 to-transparent"
                                />
                                <div className="flex items-center gap-3 border-b border-border/70 px-5 py-4 sm:px-6">
                                    <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-primary/10 text-primary-text ring-1 ring-primary/20">
                                        <KeyRound className="size-4" />
                                    </span>
                                    <div>
                                        <p className="text-xs font-semibold tracking-wider text-primary-text uppercase">
                                            Members only
                                        </p>
                                        <p className="text-sm text-muted-foreground">
                                            Read before you buy
                                        </p>
                                    </div>
                                </div>
                                <MembersTerms
                                    terms={membersDetails}
                                    className="mb-0 px-5 py-5 [--prose-marker:var(--primary-text)] sm:px-6 prose-headings:mb-3 prose-headings:text-foreground prose-h2:text-xl prose-h3:text-lg [&>*:first-child]:mt-0 [&>*:last-child]:mb-0 [&>div>*:first-child]:mt-0 [&>div>*:last-child]:mb-0"
                                />
                            </GlowCard>
                        )}
                    </div>
                </div>
            </main>
            {canReadAnyMembersDetails && (
                <Dialog
                    open={membersDialogOpen}
                    onOpenChange={setMembersDialogOpen}
                >
                    <DialogContent
                        className="grid max-h-[calc(100dvh-2rem)] grid-rows-[auto_minmax(0,1fr)_auto] gap-0 overflow-hidden p-0"
                        onOpenAutoFocus={(event) => {
                            event.preventDefault();
                            membersDialogTitle.current?.focus();
                        }}
                        onCloseAutoFocus={(event) => {
                            event.preventDefault();
                            membersDialogTrigger.current?.focus({
                                preventScroll: true,
                            });
                        }}
                    >
                        <DialogHeader className="border-b bg-primary-surface px-5 py-4 pr-12 text-left sm:px-6 sm:pr-12">
                            <DialogTitle
                                ref={membersDialogTitle}
                                tabIndex={-1}
                                className="flex items-center gap-2 leading-snug"
                            >
                                <KeyRound
                                    aria-hidden
                                    className="size-4 text-primary-text"
                                />
                                Members only
                            </DialogTitle>
                            <DialogDescription>
                                {dialogSubtitle}
                            </DialogDescription>
                        </DialogHeader>
                        <div className="min-w-0 overflow-y-auto overscroll-contain px-5 py-5 sm:px-6">
                            <MembersTerms
                                terms={dialogMembersDetails}
                                className="mb-0 break-words [--prose-marker:var(--primary-text)] prose-headings:text-foreground [&>div>*:first-child]:mt-0 [&>div>*:last-child]:mb-0"
                            />
                        </div>
                        <DialogFooter className="border-t px-5 py-3 sm:px-6">
                            <DialogClose asChild>
                                <Button type="button" className="min-h-11">
                                    Done
                                </Button>
                            </DialogClose>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>
            )}
        </>
    );
}

Show.layout = (page: React.ReactNode) => (
    <StorefrontLayout>{page}</StorefrontLayout>
);
