<?php

namespace App\Access;

use RuntimeException;

/**
 * The chat cannot be managed by the bot. The message is shown to the admin as it is.
 */
final class GroupNotSupported extends RuntimeException {}
