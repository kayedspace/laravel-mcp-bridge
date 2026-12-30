<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

/** Backed by whole numbers, which Laravel does not bind from a route's path. */
enum PageSize: int
{
    case Small = 10;
    case Large = 50;
}
