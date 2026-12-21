<?php

namespace App\Distribution;

class RoadPreviewUnavailable extends \RuntimeException
{
    public function __construct(string $message = 'Road preview is temporarily unavailable. Please try again.', public readonly int $status = 502, public readonly ?int $retryAfter = null)
    {
        parent::__construct($message);
    }
}
