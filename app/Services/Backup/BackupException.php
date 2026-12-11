<?php

namespace App\Services\Backup;

use RuntimeException;

/** A backup could not be made, read or restored. The message is fit to show people. */
class BackupException extends RuntimeException {}
