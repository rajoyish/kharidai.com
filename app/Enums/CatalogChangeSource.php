<?php

namespace App\Enums;

/**
 * What made a recorded catalog change.
 */
enum CatalogChangeSource: string
{
    /** An admin acting in the admin panel, such as pinning a supplier offer. */
    case AdminPanel = 'admin_panel';

    /** The super admin acting through the admin Telegram bot. */
    case TelegramBot = 'telegram_bot';

    /** A scheduled or on-demand scan of a supplier's catalog. */
    case Scan = 'scan';

    /** Approving an import batch. */
    case ImportBatch = 'import_batch';

    public function label(): string
    {
        return match ($this) {
            self::AdminPanel => 'Admin panel',
            self::TelegramBot => 'Telegram bot',
            self::Scan => 'Supplier scan',
            self::ImportBatch => 'Import batch',
        };
    }
}
