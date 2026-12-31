<?php

namespace App\Async;

class BatchedMessage
{
    public int $messageId = 0;

    public function __construct(int $messageId = 0)
    {
        $this->messageId = $messageId;
    }
}
