<?php

namespace App\Services\Update;

/** Thrown at a safe point of an update when the administrator asked to cancel it. */
class UpdateCancelled extends \RuntimeException {}
