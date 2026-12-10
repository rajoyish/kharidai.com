import { Link } from '@inertiajs/react';
import { cn } from '@/lib/utils';

export type PaginationLink = {
    url: string | null;
    label: string;
    active: boolean;
};

const HTML_ENTITIES: Record<string, string> = {
    '&laquo;': '\u00AB',
    '&raquo;': '\u00BB',
    '&lsaquo;': '\u2039',
    '&rsaquo;': '\u203A',
    '&hellip;': '\u2026',
    '&nbsp;': '\u00A0',
    '&amp;': '&',
    '&lt;': '<',
    '&gt;': '>',
    '&quot;': '"',
    '&#039;': "'",
    '&#39;': "'",
};

/**
 * Decode the HTML entities Laravel's paginator puts in link labels (such as
 * `&laquo; Previous` and `Next &raquo;`) into plain text without touching an
 * HTML parser or `dangerouslySetInnerHTML`.
 */
export function decodePaginationLabel(label: string): string {
    return label.replace(/&(?:[a-z]+|#\d+|#x[0-9a-f]+);/gi, (entity) => {
        const mapped = HTML_ENTITIES[entity.toLowerCase()];

        if (mapped !== undefined) {
            return mapped;
        }

        if (entity.startsWith('&#x') || entity.startsWith('&#X')) {
            const code = Number.parseInt(entity.slice(3, -1), 16);

            return Number.isNaN(code) ? entity : String.fromCodePoint(code);
        }

        if (entity.startsWith('&#')) {
            const code = Number.parseInt(entity.slice(2, -1), 10);

            return Number.isNaN(code) ? entity : String.fromCodePoint(code);
        }

        return entity;
    });
}

/**
 * Page links for a Laravel paginator. Renders nothing for a single page.
 *
 * Pass `only` when the page holds other state worth keeping, such as a form in
 * progress: the visit then reloads just that list, and keeps scroll position
 * and component state so nothing typed elsewhere on the page is lost.
 */
export function PaginationLinks({
    links,
    label,
    only,
    className,
    preserveScroll = true,
    preserveState = true,
}: {
    links: PaginationLink[];
    /** Names the navigation for screen readers, e.g. "Price history pages". */
    label: string;
    only?: string[];
    className?: string;
    preserveScroll?: boolean;
    preserveState?: boolean;
}) {
    // Laravel always sends "Previous" and "Next", so three links is one page.
    if (links.length <= 3) {
        return null;
    }

    return (
        <nav
            className={cn(
                'flex flex-wrap items-center justify-center gap-1 pt-3',
                className,
            )}
            aria-label={label}
        >
            {links.map((link, index) => {
                const text = decodePaginationLabel(link.label);

                return link.url ? (
                    <Link
                        key={index}
                        href={link.url}
                        only={only}
                        preserveScroll={preserveScroll}
                        preserveState={preserveState}
                        aria-current={link.active ? 'page' : undefined}
                        className={cn(
                            'rounded-md px-3 py-1 text-sm transition-colors',
                            link.active
                                ? 'bg-primary text-primary-foreground'
                                : 'text-muted-foreground hover:bg-muted',
                        )}
                    >
                        {text}
                    </Link>
                ) : (
                    <span
                        key={index}
                        className="px-3 py-1 text-sm text-muted-foreground opacity-50"
                    >
                        {text}
                    </span>
                );
            })}
        </nav>
    );
}
