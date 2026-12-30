<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;

/** Narrows its operations to one that is called something else. */
#[McpTool(operations: ['view'])]
#[McpScope('courses:write')]
#[McpAbility('manage-catalogue')]
class Waitlist extends Model
{
    protected $fillable = ['title'];
}
