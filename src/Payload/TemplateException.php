<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Payload;

use RuntimeException;

/**
 * A payload template is invalid or rendered too large.
 */
final class TemplateException extends RuntimeException {}
