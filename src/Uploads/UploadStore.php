<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Uploads;

use Closure;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use KayedSpace\McpBridge\Contracts\ResolvesTenant;
use KayedSpace\McpBridge\Data\ToolCall;
use KayedSpace\McpBridge\Exceptions\UploadRefused;
use KayedSpace\McpBridge\Models\McpUpload;
use KayedSpace\McpBridge\Support\Duration;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * Where a staged file lives between being uploaded and being used.
 *
 * Two steps rather than one: the agent stages a file and gets an id, then
 * passes that id to whichever tool wants it. A file arrives as base64 in a
 * tool's arguments, which suits only a small one, or through a link made for
 * it, which keeps the bytes out of the agent's context altogether.
 *
 * A staged file belongs to whoever staged it. One agent must not be able to
 * attach another's upload to its own call by guessing an id, so claiming
 * checks the owner and not merely the id.
 */
class UploadStore
{
    protected const DIRECTORY = 'mcp-bridge/uploads';

    /** @var WeakMap<UploadedFile, resource>|null the local copies of files on a remote disk, each gone with its file and not with this store */
    protected static ?WeakMap $copies = null;

    public function __construct(
        protected FilesystemFactory $filesystem,
        protected Repository $config,
        protected Application $app,
    ) {}

    /**
     * The file an agent sent, decoded and put somewhere a tool can reach it.
     *
     * Used on the server it was sent to and in its tenant, as a link's is:
     * an owner is a class and an id, which another tenant's user can share.
     * Code that stages a file for an agent itself may name no server, and
     * any of them takes it then.
     */
    public function stage(string $name, string $base64, Authenticatable $actor, ?string $server = null): McpUpload
    {
        $contents = base64_decode($base64, strict: true);

        if ($contents === false) {
            throw new UploadRefused('The file contents are not valid base64.');
        }

        $max = $this->config->integer('mcp-bridge.uploads.max_kb', 10240) * 1024;

        if (strlen($contents) > $max) {
            throw new UploadRefused(
                'That file is larger than this application accepts, which is '.
                round($max / 1024 / 1024, 1).' MB.'
            );
        }

        $disk = $this->config->string('mcp-bridge.uploads.disk', 'local');
        $id = (string) Str::uuid();
        $path = self::DIRECTORY.'/'.$id.'.'.$this->extension($name);

        // A disk answers false rather than throwing unless its `throw` is on,
        // and an id for a file that is not there fails only when it is used.
        if ($this->filesystem->disk($disk)->put($path, $contents) === false) {
            throw new RuntimeException("The [{$disk}] disk could not store the file.");
        }

        return $this->keeping($disk, $path, fn (): McpUpload => $this->save([
            'id' => $id,
            'disk' => $disk,
            'path' => $path,
            'name' => $name,
            'mime_type' => $this->mimeType($disk, $path),
            'size' => strlen($contents),
            'server' => $server,
            'expires_at' => $this->waitsUntil(),
        ], $actor));
    }

    /**
     * A link's row, before its file: who it is for, and the tool and field
     * it was asked for. It names the path a file would take, so that nothing
     * that reads a row finds an empty one.
     */
    public function await(Authenticatable $actor, string $server, string $tool, string $field): McpUpload
    {
        $id = (string) Str::uuid();

        return $this->save([
            'id' => $id,
            'disk' => $this->config->string('mcp-bridge.uploads.disk', 'local'),
            'path' => self::DIRECTORY.'/'.$id,
            'name' => '',
            'size' => 0,
            'server' => $server,
            'tool' => $tool,
            'field' => $field,
            'expires_at' => Date::now()->addSeconds(
                Duration::seconds($this->config->get('mcp-bridge.uploads.link.ttl'), 1800),
            ),
        ], $actor);
    }

    /**
     * The one file a link takes. False when another arrived first or the
     * link ended meanwhile: whoever changes the row from awaited to received
     * is the one whose file is kept, however many were sent at once.
     */
    public function receive(McpUpload $upload, UploadedFile $file): bool
    {
        $disk = $this->filesystem->disk($upload->disk);
        // The end of a name too long for its column, where its type is.
        $name = mb_substr($file->getClientOriginalName(), -255);
        $path = self::DIRECTORY.'/'.$upload->id.'-'.Str::random(8).'.'.$this->extension($name);
        $stream = fopen($file->getPathname(), 'r');

        if ($stream === false || $disk->put($path, $stream) === false) {
            throw new RuntimeException("The [{$upload->disk}] disk could not store the file.");
        }

        $kept = $this->keeping($upload->disk, $path, fn (): int => McpUpload::query()
            ->whereKey($upload->id)
            ->whereNull('received_at')
            ->where('expires_at', '>', Date::now())
            ->update([
                'path' => $path,
                'name' => $name,
                'mime_type' => $file->getMimeType(),
                'size' => (int) $file->getSize(),
                'received_at' => Date::now(),
                'expires_at' => $this->waitsUntil(),
            ]));

        if ($kept === 0) {
            $disk->delete($path);

            return false;
        }

        $upload->refresh();

        return true;
    }

    /**
     * Whether an upload is of the tenant this request is in. One made before
     * tenants were kept, which has no server either, is of any.
     */
    public function isOfThisTenant(McpUpload $upload): bool
    {
        return ($upload->server === null && $upload->tenant === null) || $upload->tenant === $this->tenant();
    }

    /**
     * Whether an upload's link may be opened here. An address is a secret of
     * its own, so a page served where no tenant is known takes its file. Not
     * for a guard, which tells one person from another by a class and an id
     * that another tenant's user can share.
     */
    public function opensHere(McpUpload $upload, bool $signedIn): bool
    {
        return $this->isOfThisTenant($upload) || (! $signedIn && ($upload->tenant === null || $this->tenant() === null));
    }

    /**
     * Where this request stores an upload's file, in a word that tells
     * nobody the path. Tenancy can give each tenant a disk of its own, and
     * then a file that arrives outside its tenant is where no tool looks.
     */
    public function place(McpUpload $upload): string
    {
        $root = $this->filesystem->disk($upload->disk)->path('');

        // One directory has more than one name where a release links to it.
        return hash('xxh128', realpath($root) ?: $root);
    }

    /**
     * The uploads a call names, by the path of each, its file arrived or
     * not. Null for one that is not this caller's to use here.
     *
     * Asked before the call runs, where the tenant is asked as well: a call
     * can enter a tenant of its own in the application's middleware.
     *
     * @return array<string, McpUpload|null>
     */
    public function sent(ToolCall $call): array
    {
        return array_map(function (string $id) use ($call): ?McpUpload {
            $upload = $this->find($id, $call->actor, $call->definition->server);

            return $upload !== null && $this->isOfThisTenant($upload) ? $upload : null;
        }, Uploads::in($call));
    }

    /**
     * The files a call names, by the path of each.
     *
     * @return array<string, UploadedFile>
     *
     * @throws ValidationException when one has gone since the call was let in
     */
    public function claimed(ToolCall $call): array
    {
        $files = array_map(
            fn (string $id): ?UploadedFile => $this->claim($id, $call->actor, $call->definition->server),
            Uploads::in($call),
        );
        $gone = array_diff_key($files, $files = array_filter($files));

        if ($gone !== []) {
            throw ValidationException::withMessages(array_map(fn (): array => [Uploads::UNKNOWN], $gone));
        }

        return $files;
    }

    /**
     * An upload this caller may use on this server. Not theirs, ended, for
     * another server and never made all answer null, so that an id tells
     * nobody whose it is.
     */
    protected function find(string $id, Authenticatable $actor, string $server): ?McpUpload
    {
        $upload = Str::isUuid($id) ? McpUpload::query()->find($id) : null;

        return $upload === null || $upload->hasExpired() || ! $upload->belongsToActor($actor) || ($upload->server ?? $server) !== $server
            ? null
            : $upload;
    }

    /**
     * The staged file as an UploadedFile, so the application's own `file`,
     * `image`, `mimes` and `dimensions` rules run exactly as they would for a
     * browser upload.
     */
    public function claim(string $id, Authenticatable $actor, string $server): ?UploadedFile
    {
        $upload = $this->find($id, $actor, $server);

        if ($upload === null || $upload->isAwaited()) {
            return null;
        }

        $disk = $this->filesystem->disk($upload->disk);
        $path = $disk->path($upload->path);
        $copy = null;

        // An UploadedFile reads a path on this machine, which a file on a
        // remote disk has not.
        if (! is_file($path)) {
            $stream = $disk->exists($upload->path) ? $disk->readStream($upload->path) : null;
            $copy = $stream === null ? false : tmpfile();

            if ($stream === null || $copy === false || stream_copy_to_stream($stream, $copy) === false) {
                return null;
            }

            $path = stream_get_meta_data($copy)['uri'] ?? '';
        }

        $upload->forceFill(['claimed_at' => Date::now()])->saveQuietly();

        // test: true, because the file is already on disk and PHP never saw an
        // HTTP upload for it; without it isValid() fails on a real path.
        $file = new UploadedFile($path, $upload->name, $upload->mime_type, test: true);

        if ($copy !== null) {
            self::$copies ??= new WeakMap;
            self::$copies[$file] = $copy;
        }

        return $file;
    }

    /**
     * What a row says of the file at a path, the file gone when no row can:
     * nothing else knows that it is there.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    protected function keeping(string $disk, string $path, Closure $write): mixed
    {
        try {
            return $write();
        } catch (Throwable $exception) {
            $this->filesystem->disk($disk)->delete($path);

            throw $exception;
        }
    }

    /** @param array<string, mixed> $values */
    protected function save(array $values, Authenticatable $actor): McpUpload
    {
        $upload = new McpUpload;
        $upload->forceFill([
            ...$values,
            'tenant' => $this->tenant(),
            'uploader_type' => $actor::class,
            'uploader_id' => $actor->getAuthIdentifier(),
        ]);
        $upload->save();

        return $upload;
    }

    protected function tenant(): ?string
    {
        $tenant = $this->app->bound(ResolvesTenant::class) ? $this->app->make(ResolvesTenant::class)->current() : null;

        return $tenant === null ? null : (string) $tenant;
    }

    /** How long a file that is here waits to be used. */
    protected function waitsUntil(): \DateTimeInterface
    {
        return Date::now()->addSeconds(Duration::seconds($this->config->get('mcp-bridge.uploads.ttl'), 86400));
    }

    protected function mimeType(string $disk, string $path): ?string
    {
        $mime = $this->filesystem->disk($disk)->mimeType($path);

        return is_string($mime) ? $mime : null;
    }

    protected function extension(string $name): string
    {
        $extension = pathinfo($name, PATHINFO_EXTENSION);

        return $extension === '' ? 'bin' : strtolower(preg_replace('/[^A-Za-z0-9]/', '', $extension) ?? 'bin');
    }
}
