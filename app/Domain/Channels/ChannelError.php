<?php

namespace App\Domain\Channels;

/** The channel answered with an error that retrying the same request may fix (5xx, timeouts). */
final class ChannelError extends \RuntimeException {}
