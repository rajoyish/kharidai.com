import { cn } from '@/lib/utils';

type ImagePlaceholderProps = {
    className?: string;
    /** The name the missing image stands for; when given, part of it is shown. */
    title?: string;
    /**
     * How much of the title to show: `initial` for slots too small for a word
     * (marquee circles, list thumbnails), `word` for the title's first word.
     */
    show?: 'initial' | 'word';
};

/**
 * The part of a title a placeholder shows: its first word ("ChatGPT Plus"
 * becomes "ChatGPT") or that word's first character, upper-cased ("C").
 */
export function placeholderText(
    title: string,
    show: 'initial' | 'word',
): string {
    const firstWord = title.trim().split(/\s+/)[0] ?? '';

    if (show === 'word') {
        return firstWord;
    }

    return (Array.from(firstWord)[0] ?? '').toUpperCase();
}

/**
 * Fills the space of a missing image with the brand gradient of the default
 * button, so an empty slot reads as part of the design rather than a grey box.
 * With a title it centres a short form of the name on the gradient. It is
 * hidden from assistive tech, since the name is always shown beside it.
 * Rendered as a `span` so it is valid inside links and buttons.
 */
export function ImagePlaceholder({
    className,
    title,
    show = 'word',
}: ImagePlaceholderProps) {
    const text = title ? placeholderText(title, show) : '';

    return (
        <span
            aria-hidden
            data-slot="image-placeholder"
            className={cn(
                'flex items-center justify-center overflow-hidden bg-linear-to-tr/oklab from-brand-blend-from to-brand-blend-to font-semibold text-brand-blend-foreground select-none',
                className,
            )}
        >
            {text && (
                <span className="max-w-full truncate px-[8%] leading-none">
                    {text}
                </span>
            )}
        </span>
    );
}
