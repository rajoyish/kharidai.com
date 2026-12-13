import { Link } from '@inertiajs/react';
import { ArrowUpRight } from 'lucide-react';

import { AdminEditLink } from '@/components/admin-edit-link';
import { ImagePlaceholder } from '@/components/image-placeholder';
import { TruncatedText } from '@/components/truncated-text';
import { Badge } from '@/components/ui/badge';
import { formatNpr } from '@/lib/currency';
import { LINK_PREFETCH } from '@/lib/prefetch';
import { edit as editProduct } from '@/routes/admin/products';
import { show as showProduct } from '@/routes/products';
import type { StorefrontProduct } from '@/types';

function formatStartingPrice(product: StorefrontProduct): string | null {
    const cents = product.starting_price_cents;

    // No priced variant (null) or a price-on-request placeholder (0) shows no
    // "Starting at" line, matching the product detail page.
    if (cents == null || cents <= 0) {
        return null;
    }

    return formatNpr(cents / 100);
}

export function StorefrontProductCard({
    product,
}: {
    product: StorefrontProduct;
}) {
    const startingPrice = formatStartingPrice(product);

    return (
        // The hover lift lives on this wrapper so the card stays raised while
        // the pointer is on the admin Edit button laid over it.
        <div className="group relative transition-transform duration-300 ease-out hover:-translate-y-1">
            <StorefrontProductCardLink
                product={product}
                startingPrice={startingPrice}
            />
            {/* A sibling of the card link, since links cannot nest. */}
            <AdminEditLink
                href={editProduct.url(product)}
                ariaLabel={`Edit ${product.title}`}
                className="absolute top-7 right-7 bg-background/90 shadow-sm backdrop-blur"
            />
        </div>
    );
}

function StorefrontProductCardLink({
    product,
    startingPrice,
}: {
    product: StorefrontProduct;
    startingPrice: string | null;
}) {
    return (
        <Link
            href={showProduct(product)}
            prefetch={LINK_PREFETCH}
            className="block rounded-2xl border border-border bg-card p-5 shadow-sm transition-[box-shadow,border-color] duration-300 ease-out group-hover:border-primary/40 group-hover:shadow-lg"
        >
            {/* Nested corners: inset 13px (20px padding pulled in by 8px, plus
                the 1px border), so the radius is the card's minus 13px. */}
            <div className="-mx-2 -mt-2 mb-5 aspect-[4/3] overflow-hidden rounded-[calc(var(--radius-2xl)-13px)] bg-muted">
                {product.image ? (
                    <img
                        src={`/storage/${product.image}`}
                        alt={product.image_alt ?? product.title}
                        width={640}
                        height={480}
                        loading="lazy"
                        decoding="async"
                        className="h-full w-full object-cover transition-transform duration-500 group-hover:scale-[1.04]"
                    />
                ) : (
                    <ImagePlaceholder
                        title={product.title}
                        className="size-full text-3xl tracking-tight md:text-4xl"
                    />
                )}
            </div>

            <div className="flex items-start justify-between gap-4">
                <div className="min-w-0 flex-1">
                    <div className="mb-1 flex items-center gap-2">
                        <TruncatedText asChild title={product.title}>
                            <h3 className="min-w-0 text-lg leading-tight font-semibold text-card-foreground">
                                {product.title}
                            </h3>
                        </TruncatedText>
                        {product.type === 'physical' && (
                            <Badge
                                variant="neutral"
                                className="h-5 py-0 text-xs"
                            >
                                Physical
                            </Badge>
                        )}
                        {product.type === 'service' && (
                            <Badge variant="info" className="h-5 py-0 text-xs">
                                Service
                            </Badge>
                        )}
                    </div>
                    {startingPrice && (
                        <p className="mt-1 text-sm font-medium text-muted-foreground">
                            Starting at{' '}
                            <span className="text-base font-semibold text-primary-text">
                                {startingPrice}
                            </span>
                        </p>
                    )}
                </div>
                <span className="mt-0.5 rounded-full bg-accent p-2 text-accent-foreground transition-colors duration-200 group-hover:bg-accent-hover">
                    <ArrowUpRight className="h-4 w-4" />
                </span>
            </div>
        </Link>
    );
}
