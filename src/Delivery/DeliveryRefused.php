<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Delivery;

use RuntimeException;

/**
 * A replay or test fire was refused before anything was queued. The message
 * is safe to show to the user.
 */
final class DeliveryRefused extends RuntimeException {}
