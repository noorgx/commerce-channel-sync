<?php

namespace App\Domain\Channels;

enum PushOutcome
{
    case Applied;
    case Stale;
    case Rejected;
}
