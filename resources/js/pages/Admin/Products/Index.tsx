import { Link, router } from '@inertiajs/react';
import {
    BookOpen,
    EllipsisVertical,
    Eye,
    EyeOff,
    ExternalLink,
    Merge,
    PackageCheck,
    PackageX,
    Trash2,
    X,
} from 'lucide-react';
import { useState } from 'react';
import {
    batch,
    create,
    destroy as destroyProduct,
    edit,
    index as productsIndex,
    toggleStock,
    toggleVisibility,
} from '@/actions/App/Http/Controllers/Admin/ProductController';
import { index as productGuides } from '@/actions/App/Http/Controllers/Admin/ProductGuideController';
import { index as productVariants } from '@/actions/App/Http/Controllers/Admin/ProductVariantController';
import { ConfirmDialog } from '@/components/confirm-dialog';
import { ImagePlaceholder } from '@/components/image-placeholder';
import { MergeProductDialog } from '@/components/merge-product-dialog';
import type { MergeTarget } from '@/components/merge-product-dialog';
import { PagePanel } from '@/components/page-panel';
import { PaginationLinks } from '@/components/pagination-links';
import type { PaginationLink } from '@/components/pagination-links';
import { CatalogStatsOverview } from '@/components/products/catalog-stats';
import type { CatalogStats } from '@/components/products/catalog-stats';
import { SearchFilter } from '@/components/search-filter';
import { SeoHead } from '@/components/seo-head';
import { TruncatedText } from '@/components/truncated-text';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Switch } from '@/components/ui/switch';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { cn } from '@/lib/utils';
import { show as showStorefrontProduct } from '@/routes/products';

type Product = {
    id: number;
    title: string;
    description: string;
    image: string;
    slug: string;
    type: 'physical' | 'digital' | 'service';
    in_stock: boolean;
    /** Hand-set switch that lists or hides the product on the storefront. */
    is_visible: boolean;
    /** False once every variant is out of stock, which unlists the product. */
    has_variant_in_stock: boolean;
    categories?: {
        id: number;
        name: string;
    }[];
    variants?: { id: number; name: string; in_stock: boolean }[];
};

type ProductTypeOption = {
    value: string;
    label: string;
};

const formatCount = (count: number) => count.toLocaleString('en-US');

type BatchAction = 'show' | 'hide' | 'in_stock' | 'out_of_stock' | 'delete';

const BATCH_ACTIONS: {
    action: Exclude<BatchAction, 'delete'>;
    label: string;
    icon: typeof Eye;
}[] = [
    { action: 'show', label: 'Show', icon: Eye },
    { action: 'hide', label: 'Hide', icon: EyeOff },
    { action: 'in_stock', label: 'In stock', icon: PackageCheck },
    { action: 'out_of_stock', label: 'Out of stock', icon: PackageX },
];

const PRODUCT_IMAGE_COLUMN_CLASSES = 'w-22 min-w-22 max-w-22 px-4';
const PRODUCT_STATUS_COLUMN_CLASSES = 'w-33 min-w-33';
const PRODUCT_VISIBLE_COLUMN_CLASSES = 'w-20 min-w-20';

export default function ProductsIndex({
    products: paginatedProducts,
    stats,
    productTypes,
    filters,
    mergeTargets,
}: {
    products: {
        data: Product[];
        links: PaginationLink[];
        from: number | null;
        to: number | null;
        total: number;
    };
    stats: CatalogStats;
    productTypes: ProductTypeOption[];
    filters: { type: string | null; search?: string };
    /** Loaded on demand when the merge dialog first opens. */
    mergeTargets?: MergeTarget[];
}) {
    const products = paginatedProducts.data;

    /**
     * Ids ticked for a batch action. Only ids on the current page count, so a
     * selection never reaches products the admin can no longer see after
     * paging, filtering or searching.
     */
    const [selectedIds, setSelectedIds] = useState<Set<number>>(new Set());
    const selectedProductIds = products
        .filter((product) => selectedIds.has(product.id))
        .map((product) => product.id);
    const hasSelection = selectedProductIds.length > 0;
    const allSelected =
        products.length > 0 && selectedProductIds.length === products.length;
    const [runningBatchAction, setRunningBatchAction] =
        useState<BatchAction | null>(null);
    const [confirmingBatchDelete, setConfirmingBatchDelete] = useState(false);

    const toggleProductSelection = (id: number) => {
        setSelectedIds((current) => {
            const next = new Set(current);

            if (!next.delete(id)) {
                next.add(id);
            }

            return next;
        });
    };

    const toggleAllProducts = () => {
        setSelectedIds(
            allSelected
                ? new Set()
                : new Set(products.map((product) => product.id)),
        );
    };

    const runBatchAction = (action: BatchAction) => {
        setRunningBatchAction(action);

        router.post(
            batch().url,
            { action, ids: selectedProductIds },
            {
                preserveScroll: true,
                onSuccess: () => setSelectedIds(new Set()),
                onFinish: () => setRunningBatchAction(null),
            },
        );
    };

    const [deletingProductId, setDeletingProductId] = useState<number | null>(
        null,
    );
    /**
     * The product awaiting delete confirmation. One dialog is driven by this
     * value rather than one per row, so the table stays cheap to render.
     */
    const [productToDelete, setProductToDelete] = useState<Product | null>(
        null,
    );

    const handleTypeChange = (type: string) => {
        router.get(
            productsIndex().url,
            {
                // "all" (rather than omitting the type) tells the server to
                // forget the remembered filter instead of restoring it.
                type: type || 'all',
                ...(filters.search ? { search: filters.search } : {}),
            },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
            },
        );
    };

    /** The duplicate product whose variants are being merged elsewhere. */
    const [productToMerge, setProductToMerge] = useState<Product | null>(null);

    const [togglingVisibilityProductId, setTogglingVisibilityProductId] =
        useState<number | null>(null);

    const handleToggleVisibility = (product: Product) => {
        setTogglingVisibilityProductId(product.id);

        router.patch(
            toggleVisibility(product).url,
            {},
            {
                preserveScroll: true,
                onFinish: () => {
                    setTogglingVisibilityProductId(null);
                },
            },
        );
    };

    const handleDelete = (product: Product) => {
        setDeletingProductId(product.id);

        router.delete(destroyProduct(product), {
            preserveScroll: true,
            onFinish: () => {
                setDeletingProductId(null);
            },
        });
    };

    return (
        <>
            <SeoHead title="Products Management" />

            <PagePanel
                title="Products"
                variant="transparent"
                actions={
                    <div className="flex w-full flex-col items-start gap-4 sm:w-auto sm:flex-row sm:items-center">
                        <SearchFilter
                            href={productsIndex().url}
                            currentSearch={filters.search ?? ''}
                            placeholder="Search products..."
                            params={{ type: filters.type ?? undefined }}
                        />
                        <Button asChild className="w-fit">
                            <Link href={create()}>Add Product</Link>
                        </Button>
                    </div>
                }
            >
                <ToggleGroup
                    type="single"
                    variant="outline"
                    value={filters.type ?? ''}
                    onValueChange={handleTypeChange}
                    className="mb-4 w-fit"
                >
                    <ToggleGroupItem value="">All</ToggleGroupItem>
                    {productTypes.map((option) => (
                        <ToggleGroupItem
                            key={option.value}
                            value={option.value}
                        >
                            {option.label}
                        </ToggleGroupItem>
                    ))}
                </ToggleGroup>

                <CatalogStatsOverview stats={stats} />

                {/*
                    Always rendered, so ticking the first row does not push the
                    table down under the cursor; the actions wake up once a
                    product is selected.
                */}
                <div
                    role="toolbar"
                    aria-label="Batch actions for selected products"
                    className="mb-3 flex flex-wrap items-center gap-2 rounded-lg border bg-muted/50 px-3 py-2"
                >
                    <span className="mr-1 text-sm font-medium tabular-nums">
                        {hasSelection
                            ? `${selectedProductIds.length} selected`
                            : 'Select products for batch actions'}
                    </span>
                    {BATCH_ACTIONS.map(({ action, label, icon: Icon }) => (
                        <Button
                            key={action}
                            variant="outline"
                            size="sm"
                            className="h-8"
                            disabled={
                                !hasSelection || runningBatchAction !== null
                            }
                            onClick={() => runBatchAction(action)}
                        >
                            <Icon />
                            {label}
                        </Button>
                    ))}
                    <Button
                        variant="outline"
                        size="sm"
                        className="h-8 text-destructive hover:text-destructive"
                        disabled={!hasSelection || runningBatchAction !== null}
                        onClick={() => setConfirmingBatchDelete(true)}
                    >
                        <Trash2 />
                        Delete
                    </Button>
                    <Button
                        variant="ghost"
                        size="sm"
                        className={cn(
                            'ml-auto h-8',
                            !hasSelection && 'invisible',
                        )}
                        onClick={() => setSelectedIds(new Set())}
                    >
                        <X />
                        Clear
                    </Button>
                </div>

                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead className="w-10 pr-0">
                                <Checkbox
                                    checked={
                                        allSelected
                                            ? true
                                            : selectedProductIds.length > 0
                                              ? 'indeterminate'
                                              : false
                                    }
                                    onCheckedChange={toggleAllProducts}
                                    disabled={products.length === 0}
                                    aria-label="Select all products on this page"
                                />
                            </TableHead>
                            <TableHead className={PRODUCT_IMAGE_COLUMN_CLASSES}>
                                Image
                            </TableHead>
                            <TableHead>Title</TableHead>
                            <TableHead>Category</TableHead>
                            <TableHead
                                className={PRODUCT_STATUS_COLUMN_CLASSES}
                            >
                                Status
                            </TableHead>
                            <TableHead
                                className={PRODUCT_VISIBLE_COLUMN_CLASSES}
                            >
                                Visible
                            </TableHead>
                            <TableHead className="text-right">
                                Actions
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {products.map((product) => (
                            <TableRow
                                key={product.id}
                                data-state={
                                    selectedIds.has(product.id)
                                        ? 'selected'
                                        : undefined
                                }
                            >
                                <TableCell className="w-10 pr-0">
                                    <Checkbox
                                        checked={selectedIds.has(product.id)}
                                        onCheckedChange={() =>
                                            toggleProductSelection(product.id)
                                        }
                                        aria-label={`Select ${product.title}`}
                                    />
                                </TableCell>
                                <TableCell
                                    className={PRODUCT_IMAGE_COLUMN_CLASSES}
                                >
                                    {product.image ? (
                                        <img
                                            src={`/storage/${product.image}`}
                                            alt={product.title}
                                            className="h-10 w-10 rounded object-cover shadow-sm"
                                        />
                                    ) : (
                                        <ImagePlaceholder
                                            title={product.title}
                                            show="initial"
                                            className="h-10 w-10 rounded text-base shadow-sm"
                                        />
                                    )}
                                </TableCell>
                                <TableCell className="max-w-50 font-medium sm:max-w-50 md:max-w-75 lg:max-w-100">
                                    <TruncatedText>
                                        {product.title}
                                    </TruncatedText>
                                </TableCell>
                                <TableCell>
                                    {product.categories &&
                                    product.categories.length > 0 ? (
                                        <div className="flex flex-wrap gap-1">
                                            {product.categories.map(
                                                (category) => (
                                                    <Badge
                                                        key={category.id}
                                                        variant="neutral"
                                                    >
                                                        {category.name}
                                                    </Badge>
                                                ),
                                            )}
                                        </div>
                                    ) : (
                                        <span className="text-xs text-muted-foreground italic">
                                            Uncategorized
                                        </span>
                                    )}
                                </TableCell>
                                <TableCell
                                    className={PRODUCT_STATUS_COLUMN_CLASSES}
                                >
                                    <span
                                        className={`inline-flex rounded-full px-2 py-0.5 text-[10px] font-bold tracking-wider whitespace-nowrap uppercase ${product.in_stock && product.has_variant_in_stock ? 'bg-success-surface text-success' : 'bg-danger-surface text-danger'}`}
                                    >
                                        {!product.in_stock
                                            ? 'Out of Stock'
                                            : product.has_variant_in_stock
                                              ? 'In Stock'
                                              : 'Variants out'}
                                    </span>
                                </TableCell>
                                <TableCell
                                    className={PRODUCT_VISIBLE_COLUMN_CLASSES}
                                >
                                    <Switch
                                        checked={product.is_visible}
                                        onCheckedChange={() =>
                                            handleToggleVisibility(product)
                                        }
                                        disabled={
                                            togglingVisibilityProductId ===
                                            product.id
                                        }
                                        aria-label={`${product.is_visible ? 'Hide' : 'Show'} ${product.title} on the storefront`}
                                    />
                                </TableCell>
                                <TableCell className="flex h-18 items-center justify-end gap-1.5">
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        className="h-8 px-2.5 text-xs hover:bg-muted"
                                        asChild
                                    >
                                        <Link href={edit(product)}>Edit</Link>
                                    </Button>
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        className="h-8 px-2.5 text-xs hover:bg-muted"
                                        asChild
                                    >
                                        <Link href={productVariants(product)}>
                                            Variants
                                        </Link>
                                    </Button>
                                    <DropdownMenu>
                                        <DropdownMenuTrigger asChild>
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                className="size-8"
                                                aria-label={`More actions for ${product.title}`}
                                                disabled={
                                                    deletingProductId ===
                                                    product.id
                                                }
                                            >
                                                <EllipsisVertical className="size-4" />
                                            </Button>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent
                                            align="end"
                                            className="w-48"
                                        >
                                            <DropdownMenuItem asChild>
                                                <a
                                                    href={showStorefrontProduct.url(
                                                        product,
                                                    )}
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                >
                                                    <ExternalLink />
                                                    View on storefront
                                                </a>
                                            </DropdownMenuItem>
                                            <DropdownMenuItem
                                                onSelect={() =>
                                                    router.patch(
                                                        toggleStock(product)
                                                            .url,
                                                        {},
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    )
                                                }
                                            >
                                                {product.in_stock ? (
                                                    <>
                                                        <PackageX />
                                                        Mark out of stock
                                                    </>
                                                ) : (
                                                    <>
                                                        <PackageCheck />
                                                        Mark in stock
                                                    </>
                                                )}
                                            </DropdownMenuItem>
                                            {product.type !== 'service' && (
                                                <>
                                                    <DropdownMenuSeparator />
                                                    <DropdownMenuItem asChild>
                                                        <Link
                                                            href={productGuides(
                                                                product,
                                                            )}
                                                        >
                                                            <BookOpen />
                                                            Guides
                                                        </Link>
                                                    </DropdownMenuItem>
                                                </>
                                            )}
                                            {product.type !== 'service' &&
                                                (product.variants?.length ??
                                                    0) > 0 && (
                                                    <DropdownMenuItem
                                                        onSelect={() =>
                                                            setProductToMerge(
                                                                product,
                                                            )
                                                        }
                                                    >
                                                        <Merge />
                                                        Merge into product
                                                    </DropdownMenuItem>
                                                )}
                                            <DropdownMenuSeparator />
                                            <DropdownMenuItem
                                                variant="destructive"
                                                onSelect={() =>
                                                    setProductToDelete(product)
                                                }
                                            >
                                                <Trash2 />
                                                Delete
                                            </DropdownMenuItem>
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                </TableCell>
                            </TableRow>
                        ))}
                        {products.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={7}
                                    className="h-24 text-center text-muted-foreground"
                                >
                                    {filters.search
                                        ? 'No products match your search.'
                                        : 'No products found.'}
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>

                {paginatedProducts.from !== null && (
                    <p className="pt-3 text-center text-xs text-muted-foreground tabular-nums">
                        Showing {formatCount(paginatedProducts.from)}–
                        {formatCount(paginatedProducts.to ?? 0)} of{' '}
                        {formatCount(paginatedProducts.total)}
                    </p>
                )}
                <PaginationLinks
                    links={paginatedProducts.links}
                    label="Product pages"
                    only={['products']}
                />
            </PagePanel>

            {productToMerge && (
                <MergeProductDialog
                    key={productToMerge.id}
                    product={productToMerge}
                    targets={mergeTargets}
                    onClose={() => setProductToMerge(null)}
                />
            )}

            {confirmingBatchDelete && (
                <ConfirmDialog
                    title={`Delete ${selectedProductIds.length} selected ${selectedProductIds.length === 1 ? 'product' : 'products'}?`}
                    description="This permanently removes them along with their variants and cannot be undone. Products that are part of an order are skipped."
                    onConfirm={() => runBatchAction('delete')}
                    onOpenChange={() => setConfirmingBatchDelete(false)}
                />
            )}

            {productToDelete && (
                <ConfirmDialog
                    title="Are you sure you want to delete this product?"
                    description={
                        <>
                            This permanently removes &ldquo;
                            {productToDelete.title}&rdquo; along with its
                            variants and cannot be undone.
                        </>
                    }
                    onConfirm={() => handleDelete(productToDelete)}
                    onOpenChange={() => setProductToDelete(null)}
                />
            )}
        </>
    );
}

ProductsIndex.layout = {
    breadcrumbs: [{ title: 'Products', href: productsIndex().url }],
};
