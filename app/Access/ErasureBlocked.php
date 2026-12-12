<?php

namespace App\Access;

use RuntimeException;

/**
 * Personal data cannot be erased yet: the person could not be removed from the group first.
 */
final class ErasureBlocked extends RuntimeException {}
