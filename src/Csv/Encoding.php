<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

enum Encoding: string
{
    case Utf8 = 'UTF-8';
    case Utf16Le = 'UTF-16LE';
    case Utf16Be = 'UTF-16BE';
    case Windows1252 = 'Windows-1252';
}
