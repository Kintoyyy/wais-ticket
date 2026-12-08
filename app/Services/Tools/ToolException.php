<?php

namespace App\Services\Tools;

use RuntimeException;

/** Its message is safe to show to staff: it never contains an address or a secret. */
class ToolException extends RuntimeException {}
