<?php

declare(strict_types=1);

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use KayedSpace\McpBridge\Contracts\ResolvesTenant;
use KayedSpace\McpBridge\Data\Field;
use KayedSpace\McpBridge\Data\ToolDefinition;
use KayedSpace\McpBridge\Data\ToolResult;
use KayedSpace\McpBridge\Enums\WireIn;
use KayedSpace\McpBridge\Execution\ToolRunner;
use KayedSpace\McpBridge\Models\McpAuditEntry;
use KayedSpace\McpBridge\Models\McpUpload;
use KayedSpace\McpBridge\Schema\JsonSchemaCompiler;
use KayedSpace\McpBridge\Schema\JsonSchemaReader;
use KayedSpace\McpBridge\Schema\ModelSchema;
use KayedSpace\McpBridge\Schema\RuleMapper;
use KayedSpace\McpBridge\Security\KillSwitch;
use KayedSpace\McpBridge\Server\UploadTool;
use KayedSpace\McpBridge\Tests\Fixtures\Course;
use KayedSpace\McpBridge\Tests\Fixtures\CourseAlbumRequest;
use KayedSpace\McpBridge\Tests\Fixtures\CourseController;
use KayedSpace\McpBridge\Tests\Fixtures\CourseCoverRequest;
use KayedSpace\McpBridge\Tests\Fixtures\Tenancy\Tenancy;
use KayedSpace\McpBridge\Tests\Fixtures\Tenancy\TenantResolver;
use KayedSpace\McpBridge\Tests\Fixtures\TestUser;
use KayedSpace\McpBridge\Tests\Fixtures\TokenUser;
use KayedSpace\McpBridge\Uploads\Uploads;
use KayedSpace\McpBridge\Uploads\UploadStore;
use Laravel\Mcp\Request;

function stage(string $name = 'cover.txt', string $contents = 'a cover', ?TestUser $as = null, string $on = 'default'): McpUpload
{
    return app(UploadStore::class)->stage($name, base64_encode($contents), $as ?? new TestUser, $on);
}

beforeEach(function (): void {
    Storage::fake('local');

    createUploadsTable();

    defineApiRoutes();
});

describe('staging', function (): void {
    it('stores the file and hands back an id', function (): void {
        $upload = stage('cover.txt', 'a cover');

        expect($upload->id)->toBeString()
            ->and($upload->size)->toBe(7)
            ->and($upload->expires_at)->not->toBeNull();

        Storage::disk('local')->assertExists($upload->path);
    });

    it('refuses a file larger than the application accepts', function (): void {
        config()->set('mcp-bridge.uploads.max_kb', 1);

        expect(fn () => stage('big.txt', str_repeat('x', 2048)))
            ->toThrow(RuntimeException::class, 'larger than this application accepts');
    });

    it('refuses contents that are not base64 at all', function (): void {
        expect(fn () => app(UploadStore::class)->stage('cover.txt', 'not base64!!', new TestUser, 'default'))
            ->toThrow(RuntimeException::class, 'not valid base64');
    });
});

it('stages nothing when the disk does not take the file', function (): void {
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('put')->andReturnFalse();
    Storage::set('local', $disk);

    expect(fn () => stage())->toThrow(RuntimeException::class, '[local] disk could not store the file')
        ->and(McpUpload::query()->count())->toBe(0);
});

it('leaves no file behind when its row cannot be written', function (): void {
    $upload = awaited();
    Schema::table('mcp_bridge_uploads', fn (Blueprint $table) => $table->renameColumn('mime_type', 'type'));

    expect(fn () => stage())->toThrow(QueryException::class)
        ->and(fn () => app(UploadStore::class)->receive($upload, UploadedFile::fake()->createWithContent('cover.txt', 'a cover')))->toThrow(QueryException::class)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

/** A link made for the cover of a course, before its file. */
function awaited(?TestUser $as = null, string $server = 'default'): McpUpload
{
    return app(UploadStore::class)->await($as ?? new TestUser, $server, 'cover_course', 'cover');
}

/** A route with a list of files and one inside a group. */
function serveAlbum(): void
{
    Route::post('api/v1/courses/album', [CourseController::class, 'album'])->name('api.v1.courses.album');
}

describe('claiming', function (): void {
    it('turns an id back into a real file', function (): void {
        $upload = stage('cover.txt', 'a cover');

        $file = app(UploadStore::class)->claim($upload->id, new TestUser, 'default');

        expect($file?->getClientOriginalName())->toBe('cover.txt')
            ->and($file?->isValid())->toBeTrue()
            ->and($upload->fresh()?->claimed_at)->not->toBeNull();
    });

    it('answers nothing for one that is not this caller\'s to use here', function (Closure $id): void {
        expect(app(UploadStore::class)->claim($id(), new TestUser, 'default'))->toBeNull();
    })->with([
        'staged by another' => [fn (): string => stage(as: new TestUser(2))->id],
        'expired' => [function (): string {
            $upload = stage();
            $upload->forceFill(['expires_at' => Date::now()->subMinute()])->save();

            return $upload->id;
        }],
        'never staged' => [fn (): string => '00000000-0000-0000-0000-000000000000'],
        'no id at all' => [fn (): string => 'cover.txt'],
        'made on another server' => [fn (): string => tap(awaited(server: 'ops'), fn (McpUpload $upload) => app(UploadStore::class)->receive($upload, UploadedFile::fake()->create('cover.txt', 1)))->id],
        'a link nothing has arrived through' => [fn (): string => awaited()->id],
    ]);

    it('copies a file its disk keeps elsewhere, for as long as the file is used', function (): void {
        $upload = stage('cover.txt', 'a cover');
        $upload->forceFill(['disk' => 'remote'])->save();
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('path')->andReturnUsing(fn (string $path): string => "/no/such/{$path}");
        $disk->shouldReceive('exists')->andReturnTrue();
        $disk->shouldReceive('readStream')->andReturnUsing(fn () => fopen('data://text/plain,a cover', 'r'));
        Storage::set('remote', $disk);

        $file = app(UploadStore::class)->claim($upload->id, new TestUser, 'default');
        $copy = (string) $file?->getPathname();

        expect($file?->getContent())->toBe('a cover')
            ->and($file?->getClientOriginalName())->toBe('cover.txt');

        unset($file);
        gc_collect_cycles();

        expect(is_file($copy))->toBeFalse();
    });
});

describe('a link\'s file', function (): void {
    it('is the first to arrive, and the only one', function (): void {
        $upload = awaited();
        $late = McpUpload::query()->findOrFail($upload->id);

        expect($upload->isAwaited())->toBeTrue()
            ->and(app(UploadStore::class)->receive($upload, UploadedFile::fake()->createWithContent('cover.txt', 'a cover')))->toBeTrue()
            ->and(app(UploadStore::class)->receive($late, UploadedFile::fake()->createWithContent('other.txt', 'another')))->toBeFalse()
            ->and($upload->fresh()?->only(['name', 'size']))->toBe(['name' => 'cover.txt', 'size' => 7])
            // The one that lost leaves nothing behind.
            ->and(Storage::disk('local')->allFiles())->toBe([$upload->path])
            ->and(app(UploadStore::class)->claim($upload->id, new TestUser, 'default')?->getContent())->toBe('a cover');
    });

    it('is refused once the link has ended, and waits as long as any other once it is here', function (): void {
        $upload = awaited();

        expect($upload->expires_at?->isBefore(Date::now()->addHour()))->toBeTrue();

        app(UploadStore::class)->receive($upload, UploadedFile::fake()->create('cover.txt', 1));

        expect($upload->expires_at?->isAfter(Date::now()->addHours(23)))->toBeTrue();

        $ended = awaited();
        $this->travel(31)->minutes();

        expect(app(UploadStore::class)->receive($ended, UploadedFile::fake()->create('cover.txt', 1)))->toBeFalse();
    });
});

describe('the schema', function (): void {
    /** @return array<string, mixed> what a client reads of one input */
    function readInput(ToolDefinition $tool, string $name): array
    {
        $compiler = app(JsonSchemaCompiler::class);

        return $compiler->compile($tool->input, new JsonSchemaTypeFactory)[$name]->toArray();
    }

    it('asks for an upload id rather than a file', function (): void {
        $tool = toolNamed('cover_course');
        $read = readInput($tool, 'cover');

        expect($tool->input->get('cover')?->file)->toBe(['file', 'mimes:txt,png', 'max:64'])
            ->and($read['type'])->toBe('string')
            ->and($read['format'])->toBe('mcp-upload')
            // The application's own limits stay in the description, so an
            // agent picks a file that will pass rather than one that will not.
            ->and($read['description'])->toContain('upload_id', 'mimes:txt,png', 'at most 64 KB')
            // They are the file's, and the id is not one.
            ->and($read)->not->toHaveKeys(['maxLength', 'minLength']);
    });

    it('reads a file from every rule that asks for one', function (mixed $rules, array $file, array $says): void {
        $field = app(RuleMapper::class)->map('cover', $rules instanceof Closure ? $rules() : $rules, WireIn::Body);

        expect($field->file)->toBe($file)
            ->and($field->format)->toBe('mcp-upload')
            ->and($field->unexpressible)->toBe($says)
            ->and([$field->min, $field->max])->toBe([null, null]);
    })->with([
        'extensions alone' => ['extensions:txt', ['file', 'extensions:txt'], ['extensions:txt']],
        'sizes' => ['file|min:1|size:5|between:2,9', ['file', 'min:1', 'size:5', 'between:2,9'], ['file', 'at least 1 KB', 'exactly 5 KB', 'between 2 and 9 KB']],
        'a File rule' => [fn (): array => [File::types(['pdf'])->max(5)], ['file', 'mimes:pdf', 'max:5'], ['file', 'mimes:pdf', 'at most 5 KB']],
        'an encoding beside a file' => ['file|encoding:utf-8', ['file', 'encoding:utf-8'], ['file', 'encoding:utf-8']],
        'an image with its dimensions' => [
            fn (): array => ['nullable', File::image()->dimensions(Rule::dimensions()->maxWidth(100))],
            ['file', 'image', 'dimensions:max_width=100'],
            ['file', 'image', 'dimensions:max_width=100'],
        ],
        'a check of the application\'s own beside it' => [fn (): array => ['image', fn () => null], ['file', 'image'], ['image', 'further checks run when it is sent']],
    ]);

    it('is not taken for one by a rule that a text can pass', function (): void {
        $field = app(RuleMapper::class)->map('note', 'string|encoding:utf-8', WireIn::Body);

        expect($field->file)->toBe([])->and($field->format)->toBeNull();
    });

    it('is not taken for one when another application says it', function (): void {
        $field = app(JsonSchemaReader::class)->read(['properties' => ['cover' => ['type' => 'string', 'format' => 'mcp-upload']]]);

        expect(Uploads::wanted($field))->toBeFalse();
    });
});

describe('calling a tool with a staged file', function (): void {
    it('arrives as a real upload, so the file rules run', function (): void {
        $upload = stage('cover.txt', 'a cover');

        $result = $this->callMcpTool('cover_course', [
            'cover' => $upload->id,
            'caption' => 'The cover',
        ], as: new TestUser);

        expect($result->isError)->toBeFalse()
            ->and($result->structured['data'])->toMatchArray([
                'name' => 'cover.txt',
                'size' => 7,
                'caption' => 'The cover',
            ]);
    });

    it('arrives in a list and in a group, and its id does not', function (): void {
        serveAlbum();

        $result = $this->callMcpTool('album_course', [
            'photos' => [stage('one.txt')->id, stage('two.txt')->id],
            'details' => ['scan' => stage('scan.txt')->id, 'caption' => 'Ours'],
        ], as: new TestUser);

        expect($result->isError)->toBeFalse($result->text)
            ->and($result->structured['data'])->toBe(['photos' => ['one.txt', 'two.txt'], 'scan' => ['scan.txt'], 'caption' => 'Ours', 'ids' => []])
            ->and($this->callMcpTool('album_course', ['details' => ['caption' => 'None', 'scan' => null]], as: new TestUser)->isError)->toBeFalse();
    });

    it('is refused by name for an id that is not theirs to use here, in the same words for each, and runs nothing', function (Closure $id): void {
        serveAlbum();
        $sent = $id();

        expect($this->callMcpTool('cover_course', ['cover' => $sent], as: new TestUser)->structured['errors'] ?? null)->toBe(['cover' => [Uploads::UNKNOWN]])
            // Not required, so nothing else would say that it is missing.
            ->and($this->callMcpTool('album_course', ['photos' => [stage()->id, $sent], 'details' => ['scan' => $sent]], as: new TestUser))
            ->errorCode->toBe('MCP_BRIDGE_VALIDATION')
            ->structured->toEqual(['errors' => ['photos.1' => [Uploads::UNKNOWN], 'details.scan' => [Uploads::UNKNOWN]]]);
    })->with([
        'staged by another' => [fn (): string => stage(as: new TestUser(2))->id],
        'expired' => [fn (): string => tap(stage(), fn (McpUpload $upload) => $upload->forceFill(['expires_at' => Date::now()->subMinute()])->save())->id],
        'never staged' => [fn (): string => '00000000-0000-0000-0000-000000000000'],
        'made on another server' => [fn (): string => awaited(server: 'ops')->id],
        'made in another tenant' => [function (): string {
            app()->bind(ResolvesTenant::class, fn (): ResolvesTenant => new class implements ResolvesTenant
            {
                public static string $tenant = 'north';

                public function current(): string
                {
                    return self::$tenant;
                }
            });
            $upload = awaited();
            app(ResolvesTenant::class)::$tenant = 'south';

            return $upload->id;
        }],
        'staged on another server' => [fn (): string => stage(on: 'ops')->id],
        'staged in another tenant' => [function (): string {
            Tenancy::$current = 'north';
            app()->bind(ResolvesTenant::class, TenantResolver::class);
            $upload = stage();
            Tenancy::$current = 'south';

            return $upload->id;
        }],
        'the file itself' => [fn (): string => base64_encode('a cover')],
        'no text' => [fn (): array => ['name' => 'cover.txt']],
    ]);

    it('is refused where a list of ids goes and one is sent, however good the id', function (): void {
        serveAlbum();

        expect($this->callMcpTool('album_course', ['photos' => stage()->id], as: new TestUser)->structured['errors'] ?? null)->toBe(['photos' => [Uploads::UNKNOWN]])
            ->and(Uploads::UNKNOWN)->toContain('in a list where the input takes several files');
    });

    it('says that a link\'s file has not arrived, before anyone is asked to confirm, and names it once it has', function (): void {
        config(['mcp-bridge.routes' => ['api.v1.courses.cover' => ['confirm' => true]]]);
        $upload = awaited();
        $pending = $this->callMcpTool('cover_course', ['cover' => $upload->id], as: new TestUser);

        expect($pending->isError)->toBeTrue()
            ->and($pending->errorCode)->toBe('MCP_BRIDGE_UPLOAD_PENDING')
            ->and($pending->text)->toContain('[cover]')
            ->and($pending->structured)->toBeNull();

        app(UploadStore::class)->receive($upload, UploadedFile::fake()->createWithContent('cover.txt', 'a cover'));
        $asked = $this->callMcpTool('cover_course', ['cover' => $upload->id], as: new TestUser);

        expect($asked->errorCode)->toBe('MCP_BRIDGE_CONFIRMATION_REQUIRED')
            ->and($asked->structured['confirmation']['files'])->toBe([['input' => 'cover', 'name' => 'cover.txt', 'size' => 7]])
            ->and($asked->text)->toContain('"name":"cover.txt"')
            ->and($this->callMcpTool('cover_course', ['cover' => $upload->id], new TestUser, $asked->structured['confirmation']['handle'])->isError)->toBeFalse();
    });

    it('answers a call that is sent again what the first one was answered, though its file is gone since', function (): void {
        $upload = stage();
        $send = fn (string $key): ToolResult => $this->callMcpTool('cover_course', ['cover' => $upload->id], as: new TestUser, idempotencyKey: $key);
        $first = $send('one');
        $upload->forceFill(['expires_at' => Date::now()->subMinute()])->save();

        expect($first->isError)->toBeFalse()
            ->and($send('one'))
            ->isError->toBeFalse()
            ->structured->toBe($first->structured)
            ->and($send('two')->structured['errors'] ?? null)->toBe(['cover' => [Uploads::UNKNOWN]]);
    });

    it('answers a store that cannot be read as a failure of the application', function (): void {
        Exceptions::fake();
        $id = stage()->id;
        Schema::drop('mcp_bridge_uploads');

        expect($this->callMcpTool('cover_course', ['cover' => $id], as: new TestUser)->errorCode)->toBe('MCP_BRIDGE_SERVER_ERROR');
        Exceptions::assertReported(QueryException::class);
    });
});

describe('an action with a staged file', function (): void {
    beforeEach(function (): void {
        config([
            'mcp-bridge.sources.action.enabled' => true,
            'mcp-bridge.sources.action.paths' => [__DIR__.'/../Fixtures/Actions'],
        ]);
        Gate::define('publish-courses', fn (): bool => true);
        $this->agent = new TokenUser(['courses:write'], 9);
        $this->file = fn (string $name, string $contents = 'text'): string => app(UploadStore::class)->stage($name, base64_encode($contents), $this->agent)->id;
    });

    it('is given the file where its rules ask for one, and held to them', function (): void {
        $attached = $this->callMcpTool('attach_materials', ['materials' => [($this->file)('one.txt'), ($this->file)('two.txt')], 'note' => 'Read both'], as: $this->agent);
        $refused = $this->callMcpTool('attach_materials', ['cover' => ($this->file)('cover.txt')], as: $this->agent);

        expect($attached->structured['data'])->toMatchArray(['materials' => ['one.txt', 'two.txt'], 'note' => 'Read both'])
            ->and($refused->errorCode)->toBe('MCP_BRIDGE_VALIDATION')
            ->and(array_keys($refused->structured['errors']))->toBe(['cover']);
    });

    it('is given it through the FormRequest it names', function (): void {
        $covered = $this->callMcpTool('action_cover_course', ['cover' => ($this->file)('cover.txt'), 'caption' => 'Ours'], as: $this->agent);

        expect($covered->structured['data'])->toMatchArray(['cover' => 'cover.txt', 'caption' => 'Ours'])
            ->and($this->callMcpTool('action_cover_course', ['cover' => ($this->file)('cover.pdf', '%PDF-1.4')], as: $this->agent)->errorCode)->toBe('MCP_BRIDGE_VALIDATION');
    });
});

it('asks for no file where a model is written, which would keep the id as the value', function (): void {
    $schema = new ReflectionMethod(ModelSchema::class, 'fromRules');
    $offered = fn (string $request): array => array_keys(array_filter($schema->invoke(app(ModelSchema::class), Course::class, $request)->fields, fn (Field $field): bool => ! $field->hidden));

    expect($offered(CourseCoverRequest::class))->toBe(['caption'])
        // Nor the list that is nothing but files, and one in a group is taken out of it.
        ->and($offered(CourseAlbumRequest::class))->toBe(['details.caption']);
});

describe('pruning', function (): void {
    it('deletes the row and the bytes behind it', function (): void {
        $kept = stage('recent.txt');
        $old = stage('old.txt');
        $old->forceFill(['created_at' => Date::now()->subDays(3)])->save();

        $this->artisan('mcp-bridge:prune-uploads --older-than=24h')->assertSuccessful();

        expect(McpUpload::query()->count())->toBe(1)
            ->and(McpUpload::query()->first()?->name)->toBe('recent.txt');

        Storage::disk('local')->assertMissing($old->path);
        Storage::disk('local')->assertExists($kept->path);
    });

    it('counts a link\'s file from when it arrived, and drops a link that nothing arrived through', function (): void {
        $late = awaited();
        app(UploadStore::class)->receive($late, UploadedFile::fake()->create('late.txt', 1));
        $late->forceFill(['created_at' => Date::now()->subDays(3)])->save();
        awaited()->forceFill(['created_at' => Date::now()->subDays(3), 'expires_at' => Date::now()->subDays(2)])->save();

        $this->artisan('mcp-bridge:prune-uploads --older-than=24h')->expectsOutputToContain('Deleted 0 staged files')->assertSuccessful();

        expect(McpUpload::query()->pluck('name')->all())->toBe(['late.txt']);
    });

    it('leaves a link that is still open, however short a file is kept', function (): void {
        $open = awaited();
        awaited()->forceFill(['expires_at' => Date::now()->subMinute()])->save();
        $this->travel(10)->minutes();

        $this->artisan('mcp-bridge:prune-uploads --older-than=5m')->assertSuccessful();

        expect(McpUpload::query()->pluck('id')->all())->toBe([$open->id]);
    });

    it('keeps the row of a file its disk does not delete, says so, and goes on to the next', function (Closure $delete): void {
        $stuck = stage('stuck.txt');
        $stuck->forceFill(['created_at' => Date::now()->subDays(4), 'disk' => 'archive'])->save();
        stage('old.txt')->forceFill(['created_at' => Date::now()->subDays(3)])->save();
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('delete')->andReturnUsing($delete);
        Storage::set('archive', $disk);

        $this->artisan('mcp-bridge:prune-uploads --older-than=24h')
            ->expectsOutputToContain('Deleted 1 staged files')
            ->expectsOutputToContain('Kept 1')
            ->assertFailed();

        expect(McpUpload::query()->pluck('name')->all())->toBe(['stuck.txt']);
    })->with([
        'and answers false' => [fn (): bool => false],
        'and throws' => [fn (): bool => throw new RuntimeException('Unable to delete file.')],
    ]);
});

it('is hidden from and refused to an account the accessMcp gate turns away', function (): void {
    Gate::define('accessMcp', fn (TestUser $user): bool => false);
    test()->actingAs(new TestUser, 'mcp-bridge');

    $request = new Request(['name' => 'cover.txt', 'contents' => base64_encode('a cover')]);
    $response = app(UploadTool::class)->handle($request);

    expect(app(UploadTool::class)->shouldRegister($request))->toBeFalse()
        ->and($response->isError())->toBeTrue()
        ->and(McpUpload::query()->count())->toBe(0);
});

it('is hidden and refused while it is switched off, by itself or with everything', function (string $target): void {
    createKillsTable();
    test()->actingAs(new TestUser, 'mcp-bridge');
    app(KillSwitch::class)->kill($target);

    $request = new Request(['name' => 'cover.txt', 'contents' => base64_encode('a cover')]);
    $response = app(UploadTool::class)->handle($request);

    expect(app(UploadTool::class)->shouldRegister($request))->toBeFalse()
        ->and($response->isError())->toBeTrue()
        ->and((string) $response->content())->toContain('is switched off')
        ->and(McpUpload::query()->count())->toBe(0);

    app(KillSwitch::class)->revive($target);

    expect(app(UploadTool::class)->shouldRegister($request))->toBeTrue();
})->with(['upload_file', 'source:upload', 'server:default', '*']);

it('tells the agent what is wrong with its file, and keeps what is wrong with the server to the log', function (): void {
    test()->actingAs(new TestUser, 'mcp-bridge');
    Exceptions::fake();
    $say = fn (string $contents): string => (string) app(UploadTool::class)->handle(new Request(['name' => 'cover.txt', 'contents' => $contents]))->content();

    expect($say('not base64!!'))->toContain('not valid base64');
    Exceptions::assertNothingReported();

    Schema::drop('mcp_bridge_uploads');

    expect($say(base64_encode('a cover')))->not->toContain('mcp_bridge_uploads')->toContain('failed to store the file');
    Exceptions::assertReported(QueryException::class);

    config()->set('mcp-bridge.security.expose_error_details', true);

    expect($say(base64_encode('a cover')))->toContain('mcp_bridge_uploads');
});

it('records a staged upload in the audit trail, without the file in it', function (): void {
    createAuditTable();

    test()->actingAs(new TestUser, 'mcp-bridge');

    app(UploadTool::class)->handle(new Request([
        'name' => 'cover.txt',
        'contents' => base64_encode('a cover'),
    ]));

    // The audit is written after a response, and calling the tool directly
    // ends no request, so flush what it deferred.
    app(DeferredCallbackCollection::class)->invoke();

    $entry = McpAuditEntry::query()->first();

    expect($entry?->tool)->toBe('upload_file')
        ->and($entry?->getAttribute('source'))->toBe('upload')
        // The whole point: a name and a size, never the bytes.
        ->and($entry?->arguments)->toBe(['name' => 'cover.txt', 'size' => 7]);
});

it('keeps the file out of the trail when the call that carries it is refused as unknown', function (): void {
    createAuditTable();
    $contents = base64_encode('a cover');

    app(ToolRunner::class)->refuseUnknown('upload_file', 'default', new TestUser, ['name' => 'cover.txt', 'contents' => $contents], 'pest');
    app(DeferredCallbackCollection::class)->invoke();

    expect(McpAuditEntry::query()->sole())
        ->tool->toBe('upload_file')
        ->arguments->toBe(['name' => '[redacted]', 'contents' => '[redacted]']);
});
