<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use KayedSpace\McpBridge\Contracts\ResolvesTenant;
use KayedSpace\McpBridge\Data\Field;
use KayedSpace\McpBridge\Doctor\Check;
use KayedSpace\McpBridge\Doctor\Checkup;
use KayedSpace\McpBridge\Enums\FieldType;
use KayedSpace\McpBridge\Manifest\ManifestRepository;
use KayedSpace\McpBridge\McpBridgeServiceProvider;
use KayedSpace\McpBridge\Models\McpAuditEntry;
use KayedSpace\McpBridge\Models\McpUpload;
use KayedSpace\McpBridge\Security\KillSwitch;
use KayedSpace\McpBridge\Server\Instructions;
use KayedSpace\McpBridge\Server\RequestUploadTool;
use KayedSpace\McpBridge\Tests\Fixtures\CourseController;
use KayedSpace\McpBridge\Tests\Fixtures\Member;
use KayedSpace\McpBridge\Tests\Fixtures\Tenancy\Tenancy;
use KayedSpace\McpBridge\Tests\Fixtures\Tenancy\TenantResolver;
use KayedSpace\McpBridge\Uploads\UploadLinks;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;

/**
 * The address exists only when links are on, and that is read at boot, so
 * the provider is booted again with them on.
 *
 * @param  array<string, mixed>  $link
 */
function enableUploadLinks(array $link = []): void
{
    config(['mcp-bridge.uploads.link' => [...config('mcp-bridge.uploads.link'), 'enabled' => true, ...$link]]);

    app()->register(McpBridgeServiceProvider::class, force: true);
}

/** A link for the cover of a course, asked for by the member. */
function coverLink(): McpUpload
{
    return app(UploadLinks::class)->make(test()->member, toolNamed('cover_course'), 'cover');
}

/** What a person's browser sends, or a shell's curl. */
function sendTo(McpUpload|string $link, ?UploadedFile $file, string $accept = '*/*'): TestResponse
{
    return test()->post(
        $link instanceof McpUpload ? app(UploadLinks::class)->url($link) : $link,
        $file === null ? [] : ['file' => $file],
        ['Accept' => $accept],
    );
}

function cover(string $name = 'cover.txt', string $contents = 'a cover'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $contents);
}

const BROWSER = 'text/html,application/xhtml+xml,*/*;q=0.8';

beforeEach(function (): void {
    Storage::fake('local');
    createUploadsTable();
    createAuditTable();
    createKillsTable();
    defineApiRoutes();

    Schema::create('members', function ($table): void {
        $table->id();
        $table->string('name');
        $table->string('email');
        $table->string('password');
        $table->rememberToken();
        $table->timestamps();
    });

    $this->member = Member::query()->create(['name' => 'Mia', 'email' => 'mia@example.com', 'password' => 'x']);
    $this->other = Member::query()->create(['name' => 'Omar', 'email' => 'omar@example.com', 'password' => 'x']);
});

it('has no address and no tool until links are switched on', function (): void {
    $routes = fn (): array => array_filter(Route::getRoutes()->getRoutes(), fn (RoutingRoute $route): bool => str_starts_with((string) $route->getName(), 'mcp-bridge.upload'));

    expect($routes())->toBe([])
        ->and(app(Instructions::class)->for('default'))->not->toContain('request_upload');

    enableUploadLinks();

    expect($routes())->toHaveCount(2)
        ->and(app(Instructions::class)->for('default'))->toContain('request_upload', 'upload_file')
        ->and(app(UploadLinks::class)->url(coverLink()))->toStartWith(url('mcp-bridge/upload/'));

    config(['mcp-bridge.uploads.enabled' => false]);

    expect(app(Instructions::class)->for('default'))->toContain('request_upload')->not->toContain('upload_file');
});

it('is a finding of doctor\'s while the table a file is staged in has not its columns', function (): void {
    // It counts the rows of each, and PostgreSQL ends a test's transaction at a table that is not there.
    foreach (['mcp_bridge_audit' => createAuditTable(...), 'mcp_bridge_kills' => createKillsTable(...), 'mcp_bridge_tokens' => createTokensTable(...)] as $table => $create) {
        Schema::hasTable($table) || $create();
    }

    $found = fn (): bool => collect(app(Checkup::class)->tables())->contains(fn (Check $check): bool => $check->label === 'Upload columns' && ! $check->ok);

    expect($found())->toBeFalse();

    Schema::table('mcp_bridge_uploads', fn (Blueprint $table) => $table->dropColumn('received_at'));

    expect($found())->toBeTrue();

    // An application that takes no files may never have made the table.
    Schema::drop('mcp_bridge_uploads');

    expect($found())->toBeFalse();

    enableUploadLinks();

    expect($found())->toBeTrue();
});

describe('the page', function (): void {
    it('says whose link it is, what the file is for and what is accepted', function (): void {
        config(['app.name' => 'Campus']);
        enableUploadLinks();

        $page = $this->get(app(UploadLinks::class)->url(coverLink()), ['Accept' => BROWSER])->assertOk();

        $page->assertSeeText(['Campus', 'Mia', 'Cover', '64 KB'])->assertSee('accept=".txt,.png"', false);

        expect($page->headers->get('Referrer-Policy'))->toBe('no-referrer')
            ->and($page->headers->get('Cache-Control'))->toContain('no-store')
            ->and($page->headers->get('X-Robots-Tag'))->toBe('noindex');
    });

    it('takes the file, says so, and takes no other', function (): void {
        enableUploadLinks();
        $link = coverLink();

        sendTo($link, cover(), BROWSER)->assertOk()->assertSeeText('cover.txt');
        sendTo($link, cover('other.txt'), BROWSER)->assertGone()->assertDontSee('<form', false);
        $this->get(app(UploadLinks::class)->url($link))->assertGone();

        expect($link->refresh()->name)->toBe('cover.txt')
            ->and($this->callMcpTool('cover_course', ['cover' => $link->id], as: $this->member)->structured['data']['name'])->toBe('cover.txt');
    });

    it('says what is wrong with a file and waits for another', function (string $accept): void {
        enableUploadLinks();
        $link = coverLink();

        foreach ([null, cover('cover.pdf'), UploadedFile::fake()->create('cover.txt', 65)] as $wrong) {
            $answer = sendTo($link, $wrong, $accept)->assertUnprocessable();
            $accept === BROWSER ? $answer->assertSee('<form', false)->assertSee('role="alert"', false) : $answer->assertJsonValidationErrors(['file']);
        }

        expect($link->refresh()->isAwaited())->toBeTrue()
            ->and(Storage::disk('local')->allFiles())->toBe([]);

        sendTo($link, cover(), $accept)->assertOk();
    })->with(['in a browser' => [BROWSER], 'from a shell' => ['*/*']]);

    it('names the limit for a file PHP would not take', function (): void {
        enableUploadLinks();

        sendTo(coverLink(), new UploadedFile(__FILE__, 'cover.txt', 'text/plain', UPLOAD_ERR_INI_SIZE))
            ->assertUnprocessable()
            ->assertJsonPath('errors.file.0', 'The file is larger than 64 KB, the most this link takes.');
    });

    it('has words of its own for a file the application has none for in that language', function (): void {
        enableUploadLinks();
        app()->setLocale('ar');
        app('translator')->setFallback('ar');

        sendTo(coverLink(), cover('cover.pdf'))->assertUnprocessable()->assertJsonPath('errors.file.0', __('mcp-bridge::upload.invalid.text'));
    });

    it('names a type by the ending people know, and gives the file picker every one of them', function (): void {
        $links = app(UploadLinks::class);
        $field = new Field(path: 'subtitles', type: FieldType::String, file: ['file', 'mimetypes:application/x-subrip,text/plain,image/*']);

        expect($links->types($field))->toBe(['application/x-subrip', 'text/plain', 'image/*'])
            ->and($links->accept($field))->toContain('application/x-subrip', '.srt', '.txt', '.log', 'image/*')
            ->and($links->accept(new Field(path: 'any', type: FieldType::String, file: ['file'])))->toBe([]);
    });

    it('is shown in the application\'s language, from a view the application can publish', function (): void {
        enableUploadLinks();
        app()->setLocale('ar');

        $this->get(app(UploadLinks::class)->url(coverLink()))->assertSee('dir="rtl"', false)->assertDontSee('mcp-bridge::');

        $published = ServiceProvider::pathsToPublish(McpBridgeServiceProvider::class, 'mcp-bridge-upload-page');

        expect(array_map(is_file(...), array_keys($published)))->toBe([true])
            ->and(array_values($published)[0])->toEndWith('views/vendor/mcp-bridge/upload.blade.php');
    });
});

describe('who may send a file', function (): void {
    it('answers a shell with the upload it made', function (): void {
        enableUploadLinks();
        $link = coverLink();

        sendTo($link, cover())->assertOk()->assertJson(['upload_id' => $link->id, 'name' => 'cover.txt', 'size' => 7]);
    });

    it('takes none at an address that was changed, has ended or was never made', function (Closure $address): void {
        enableUploadLinks();
        $url = $address(app(UploadLinks::class)->url(coverLink()));

        sendTo($url, cover())->assertGone()->assertJsonStructure(['message']);
        $this->get($url, ['Accept' => BROWSER])->assertGone()->assertDontSeeText('Mia');

        expect(Storage::disk('local')->allFiles())->toBe([]);
    })->with([
        'unsigned' => [fn (string $url): string => Str::before($url, '?')],
        'signed for another' => [fn (string $url): string => str_replace(McpUpload::query()->sole()->id, coverLink()->id, $url)],
        'ended' => [function (string $url): string {
            test()->travel(31)->minutes();

            return $url;
        }],
        'its row is gone' => [function (string $url): string {
            McpUpload::query()->delete();

            return $url;
        }],
        'its tool is gone' => [function (string $url): string {
            app(ManifestRepository::class)->write([definition()]);

            return $url;
        }],
    ]);

    it('takes none for a tool that is off, or a person who may not use the server any more', function (Closure $off): void {
        enableUploadLinks();
        $link = coverLink();
        $off();

        sendTo($link, cover())->assertForbidden();
        $this->get(app(UploadLinks::class)->url($link), ['Accept' => BROWSER])->assertForbidden()->assertDontSee('<form', false);

        expect($link->refresh()->isAwaited())->toBeTrue();
    })->with([
        'the tool' => [fn () => app(KillSwitch::class)->kill('cover_course')],
        'uploads' => [fn () => app(KillSwitch::class)->kill('source:upload')],
        'everything' => [fn () => app(KillSwitch::class)->kill('*')],
        'the person' => [fn () => Gate::define('accessMcp', fn (Member $member): bool => $member->name !== 'Mia')],
        'a person who is gone' => [function (): void {
            Gate::define('accessMcp', fn (Member $member): bool => true);
            test()->member->delete();
        }],
        'a person who is gone, with no gate to ask about them' => [fn () => test()->member->delete()],
    ]);

    it('takes none in another tenant, where the same id can be another person', function (?string $guard, ?string $opened, int $status): void {
        Tenancy::$current = 'north';
        app()->bind(ResolvesTenant::class, TenantResolver::class);
        enableUploadLinks(['guard' => $guard]);
        $link = coverLink();
        Tenancy::$current = $opened;

        $this->actingAs($this->member, 'web');

        sendTo($link, cover())->assertStatus($status);
    })->with([
        'its own' => [null, 'north', 200],
        'another' => [null, 'south', 403],
        // Whoever holds the link may send the file, wherever its page is served.
        'none, for a link anyone may open' => [null, null, 200],
        'its own, signed in' => ['web', 'north', 200],
        'another, signed in' => ['web', 'south', 403],
        'none, signed in' => ['web', null, 403],
    ]);

    it('takes none on a page that stores where no tool of the tenant looks', function (): void {
        Tenancy::$current = 'north';
        app()->bind(ResolvesTenant::class, TenantResolver::class);
        enableUploadLinks();
        $link = coverLink();
        $url = app(UploadLinks::class)->url($link);

        // A tenant can have a disk of its own, and this page knows no tenant.
        Tenancy::$current = null;
        config(['filesystems.disks.local.root' => sys_get_temp_dir()]);
        Storage::forgetDisk('local');
        $this->withoutExceptionHandling();

        expect(fn () => $this->get($url))->toThrow(RuntimeException::class, 'mcp-bridge.uploads.link.middleware')
            ->and(fn () => sendTo($url, cover()))->toThrow(RuntimeException::class)
            ->and($link->refresh()->isAwaited())->toBeTrue();
    });

    it('asks for the owner to be signed in where a guard is set', function (): void {
        Route::get('sign-in', fn () => 'sign in')->name('login');
        enableUploadLinks(['guard' => 'web']);
        $link = coverLink();
        $url = app(UploadLinks::class)->url($link);

        $this->get($url, ['Accept' => BROWSER])->assertRedirect(route('login'));
        $this->postJson($url, ['file' => cover()])->assertUnauthorized();
        $this->actingAs($this->other, 'web')->get($url)->assertForbidden();
        sendTo($link, cover())->assertForbidden();
        $this->actingAs($this->member, 'web')->get($url)->assertOk();
        sendTo($link, cover())->assertOk();
    });

    it('is served where the configuration says', function (): void {
        enableUploadLinks(['path' => 'send', 'domain' => 'files.example.com', 'middleware' => ['web', 'throttle:1,1']]);
        $url = app(UploadLinks::class)->url(coverLink());

        expect(parse_url($url))->toMatchArray(['host' => 'files.example.com', 'path' => '/send/'.McpUpload::query()->sole()->id]);
        $this->get($url)->assertOk();
        $this->get($url)->assertTooManyRequests();
    });
});

describe('request_upload', function (): void {
    beforeEach(function (): void {
        enableUploadLinks();
        Route::post('api/v1/courses/album', [CourseController::class, 'album'])->name('api.v1.courses.album');
        $this->actingAs($this->member, 'mcp-bridge');
        $this->ask = fn (array $arguments) => app(RequestUploadTool::class)->handle(new Request($arguments));
    });

    it('answers with a link that takes the file, and the id to pass on', function (): void {
        $answer = ($this->ask)(['tool' => 'cover_course', 'field' => 'cover'])->getStructuredContent();

        expect($answer)->toMatchArray(['max_bytes' => 64 * 1024, 'accept' => ['.txt', '.png']])
            ->and($answer['expires_at'])->toBeString();

        sendTo($answer['url'], cover())->assertOk();

        expect($this->callMcpTool('cover_course', ['cover' => $answer['upload_id']], as: $this->member)->isError)->toBeFalse();
    });

    it('takes an input as an agent may write it', function (array $asked, string $field): void {
        expect(($this->ask)($asked))->toBeInstanceOf(ResponseFactory::class)
            ->and(McpUpload::query()->sole()->field)->toBe($field);
    })->with([
        'left out where there is one' => [['tool' => 'cover_course'], 'cover'],
        'a list' => [['tool' => 'album_course', 'field' => 'photos'], 'photos.*'],
        'an item of a list' => [['tool' => 'album_course', 'field' => 'photos.2'], 'photos.*'],
        'in a group' => [['tool' => 'album_course', 'field' => 'details.scan'], 'details.scan'],
    ]);

    it('makes no link for what takes no file, or for a tool this person cannot see', function (array $asked, array $says): void {
        config(['mcp-bridge.routes' => ['api.v1.courses.cover' => ['abilities' => ['edit-covers']]]]);

        $answer = ($this->ask)($asked);

        expect($answer->isError())->toBeTrue()
            ->and((string) $answer->content())->toContain(...$says)
            ->and(McpUpload::query()->count())->toBe(0);
    })->with([
        'no such tool' => [['tool' => 'nothing'], ['[nothing]', 'takes a file']],
        'hidden from them' => [['tool' => 'cover_course', 'field' => 'cover'], ['[cover_course]', 'takes a file']],
        'a tool without a file' => [['tool' => 'store_course'], ['[store_course]', 'takes a file']],
        'another input' => [['tool' => 'album_course', 'field' => 'details.caption'], ['details.scan', 'photos.*']],
        'one of several, unnamed' => [['tool' => 'album_course'], ['details.scan', 'photos.*']],
        'no tool' => [[], ['takes a file']],
    ]);

    it('leaves the link and its file in the audit trail, and never the address', function (): void {
        $answer = ($this->ask)(['tool' => 'cover_course', 'field' => 'cover'])->getStructuredContent();
        sendTo($answer['url'], cover())->assertOk();
        app(DeferredCallbackCollection::class)->invoke();

        $entries = McpAuditEntry::query()->orderBy('id')->get();

        expect($entries->map(fn (McpAuditEntry $entry): array => [$entry->tool, $entry->getAttribute('actor_id'), $entry->arguments])->all())->toEqual([
            ['request_upload', (string) $this->member->id, ['tool' => 'cover_course', 'field' => 'cover']],
            ['request_upload', (string) $this->member->id, ['tool' => 'cover_course', 'field' => 'cover', 'name' => 'cover.txt', 'size' => 7]],
        ]);
    });

    it('is hidden and refused while it is switched off', function (): void {
        expect(app(RequestUploadTool::class)->shouldRegister(new Request))->toBeTrue();

        app(KillSwitch::class)->kill('request_upload');

        expect(app(RequestUploadTool::class)->shouldRegister(new Request))->toBeFalse()
            ->and((string) ($this->ask)(['tool' => 'cover_course'])->content())->toContain('is switched off');
    });
});
