<?php

namespace App\Message;

final class ImportDonations
{
    public function __construct(public readonly int $importJobId)
    {
    }
}
