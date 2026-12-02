<?php

namespace App\Message;

final class ImportMembers
{
    public function __construct(public readonly int $importJobId)
    {
    }
}
