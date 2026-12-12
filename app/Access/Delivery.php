<?php

namespace App\Access;

enum Delivery
{
    case Sent;

    // Telegram did not respond; the queue sends the message later.
    case Later;

    // The person blocked the bot, never started it, or Telegram refused the message.
    case NotDelivered;
}
