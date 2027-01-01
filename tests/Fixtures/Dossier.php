<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpInput;
use KayedSpace\McpBridge\Attributes\McpParam;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;

/** Its rules put an owner and a file inside a group, and an owner inside a list's items. */
#[McpTool]
#[McpScope('dossiers:write')]
#[McpAbility('manage-catalogue')]
#[McpInput(DossierRequest::class)]
#[McpParam('meta.owner', fromAuth: true)]
#[McpParam('lines.*.owner', fromAuth: true)]
class Dossier extends Model
{
    protected $fillable = ['meta', 'lines'];

    protected $casts = ['meta' => 'array', 'lines' => 'array'];
}
