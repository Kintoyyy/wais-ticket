<?php

namespace App\Services\Cloudflare;

use RuntimeException;

/** Cloudflare could not be read. The message is fit to show people. */
class CloudflareException extends RuntimeException {}
