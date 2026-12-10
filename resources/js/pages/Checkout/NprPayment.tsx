import { useForm } from '@inertiajs/react';
import { Upload } from 'lucide-react';
import { useRef, useState } from 'react';
import { toast } from 'sonner';

import { FloatingContactActions } from '@/components/floating-contact-actions';
import InputError from '@/components/input-error';
import { PaymentQrPanel } from '@/components/payment-qr-panel';
import { SeoHead } from '@/components/seo-head';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatNpr } from '@/lib/currency';
import {
    focusFirstInvalidField,
    formatErrorAnnouncement,
} from '@/lib/form-accessibility';
import { process as processNpr } from '@/routes/checkout/npr';

type Order = {
    id: number;
    /** The order's URL key; the id is never used in links. */
    uuid: string;
    order_number: string;
    total_amount: string;
    amount_due_now: string;
    balance_due: string;
    payment_option: string | null;
    currency: string;
};

export default function NprPayment({ order }: { order: Order }) {
    const formRef = useRef<HTMLFormElement>(null);
    const [errorAnnouncement, setErrorAnnouncement] = useState('');

    const { data, setData, post, processing, errors, progress } = useForm({
        receipt: null as File | null,
    });

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        setErrorAnnouncement('');

        if (!data.receipt) {
            toast.error('Please select a receipt image to upload');

            return;
        }

        post(processNpr.url(order.uuid), {
            preserveScroll: true,
            onError: (validationErrors) => {
                setErrorAnnouncement(formatErrorAnnouncement(validationErrors));
                requestAnimationFrame(() =>
                    focusFirstInvalidField(formRef.current, validationErrors),
                );
            },
        });
    };

    return (
        <>
            <SeoHead title="Complete Payment" />
            <div className="flex min-h-screen flex-col items-center justify-center bg-background px-4 py-12 text-foreground">
                <div className="w-full max-w-md space-y-8 rounded-xl border bg-card p-8 shadow-sm">
                    <div className="text-center">
                        <h1 className="text-2xl font-bold tracking-tight">
                            Complete Payment
                        </h1>
                        <p className="mt-2 text-muted-foreground">
                            Order {order.order_number}
                        </p>
                    </div>

                    <PaymentQrPanel
                        amountLabel={formatNpr(order.amount_due_now)}
                    >
                        {Number(order.balance_due) > 0 && (
                            <p className="mt-1 text-center text-sm text-muted-foreground">
                                Pay {formatNpr(order.amount_due_now)} now
                                (shipping). Remaining{' '}
                                {formatNpr(order.balance_due)} is collected on
                                delivery.
                            </p>
                        )}
                    </PaymentQrPanel>

                    <form
                        ref={formRef}
                        onSubmit={handleSubmit}
                        className="space-y-6"
                    >
                        <div
                            role="status"
                            aria-live="polite"
                            aria-atomic="true"
                            className="sr-only"
                        >
                            {errorAnnouncement}
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="receipt" className="font-semibold">
                                Upload Payment Receipt
                            </Label>
                            <p
                                id="receipt-hint"
                                className="mb-4 text-sm text-muted-foreground"
                            >
                                After successful payment, please upload a
                                screenshot of your payment receipt.
                            </p>
                            <div className="flex items-center gap-4">
                                <Input
                                    id="receipt"
                                    name="receipt"
                                    type="file"
                                    accept="image/*"
                                    required
                                    aria-invalid={Boolean(errors.receipt)}
                                    aria-describedby={
                                        errors.receipt
                                            ? 'receipt-hint receipt-error'
                                            : 'receipt-hint'
                                    }
                                    onChange={(e) =>
                                        setData(
                                            'receipt',
                                            e.target.files
                                                ? e.target.files[0]
                                                : null,
                                        )
                                    }
                                    className="cursor-pointer"
                                />
                            </div>
                            <InputError
                                id="receipt-error"
                                className="mt-1"
                                message={errors.receipt}
                            />
                        </div>

                        {progress && (
                            <div className="h-2.5 w-full rounded-full bg-secondary">
                                <div
                                    className="h-2.5 rounded-full bg-primary"
                                    style={{ width: `${progress.percentage}%` }}
                                ></div>
                            </div>
                        )}

                        <Button
                            type="submit"
                            className="w-fit"
                            size="lg"
                            disabled={processing || !data.receipt}
                        >
                            <Upload className="mr-2 h-4 w-4" />
                            Submit Receipt
                        </Button>
                    </form>
                </div>
            </div>
            <FloatingContactActions />
        </>
    );
}
