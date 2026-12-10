<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * An AI enrichment run stopped for a reason written for the admin (a refused
 * key, an answer that kept leaving items out), not a bug to report.
 */
class EnrichmentFailed extends RuntimeException {}
