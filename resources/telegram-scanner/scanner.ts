/**
 * Supplier scanner: drives a dedicated Telegram *user* account through a
 * supplier's bot and reports the bot's raw messages.
 *
 * Laravel starts this process (see App\Services\Telegram\Scanner\ScannerProcess),
 * writes one JSON request to stdin, and reads JSON lines from stdout:
 *
 *   {"type":"session","session":"..."}     refreshed session to store (encrypted)
 *   {"type":"result", ...}                  the outcome
 *   {"type":"error","code":"...", ...}      why it failed
 *
 * Secrets (API hash, session, 2FA password) only ever travel over stdin, never
 * argv or the environment, and nothing is written to disk. Parsing prices and
 * stock out of the messages is Laravel's job (RecipeParser), so the same rules
 * also read messages the admin forwards to the admin bot.
 *
 * Built by `npm run build:scanner` into bootstrap/telegram-scanner/scanner.cjs
 * with every dependency inlined: the shared host has no node_modules.
 */
import { Api, TelegramClient } from 'teleproto';
import { errors } from 'teleproto';
import { Logger, LogLevel } from 'teleproto/extensions/Logger';
import { StringSession } from 'teleproto/sessions';

type Limits = {
    min_delay_ms: number;
    max_delay_ms: number;
    max_messages: number;
    reply_wait_ms: number;
};

type ButtonStyle = 'danger' | 'primary' | 'success';

type Pages = { next: string; max?: number };

/** Buttons to open one by one, and the button that returns to the list. */
type Opener = {
    button: string;
    data?: string;
    skip_styles?: ButtonStyle[];
    back?: string;
    max?: number;
    pages?: Pages;
    items?: Opener;
};

type Recipe = {
    steps?: ({ send: string } | { click: string })[];
    pages?: Pages;
    items?: Opener;
    details?: Opener;
};

type Request = {
    mode: 'ping' | 'send-code' | 'sign-in' | 'collect';
    api_id?: number;
    api_hash?: string;
    session?: string;
    phone?: string;
    phone_code_hash?: string;
    code?: string;
    password?: string;
    bot_username?: string;
    recipe?: Recipe;
    limits?: Partial<Limits>;
    /** Open each product with `recipe.details`. Slow: exports only. */
    with_details?: boolean;
};

type CollectedButton = {
    text: string;
    data: string | null;
    style?: ButtonStyle;
};

type StyledButton = {
    button?: {
        style?: {
            bgDanger?: boolean;
            bgPrimary?: boolean;
            bgSuccess?: boolean;
        };
    };
};

type CollectedMessage = {
    id: number;
    text: string;
    buttons: CollectedButton[][];
    source_button: CollectedButton | null;
    /** A product's own page, opened by `recipe.details`, not a listing. */
    details?: true;
};

class RecipeError extends Error {}

/** How long to let a bot finish answering before reading its reply. */
const SETTLE_MS = 1500;

const DEFAULT_LIMITS: Limits = {
    min_delay_ms: 2000,
    max_delay_ms: 5000,
    max_messages: 2000,
    reply_wait_ms: 15000,
};

/** Poll backoff while waiting for a bot reply: fast on quick edits, gentle on slow ones. */
const REPLY_POLL_MS = [250, 500, 1000] as const;

function styleOf(button: StyledButton): ButtonStyle | undefined {
    const style = button.button?.style;

    if (style?.bgDanger) {
        return 'danger';
    }

    if (style?.bgPrimary) {
        return 'primary';
    }

    if (style?.bgSuccess) {
        return 'success';
    }

    return undefined;
}

function markupSignature(message: Api.Message): string {
    const markup = message.replyMarkup;

    if (!(markup instanceof Api.ReplyInlineMarkup)) {
        return '';
    }

    return markup.rows
        .map((row) =>
            row.buttons
                .map((button) => {
                    const data =
                        'data' in button && button.data
                            ? Buffer.from(button.data).toString('base64')
                            : '';

                    return `${button.text}\0${data}`;
                })
                .join('\x1f'),
        )
        .join('\x1e');
}

function pageFingerprint(message: Api.Message): string {
    return `${message.message ?? ''}\x1d${markupSignature(message)}`;
}

function matchesOpener(
    button: { text: string; data?: Buffer } & StyledButton,
    textRegex: RegExp,
    dataRegex: RegExp | null,
    skipStyles: Set<ButtonStyle>,
): boolean {
    if (!textRegex.test(button.text)) {
        return false;
    }

    if (dataRegex !== null) {
        const decoded = button.data
            ? Buffer.from(button.data).toString('utf8')
            : '';

        if (!dataRegex.test(decoded)) {
            return false;
        }
    }

    if (skipStyles.size > 0) {
        const style = styleOf(button);

        if (style !== undefined && skipStyles.has(style)) {
            return false;
        }
    }

    return true;
}

function emit(line: Record<string, unknown>): void {
    process.stdout.write(JSON.stringify(line) + '\n');
}

function readRequest(): Promise<Request> {
    return new Promise((resolve, reject) => {
        let input = '';
        process.stdin.setEncoding('utf8');
        process.stdin.on('data', (chunk) => (input += chunk));
        process.stdin.on('end', () => {
            try {
                resolve(JSON.parse(input) as Request);
            } catch {
                reject(new RecipeError('The request on stdin is not JSON.'));
            }
        });
        process.stdin.on('error', reject);
    });
}

function sleep(ms: number): Promise<void> {
    return new Promise((resolve) => setTimeout(resolve, ms));
}

function pattern(source: string): RegExp {
    return new RegExp(source, 'iu');
}

function makeClient(request: Request): TelegramClient {
    if (!request.api_id || !request.api_hash) {
        throw new RecipeError(
            'TELEGRAM_API_ID and TELEGRAM_API_HASH are not set.',
        );
    }

    return new TelegramClient(
        new StringSession(request.session ?? ''),
        Number(request.api_id),
        request.api_hash,
        { connectionRetries: 3, baseLogger: new Logger(LogLevel.NONE) },
    );
}

function saveSession(client: TelegramClient): void {
    emit({
        type: 'session',
        session: (client.session as StringSession).save(),
    });
}

async function sendCode(request: Request): Promise<void> {
    const client = makeClient(request);
    await client.connect();

    const { phoneCodeHash, isCodeViaApp } = await client.sendCode(
        { apiId: Number(request.api_id), apiHash: String(request.api_hash) },
        String(request.phone),
    );

    saveSession(client);
    emit({
        type: 'result',
        phone_code_hash: phoneCodeHash,
        code_via_app: isCodeViaApp,
    });
    await client.disconnect();
}

async function signIn(request: Request): Promise<void> {
    const client = makeClient(request);
    await client.connect();

    try {
        await client.invoke(
            new Api.auth.SignIn({
                phoneNumber: String(request.phone),
                phoneCodeHash: String(request.phone_code_hash),
                phoneCode: String(request.code),
            }),
        );
    } catch (error) {
        if (
            !(error instanceof errors.RPCError) ||
            error.errorMessage !== 'SESSION_PASSWORD_NEEDED'
        ) {
            throw error;
        }

        if (!request.password) {
            emit({
                type: 'error',
                code: 'PASSWORD_NEEDED',
                message: 'This account has a 2FA password.',
            });
            await client.disconnect();

            return;
        }

        await client.signInWithPassword(
            {
                apiId: Number(request.api_id),
                apiHash: String(request.api_hash),
            },
            {
                password: async () => String(request.password),
                onError: async (passwordError) => {
                    throw passwordError;
                },
            },
        );
    }

    const me = await client.getMe();
    saveSession(client);
    emit({
        type: 'result',
        user_id: String(me.id),
        username: me.username ?? null,
    });
    await client.disconnect();
}

/**
 * Follow the recipe through the supplier's bot and report every message it
 * showed: the menu pages, and each item's own message when the recipe opens
 * items.
 */
async function collect(request: Request): Promise<void> {
    const limits: Limits = { ...DEFAULT_LIMITS, ...(request.limits ?? {}) };
    const recipe: Recipe = request.recipe ?? {};

    if (!request.bot_username) {
        throw new RecipeError('The supplier has no bot username.');
    }

    const client = makeClient(request);
    await client.connect();

    if (!(await client.checkAuthorization())) {
        throw Object.assign(
            new Error('The scanner account is not logged in.'),
            { code: 'SESSION_INVALID' },
        );
    }

    const bot = await client.getEntity(request.bot_username);
    const collected: CollectedMessage[] = [];
    let truncated = false;

    /** Some buttons could not be opened, so the result is not the whole catalog. */
    let incomplete = false;

    /**
     * Every message of a reply the bot split in several, oldest first, by the
     * id of the one the scanner went on with. A long product description
     * often arrives apart from the message holding its buttons.
     */
    const replyTexts = new Map<number, string>();

    const pause = () =>
        sleep(
            limits.min_delay_ms +
                Math.random() * (limits.max_delay_ms - limits.min_delay_ms),
        );

    const latestId = async (): Promise<number> =>
        (await client.getMessages(bot, { limit: 1 }))[0]?.id ?? 0;

    /** Wait for the bot to answer: a newer message, or an edit of `edited`. */
    const waitForReply = async (
        afterId: number,
        edited?: Api.Message,
    ): Promise<Api.Message> => {
        const deadline = Date.now() + limits.reply_wait_ms;
        let attempt = 0;

        while (Date.now() < deadline) {
            await sleep(
                REPLY_POLL_MS[Math.min(attempt, REPLY_POLL_MS.length - 1)],
            );
            attempt++;
            const messages = await client.getMessages(bot, { limit: 5 });
            const editedNow = edited
                ? editedVersion(
                      messages.find((message) => message.id === edited.id),
                      edited,
                  )
                : null;

            if (editedNow) {
                return editedNow;
            }

            if (
                messages.some((message) => !message.out && message.id > afterId)
            ) {
                return settledReply(afterId, edited);
            }
        }

        throw new RecipeError('The supplier bot did not answer in time.');
    };

    /**
     * The clicked message as the bot edited it, or null when it is gone or
     * unchanged. A bot that answers by editing in place may also post
     * something unrelated meanwhile, such as an announcement with its own
     * buttons: the edit is the answer, never that message.
     */
    function editedVersion(
        current: Api.Message | undefined,
        edited: Api.Message,
    ): Api.Message | null {
        if (!current) {
            return null;
        }

        const editChanged = (current.editDate ?? 0) !== (edited.editDate ?? 0);
        const contentChanged =
            (current.message ?? '') !== (edited.message ?? '') ||
            markupSignature(current) !== markupSignature(edited);

        if (!editChanged && !contentChanged) {
            return null;
        }

        // Edited in place: any text kept for this id is stale.
        replyTexts.delete(current.id);

        return current;
    }

    /**
     * Some bots answer with more than one message, such as a notice and then
     * the menu. Give them a moment to finish, then take the newest answer
     * that has buttons, or the newest one when none has. The clicked message,
     * when the bot edited it by then, wins over all of them.
     */
    async function settledReply(
        afterId: number,
        edited?: Api.Message,
    ): Promise<Api.Message> {
        await sleep(SETTLE_MS);

        if (edited) {
            const [current] = await client.getMessages(bot, {
                ids: [edited.id],
            });
            const editedNow = editedVersion(current, edited);

            if (editedNow) {
                return editedNow;
            }
        }

        const answers = (await client.getMessages(bot, { limit: 10 })).filter(
            (message) => !message.out && message.id > afterId,
        );

        const chosen =
            answers.find((message) => (message.buttons ?? []).length > 0) ??
            answers[0];

        replyTexts.set(
            chosen.id,
            answers
                .toSorted((a, b) => a.id - b.id)
                .map((message) => message.message ?? '')
                .filter((text) => text.trim() !== '')
                .join('\n\n'),
        );

        return chosen;
    }

    const buttonsOf = (message: Api.Message): CollectedButton[][] =>
        (message.buttons ?? []).map((row) =>
            row.map((button) => {
                const style = styleOf(button);

                return {
                    text: button.text,
                    data: button.data
                        ? Buffer.from(button.data).toString('base64')
                        : null,
                    ...(style ? { style } : {}),
                };
            }),
        );

    const record = (
        message: Api.Message,
        source: CollectedButton | null = null,
        isDetails = false,
    ): void => {
        if (collected.length >= limits.max_messages) {
            truncated = true;

            return;
        }

        collected.push({
            id: message.id,
            // A product page keeps every part of a split reply; a listing
            // keeps only its own text, so notices never reach price parsing.
            text:
                (isDetails ? replyTexts.get(message.id) : undefined) ??
                message.message ??
                '',
            buttons: buttonsOf(message),
            source_button: source,
            ...(isDetails ? { details: true as const } : {}),
        });
    };

    const click = async (
        message: Api.Message,
        match: string,
    ): Promise<Api.Message | null> => {
        await message.getButtons();
        const regex = pattern(match);
        const button = (message.buttons ?? [])
            .flat()
            .find((candidate) => regex.test(candidate.text));

        if (!button) {
            return null;
        }

        await pause();
        const before = await latestId();
        await button.click({});

        return waitForReply(before, message);
    };

    /** The button of `message` that `target` names: by callback data, else by label. */
    const findButton = (message: Api.Message, target: CollectedButton) =>
        (message.buttons ?? [])
            .flat()
            .find((candidate) =>
                target.data !== null
                    ? candidate.data !== undefined &&
                      Buffer.from(candidate.data).toString('base64') ===
                          target.data
                    : candidate.text === target.text,
            );

    /**
     * Some bots' "back" skips a level: a product page's "Back to list" returns
     * to the category's first screen (its countries or models), not to the
     * plans the product was listed in. Given the button that opened a listing,
     * this opens the listing again when `current` is the screen that button
     * is on, and otherwise leaves `current` as it is.
     */
    const reopenFrom =
        (opener: CollectedButton) =>
        async (current: Api.Message): Promise<Api.Message> => {
            await current.getButtons();
            const button = findButton(current, opener);

            if (!button) {
                return current;
            }

            await pause();
            const before = await latestId();
            await button.click({});

            return waitForReply(before, current);
        };

    let current: Api.Message | null = null;

    // Errors name the step by number, never by its text: the recipe is stored
    // encrypted, and the error is saved and shown in plain text.
    for (const [index, step] of (
        recipe.steps ?? [{ send: '/start' }]
    ).entries()) {
        if ('send' in step) {
            await pause();
            const sent = await client.sendMessage(bot, { message: step.send });
            current = await waitForReply(sent.id);
        } else {
            if (!current) {
                throw new RecipeError(
                    `Step ${index + 1} clicks a button before any message arrived.`,
                );
            }

            current = await click(current, step.click);

            if (!current) {
                throw new RecipeError(
                    `No button matches the click in step ${index + 1}.`,
                );
            }
        }
    }

    if (!current) {
        throw new RecipeError('The recipe has no steps.');
    }

    const details =
        request.with_details && recipe.details ? recipe.details : null;

    await walkPages(current, recipe.pages, async (page, restorePage) => {
        record(page);

        if (!recipe.items) {
            return openDetails(page, restorePage);
        }

        return openItems(page, recipe.items, restorePage);
    });

    /**
     * Walk every page of a listing, stopping on repeated pages or once there is
     * no `next` button. Passes `restorePage` so `openEach` can return to the
     * active page when a bot's `back` button resets pagination to page 1,
     * or, with `reopen`, left the listing for the screen that opened it.
     */
    async function walkPages(
        start: Api.Message,
        pages: Pages | undefined,
        visitPage: (
            page: Api.Message,
            restorePage: (current: Api.Message) => Promise<Api.Message>,
        ) => Promise<Api.Message>,
        reopen?: (current: Api.Message) => Promise<Api.Message>,
    ): Promise<Api.Message> {
        let page: Api.Message | null = start;
        let latest: Api.Message = start;
        const maxPages = pages?.max ?? 20;
        const nextRegex = pages ? pattern(pages.next) : null;
        const visitedPages = new Set<string>();

        for (
            let pageNumber = 0;
            page && pageNumber < maxPages && !truncated;
            pageNumber++
        ) {
            const fp = pageFingerprint(page);

            if (visitedPages.has(fp)) {
                break;
            }

            visitedPages.add(fp);
            await page.getButtons();
            const hasNext =
                nextRegex !== null &&
                (page.buttons ?? [])
                    .flat()
                    .some((candidate) => nextRegex.test(candidate.text));

            const restorePage = async (
                current: Api.Message,
            ): Promise<Api.Message> => {
                if (pageFingerprint(current) === fp) {
                    return current;
                }

                if (reopen) {
                    current = await reopen(current);
                }

                if (
                    pageNumber === 0 ||
                    !pages ||
                    pageFingerprint(current) === fp
                ) {
                    return current;
                }

                let cursor = current;

                for (let step = 0; step < pageNumber; step++) {
                    const next = await click(cursor, pages.next);

                    if (!next) {
                        return cursor;
                    }

                    cursor = next;

                    if (pageFingerprint(cursor) === fp) {
                        return cursor;
                    }
                }

                return cursor;
            };

            latest = await visitPage(page, restorePage);

            if (!pages || !hasNext || truncated) {
                page = null;
                break;
            }

            if (pageFingerprint(latest) !== fp) {
                latest = await restorePage(latest);
            }

            page = await click(latest, pages.next);
        }

        return latest;
    }

    function openDetails(
        message: Api.Message,
        restorePage?: (current: Api.Message) => Promise<Api.Message>,
    ): Promise<Api.Message> {
        return details
            ? openEach(
                  message,
                  details,
                  async (reply, target) => {
                      record(reply, target, true);

                      return reply;
                  },
                  restorePage,
              )
            : Promise.resolve(message);
    }

    /**
     * Open each matching item button of a listing, recursively stepping into
     * sub-menus (`opener.items`), sub-pages (`opener.pages`), and product
     * detail pages (`recipe.details`).
     */
    function openItems(
        listing: Api.Message,
        opener: Opener,
        restorePage?: (current: Api.Message) => Promise<Api.Message>,
    ): Promise<Api.Message> {
        return openEach(
            listing,
            opener,
            async (reply, target) => {
                const visitReplyPage = async (
                    page: Api.Message,
                    restoreReplyPage: (
                        current: Api.Message,
                    ) => Promise<Api.Message>,
                ): Promise<Api.Message> => {
                    record(page, target);

                    let after = page;

                    if (opener.items) {
                        after = await openItems(
                            after,
                            opener.items,
                            restoreReplyPage,
                        );
                    }

                    return openDetails(after, restoreReplyPage);
                };

                const reopen = reopenFrom(target);

                return opener.pages
                    ? walkPages(reply, opener.pages, visitReplyPage, reopen)
                    : visitReplyPage(reply, reopen);
            },
            restorePage,
        );
    }

    /**
     * Open each matching button of a listing and hand the reply to `visit`,
     * which returns the message to look for `back` on.
     *
     * Some bots delete the message a button belongs to and send a new one, so
     * after the first click the original listing is gone and its buttons are
     * refused. With `back`, each next button is therefore looked up, by its
     * callback data, on the listing `back` brought up. Returns that latest
     * listing.
     */
    async function openEach(
        listing: Api.Message,
        opener: Opener,
        visit: (
            reply: Api.Message,
            target: CollectedButton,
        ) => Promise<Api.Message>,
        restorePage?: (current: Api.Message) => Promise<Api.Message>,
    ): Promise<Api.Message> {
        await listing.getButtons();
        const regex = pattern(opener.button);
        const dataRegex = opener.data ? pattern(opener.data) : null;
        const skipStyles = new Set<ButtonStyle>(opener.skip_styles ?? []);
        const targets = (listing.buttons ?? [])
            .flat()
            .filter((button) =>
                matchesOpener(button, regex, dataRegex, skipStyles),
            )
            .slice(0, opener.max ?? 100)
            .map((button) => ({
                text: button.text,
                data: button.data
                    ? Buffer.from(button.data).toString('base64')
                    : null,
            }));

        let current = listing;

        for (const target of targets) {
            if (truncated) {
                break;
            }

            await current.getButtons();
            let button = findButton(current, target);

            if (!button && restorePage) {
                current = await restorePage(current);
                await current.getButtons();
                button = findButton(current, target);
            }

            if (!button) {
                // The listing `back` brought up has none of the buttons at
                // all: it is not the listing, so the recipe no longer fits.
                if (
                    !(current.buttons ?? [])
                        .flat()
                        .some((candidate) =>
                            matchesOpener(
                                candidate,
                                regex,
                                dataRegex,
                                skipStyles,
                            ),
                        )
                ) {
                    throw new RecipeError(
                        'An item button vanished from the listing after going back.',
                    );
                }

                // Live bots reshuffle their menus while a scan runs: a
                // category that sold out, or slid onto another page, is
                // skipped, and the result is marked incomplete so nothing
                // it would have listed counts as missing.
                incomplete = true;
                continue;
            }

            await pause();
            const before = await latestId();
            await button.click({});
            const reply = await visit(
                await waitForReply(before, current),
                target,
            );

            await reply.getButtons();

            // A bot whose "back" skips a level (see reopenFrom) can leave
            // the scan on this listing already: going back from it would
            // leave the listing instead.
            if (findButton(reply, target)) {
                current = reply;
            } else if (opener.back) {
                const back = await click(reply, opener.back);

                if (!back) {
                    // Name what the bot showed, never the recipe's patterns.
                    const shown = (reply.buttons ?? [])
                        .flat()
                        .map((candidate) => `"${candidate.text}"`)
                        .join(', ');

                    throw new RecipeError(
                        (opener === recipe.details
                            ? 'No button matches "back" on a product page'
                            : 'No button matches "back" in an item message') +
                            ` (opened "${target.text}"; it showed ${shown || 'no buttons'}).`,
                    );
                }

                current = back;
            }
        }

        return current;
    }

    saveSession(client);
    emit({
        type: 'result',
        messages: collected,
        truncated: truncated || incomplete,
    });
    await client.disconnect();
}

function describe(error: unknown): Record<string, unknown> {
    if (error instanceof errors.FloodWaitError) {
        return {
            code: 'FLOOD_WAIT',
            seconds: error.seconds,
            message: `Telegram asked to wait ${error.seconds} seconds.`,
        };
    }

    if (error instanceof RecipeError) {
        return { code: 'RECIPE_MISMATCH', message: error.message };
    }

    const rpc =
        error instanceof errors.RPCError
            ? error.errorMessage
            : (error as { code?: string })?.code;

    const byMessage: Record<string, string> = {
        AUTH_KEY_UNREGISTERED: 'SESSION_INVALID',
        SESSION_REVOKED: 'SESSION_INVALID',
        SESSION_EXPIRED: 'SESSION_INVALID',
        AUTH_KEY_DUPLICATED: 'SESSION_INVALID',
        SESSION_INVALID: 'SESSION_INVALID',
        USER_DEACTIVATED: 'ACCOUNT_BANNED',
        USER_DEACTIVATED_BAN: 'ACCOUNT_BANNED',
        PHONE_NUMBER_BANNED: 'ACCOUNT_BANNED',
        PHONE_CODE_INVALID: 'LOGIN_FAILED',
        PHONE_CODE_EXPIRED: 'LOGIN_FAILED',
        PASSWORD_HASH_INVALID: 'LOGIN_FAILED',
        USERNAME_NOT_OCCUPIED: 'RECIPE_MISMATCH',
        USERNAME_INVALID: 'RECIPE_MISMATCH',
    };

    return {
        code: (rpc && byMessage[rpc]) || 'UNKNOWN',
        message: error instanceof Error ? error.message : String(error),
    };
}

async function main(): Promise<void> {
    const request = await readRequest();

    switch (request.mode) {
        case 'ping':
            emit({ type: 'result', ok: true });
            break;
        case 'send-code':
            await sendCode(request);
            break;
        case 'sign-in':
            await signIn(request);
            break;
        case 'collect':
            await collect(request);
            break;
        default:
            throw new RecipeError(`Unknown mode "${String(request.mode)}".`);
    }
}

/**
 * Exit once everything written to stdout has been flushed. When stdout is a
 * pipe, as it is under PHP, writes are asynchronous and `process.exit` alone
 * would cut a large answer short.
 */
function exitAfterFlush(code: number): void {
    process.stdout.write('', () => process.exit(code));
}

main()
    .then(() => exitAfterFlush(0))
    .catch((error: unknown) => {
        emit({ type: 'error', ...describe(error) });
        exitAfterFlush(1);
    });
