<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Telegram did not take an admin alert that must arrive, so the queued job
 * that sent it fails and is tried again later.
 */
class AdminAlertNotDelivered extends RuntimeException {}
