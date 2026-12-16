<?php

namespace App\Services\Review;

use RuntimeException;

/**
 * No review suggestion: the message is shown to the shop as it is (ReviewSuggester sets it; a writer's own detail goes to
 * the log only).
 */
class ReviewWriterFailed extends RuntimeException
{
}
