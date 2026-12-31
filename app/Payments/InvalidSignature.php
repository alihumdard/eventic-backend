<?php

namespace App\Payments;

/** A callback whose signature does not match: it is logged and rejected. */
class InvalidSignature extends \RuntimeException {}
