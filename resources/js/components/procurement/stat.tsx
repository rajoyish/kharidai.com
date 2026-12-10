import { Card, CardContent } from '@/components/ui/card';
import { cn } from '@/lib/utils';

/**
 * A headline figure with its label and an optional line of context. A
 * warning hint calls out something to act on, such as a wallet mismatch.
 */
export function Stat({
    label,
    value,
    hint,
    hintTone = 'muted',
}: {
    label: string;
    value: string;
    hint?: string;
    hintTone?: 'muted' | 'warning';
}) {
    return (
        <Card className="gap-1 py-4">
            <CardContent className="px-4">
                <div className="text-xs text-muted-foreground">{label}</div>
                <div className="text-xl font-semibold tabular-nums">
                    {value}
                </div>
                {hint && (
                    <div
                        className={cn(
                            'mt-0.5 text-xs',
                            hintTone === 'warning'
                                ? 'text-warning'
                                : 'text-muted-foreground',
                        )}
                    >
                        {hint}
                    </div>
                )}
            </CardContent>
        </Card>
    );
}
