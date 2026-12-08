import { Link, router } from '@inertiajs/react';
import {
    BookOpen,
    EllipsisVertical,
    ExternalLink,
    Merge,
    PackageCheck,
    PackageX,
    Trash2,
} from 'lucide-react';
import { useState } from 'react';
import {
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
import { SearchFilter } from '@/components/search-filter';
import { SeoHead } from '@/components/seo-head';
import { TruncatedText } from '@/components/truncated-text';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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

const PRODUCT_IMAGE_COLUMN_CLASSES = 'w-22 min-w-22 max-w-22 px-4';
const PRODUCT_STATUS_COLUMN_CLASSES = 'w-33 min-w-33';
const PRODUCT_VISIBLE_COLUMN_CLASSES = 'w-20 min-w-20';

export default function ProductsIndex({
    products,
    productTypes,
    filters,
    mergeTargets,
}: {
    products: Product[];
    productTypes: ProductTypeOption[];
    filters: { type: string | null; search?: string };
    /** Loaded on demand when the merge dialog first opens. */
    mergeTargets?: MergeTarget[];
}) {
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

                <Table>
                    <TableHeader>
                        <TableRow>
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
                            <TableRow key={product.id}>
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
                                                        variant="secondary"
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
                                    colSpan={6}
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
            </PagePanel>

            {productToMerge && (
                <MergeProductDialog
                    key={productToMerge.id}
                    product={productToMerge}
                    targets={mergeTargets}
                    onClose={() => setProductToMerge(null)}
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
