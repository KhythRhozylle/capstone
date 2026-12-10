<?php

namespace App\Service;

/** An account change an administrator asked for was refused; the message is safe to show them. */
class AccountChangeRejected extends \DomainException
{
    public function __construct(string $message, public readonly bool $adoptable = false)
    {
        parent::__construct($message);
    }
}
