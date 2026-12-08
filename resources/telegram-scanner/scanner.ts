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

type Recipe = {
    steps?: ({ send: string } | { click: string })[];
    pages?: { next: string; max?: number };
    items?: { button: string; back?: string; max?: number };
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
};

type CollectedButton = { text: string; data: string | null };

type CollectedMessage = {
    id: number;
    text: string;
    buttons: CollectedButton[][];
    source_button: CollectedButton | null;
};

class RecipeError extends Error {}

/** How long to let a bot finish answering before reading its reply. */
const SETTLE_MS = 1500;

const DEFAULT_LIMITS: Limits = {
    min_delay_ms: 2000,
    max_delay_ms: 5000,
    max_messages: 300,
    reply_wait_ms: 15000,
};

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

        while (Date.now() < deadline) {
            await sleep(1000);
            const messages = await client.getMessages(bot, { limit: 5 });

            if (
                messages.some((message) => !message.out && message.id > afterId)
            ) {
                return settledReply(afterId);
            }

            if (edited) {
                const current = messages.find(
                    (message) => message.id === edited.id,
                );

                if (
                    current &&
                    (current.editDate ?? 0) !== (edited.editDate ?? 0)
                ) {
                    return current;
                }
            }
        }

        throw new RecipeError('The supplier bot did not answer in time.');
    };

    /**
     * Some bots answer with more than one message, such as a notice and then
     * the menu. Give them a moment to finish, then take the newest answer
     * that has buttons, or the newest one when none has.
     */
    async function settledReply(afterId: number): Promise<Api.Message> {
        await sleep(SETTLE_MS);
        const answers = (await client.getMessages(bot, { limit: 10 })).filter(
            (message) => !message.out && message.id > afterId,
        );

        return (
            answers.find((message) => (message.buttons ?? []).length > 0) ??
            answers[0]
        );
    }

    const buttonsOf = (message: Api.Message): CollectedButton[][] =>
        (message.buttons ?? []).map((row) =>
            row.map((button) => ({
                text: button.text,
                data: button.data
                    ? Buffer.from(button.data).toString('base64')
                    : null,
            })),
        );

    const record = (
        message: Api.Message,
        source: CollectedButton | null = null,
    ): void => {
        if (collected.length >= limits.max_messages) {
            truncated = true;

            return;
        }

        collected.push({
            id: message.id,
            text: message.message ?? '',
            buttons: buttonsOf(message),
            source_button: source,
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

    let page: Api.Message | null = current;
    const maxPages = recipe.pages?.max ?? 20;

    for (
        let pageNumber = 0;
        page && pageNumber < maxPages && !truncated;
        pageNumber++
    ) {
        record(page);

        const latest = recipe.items ? await openItems(page) : page;

        page = recipe.pages ? await click(latest, recipe.pages.next) : null;
    }

    /**
     * Open each matching button of a listing and record the reply.
     *
     * Some bots delete the message a button belongs to and send a new one, so
     * after the first click the original listing is gone and its buttons are
     * refused. With `back`, each next button is therefore looked up, by its
     * callback data, on the listing `back` brought up. Returns that latest
     * listing, so the caller turns the page from it.
     */
    async function openItems(listing: Api.Message): Promise<Api.Message> {
        const items = recipe.items!;
        await listing.getButtons();
        const regex = pattern(items.button);
        const targets = (listing.buttons ?? [])
            .flat()
            .filter((button) => regex.test(button.text))
            .slice(0, items.max ?? 100)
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
            const button = (current.buttons ?? [])
                .flat()
                .find((candidate) =>
                    target.data !== null
                        ? candidate.data !== undefined &&
                          Buffer.from(candidate.data).toString('base64') ===
                              target.data
                        : candidate.text === target.text,
                );

            if (!button) {
                throw new RecipeError(
                    'An item button vanished from the listing after going back.',
                );
            }

            await pause();
            const before = await latestId();
            await button.click({});
            const itemMessage = await waitForReply(before, current);
            record(itemMessage, target);

            if (items.back) {
                const back = await click(itemMessage, items.back);

                if (!back) {
                    throw new RecipeError(
                        'No button matches "back" in an item message.',
                    );
                }

                current = back;
            }
        }

        return current;
    }

    saveSession(client);
    emit({ type: 'result', messages: collected, truncated });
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
