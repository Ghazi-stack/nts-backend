<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * An order identifier on an endpoint shared by drafts and placed orders
 * matched both a draft (internal id) and a placed order (order number).
 * The request must say which one it means with isDraft=1 or isDraft=0.
 */
class AmbiguousOrderIdentifierException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This identifier matches both a draft and a placed order. Send isDraft=1 for the draft or isDraft=0 for the order.');
    }
}
