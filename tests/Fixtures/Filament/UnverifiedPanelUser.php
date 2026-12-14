<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Illuminate\Contracts\Auth\MustVerifyEmail;

/** A panel user who has to verify an email address before a panel that asks for one lets them in. */
class UnverifiedPanelUser extends PanelUser implements MustVerifyEmail {}
