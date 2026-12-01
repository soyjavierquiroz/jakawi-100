<?php

namespace App\Payments;

// Only stable internal codes: HTTP bodies/headers and credentials never enter exception logs.
class CobraFacilException extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly bool $uncertain = false)
    {
        parent::__construct('CobraFacil: '.$reason);
    }
}
