<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use KayedSpace\McpBridge\Contracts\GrantsMcpScopes;
use KayedSpace\McpBridge\Contracts\ResolvesTenant;
use KayedSpace\McpBridge\Exceptions\JobNoLongerAuthorized;
use KayedSpace\McpBridge\Execution\JobExecutor;
use KayedSpace\McpBridge\Execution\JobStatuses;
use KayedSpace\McpBridge\Execution\ReauthorizesJob;
use KayedSpace\McpBridge\Execution\TracksJobStatus;
use KayedSpace\McpBridge\Manifest\CompileResult;
use KayedSpace\McpBridge\Manifest\ManifestCompiler;
use KayedSpace\McpBridge\Models\McpToken;
use KayedSpace\McpBridge\Security\KillSwitch;
use KayedSpace\McpBridge\Server\JobStatusTool;
use KayedSpace\McpBridge\Server\ServerKeyResolver;
use KayedSpace\McpBridge\Tests\Fixtures\AgentUser;
use KayedSpace\McpBridge\Tests\Fixtures\Course;
use KayedSpace\McpBridge\Tests\Fixtures\Jobs\ImportWithCallback;
use KayedSpace\McpBridge\Tests\Fixtures\Jobs\RecalculateCourse;
use KayedSpace\McpBridge\Tests\Fixtures\Jobs\RemindAuthor;
use KayedSpace\McpBridge\Tests\Fixtures\Jobs\RemindMember;
use KayedSpace\McpBridge\Tests\Fixtures\Jobs\SendDigestNow;
use KayedSpace\McpBridge\Tests\Fixtures\Middleware\EntersTenant;
use KayedSpace\McpBridge\Tests\Fixtures\PassportAgentUser;
use KayedSpace\McpBridge\Tests\Fixtures\SanctumAgentUser;
use KayedSpace\McpBridge\Tests\Fixtures\Tenancy\Tenancy;
use KayedSpace\McpBridge\Tests\Fixtures\Tenancy\TenantResolver;
use KayedSpace\McpBridge\Tests\Fixtures\TestUser;
use KayedSpace\McpBridge\Tests\Fixtures\TokenUser;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\ResponseFactory;
use Laravel\Passport\AccessToken as PassportAccessToken;

function compileJobs(): CompileResult
{
    config()->set('mcp-bridge.sources.job.enabled', true);
    config()->set('mcp-bridge.sources.job.paths', [__DIR__.'/../Fixtures/Jobs']);

    return app(ManifestCompiler::class)->compile();
}

beforeEach(function (): void {
    app(Gate::class)->define('run-reports', fn (): bool => true);
});

describe('discovery', function (): void {
    it('finds job classes under the configured paths and names them', function (): void {
        expect(compileJobs()->names())->toContain('recalculate_course', 'send_digest_now');
    });

    it('refuses a job whose constructor an agent could not fill', function (): void {
        $result = compileJobs();

        expect($result->names())->not->toContain('import_with_callback')
            ->and($result->refusals['job:'.ImportWithCallback::class][0]->message)
            ->toContain('onEach')
            ->toContain('rows: it has no type');
    });

    it('sends job tools to the operations server', function (): void {
        expect(toolNamed('recalculate_course', compileJobs())->server)->toBe('ops');
    });

    it('says whether the work will be finished or merely accepted', function (): void {
        $result = compileJobs();

        expect(toolNamed('recalculate_course', $result)->description)
            ->toContain('accepted for processing rather than finished')
            ->and(toolNamed('send_digest_now', $result)->description)->toStartWith('Send the digest and wait.');
    });
});

describe('the schema', function (): void {
    it('reads the constructor, including enums, defaults and nullability', function (): void {
        $input = toolNamed('recalculate_course', compileJobs())->input;

        expect($input->get('course')?->type->value)->toBe('integer')
            ->and($input->get('course')?->required)->toBeTrue()
            ->and($input->get('course')?->description)->toBe('The id of the Course to use.')
            ->and($input->get('status')?->enum)->toBe(['draft', 'published', 'archived'])
            ->and($input->get('status')?->default)->toBe('draft')
            ->and($input->get('reason')?->nullable)->toBeTrue()
            ->and($input->get('reason')?->required)->toBeFalse()
            ->and($input->get('force')?->type->value)->toBe('boolean');
    });
});

describe('dispatch', function (): void {
    beforeEach(function (): void {
        Schema::create('courses', function ($table): void {
            $table->id();
            $table->string('title');
            $table->string('status')->default('draft');
            $table->softDeletes();
            $table->timestamps();
        });

        Course::query()->insert([['id' => 4, 'title' => 'Cardiology']]);
    });

    it('queues the job on its own queue, and says so', function (): void {
        Queue::fake();

        $result = app(JobExecutor::class)->execute(callTool(
            toolNamed('recalculate_course', compileJobs()),
            ['course' => 4, 'status' => 'published'],
            new TokenUser(['ops:write'], 7),
        ));

        expect($result->successful())->toBeTrue()
            ->and($result->payload['status'])->toBe('queued')
            ->and($result->payload['queue'])->toBe('mcp-bridge');

        Queue::assertPushedOn('mcp-bridge', RecalculateCourse::class, function (RecalculateCourse $job): bool {
            // The model parameter arrives as the record, not as the id.
            return $job->course->is(Course::query()->find(4))
                && $job->status->value === 'published';
        });
    });

    it('runs a job that asked to be synchronous', function (): void {
        SendDigestNow::$ran = false;

        $result = app(JobExecutor::class)->execute(callTool(
            toolNamed('send_digest_now', compileJobs()),
            ['audience' => 'subscribers'],
            new TokenUser(['ops:write'], 7),
        ));

        expect($result->payload['status'])->toBe('completed')
            ->and(SendDigestNow::$ran)->toBeTrue();
    });

    it('reports a record that does not exist as a not-found, not a crash', function (): void {
        Queue::fake();

        $result = app(JobExecutor::class)->execute(callTool(
            toolNamed('recalculate_course', compileJobs()),
            ['course' => 999],
            new TokenUser(['ops:write'], 7),
        ));

        expect($result->status)->toBe(404)
            ->and($result->meta['code'])->toBe('MCP_BRIDGE_NOT_FOUND');
    });

    it('honours a queue named on the declaration', function (): void {
        Queue::fake();

        config()->set('mcp-bridge.sources.job.queue', 'agents');

        $result = app(JobExecutor::class)->execute(callTool(
            toolNamed('recalculate_course', compileJobs()),
            ['course' => 4],
            new TokenUser(['ops:write'], 7),
        ));

        expect($result->payload['queue'])->toBe('agents');

        Queue::assertPushedOn('agents', RecalculateCourse::class);
    });

    it('refuses a missing required record instead of building a blank one', function (): void {
        Queue::fake();

        $result = app(JobExecutor::class)->execute(callTool(
            toolNamed('recalculate_course', compileJobs()),
            ['status' => 'published'],
            new TokenUser(['ops:write'], 7),
        ));

        expect($result->status)->toBe(422)
            ->and($result->payload['errors'])->toHaveKey('course');

        Queue::assertNothingPushed();
    });
});

describe('users', function (): void {
    it('refuses a user parameter that does not say whose it is', function (): void {
        $result = compileJobs();

        expect($result->names())->not->toContain('remind_member')
            ->and($result->refusals['job:'.RemindMember::class][0]->message)
            ->toContain('member: ['.TestUser::class.'] is a user');
    });

    it('hands the job the caller itself, never a user looked up by the caller id', function (): void {
        Queue::fake();
        $actor = new TokenUser(['ops:write'], 7);

        $definition = toolNamed('remind_author', compileJobs());

        expect($definition->input->get('author')?->hidden)->toBeTrue()
            ->and($definition->input->get('requestedBy'))->toBeNull();

        // No users table: a lookup by id would fail, and with two user
        // models sharing ids it would find someone else.
        $result = app(JobExecutor::class)->execute(callTool($definition, ['message' => 'Soon', 'author' => 1], $actor));

        expect($result->successful())->toBeTrue();

        Queue::assertPushed(RemindAuthor::class, fn (RemindAuthor $job): bool => $job->author === $actor && $job->requestedBy === $actor);
    });

    it('refuses the call when the caller is not the user type the job declares', function (): void {
        Queue::fake();

        $result = app(JobExecutor::class)->execute(callTool(
            toolNamed('remind_author', compileJobs()),
            ['message' => 'Soon'],
            new AgentUser,
        ));

        expect($result->status)->toBe(403);

        Queue::assertNothingPushed();
    });
});

describe('authority at run time', function (): void {
    beforeEach(function (): void {
        Schema::create('courses', function ($table): void {
            $table->id();
            $table->string('title');
            $table->string('status')->default('draft');
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('users', function ($table): void {
            $table->id();
            $table->string('name')->nullable();
        });

        Course::query()->insert([['id' => 4, 'title' => 'Cardiology']]);
        TestUser::query()->insert([['id' => 7, 'name' => 'Agent owner']]);
    });

    it('sends the re-authorization check along with the job', function (): void {
        Queue::fake();

        app(JobExecutor::class)->execute(callTool(
            toolNamed('recalculate_course', compileJobs()),
            ['course' => 4, 'status' => 'published'],
            new TokenUser(['ops:write'], 7),
        ));

        Queue::assertPushed(RecalculateCourse::class, fn (RecalculateCourse $job): bool => collect($job->middleware)
            ->contains(fn (object $middleware): bool => $middleware instanceof ReauthorizesJob));
    });

    it('will not run the job once the ability is gone', function (): void {
        $middleware = new ReauthorizesJob('recalculate_course', TestUser::class, 7, ['run-reports']);

        $ran = false;
        $middleware->handle(new stdClass, function () use (&$ran): void {
            $ran = true;
        });

        expect($ran)->toBeTrue();

        // Revoked between the dispatch and the worker picking it up.
        app(Gate::class)->define('run-reports', fn (): bool => false);

        expect(fn () => $middleware->handle(new stdClass, fn (): null => null))
            ->toThrow(JobNoLongerAuthorized::class, 'can no longer [run-reports]');
    });

    it('will not run the job once the token that queued it is revoked', function (): void {
        createTokensTable();
        config()->set('auth.providers.users.model', AgentUser::class);
        $issued = McpToken::issue(AgentUser::query()->findOrFail(7), 'agent', ['ops:write']);
        app(Gate::class)->define('run-reports', fn (): bool => true);

        $actor = AgentUser::query()->findOrFail(7)->withMcpToken($issued->accessToken);
        Queue::fake();

        app(JobExecutor::class)->execute(callTool(
            toolNamed('recalculate_course', compileJobs()),
            ['course' => 4, 'status' => 'published'],
            $actor,
        ));

        $middleware = null;
        Queue::assertPushed(RecalculateCourse::class, function (RecalculateCourse $job) use (&$middleware): bool {
            $middleware = collect($job->middleware)->first(fn (object $m): bool => $m instanceof ReauthorizesJob);

            return $middleware !== null;
        });

        // Through the queue's own serialisation, as a worker would get it.
        $middleware = unserialize(serialize($middleware));
        $middleware->handle(new stdClass, fn (): null => null);

        $issued->accessToken->revoke();

        expect(fn () => $middleware->handle(new stdClass, fn (): null => null))
            ->toThrow(JobNoLongerAuthorized::class, 'revoked or has expired');
    });

    it('will not run the job once its Sanctum token is older than sanctum.expiration', function (): void {
        (require __DIR__.'/../../vendor/laravel/sanctum/database/migrations/2019_12_14_000001_create_personal_access_tokens_table.php')->up();
        app(Gate::class)->define('run-reports', fn (): bool => true);

        $token = SanctumAgentUser::query()->findOrFail(7)->createToken('agent')->accessToken;
        $middleware = new ReauthorizesJob('recalculate_course', TestUser::class, 7, ['run-reports'], $token->getMorphClass(), $token->getKey());

        config(['sanctum.expiration' => 60]);
        $middleware->handle(new stdClass, fn (): null => null);

        // The token has no expires_at of its own; Sanctum's guard would still refuse it now.
        Date::setTestNow(Date::now()->addMinutes(61));

        expect(fn () => $middleware->handle(new stdClass, fn (): null => null))
            ->toThrow(JobNoLongerAuthorized::class, 'revoked or has expired');
    });

    it('will not run the job once the Passport token that queued it is revoked', function (): void {
        (require __DIR__.'/../../vendor/laravel/passport/database/migrations/2016_06_01_000002_create_oauth_access_tokens_table.php')->up();
        app(Gate::class)->define('run-reports', fn (): bool => true);
        DB::table('oauth_access_tokens')->insert(['id' => 'oauth-1', 'user_id' => 7, 'client_id' => (string) Str::uuid(), 'revoked' => false, 'created_at' => now(), 'updated_at' => now()]);

        // Passport 13 hands back an access token that is not a model.
        $actor = (new PassportAgentUser(7))->withAccessToken(new PassportAccessToken(['oauth_access_token_id' => 'oauth-1', 'oauth_scopes' => ['*']]));
        Queue::fake();

        app(JobExecutor::class)->execute(callTool(toolNamed('recalculate_course', compileJobs()), ['course' => 4, 'status' => 'published'], $actor));

        $middleware = null;
        Queue::assertPushed(RecalculateCourse::class, function (RecalculateCourse $job) use (&$middleware): bool {
            $middleware = collect($job->middleware)->first(fn (object $m): bool => $m instanceof ReauthorizesJob);

            return $middleware !== null;
        });

        $middleware = unserialize(serialize($middleware));
        $middleware->handle(new stdClass, fn (): null => null);

        DB::table('oauth_access_tokens')->where('id', 'oauth-1')->update(['revoked' => true]);

        expect(fn () => $middleware->handle(new stdClass, fn (): null => null))
            ->toThrow(JobNoLongerAuthorized::class, 'revoked or has expired');
    });

    it('will not run the job once a call of its tool would be turned away', function (Closure $close, string $said): void {
        createKillsTable();
        app()->instance(GrantsMcpScopes::class, $level = new class implements GrantsMcpScopes
        {
            /** @var list<string> */
            public array $scopes = ['ops:*'];

            public function for(Authenticatable $user, string $server): array
            {
                return $server === 'ops' ? $this->scopes : [];
            }
        });
        Queue::fake();

        app(JobExecutor::class)->execute(callTool(toolNamed('recalculate_course', compileJobs()), ['course' => 4, 'status' => 'published'], TestUser::query()->findOrFail(7)));

        $middleware = null;
        Queue::assertPushed(RecalculateCourse::class, function (RecalculateCourse $job) use (&$middleware): bool {
            $middleware = collect($job->middleware)->first(fn (object $m): bool => $m instanceof ReauthorizesJob);

            return $middleware !== null;
        });

        $middleware = unserialize(serialize($middleware));
        $middleware->handle(new stdClass, fn (): null => null);

        $close($level);

        expect(fn () => $middleware->handle(new stdClass, fn (): null => null))
            ->toThrow(JobNoLongerAuthorized::class, $said);
    })->with([
        'its tool switched off' => [fn () => app(KillSwitch::class)->kill('recalculate_course'), 'switched off'],
        'its source switched off' => [fn () => app(KillSwitch::class)->kill('source:job'), 'switched off'],
        'its server switched off' => [fn () => app(KillSwitch::class)->kill('server:ops'), 'switched off'],
        'an account with no access to its server' => [fn () => app(Gate::class)->define('accessMcp', fn (TestUser $user, string $server): bool => $server !== 'ops'), 'may no longer use the server [ops]'],
        'a person whose level was lowered' => [fn (object $level): array => $level->scopes = ['ops:read'], 'can no longer hold the scope [ops:write]'],
    ]);

    it('judges a job an earlier release queued by what it carries', function (array $carried): void {
        createKillsTable();
        app(KillSwitch::class)->kill('server:ops');

        $class = ReauthorizesJob::class;
        $queued = sprintf('O:%d:"%s":%d:{%s}', strlen($class), $class, count($carried), collect($carried)
            ->map(fn (mixed $value, string $property): string => serialize($property).serialize($value))->implode(''));

        $ran = false;
        unserialize($queued)->handle(new stdClass, function () use (&$ran): void {
            $ran = true;
        });

        expect($ran)->toBeTrue();

        app(KillSwitch::class)->kill('recalculate_course');

        expect(fn () => unserialize($queued)->handle(new stdClass, fn (): null => null))->toThrow(JobNoLongerAuthorized::class, 'switched off');
    })->with([
        'v0.1' => [['tool' => 'recalculate_course', 'actorType' => TestUser::class, 'actorId' => 7, 'abilities' => ['run-reports']]],
        'v0.2' => [['tool' => 'recalculate_course', 'actorType' => TestUser::class, 'actorId' => 7, 'abilities' => ['run-reports'], 'tokenType' => null, 'tokenId' => null]],
    ]);

    it('will not run the job once the actor is gone', function (): void {
        TestUser::query()->where('id', 7)->delete();

        $middleware = new ReauthorizesJob('recalculate_course', TestUser::class, 7, ['run-reports']);

        expect(fn () => $middleware->handle(new stdClass, fn (): null => null))
            ->toThrow(JobNoLongerAuthorized::class, 'no longer exists');
    });
});

describe('what became of it', function (): void {
    // The server the job tools of these fixtures are on, and so their status.
    beforeEach(fn () => ServerKeyResolver::serving('ops'));

    beforeEach(function (): void {
        Schema::create('courses', function ($table): void {
            $table->id();
            $table->string('title');
            $table->string('status')->default('draft');
            $table->softDeletes();
            $table->timestamps();
        });

        Course::query()->insert([['id' => 4, 'title' => 'Cardiology']]);
    });

    it('returns an id of its own, and answers job_status for the caller who queued it', function (): void {
        Queue::fake();

        $actor = new TokenUser(['ops:write'], 7);

        $result = app(JobExecutor::class)->execute(callTool(
            toolNamed('recalculate_course', compileJobs()),
            ['course' => 4],
            $actor,
        ));

        $id = $result->payload['id'];

        expect($id)->toBeString();

        // Tracking rides along as the outermost middleware, so a job refused
        // in the worker is recorded as failed rather than left queued.
        Queue::assertPushed(RecalculateCourse::class, fn (RecalculateCourse $job): bool => $job->middleware[0] instanceof TracksJobStatus
            && $job->middleware[1] instanceof ReauthorizesJob);

        auth()->guard()->setUser($actor);

        $response = app(JobStatusTool::class)->handle(new McpRequest(['id' => $id]));

        expect($response->getStructuredContent())->toMatchArray(['id' => $id, 'status' => 'queued', 'job' => 'RecalculateCourse'])
            ->and($response->responses()->first()->isError())->toBeFalse();
    });

    it('answers another caller as if the job never existed', function (): void {
        Queue::fake();

        $result = app(JobExecutor::class)->execute(callTool(
            toolNamed('recalculate_course', compileJobs()),
            ['course' => 4],
            new TokenUser(['ops:write'], 7),
        ));

        auth()->guard()->setUser(new TokenUser(['ops:write'], 8));

        $response = app(JobStatusTool::class)->handle(new McpRequest(['id' => $result->payload['id']]));

        expect($response->isError())->toBeTrue()
            ->and(app(JobStatusTool::class)->handle(new McpRequest(['id' => 'no-such-id']))->isError())->toBeTrue();
    });

    it('answers nobody on another server or in another tenant, where the same id can be another person', function (Closure $move): void {
        Tenancy::$current = 'north';
        app()->bind(ResolvesTenant::class, TenantResolver::class);
        $actor = new TokenUser(['ops:write'], 7);
        $id = app(JobStatuses::class)->queued(callTool(toolNamed('recalculate_course', compileJobs()), actor: $actor), RecalculateCourse::class);
        auth()->guard()->setUser($actor);
        $ask = fn (): bool => app(JobStatusTool::class)->handle(new McpRequest(['id' => $id])) instanceof ResponseFactory;

        expect($ask())->toBeTrue();

        $move();

        expect($ask())->toBeFalse();
    })->with([
        'another tenant' => [fn () => Tenancy::$current = 'south'],
        'no tenant' => [fn () => Tenancy::$current = null],
        'another server' => [fn () => ServerKeyResolver::serving('default')],
    ]);

    it('answers where no tenant is known when a call middleware is what enters one', function (): void {
        Tenancy::$current = 'north';
        app()->bind(ResolvesTenant::class, TenantResolver::class);
        config()->set('mcp-bridge.execution.middleware', [EntersTenant::class]);
        $actor = new TokenUser(['ops:write'], 7);
        $record = app(JobStatuses::class)->find(app(JobStatuses::class)->queued(callTool(toolNamed('recalculate_course', compileJobs()), actor: $actor), RecalculateCourse::class));
        $asks = function (?string $tenant) use ($record, $actor): bool {
            Tenancy::$current = $tenant;

            return app(JobStatuses::class)->belongsTo($record, $actor, $record['server']);
        };

        expect($asks(null))->toBeTrue()->and($asks('north'))->toBeTrue()->and($asks('south'))->toBeFalse();
    });

    it('is hidden and refused while it is switched off, or to an account the accessMcp gate turns away', function (Closure $close, string $said): void {
        createKillsTable();
        $actor = new TokenUser(['ops:write'], 7);
        $id = app(JobStatuses::class)->queued(callTool(toolNamed('recalculate_course', compileJobs()), actor: $actor), RecalculateCourse::class);
        auth()->guard()->setUser($actor);
        $request = new McpRequest(['id' => $id]);

        expect(app(JobStatusTool::class)->shouldRegister($request))->toBeTrue();

        $close();
        $response = app(JobStatusTool::class)->handle($request);

        expect(app(JobStatusTool::class)->shouldRegister($request))->toBeFalse()
            ->and($response->isError())->toBeTrue()
            ->and((string) $response->content())->toContain($said);
    })->with([
        'itself' => [fn () => app(KillSwitch::class)->kill('job_status'), 'is switched off'],
        'every job' => [fn () => app(KillSwitch::class)->kill('source:job'), 'is switched off'],
        'everything' => [fn () => app(KillSwitch::class)->kill('*'), 'is switched off'],
        'accessMcp' => [fn () => app(Gate::class)->define('accessMcp', fn (): bool => false), 'does not have access'],
    ]);

    it('marks the job running, then done, or failed with the reason', function (): void {
        $statuses = app(JobStatuses::class);
        $definition = toolNamed('recalculate_course', compileJobs());

        $done = $statuses->queued(callTool($definition), RecalculateCourse::class);

        (new TracksJobStatus($done))->handle(new stdClass, function () use ($statuses, $done): void {
            expect($statuses->find($done)['status'])->toBe('running');
        });

        expect($statuses->find($done)['status'])->toBe('done')
            ->and($statuses->find($done)['finished_at'])->not->toBeNull();

        $failed = $statuses->queued(callTool($definition), RecalculateCourse::class);

        expect(fn () => (new TracksJobStatus($failed))->handle(new stdClass, function (): never {
            throw new RuntimeException('the import broke');
        }))->toThrow(RuntimeException::class);

        expect($statuses->find($failed)['status'])->toBe('failed')
            ->and($statuses->find($failed)['error'])->toBe('the import broke');
    });

    it('keeps the failure detail to itself unless the application exposes error details', function (): void {
        $actor = new TokenUser(['ops:write'], 7);
        $statuses = app(JobStatuses::class);

        $id = $statuses->queued(callTool(toolNamed('recalculate_course', compileJobs()), actor: $actor), RecalculateCourse::class);
        $statuses->mark($id, JobStatuses::FAILED, 'the import broke');

        auth()->guard()->setUser($actor);

        $hidden = app(JobStatusTool::class)->handle(new McpRequest(['id' => $id]));

        expect($hidden->getStructuredContent()['error'])->toBeNull()
            ->and($hidden->getStructuredContent()['status'])->toBe('failed');

        config(['mcp-bridge.security.expose_error_details' => true]);

        $shown = app(JobStatusTool::class)->handle(new McpRequest(['id' => $id]));

        expect($shown->getStructuredContent()['error'])->toBe('the import broke');
    });
});

it('fills a hidden constructor argument from the actor and never from the agent', function (): void {
    Queue::fake();
    Schema::create('courses', function ($table): void {
        $table->id();
        $table->string('title');
        $table->string('status')->default('draft');
        $table->softDeletes();
        $table->timestamps();
    });
    Course::query()->create(['title' => 'Anatomy']);
    config()->set('mcp-bridge.security.fill_from_auth', ['reason']);

    $tool = toolNamed('recalculate_course', compileJobs());

    expect($tool->input->get('reason')?->hidden)->toBeTrue();

    $result = app(JobExecutor::class)->execute(callTool($tool, ['course' => 1, 'reason' => 'sent anyway'], new TokenUser(['ops:write'], 7)));

    expect($result->successful())->toBeTrue();

    Queue::assertPushed(RecalculateCourse::class, fn (RecalculateCourse $job): bool => $job->reason === '7');
});
