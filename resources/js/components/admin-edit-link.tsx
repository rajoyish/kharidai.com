import { Link, usePage } from '@inertiajs/react';
import { Pencil } from 'lucide-react';

import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';

/**
 * A small "Edit" shortcut into the admin panel, rendered only for admins so
 * shoppers never see it. The server still guards the admin route itself.
 */
export function AdminEditLink({
    href,
    label = 'Edit',
    ariaLabel,
    className,
}: {
    href: string;
    label?: string;
    ariaLabel?: string;
    className?: string;
}) {
    const { auth } = usePage<PageProps>().props;

    if (!auth.user?.is_admin) {
        return null;
    }

    return (
        <Button
            asChild
            size="sm"
            variant="outline"
            className={cn('min-h-9 w-fit gap-1.5', className)}
        >
            <Link href={href} aria-label={ariaLabel}>
                <Pencil aria-hidden />
                {label}
            </Link>
        </Button>
    );
}
