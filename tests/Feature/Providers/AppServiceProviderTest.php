<?php

use Illuminate\Foundation\Console\ServeCommand;

it('passes the php ini location and temp folder through to the artisan serve worker', function () {
    expect(ServeCommand::$passthroughVariables)
        ->toContain('PHPRC', 'PHP_INI_SCAN_DIR', 'TEMP', 'TMP', 'APP_ENV')
        ->and(array_count_values(ServeCommand::$passthroughVariables)['PHPRC'])->toBe(1);
});
