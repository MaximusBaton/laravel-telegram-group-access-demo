<?php

namespace App\Access;

use RuntimeException;

/**
 * The API request contradicts an existing grant: answered with 409.
 */
final class GrantConflict extends RuntimeException {}
