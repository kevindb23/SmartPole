<?php

namespace App\Services;

use RuntimeException;

/** An encode that cannot succeed, with a message the user can act on. The original file is always kept. */
class EncodeFailed extends RuntimeException
{
}
