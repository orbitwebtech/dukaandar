<?php

namespace App\Services\WhatsApp;

use RuntimeException;

/** WhatsApp W2: a message that can't be sent (not connected, template not approved, no number...); the text is for the user. */
class SendRefused extends RuntimeException
{
}
