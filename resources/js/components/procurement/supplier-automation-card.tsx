import { router, useForm, useHttp, usePoll } from '@inertiajs/react';
import { useEffect } from 'react';
import {
    botUsername,
    scanNow,
    update as updateAutomation,
} from '@/actions/App/Http/Controllers/Admin/SupplierAutomationController';
import { CopyButton } from '@/components/copy-button';
import { FormField } from '@/components/procurement/form-field';
import type { Option } from '@/components/procurement/price-calculator';
import { TaskProgress } from '@/components/task-progress';
import type { ProgressTask } from '@/components/task-progress';
import { Badge } from '@/components/ui/badge';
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
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { formatShopDayTime } from '@/lib/dates';

export type SupplierAutomation = {
    has_telegram_bot_username: boolean;
    has_credentials: boolean;
    has_scan_recipe: boolean;
    scan_recipe: string | null;
    scan_enabled: boolean;
    is_verified: boolean;
    default_cost_basis: string;
    default_profit_mode: 'amount' | 'margin';
    default_target_profit_npr: string | null;
    default_target_margin_percent: string | null;
    default_rounding: string;
    shop_target_profit_npr: string;
    shop_target_margin_percent: string;
    scanner: {
        last_scanned_at: string | null;
        next_scan_at: string | null;
        paused_until: string | null;
        error_code: string | null;
        error: string | null;
        error_at: string | null;
        blocked_reason: string | null;
        /** The scan "Scan now" asked for, while it is queued or running. */
        task: ProgressTask | null;
    };
};

const formatScanTime = (value: string | null): string =>
    value ? formatShopDayTime(new Date(value)) : 'never';

/**
 * How the last scan went, and a way to run one now. A requested scan runs at
 * the next scheduler tick, so the card polls while it is queued or running
 * and shows the result as soon as it lands.
 */
function ScannerHealth({
    supplierId,
    automation,
}: {
    supplierId: number;
    automation: SupplierAutomation;
}) {
    const { scanner } = automation;
    const canScan =
        automation.has_telegram_bot_username && automation.has_scan_recipe;

    const isWaiting = scanner.task !== null;
    const { start, stop } = usePoll(
        10000,
        { only: ['automation'] },
        { autoStart: isWaiting },
    );

    // Nothing changes between scans, so polling stops once the scan is done.
    useEffect(() => {
        if (isWaiting) {
            start();
        } else {
            stop();
        }
    }, [isWaiting, start, stop]);

    return (
        <div className="mb-6 grid gap-2 rounded-lg border p-4 text-sm">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex flex-wrap items-center gap-2">
                    <span className="font-medium">Scanner</span>
                    {scanner.error_code ? (
                        <Badge variant="danger">{scanner.error_code}</Badge>
                    ) : scanner.last_scanned_at ? (
                        <Badge variant="success">Healthy</Badge>
                    ) : (
                        <Badge variant="neutral">Not scanned yet</Badge>
                    )}
                    {!automation.scan_enabled && (
                        <Badge variant="neutral">Off</Badge>
                    )}
                    {automation.is_verified && (
                        <Badge variant="info">Updates stock</Badge>
                    )}
                </div>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    disabled={!canScan || isWaiting}
                    onClick={() =>
                        router.post(
                            scanNow.url(supplierId),
                            {},
                            { preserveScroll: true },
                        )
                    }
                >
                    {scanner.task?.status === 'running'
                        ? 'Scanning…'
                        : isWaiting
                          ? 'Scan queued'
                          : 'Scan now'}
                </Button>
            </div>
            {scanner.task && (
                <TaskProgress task={scanner.task} className="my-1" />
            )}
            <div className="text-muted-foreground">
                Last scan {formatScanTime(scanner.last_scanned_at)} · next{' '}
                {formatScanTime(scanner.next_scan_at)}
                {scanner.paused_until &&
                    ` · paused by Telegram until ${formatScanTime(scanner.paused_until)}`}
            </div>
            {scanner.error && (
                <div className="text-destructive">
                    {formatScanTime(scanner.error_at)}: {scanner.error}
                </div>
            )}
            {scanner.blocked_reason && (
                <div className="text-destructive">{scanner.blocked_reason}</div>
            )}
        </div>
    );
}

type SecretField = 'telegram_bot_username' | 'credentials' | 'scan_recipe';

/**
 * The supplier's private bot details and the pricing rule imports use.
 *
 * The bot username and login details are write-only: the page only knows
 * whether each is set, and leaving one blank keeps what is stored. The bot
 * username can be copied; it is fetched on click so the page never holds it.
 * The scan recipe is sent back so it can be edited in place.
 */
export function SupplierAutomationCard({
    supplierId,
    automation,
    costBases,
    roundings,
}: {
    supplierId: number;
    automation: SupplierAutomation;
    costBases: Option[];
    roundings: Option[];
}) {
    const form = useForm({
        telegram_bot_username: '',
        credentials: '',
        scan_recipe: automation.scan_recipe ?? '',
        clear: [] as SecretField[],
        scan_enabled: automation.scan_enabled,
        is_verified: automation.is_verified,
        default_cost_basis: automation.default_cost_basis,
        default_profit_mode: automation.default_profit_mode,
        default_target_profit_npr: automation.default_target_profit_npr ?? '',
        default_target_margin_percent:
            automation.default_target_margin_percent ?? '',
        default_rounding: automation.default_rounding,
    });

    const botUsernameRequest = useHttp<
        Record<string, never>,
        { telegram_bot_username: string }
    >({});

    const fetchBotUsername = async () =>
        (await botUsernameRequest.get(botUsername.url(supplierId)))
            .telegram_bot_username;

    const isSet: Record<SecretField, boolean> = {
        telegram_bot_username: automation.has_telegram_bot_username,
        credentials: automation.has_credentials,
        scan_recipe: automation.has_scan_recipe,
    };

    const toggleClear = (field: SecretField, checked: boolean) =>
        form.setData(
            'clear',
            checked
                ? [...form.data.clear, field]
                : form.data.clear.filter((item) => item !== field),
        );

    const secretHint = (field: SecretField) =>
        isSet[field] ? (
            <span className="flex items-center gap-3">
                <Badge variant="success">Set</Badge>
                {field === 'telegram_bot_username' && (
                    <CopyButton
                        value={fetchBotUsername}
                        label="bot username"
                        className="-mx-2"
                    />
                )}
                {field !== 'scan_recipe' && (
                    <span>Leave blank to keep it.</span>
                )}
                <span className="flex items-center gap-1.5">
                    <Checkbox
                        id={`clear_${field}`}
                        checked={form.data.clear.includes(field)}
                        onCheckedChange={(checked) =>
                            toggleClear(field, checked === true)
                        }
                    />
                    <Label htmlFor={`clear_${field}`} className="text-xs">
                        Clear
                    </Label>
                </span>
            </span>
        ) : (
            'Not set.'
        );

    return (
        <Card>
            <CardHeader>
                <CardTitle>Bot access &amp; pricing rule</CardTitle>
                <CardDescription>
                    Bot details are stored encrypted. The bot username and login
                    details are never shown again after saving. The pricing rule
                    quotes this supplier&rsquo;s imported variants.
                </CardDescription>
            </CardHeader>
            <CardContent>
                <ScannerHealth
                    supplierId={supplierId}
                    automation={automation}
                />
                <form
                    className="grid gap-5 sm:grid-cols-2"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.patch(updateAutomation.url(supplierId), {
                            preserveScroll: true,
                            onSuccess: (page) => {
                                form.reset(
                                    'telegram_bot_username',
                                    'credentials',
                                    'clear',
                                );
                                form.setData(
                                    'scan_recipe',
                                    (
                                        page.props
                                            .automation as SupplierAutomation
                                    ).scan_recipe ?? '',
                                );
                            },
                        });
                    }}
                >
                    <FormField
                        id="telegram_bot_username"
                        label="Supplier bot username"
                        hint={secretHint('telegram_bot_username')}
                        error={form.errors.telegram_bot_username}
                    >
                        <Input
                            id="telegram_bot_username"
                            autoComplete="off"
                            placeholder="@example_shop_bot"
                            value={form.data.telegram_bot_username}
                            onChange={(event) =>
                                form.setData(
                                    'telegram_bot_username',
                                    event.target.value,
                                )
                            }
                        />
                    </FormField>
                    <FormField
                        id="scan_enabled"
                        label="Scan this supplier"
                        hint="Takes effect once the scanner is set up."
                    >
                        <Switch
                            id="scan_enabled"
                            checked={form.data.scan_enabled}
                            onCheckedChange={(checked) =>
                                form.setData('scan_enabled', checked)
                            }
                            className="my-2"
                        />
                    </FormField>
                    <FormField
                        id="is_verified"
                        label="Verified supplier"
                        hint="Scans mark linked variants out of stock and back in stock without asking. You still get a message for each change, with a button to undo it."
                        error={form.errors.is_verified}
                        className="sm:col-span-2"
                    >
                        <Switch
                            id="is_verified"
                            checked={form.data.is_verified}
                            onCheckedChange={(checked) =>
                                form.setData('is_verified', checked)
                            }
                            className="my-2"
                        />
                    </FormField>
                    <FormField
                        id="credentials"
                        label="Login or API details"
                        hint={secretHint('credentials')}
                        error={form.errors.credentials}
                        className="sm:col-span-2"
                    >
                        <Textarea
                            id="credentials"
                            autoComplete="off"
                            rows={2}
                            value={form.data.credentials}
                            onChange={(event) =>
                                form.setData('credentials', event.target.value)
                            }
                        />
                    </FormField>
                    <FormField
                        id="scan_recipe"
                        label="Scan recipe (JSON)"
                        hint={secretHint('scan_recipe')}
                        error={form.errors.scan_recipe}
                        className="sm:col-span-2"
                    >
                        <Textarea
                            id="scan_recipe"
                            rows={automation.scan_recipe ? 12 : 4}
                            className="font-mono text-xs"
                            value={form.data.scan_recipe}
                            onChange={(event) =>
                                form.setData('scan_recipe', event.target.value)
                            }
                        />
                    </FormField>

                    <FormField
                        id="default_cost_basis"
                        label="Credit price"
                        error={form.errors.default_cost_basis}
                    >
                        <Select
                            value={form.data.default_cost_basis}
                            onValueChange={(value) =>
                                form.setData('default_cost_basis', value)
                            }
                        >
                            <SelectTrigger id="default_cost_basis">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {costBases
                                    .filter(
                                        (option) => option.value !== 'manual',
                                    )
                                    .map((option) => (
                                        <SelectItem
                                            key={option.value}
                                            value={option.value}
                                        >
                                            {option.label}
                                        </SelectItem>
                                    ))}
                            </SelectContent>
                        </Select>
                    </FormField>
                    <FormField
                        id="default_rounding"
                        label="Rounding"
                        error={form.errors.default_rounding}
                    >
                        <Select
                            value={form.data.default_rounding}
                            onValueChange={(value) =>
                                form.setData('default_rounding', value)
                            }
                        >
                            <SelectTrigger id="default_rounding">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {roundings.map((option) => (
                                    <SelectItem
                                        key={option.value}
                                        value={option.value}
                                    >
                                        {option.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </FormField>
                    <FormField id="default_profit_mode" label="Profit by">
                        <Select
                            value={form.data.default_profit_mode}
                            onValueChange={(value) =>
                                form.setData(
                                    'default_profit_mode',
                                    value as 'amount' | 'margin',
                                )
                            }
                        >
                            <SelectTrigger id="default_profit_mode">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="margin">
                                    Margin (%)
                                </SelectItem>
                                <SelectItem value="amount">
                                    Fixed amount (Rs.)
                                </SelectItem>
                            </SelectContent>
                        </Select>
                    </FormField>
                    {form.data.default_profit_mode === 'margin' ? (
                        <FormField
                            id="default_target_margin_percent"
                            label="Target margin (%)"
                            error={form.errors.default_target_margin_percent}
                            hint={`Blank uses the shop default, ${automation.shop_target_margin_percent}%.`}
                        >
                            <Input
                                id="default_target_margin_percent"
                                inputMode="decimal"
                                placeholder={
                                    automation.shop_target_margin_percent
                                }
                                value={form.data.default_target_margin_percent}
                                onChange={(event) =>
                                    form.setData(
                                        'default_target_margin_percent',
                                        event.target.value,
                                    )
                                }
                            />
                        </FormField>
                    ) : (
                        <FormField
                            id="default_target_profit_npr"
                            label="Target profit (Rs.)"
                            error={form.errors.default_target_profit_npr}
                            hint={`Blank uses the shop default, Rs. ${automation.shop_target_profit_npr}.`}
                        >
                            <Input
                                id="default_target_profit_npr"
                                inputMode="decimal"
                                placeholder={automation.shop_target_profit_npr}
                                value={form.data.default_target_profit_npr}
                                onChange={(event) =>
                                    form.setData(
                                        'default_target_profit_npr',
                                        event.target.value,
                                    )
                                }
                            />
                        </FormField>
                    )}

                    <div className="sm:col-span-2">
                        <Button type="submit" disabled={form.processing}>
                            Save settings
                        </Button>
                    </div>
                </form>
            </CardContent>
        </Card>
    );
}
