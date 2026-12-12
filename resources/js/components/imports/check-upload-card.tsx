import { useForm, useHttp } from '@inertiajs/react';
import { AlertTriangle, CircleCheck, CircleX } from 'lucide-react';
import { useEffect, useState } from 'react';
import {
    check as checkImport,
    store as storeImport,
} from '@/actions/App/Http/Controllers/Admin/ImportBatchController';
import { FormField } from '@/components/procurement/form-field';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';

type ErrorGroup = {
    /** 1-based position in the file, or null for a problem with the whole file. */
    item: number | null;
    key: string | null;
    name: string | null;
    messages: string[];
};

export type CheckReport = {
    passed: boolean;
    items_count: number;
    errors: ErrorGroup[];
    warnings: string[];
};

/**
 * Step 3: check the enriched file against every upload rule as soon as it is
 * chosen, then upload it. The check is the same one `suppliers:validate-batch`
 * runs; with a supplier chosen it also warns about keys that supplier is not
 * known to list. The upload validates again on the server either way.
 */
export function CheckUploadCard({
    suppliers,
}: {
    suppliers: { id: number; name: string }[];
}) {
    const upload = useForm<{
        supplier_id: string;
        file: File | null;
        include_ignored: boolean;
    }>({
        supplier_id: '',
        file: null,
        include_ignored: false,
    });

    const check = useHttp<
        { supplier_id: string; file: File | null },
        CheckReport
    >({ supplier_id: '', file: null });

    const { file, supplier_id: supplierId } = upload.data;

    // The report for the exact file and supplier it was checked against, so a
    // result never shows against a newer choice.
    const [result, setResult] = useState<{
        file: File;
        supplierId: string;
        report: CheckReport;
    } | null>(null);
    const [failed, setFailed] = useState<{
        file: File;
        supplierId: string;
        message: string;
    } | null>(null);

    useEffect(() => {
        check.clearErrors();

        if (file === null) {
            return;
        }

        let isCurrent = true;

        check.transform(() => ({ supplier_id: supplierId, file }));
        check
            .post(checkImport.url(), {
                onHttpException: (response) => {
                    if (isCurrent) {
                        setFailed({
                            file,
                            supplierId,
                            message: checkFailureMessage(response.status),
                        });
                    }
                },
                onNetworkError: () => {
                    if (isCurrent) {
                        setFailed({
                            file,
                            supplierId,
                            message:
                                'The check could not reach the server. Check your connection and choose the file again.',
                        });
                    }
                },
            })
            .then((report) => {
                // A 422 resolves without a report; its message is in check.errors.
                if (isCurrent && report) {
                    setResult({ file, supplierId, report });
                }
            })
            .catch(() => {
                // Reported through onHttpException / onNetworkError, or cancelled.
            });

        return () => {
            isCurrent = false;
            check.cancel();
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [file, supplierId]);

    const report =
        result !== null &&
        result.file === file &&
        result.supplierId === supplierId
            ? result.report
            : null;
    const failure =
        failed !== null &&
        failed.file === file &&
        failed.supplierId === supplierId
            ? failed.message
            : null;
    const canUpload =
        !upload.processing &&
        !check.processing &&
        supplierId !== '' &&
        file !== null &&
        report?.passed === true;

    return (
        <Card>
            <CardHeader>
                <CardTitle>3. Check and upload</CardTitle>
                <CardDescription>
                    Choose the enriched file: it is checked against every upload
                    rule straight away, without creating a batch. Upload the
                    same file here and on the live site; items already waiting
                    in a batch are updated by their key.
                </CardDescription>
            </CardHeader>
            <CardContent className="grid gap-5">
                <form
                    className="grid items-end gap-4 sm:grid-cols-[1fr_1fr_auto]"
                    onSubmit={(event) => {
                        event.preventDefault();
                        upload.post(storeImport.url(), {
                            forceFormData: true,
                        });
                    }}
                >
                    <FormField
                        id="import_supplier_id"
                        label="Supplier"
                        error={upload.errors.supplier_id}
                    >
                        <Select
                            value={upload.data.supplier_id}
                            onValueChange={(value) =>
                                upload.setData('supplier_id', String(value))
                            }
                        >
                            <SelectTrigger id="import_supplier_id">
                                <SelectValue placeholder="Choose a supplier" />
                            </SelectTrigger>
                            <SelectContent>
                                {suppliers.map((supplier) => (
                                    <SelectItem
                                        key={supplier.id}
                                        value={String(supplier.id)}
                                    >
                                        {supplier.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </FormField>
                    <FormField
                        id="import_file"
                        label="Enriched JSON file"
                        error={upload.errors.file ?? check.errors.file}
                    >
                        <Input
                            id="import_file"
                            type="file"
                            accept="application/json,.json"
                            // Choosing the same file again after fixing it
                            // must still fire onChange and re-run the check.
                            // The choice is cleared with it, so cancelling
                            // the dialog never leaves an unseen file selected.
                            onClick={(event) => {
                                event.currentTarget.value = '';
                                upload.setData('file', null);
                            }}
                            onChange={(event) =>
                                upload.setData(
                                    'file',
                                    event.target.files?.[0] ?? null,
                                )
                            }
                        />
                    </FormField>
                    <Button
                        type="submit"
                        className="w-fit"
                        disabled={!canUpload}
                    >
                        Upload
                    </Button>
                    <div className="flex items-start gap-2 sm:col-span-3">
                        <Checkbox
                            id="import_include_ignored"
                            checked={upload.data.include_ignored}
                            onCheckedChange={(checked) =>
                                upload.setData(
                                    'include_ignored',
                                    checked === true,
                                )
                            }
                        />
                        <Label
                            htmlFor="import_include_ignored"
                            className="grid gap-0.5 font-normal"
                        >
                            Include items skipped before
                            <span className="text-xs text-muted-foreground">
                                Items you skipped in an earlier batch are left
                                out unless this is ticked.
                            </span>
                        </Label>
                    </div>
                </form>

                {file !== null && check.processing && (
                    <p className="flex items-center gap-2 text-sm text-muted-foreground">
                        <Spinner />
                        Checking {file.name}…
                    </p>
                )}

                {failure && (
                    <Alert variant="destructive">
                        <CircleX />
                        <AlertTitle>The file was not checked</AlertTitle>
                        <AlertDescription>{failure}</AlertDescription>
                    </Alert>
                )}

                {file !== null && report !== null && (
                    <CheckResult report={report} fileName={file.name} />
                )}

                {file !== null && report?.passed && supplierId === '' && (
                    <p className="text-sm text-muted-foreground">
                        Choose the supplier to upload for.
                    </p>
                )}
            </CardContent>
        </Card>
    );
}

function checkFailureMessage(status: number): string {
    if (status === 419) {
        return 'Your session expired. Reload the page, then choose the file again.';
    }

    if (status === 413) {
        return 'The file is too large for the server to accept.';
    }

    return `The check failed on the server (error ${status}). Try again, or run php artisan suppliers:validate-batch locally.`;
}

/** The upload check's verdict on a file; the AI enrichment card shows it too. */
export function CheckResult({
    report,
    fileName,
}: {
    report: CheckReport;
    fileName: string;
}) {
    if (!report.passed) {
        const itemGroups = report.errors.filter(
            (group) => group.item !== null,
        ).length;

        return (
            <div className="grid gap-3">
                <Alert variant="destructive">
                    <CircleX />
                    <AlertTitle>{fileName} would be refused</AlertTitle>
                    <AlertDescription>
                        {itemGroups > 0
                            ? `${itemGroups} of ${report.items_count} items need fixing. `
                            : ''}
                        Fix them locally, then choose the file again.
                    </AlertDescription>
                </Alert>
                <ul className="max-h-96 divide-y overflow-y-auto rounded-md border">
                    {report.errors.map((group) => (
                        <li
                            key={group.item ?? 'file'}
                            className="grid gap-1 px-4 py-3"
                        >
                            <p className="text-sm font-medium">
                                {group.item === null
                                    ? 'Whole file'
                                    : `Item ${group.item}`}
                                {group.name && (
                                    <span className="font-normal">
                                        {' · '}
                                        {group.name}
                                    </span>
                                )}
                            </p>
                            {group.key && (
                                <p className="font-mono text-xs break-all text-muted-foreground">
                                    {group.key}
                                </p>
                            )}
                            <ul className="list-disc pl-5 text-sm text-destructive">
                                {group.messages.map((message) => (
                                    <li key={message}>{message}</li>
                                ))}
                            </ul>
                        </li>
                    ))}
                </ul>
            </div>
        );
    }

    return (
        <div className="grid gap-3">
            <Alert>
                <CircleCheck />
                <AlertTitle>Ready to upload · {fileName}</AlertTitle>
                <AlertDescription>
                    {report.items_count === 1
                        ? '1 item passes'
                        : `${report.items_count} items pass`}{' '}
                    every upload rule.
                </AlertDescription>
            </Alert>
            {report.warnings.map((warning) => (
                <Alert key={warning}>
                    <AlertTriangle className="text-warning" />
                    <AlertDescription>{warning}</AlertDescription>
                </Alert>
            ))}
        </div>
    );
}
