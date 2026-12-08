import { Badge } from '@/components/ui/badge';

export function SubscriptionStatusBadge({ isExpired }: { isExpired: boolean }) {
    if (!isExpired) {
        return <span className="text-muted-foreground">-</span>;
    }

    return <Badge variant="danger">Expired</Badge>;
}
