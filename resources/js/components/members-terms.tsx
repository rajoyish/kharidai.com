import Markdown from 'markdown-to-jsx/react';
import type { MarkdownToJSX } from 'markdown-to-jsx/react';
import {
    Children,
    createContext,
    createElement,
    isValidElement,
    useContext,
} from 'react';
import type { ComponentPropsWithoutRef, ReactNode } from 'react';

import { productDescriptionMarkdownOptions } from '@/components/product-description';
import { normalizeProductDescriptionMarkdown } from '@/lib/product-description-markdown';
import { termsIconFor } from '@/lib/terms-icons';
import { cn } from '@/lib/utils';

/** Set inside a list item, so its paragraph does not draw a second icon. */
const InsideListItem = createContext(false);

function textOf(node: ReactNode): string {
    if (typeof node === 'string' || typeof node === 'number') {
        return String(node);
    }

    if (Array.isArray(node)) {
        return node.map(textOf).join('');
    }

    if (isValidElement<{ children?: ReactNode }>(node)) {
        return textOf(node.props.children);
    }

    return '';
}

/**
 * Drop a typed "- " or "• " at the start of a line: the icon replaces it.
 */
function withoutTypedBullet(children: ReactNode): ReactNode {
    const nodes = Children.toArray(children);
    const [first] = nodes;

    if (typeof first !== 'string' || !/^\s*[-•–]\s+/.test(first)) {
        return children;
    }

    return [first.replace(/^\s*[-•–]\s+/, ''), ...nodes.slice(1)];
}

/**
 * A paragraph that heads the lines after it rather than stating a term: a
 * lead-in ending in a colon, or a label that is nothing but bold text, such
 * as "**Warranty**". It stays plain, so the icon is not repeated below it.
 */
function introducesLines(children: ReactNode): boolean {
    const nodes = Children.toArray(children).filter(
        (node) => typeof node !== 'string' || node.trim() !== '',
    );
    const isBoldLabel =
        nodes.length === 1 &&
        isValidElement(nodes[0]) &&
        nodes[0].type === 'strong';

    return isBoldLabel || textOf(children).trim().endsWith(':');
}

function TermsLine({
    children,
    as: Tag,
    className,
}: {
    children: ReactNode;
    as: 'div' | 'li';
    className?: string;
}) {
    return (
        <Tag className={cn('flex gap-3', className)}>
            <span
                aria-hidden
                className="mt-[calc((1lh-1.5rem)/2)]! flex size-6 shrink-0 items-center justify-center rounded-full bg-primary/10 text-primary-text"
            >
                {createElement(termsIconFor(textOf(children)), {
                    className: 'size-3.5',
                })}
            </span>
            <div className="min-w-0 flex-1">{withoutTypedBullet(children)}</div>
        </Tag>
    );
}

function TermsParagraph({ children, ...props }: ComponentPropsWithoutRef<'p'>) {
    if (useContext(InsideListItem)) {
        return (
            // The editor's own spacing classes (`-mb-2` and the like) are
            // dropped: the list sets one rhythm for every line.
            <p className="my-0!">{children}</p>
        );
    }

    if (introducesLines(children)) {
        return <p {...props}>{children}</p>;
    }

    return (
        <TermsLine as="div" className="my-2.5!">
            <p className="my-0!">{children}</p>
        </TermsLine>
    );
}

function TermsListItem({ children }: ComponentPropsWithoutRef<'li'>) {
    return (
        <InsideListItem.Provider value={true}>
            <TermsLine as="li" className="my-2.5! ps-0!">
                {children}
            </TermsLine>
        </InsideListItem.Provider>
    );
}

/**
 * The editor saves lists with layout classes of its own, such as a 12px
 * `leading-3` that squeezes wrapped lines together. Only the items are kept.
 */
function TermsList({ children }: ComponentPropsWithoutRef<'ul'>) {
    return <ul className="my-2.5! list-none ps-0!">{children}</ul>;
}

const membersTermsMarkdownOptions = {
    ...productDescriptionMarkdownOptions,
    overrides: {
        ...productDescriptionMarkdownOptions.overrides,
        p: { component: TermsParagraph },
        li: { component: TermsListItem },
        ul: { component: TermsList },
    },
} satisfies MarkdownToJSX.Options;

/**
 * Members-only terms with an icon beside each line, picked from its wording
 * (a shield for warranty, a link for activation links, and so on), so every
 * set of terms gets icons without anyone choosing them. Headings stay plain.
 */
export function MembersTerms({
    terms,
    className,
}: {
    terms?: string | null;
    className?: string;
}) {
    if (!terms) {
        return null;
    }

    return (
        <div
            className={cn(
                'prose max-w-none text-muted-foreground dark:prose-invert prose-a:break-words',
                className,
            )}
        >
            <Markdown options={membersTermsMarkdownOptions}>
                {normalizeProductDescriptionMarkdown(terms)}
            </Markdown>
        </div>
    );
}
