<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

/** Staff whose model extends the people's, on a table of its own, so an instance of it is an OAuthPerson too. */
class OAuthStaffMember extends OAuthPerson
{
    protected $table = 'staff';
}
