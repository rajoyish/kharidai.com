import { router, useForm } from '@inertiajs/react';
import { DatabaseZap, Trash2, Upload } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { ConfirmDialog } from '@/components/confirm-dialog';
import InputError from '@/components/input-error';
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
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { destroyUpload, run, upload } from '@/routes/admin/backups/import';

export type ImportSettings = {
    blocked_reason: string | null;
    target: string;
    uploads: { file_name: string; size_bytes: number; uploaded_at: string }[];
    max_upload: string;
    uploads_folder: string;
};

export type ImportSource = {
    source: 'full' | 'database' | 'uploaded';
    fileName: string;
    label: string;
};

/**
 * Asks how to import an archive into the local database, then runs it. The
 * request wipes and reloads the database, so it can take a while; the dialog
 * stays open with a spinner until the server answers.
 */
export function ImportBackupDialog({
    target,
    importSource,
    onClose,
}: {
    target: string;
    importSource: ImportSource;
    onClose: () => void;
}) {
    const form = useForm({
        password: '',
        restore_files: importSource.source !== 'database',
        trust_key: true,
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(
            run.url({
                source: importSource.source,
                fileName: importSource.fileName,
            }),
            { preserveScroll: true },
        );
    };

    return (
        <Dialog
            open
            onOpenChange={(open) => !open && !form.processing && onClose()}
        >
            <DialogContent>
                <form onSubmit={submit} className="grid gap-5">
                    <DialogHeader>
                        <DialogTitle>
                            Import into the local database?
                        </DialogTitle>
                        <DialogDescription>
                            Every table in <strong>{target}</strong> is replaced
                            with the data in {importSource.label}, then the
                            migrations run. Your current local data is backed up
                            first, and you sign in again afterwards.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-2">
                        <Label htmlFor="import-password">
                            Archive password
                        </Label>
                        <Input
                            id="import-password"
                            type="password"
                            autoComplete="off"
                            placeholder="Only for an encrypted backup"
                            value={form.data.password}
                            onChange={(event) =>
                                form.setData('password', event.target.value)
                            }
                        />
                        <InputError message={form.errors.password} />
                    </div>

                    <div className="grid gap-3">
                        <label className="flex items-start gap-3 text-sm">
                            <Checkbox
                                checked={form.data.restore_files}
                                onCheckedChange={(checked) =>
                                    form.setData(
                                        'restore_files',
                                        checked === true,
                                    )
                                }
                            />
                            <span>
                                <span className="font-medium">
                                    Restore uploaded files
                                </span>
                                <span className="block text-muted-foreground">
                                    Product images, receipts and guide media
                                    from a full backup go into storage/app. The
                                    production Telegram session and .env are
                                    never copied.
                                </span>
                            </span>
                        </label>
                        <label className="flex items-start gap-3 text-sm">
                            <Checkbox
                                checked={form.data.trust_key}
                                onCheckedChange={(checked) =>
                                    form.setData('trust_key', checked === true)
                                }
                            />
                            <span>
                                <span className="font-medium">
                                    Read encrypted fields
                                </span>
                                <span className="block text-muted-foreground">
                                    Adds the archive&apos;s APP_KEY to
                                    APP_PREVIOUS_KEYS in your local .env, so
                                    supplier bot details and credentials can be
                                    decrypted. Needs a full backup.
                                </span>
                            </span>
                        </label>
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={form.processing}
                            onClick={onClose}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            variant="destructive"
                            disabled={form.processing}
                        >
                            {form.processing ? <Spinner /> : <DatabaseZap />}
                            {form.processing
                                ? 'Importing…'
                                : 'Replace local data'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/**
 * The local-only part of Admin → Backups: upload an archive downloaded from
 * production and import it, or import one already on the backups disk from
 * the archives table.
 */
export function BackupImportPanel({
    settings,
    formatBytes,
    formatDate,
    onImport,
}: {
    settings: ImportSettings;
    formatBytes: (bytes: number) => string;
    formatDate: (iso: string | null) => string;
    onImport: (importSource: ImportSource) => void;
}) {
    const form = useForm<{ archive: File | null }>({ archive: null });
    const [uploadToDelete, setUploadToDelete] = useState<string | null>(null);
    const isBlocked = settings.blocked_reason !== null;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(upload.url(), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    return (
        <Card className="border-dashed">
            <CardHeader>
                <CardTitle className="flex items-center gap-2 text-base">
                    <DatabaseZap className="size-4" />
                    Import into local
                </CardTitle>
                <CardDescription>
                    Local development only; this section does not exist in
                    production. Download a backup from the live site, then
                    import it here to test against real data. It replaces{' '}
                    <strong>{settings.target}</strong>.
                </CardDescription>
            </CardHeader>
            <CardContent className="grid gap-5">
                {isBlocked && (
                    <Alert variant="destructive">
                        <AlertTitle>Import unavailable</AlertTitle>
                        <AlertDescription>
                            {settings.blocked_reason}
                        </AlertDescription>
                    </Alert>
                )}

                <form
                    onSubmit={submit}
                    className="flex flex-col gap-2 sm:flex-row sm:items-start"
                >
                    <div className="grid flex-1 gap-1">
                        <Input
                            type="file"
                            accept=".zip,application/zip"
                            disabled={isBlocked || form.processing}
                            onChange={(event) =>
                                form.setData(
                                    'archive',
                                    event.target.files?.[0] ?? null,
                                )
                            }
                        />
                        <InputError message={form.errors.archive} />
                        <p className="text-xs text-muted-foreground">
                            Up to {settings.max_upload}. For a larger archive,
                            copy it into <code>{settings.uploads_folder}</code>{' '}
                            or run{' '}
                            <code>php artisan backups:import path/to.zip</code>.
                        </p>
                    </div>
                    <Button
                        type="submit"
                        variant="outline"
                        disabled={
                            isBlocked || form.processing || !form.data.archive
                        }
                    >
                        {form.processing ? <Spinner /> : <Upload />}
                        {form.progress
                            ? `Uploading ${form.progress.percentage ?? 0}%`
                            : 'Upload'}
                    </Button>
                </form>

                {settings.uploads.length > 0 && (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Uploaded archive</TableHead>
                                <TableHead>Size</TableHead>
                                <TableHead className="text-right">
                                    Actions
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {settings.uploads.map((item) => (
                                <TableRow key={item.file_name}>
                                    <TableCell>
                                        <div className="font-mono text-xs">
                                            {item.file_name}
                                        </div>
                                        <div className="text-xs text-muted-foreground">
                                            {formatDate(item.uploaded_at)}
                                        </div>
                                    </TableCell>
                                    <TableCell className="whitespace-nowrap">
                                        {formatBytes(item.size_bytes)}
                                    </TableCell>
                                    <TableCell>
                                        <div className="flex justify-end gap-2">
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                disabled={isBlocked}
                                                onClick={() =>
                                                    onImport({
                                                        source: 'uploaded',
                                                        fileName:
                                                            item.file_name,
                                                        label: item.file_name,
                                                    })
                                                }
                                            >
                                                <DatabaseZap />
                                                Import
                                            </Button>
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                aria-label={`Delete ${item.file_name}`}
                                                onClick={() =>
                                                    setUploadToDelete(
                                                        item.file_name,
                                                    )
                                                }
                                            >
                                                <Trash2 />
                                            </Button>
                                        </div>
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
            </CardContent>

            {uploadToDelete && (
                <ConfirmDialog
                    title="Delete this uploaded archive?"
                    description={`${uploadToDelete} is removed from this machine.`}
                    confirmLabel="Delete"
                    onOpenChange={(open) => !open && setUploadToDelete(null)}
                    onConfirm={() =>
                        router.delete(destroyUpload.url(uploadToDelete), {
                            preserveScroll: true,
                            onSuccess: () => setUploadToDelete(null),
                        })
                    }
                />
            )}
        </Card>
    );
}
