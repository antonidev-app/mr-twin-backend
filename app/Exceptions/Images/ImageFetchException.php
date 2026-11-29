<?php

namespace App\Exceptions\Images;

use RuntimeException;

/**
 * Thrown when a remote URL can't be safely fetched or doesn't contain a usable
 * image. The message is Indonesian and safe to show to an admin as-is.
 */
class ImageFetchException extends RuntimeException {}
