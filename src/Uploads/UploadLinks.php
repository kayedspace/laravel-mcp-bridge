<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Uploads;

use Illuminate\Config\Repository;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use KayedSpace\McpBridge\Data\Field;
use KayedSpace\McpBridge\Data\ToolDefinition;
use KayedSpace\McpBridge\Manifest\ManifestRepository;
use KayedSpace\McpBridge\Models\McpUpload;
use Symfony\Component\Mime\MimeTypes;

/**
 * An address that takes one file for one input of one tool, for the person
 * an agent works for: they open it, or a shell sends to it, and the file
 * never passes through the agent's context.
 *
 * laravel/mcp has no transport for a file, and the protocol's own proposal
 * for one is a draft, so this is a signed route of Laravel's. The signature
 * is the secret and not the upload's id, which the agent passes on and the
 * audit trail keeps.
 */
class UploadLinks
{
    /** The route that shows the page; the one that takes the file adds `.store`. */
    public const ROUTE = 'mcp-bridge.upload';

    public function __construct(
        protected UploadStore $uploads,
        protected ManifestRepository $manifest,
        protected Repository $config,
    ) {}

    public static function enabled(Repository $config): bool
    {
        return $config->boolean('mcp-bridge.uploads.link.enabled', false);
    }

    /** The guard a link's page asks who is signed in on, or null where whoever holds the link may send its file. */
    public static function guard(Repository $config): ?string
    {
        $guard = $config->get('mcp-bridge.uploads.link.guard');

        return is_string($guard) && $guard !== '' ? $guard : null;
    }

    public function make(Authenticatable $actor, ToolDefinition $tool, string $field): McpUpload
    {
        return $this->uploads->await($actor, $tool->server, $tool->name, $field);
    }

    /**
     * Signed without its host, which a proxy or an application served on
     * many of them can change on the way. A tenant's says where its tools
     * look for the file, which the page may not.
     */
    public function url(McpUpload $upload): string
    {
        $signed = URL::temporarySignedRoute(self::ROUTE, $upload->expires_at ?? Date::now(), [
            'upload' => $upload->id,
            ...($upload->tenant === null ? [] : ['place' => $this->uploads->place($upload)]),
        ], absolute: false);

        return URL::route(self::ROUTE, ['upload' => $upload->id]).'?'.Str::after($signed, '?');
    }

    /** The upload an address is for, unless the address was changed, has ended or its upload is gone. */
    public function find(Request $request, string $id): ?McpUpload
    {
        $upload = $request->hasValidRelativeSignature() ? McpUpload::query()->find($id) : null;

        return $upload === null || $upload->hasExpired() ? null : $upload;
    }

    /** Whether the page stores a link's file where the tool it is for will look for it. */
    public function isInPlace(Request $request, McpUpload $upload): bool
    {
        $place = $request->query('place');

        return $place === null || $place === $this->uploads->place($upload);
    }

    /** The tool a link was made for, as it is served now. */
    public function tool(McpUpload $upload): ?ToolDefinition
    {
        $tool = $upload->tool === null ? null : $this->manifest->find($upload->tool);

        return $tool?->server === $upload->server && $this->field($upload, $tool) !== null ? $tool : null;
    }

    public function field(McpUpload $upload, ?ToolDefinition $tool): ?Field
    {
        return $tool === null ? null : Uploads::fields($tool->input)[$upload->field] ?? null;
    }

    /** @return list<string> what a file is held to before it is stored: the input's own rules, and the most a link takes */
    public function rules(Field $field): array
    {
        return ['bail', 'required', ...$field->file, 'max:'.$this->kilobytes()];
    }

    /** The largest file that can arrive: the smallest of the link's limit, the input's and PHP's. */
    public function bytes(Field $field): int
    {
        $limits = [$this->kilobytes() * 1024, (int) UploadedFile::getMaxFilesize()];

        foreach ($field->file as $rule) {
            $most = in_array(Str::before($rule, ':'), ['max', 'size', 'between'], true) ? Str::afterLast(str_replace(',', ':', $rule), ':') : null;

            if (is_numeric($most)) {
                $limits[] = (int) ($most * 1024);
            }
        }

        return min($limits);
    }

    /**
     * What a browser's file picker is given: each type with every ending a
     * file of it has, since a system that does not know the type greys such
     * a file out.
     *
     * @return list<string>
     */
    public function accept(Field $field): array
    {
        return array_values(array_unique(array_merge(...array_map(
            fn (string $type): array => [$type, ...self::endings($type)],
            $this->types($field),
        ))));
    }

    /** @return list<string> the types an input takes, such as `.pdf`, `image/png` or `image/*`; none for any */
    public function types(Field $field): array
    {
        $types = [];
        $image = false;

        foreach ($field->file as $rule) {
            $values = array_filter(explode(',', Str::after($rule, ':')));
            $image = $image || Str::before($rule, ':') === 'image';

            array_push($types, ...match (Str::before($rule, ':')) {
                'mimes', 'extensions' => array_map(fn (string $type): string => '.'.$type, $values),
                'mimetypes' => $values,
                default => [],
            });
        }

        return $types === [] && $image ? ['image/*'] : array_values(array_unique($types));
    }

    /** @return list<string> the endings of a file of a type, the usual one first */
    public static function endings(string $type): array
    {
        return array_values(array_map(fn (string $ending): string => '.'.$ending, MimeTypes::getDefault()->getExtensions($type)));
    }

    protected function kilobytes(): int
    {
        return $this->config->integer('mcp-bridge.uploads.link.max_kb', 204800);
    }
}
