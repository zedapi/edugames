<?php

namespace App\Exceptions;

use RuntimeException;

// The material generators are the only thrower whose message is a localized,
// user-facing string, so the API may echo it. A bare RuntimeException from a
// library carries internal text (a path, a host) and must not be echoed.
class MaterialGenerationException extends RuntimeException {}
