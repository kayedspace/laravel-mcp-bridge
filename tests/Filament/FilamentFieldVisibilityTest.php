<?php

declare(strict_types=1);

use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use KayedSpace\McpBridge\Data\ToolResult;
use KayedSpace\McpBridge\Lint\Linter;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\CaseResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\CaseResource\ViewCase;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\PanelUser;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\StackedCaseResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\Ticket;

/** @param array<string, mixed> $settings */
function serveCases(string $resource = CaseResource::class, array $settings = []): void
{
    config()->set('mcp-bridge.sources.filament.enabled', true);
    config()->set('mcp-bridge.sources.filament.panel', 'desk');
    config()->set('mcp-bridge.sources.filament.resources', [
        $resource => ['scopes' => ['cases:read'], 'abilities' => ['view-cases'], ...$settings],
    ]);
}

function caseAgent(string $name): PanelUser
{
    $user = PanelUser::query()->create(['name' => $name, 'email' => uniqid('case').'@example.com', 'password' => 'x', 'is_admin' => true, 'panel_access' => true]);

    return $user->withMcpToken($user->createMcpToken('agent', ['cases:read'])->accessToken);
}

/** @return array<array-key, mixed> */
function caseData(ToolResult $result): array
{
    expect($result->isError)->toBeFalse($result->text);
    $data = $result->structured['data'] ?? null;

    return is_array($data) ? $data : [];
}

beforeEach(function (): void {
    if (! class_exists(Panel::class)) {
        $this->markTestSkipped('filament/filament is not installed');
    }

    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->string('password');
        $table->boolean('is_admin')->default(false);
        $table->boolean('panel_access')->default(true);
        $table->timestamps();
    });
    Schema::create('tickets', function (Blueprint $table): void {
        $table->id();
        $table->string('title');
        $table->string('status');
        $table->string('notes')->nullable();
        $table->string('internal_code')->nullable();
        $table->boolean('archived')->default(false);
        $table->foreignId('author_id')->nullable();
        $table->timestamps();
    });
    Schema::create('ticket_replies', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('ticket_id');
        $table->string('body');
        $table->timestamps();
    });

    createTokensTable();
    createAuditTable();

    config()->set('auth.providers.users.model', PanelUser::class);
    Gate::define('view-cases', fn (Authenticatable $user): bool => true);
    app(PanelRegistry::class)->register(Panel::make()->id('desk')->path('desk')->resources([CaseResource::class, StackedCaseResource::class]));
    serveCases();
    Auth::shouldUse('mcp-bridge');

    $this->lead = caseAgent('Lead');
    $this->clerk = caseAgent('Clerk');
    $this->member = caseAgent('Member');

    DB::table('tickets')->insert([
        ['id' => 1, 'title' => 'Printer jam', 'status' => 'open', 'notes' => 'Tray 2', 'internal_code' => 'X1', 'author_id' => $this->lead->id],
        ['id' => 2, 'title' => 'Payroll', 'status' => 'sealed', 'notes' => 'Salaries', 'internal_code' => 'X2', 'author_id' => $this->lead->id],
    ]);
    DB::table('ticket_replies')->insert([
        ['id' => 1, 'ticket_id' => 1, 'body' => 'Cleared it.'],
        ['id' => 2, 'ticket_id' => 1, 'body' => 'Private: blame Bob.'],
        ['id' => 3, 'ticket_id' => 1, 'body' => 'Jammed again.'],
    ]);
});

afterEach(function (): void {
    if (class_exists(Panel::class)) {
        ViewCase::$resolves = null;
        CaseResource::$linked = false;
        CaseResource::$titled = null;
    }
});

describe('the columns of a list', function (): void {
    it('offers every column but the withheld ones as `fields`, naming those the table keeps toggled off', function (): void {
        $input = $this->mcpTool('filament_list_tickets')->input;

        expect($input->get('fields.*')?->enum)->toBe(['id', 'title', 'status', 'notes', 'internal_code', 'author.name'])
            ->and($input->get('fields')?->description)->toContain('leaves out [status] until asked for');

        serveCases(settings: ['withhold' => ['notes']]);
        config()->set('mcp-bridge.security.withhold', ['name']);
        config()->set('mcp-bridge.security.redact', ['status']);
        $this->refreshMcpTools();

        expect($this->mcpTool('filament_list_tickets')->input->get('fields.*')?->enum)->toBe(['id', 'title', 'internal_code']);
    });

    it('returns the columns asked for with the key, a toggled one included, and the table\'s own without', function (): void {
        expect(caseData($this->callMcpTool('filament_list_tickets', ['fields' => ['status', 'title']], $this->member))[0])
            ->toBe(['id' => 1, 'title' => 'Printer jam', 'status' => 'open'])
            ->and(array_keys(caseData($this->callMcpTool('filament_list_tickets', [], $this->member))[0]))
            ->toBe(['id', 'title', 'notes', 'author.name'])
            ->and(caseData($this->callMcpTool('filament_list_tickets', ['fields' => ['id']], $this->member)))
            ->toBe([['id' => 1], ['id' => 2]]);
    });

    it('asks a visibility closure as the person calling, and refuses by name a column they may not see', function (): void {
        $lead = caseData($this->callMcpTool('filament_list_tickets', [], $this->lead));
        $refused = $this->callMcpTool('filament_list_tickets', ['fields' => ['title', 'internal_code']], $this->member);
        $sorted = $this->callMcpTool('filament_list_tickets', ['sort' => 'internal_code'], $this->member);

        expect(array_column($lead, 'internal_code'))->toBe(['X1', 'X2'])
            ->and(caseData($this->callMcpTool('filament_list_tickets', [], $this->member))[0])->not->toHaveKey('internal_code')
            ->and($refused->errorCode)->toBe('MCP_BRIDGE_VALIDATION')
            ->and($refused->structured['errors'] ?? null)->toBe(['fields' => ['This table shows this user no [internal_code] column.']])
            ->and(array_keys($sorted->structured['errors'] ?? []))->toBe(['sort']);
    });

    it('asks again for each person in turn, a plain boolean worked out per request included', function (): void {
        foreach ([[$this->clerk, false], [$this->member, true], [$this->clerk, false]] as [$person, $shown]) {
            expect(array_key_exists('author.name', caseData($this->callMcpTool('filament_list_tickets', [], $person))[0]))->toBe($shown);
        }
    });

    it('leaves a column a closure hides on one record out of that row alone', function (): void {
        $rows = caseData($this->callMcpTool('filament_list_tickets', ['fields' => ['notes']], $this->member));

        expect($rows)->toBe([['id' => 1, 'notes' => 'Tray 2'], ['id' => 2]]);
    });

    it('asks a layout and the columns in it about each record, in a list and a get, with the columns the page adds', function (): void {
        serveCases(StackedCaseResource::class);

        expect(caseData($this->callMcpTool('filament_list_tickets', [], $this->member)))
            ->toBe([['id' => 1, 'title' => 'Printer jam', 'notes' => 'Tray 2', 'archived' => false], ['id' => 2, 'title' => 'Payroll', 'archived' => false]])
            ->and(caseData($this->callMcpTool('filament_list_tickets', [], $this->lead))[0])->toHaveKey('internal_code')
            ->and(caseData($this->callMcpTool('filament_get_ticket', ['id' => 1], $this->member)))->toBe(['id' => 1, 'title' => 'Printer jam', 'notes' => 'Tray 2', 'archived' => false])
            ->and(caseData($this->callMcpTool('filament_get_ticket', ['id' => 2], $this->lead)))->toBe(['id' => 2, 'title' => 'Payroll', 'archived' => false]);
    });
});

describe('the entries of a record', function (): void {
    it('shows what the view page shows this person, through the layout around it', function (): void {
        $lead = caseData($this->callMcpTool('filament_get_ticket', ['id' => 1], $this->lead));
        $member = caseData($this->callMcpTool('filament_get_ticket', ['id' => 1], $this->member));

        expect($lead)->toMatchArray(['title' => 'Printer jam', 'notes' => 'Tray 2', 'internal_code' => 'X1', 'author.name' => 'Lead'])
            // Masked for the member by an entry of the same name, whose value
            // is a closure's, so the raw one must not stand in for it.
            ->and($member)->toMatchArray(['title' => 'Printer jam', 'notes' => 'Tray 2'])->not->toHaveKeys(['internal_code', 'author.name']);
    });

    it('answers with the record the page holds, what it worked out for it included', function (): void {
        ViewCase::$resolves = fn (Ticket $record): Ticket => $record->loadCount('replies')
            ->load(['replies' => fn (HasMany $replies) => $replies->where('id', '>', 1)])
            ->setAttribute('secret', 'hush')->makeVisible('secret');

        $data = caseData($this->callMcpTool('filament_get_ticket', ['id' => 1], $this->lead));

        expect($data)->toMatchArray(['id' => 1, 'replies_count' => 3, 'replies.id' => [2, 3]])
            // The model's word that it is not for output, which no page takes back.
            ->and($data['secret'] ?? null)->toBeNull();

        serveCases(settings: ['confirm' => true, 'preview' => ['replies_count']]);
        $this->refreshMcpTools();

        expect($this->callMcpTool('filament_get_ticket', ['id' => 1], $this->lead)->structured['confirmation']['subject'] ?? null)
            ->toBe(['replies_count' => 3]);
    });

    it('hides an entry by the record\'s own value', function (): void {
        expect(caseData($this->callMcpTool('filament_get_ticket', ['id' => 2], $this->lead)))->not->toHaveKey('notes')->toHaveKey('internal_code');
    });

    it('asks the page as mounted, which hiddenOn() and a page\'s own state are about', function (): void {
        expect(caseData($this->callMcpTool('filament_get_ticket', ['id' => 1], $this->member)))
            ->toHaveKey('status')->not->toHaveKey('created_at');
    });

    it('decides a repeated entry per item, keeping the others in line, and drops one shown on none', function (): void {
        $member = caseData($this->callMcpTool('filament_get_ticket', ['id' => 1], $this->member));

        expect($member['replies.id'])->toBe([1, 2, 3])
            ->and($member['replies.body'])->toBe(['Cleared it.', null, 'Jammed again.'])
            ->and($member)->not->toHaveKey('replies.ticket_id')
            ->and(caseData($this->callMcpTool('filament_get_ticket', ['id' => 1], $this->lead))['replies.ticket_id'])->toBe([1, 1, 1])
            ->and(caseData($this->callMcpTool('filament_get_ticket', ['id' => 2], $this->member))['replies.body'])->toBe([]);
    });

    it('reads a layout with a relationship as paths through it, asking what is in it about the related record', function (): void {
        CaseResource::$linked = true;
        $lead = caseData($this->callMcpTool('filament_get_ticket', ['id' => 1], $this->lead));
        $member = caseData($this->callMcpTool('filament_get_ticket', ['id' => 1], $this->member));

        expect($lead)->toMatchArray([
            'author.id' => $this->lead->id,
            'author.email' => $this->lead->email,
            'author.is_admin' => true,
            'replies.ticket.title' => ['Printer jam', 'Printer jam', 'Printer jam'],
            'replies.ticket.author.name' => ['Lead', 'Lead', 'Lead'],
        ])
            // Hidden by its own model, and two layouts whose state is elsewhere.
            ->and($lead['author.password'] ?? null)->toBeNull()
            ->and($this->mcpTool('filament_get_ticket')->output?->fields)->not->toContain('flag', 'author.panel_access', 'other.panel_access', 'panel_access')
            ->and($member)->toHaveKeys(['author.email', 'replies.ticket.title'])->not->toHaveKeys(['author.is_admin', 'replies.ticket.author.name']);

        Ticket::query()->whereKey(1)->update(['author_id' => $this->member->id]);
        Ticket::query()->whereKey(2)->update(['author_id' => null]);

        expect(caseData($this->callMcpTool('filament_get_ticket', ['id' => 1], $this->lead)))->toHaveKey('author.id')->not->toHaveKey('author.email')
            ->and(caseData($this->callMcpTool('filament_get_ticket', ['id' => 2], $this->lead)))->toHaveKey('title')->not->toHaveKeys(['author.id', 'author.email']);
    });

    it('withholds and redacts a field of such a layout by its path, as an entry written that way', function (): void {
        CaseResource::$linked = true;
        serveCases(settings: ['withhold' => ['author.id']]);
        config()->set('mcp-bridge.security.redact', ['email']);
        $this->refreshMcpTools();

        expect($this->mcpTool('filament_get_ticket')->output?->fields)->toContain('author.is_admin')->not->toContain('author.id')
            ->and(caseData($this->callMcpTool('filament_get_ticket', ['id' => 1], $this->lead))['author.email'] ?? null)->not->toBe($this->lead->email);
    });

    it('reports a closure that fails and hides its field, never the record', function (): void {
        Exceptions::fake();

        expect(caseData($this->callMcpTool('filament_get_ticket', ['id' => 1], $this->lead)))->toHaveKey('title')->not->toHaveKey('updated_at');

        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'No answer.');
    });

    it('still reads a record whose page does not open, without any field a closure decides', function (): void {
        Exceptions::fake();
        ViewCase::$breaks = true;

        try {
            $lead = caseData($this->callMcpTool('filament_get_ticket', ['id' => 1], $this->lead));
        } finally {
            ViewCase::$breaks = false;
        }

        expect($lead)->toBe(['id' => 1, 'title' => 'Printer jam', 'replies.id' => [1, 2, 3]]);

        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'No session.');
    });

    it('previews for a confirmation only what this person is shown', function (): void {
        serveCases(settings: ['confirm' => true, 'preview' => ['title', 'internal_code', 'notes']]);
        $subject = fn (int $id, PanelUser $person): mixed => $this->callMcpTool('filament_get_ticket', ['id' => $id], $person)->structured['confirmation']['subject'] ?? null;

        expect($subject(1, $this->lead))->toBe(['title' => 'Printer jam', 'internal_code' => 'X1', 'notes' => 'Tray 2'])
            ->and($subject(2, $this->member))->toBe(['title' => 'Payroll']);
    });

    it('names the record in a confirmation only by a title this person is shown', function (): void {
        serveCases(settings: ['confirm' => true]);
        $subject = function (PanelUser $person): mixed {
            $this->refreshMcpTools();

            return $this->callMcpTool('filament_get_ticket', ['id' => 2], $person)->structured['confirmation']['subject'] ?? null;
        };
        // Shown to the lead alone.
        CaseResource::$titled = 'internal_code';

        expect($subject($this->lead))->toBe(['internal_code' => 'X2'])
            ->and($subject($this->member))->toBeNull();

        // On neither the page nor the table, so the panel names the record by it.
        CaseResource::$titled = 'id';
        expect($subject($this->member))->toBe(['id' => '2']);

        // What the resource shows under its name is something else, or nothing.
        CaseResource::$titled = 'archived';
        expect($subject($this->lead))->toBeNull();

        CaseResource::$titled = 'title';
        expect($subject($this->member))->toBe(['title' => 'Payroll']);
    });

    it('keeps out of a confirmation what is withheld by its path in the answer', function (string $setting): void {
        CaseResource::$titled = 'title';
        serveCases(settings: ['confirm' => true, 'preview' => ['notes', 'internal_code'], ...($setting === 'withhold' ? ['withhold' => ['data.title', 'data.notes']] : [])]);
        config()->set('mcp-bridge.security.withhold', $setting === 'security.withhold' ? ['data.title', 'data.notes'] : []);

        expect($this->callMcpTool('filament_get_ticket', ['id' => 1], $this->lead)->structured['confirmation']['subject'] ?? null)->toBe(['internal_code' => 'X1']);
    })->with(['security.withhold', 'withhold']);

    it('leaves out, and has the lint name, an entry only a browser decides', function (): void {
        $note = collect(app(Linter::class)->lint(only: 'filament'))->firstWhere('subject', 'filament:'.CaseResource::class.':get');

        expect($this->mcpTool('filament_get_ticket')->output?->fields)->not->toContain('archived')
            ->and($note?->message)->toContain('because its visibility is decided in the browser: archived.')->not->toContain('internal_code');
    });
});
