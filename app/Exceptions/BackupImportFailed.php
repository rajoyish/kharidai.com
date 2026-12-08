<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A backup could not be imported into the local database. The message is
 * written for the admin and shown as it is.
 */
class BackupImportFailed extends RuntimeException {}
