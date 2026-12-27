<?php

namespace App\Services\Plugin;

use RuntimeException;

/** The installed plugin has already changed and must be refreshed by the admin UI. */
final class UpgradeIncompleteException extends RuntimeException
{
}
