<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Actions;

use Illuminate\Http\UploadedFile;
use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;

/** An action whose own rules ask for files, one of them in a list. */
#[McpTool(description: 'Attach the materials of a course.')]
#[McpScope('courses:write')]
#[McpAbility('publish-courses')]
class AttachMaterials
{
    /** @return array<string, string> */
    public function rules(): array
    {
        return ['cover' => 'nullable|image', 'materials' => 'array', 'materials.*' => 'file|mimes:txt|max:64', 'note' => 'nullable|string'];
    }

    /**
     * @param  array{cover?: UploadedFile|null, materials?: list<UploadedFile>, note?: string|null}  $data
     * @return array<string, mixed>
     */
    public function handle(array $data): array
    {
        return ['materials' => array_map(fn (UploadedFile $file): string => $file->getClientOriginalName(), $data['materials'] ?? []), 'note' => $data['note'] ?? null];
    }
}
