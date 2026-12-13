import { useId } from 'react';

import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useDebouncedSearch } from '@/hooks/use-debounced-search';
import { cn } from '@/lib/utils';

/**
 * Debounced storefront search box: a pill-shaped input on a pill-shaped card.
 * The request behaviour, including the `only` contract, lives in
 * {@link useDebouncedSearch}.
 *
 * Both are fully rounded, so the corners nest perfectly: a pill's radius is
 * half its height, and the input is the card's height less twice the gap
 * (padding plus border), so its radius is exactly the card's minus that gap.
 * `className` places the card; its shape belongs here.
 */
export function StorefrontSearch({
    href,
    only,
    currentSearch,
    placeholder = 'Search categories or products...',
    label,
    className,
}: {
    href: string;
    only: string[];
    currentSearch: string;
    placeholder?: string;
    label?: string;
    className?: string;
}) {
    const inputId = useId();
    const [searchQuery, setSearchQuery] = useDebouncedSearch({
        href,
        currentSearch,
        only,
    });

    return (
        <div
            className={cn(
                'rounded-full border border-border bg-card p-2 shadow-sm',
                className,
            )}
        >
            <Label htmlFor={inputId} className="sr-only">
                {label ?? placeholder}
            </Label>
            <Input
                id={inputId}
                type="search"
                enterKeyHint="search"
                placeholder={placeholder}
                value={searchQuery}
                onChange={(event) => setSearchQuery(event.target.value)}
                className="h-12 w-full rounded-full border-input bg-card px-5 text-base focus-visible:ring-ring"
            />
        </div>
    );
}
