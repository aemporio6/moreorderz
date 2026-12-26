<?php

namespace App\Services;

/** Somebody else changed this person while the page was open – nothing is saved over it. */
class AccessMoved extends \InvalidArgumentException {}
