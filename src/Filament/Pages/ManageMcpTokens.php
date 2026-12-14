<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Filament\Pages;

use Closure;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\App;
use KayedSpace\McpBridge\Contracts\ResolvesTenant;
use KayedSpace\McpBridge\Http\Middleware\Authorize;
use KayedSpace\McpBridge\Manifest\ManifestRepository;
use KayedSpace\McpBridge\Models\McpToken;
use RuntimeException;

/**
 * Everyone's agent tokens, for whoever the `manageMcpTokens` gate allows.
 *
 * The other page hands out tokens only for the person looking at it. An
 * administrator also needs to see every token, take any back, and issue one
 * for someone else, without a shell. A level stands in for a scope list, so
 * the person issuing it picks what the agent may do rather than spelling
 * scopes, and what each level grants is shown before it is picked.
 */
class ManageMcpTokens extends McpTokens
{
    protected static ?string $navigationLabel = 'All MCP tokens';

    protected static ?string $title = 'All MCP tokens';

    protected static ?string $slug = 'all-mcp-tokens';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return App::make(Authorize::class)->allows($user instanceof Authenticatable ? $user : null, Authorize::MANAGE_GATE);
    }

    public function table(Table $table): Table
    {
        return parent::table($table)
            ->query(function (): Builder {
                $query = McpToken::query()->with('tokenable')->latest();
                $tenant = $this->tenant();

                return $tenant === null ? $query : $query->where('binding', $tenant);
            })
            ->pushColumns([
                TextColumn::make('owner')->state(fn (McpToken $record): string => $this->label($record->tokenable)),
            ])
            ->emptyStateDescription('Nobody holds a token yet.');
    }

    /** @return list<Component> */
    protected function issueFields(): array
    {
        return [
            TextInput::make('user')
                ->required()
                ->placeholder('42 or ada@example.com')
                ->helperText('Who the agent acts as: their id, or their email.')
                ->rules([fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                    $user = $this->find($value);

                    if ($user === null) {
                        $fail('No user matched.');
                    } elseif (! method_exists($user, 'createMcpToken')) {
                        $fail('That user model needs the HasMcpTokens trait before it can hold a token.');
                    }
                }]),
            ...parent::issueFields(),
        ];
    }

    protected function scopeField(): Component
    {
        return Radio::make('level')
            ->required()
            ->default('view')
            ->options(['view' => 'View', 'change' => 'View and change'])
            ->descriptions(fn (): array => [
                'view' => $this->describe($this->levelScopes('view')),
                'change' => $this->describe($this->levelScopes('change')),
            ]);
    }

    /** @param  array<mixed>  $data */
    protected function owner(array $data): Model
    {
        return $this->find($data['user'] ?? null)
            ?? throw new RuntimeException('No user matched.');
    }

    /**
     * @param  array<mixed>  $data
     * @return list<string>
     */
    protected function scopes(array $data): array
    {
        return $this->levelScopes(($data['level'] ?? null) === 'change' ? 'change' : 'view');
    }

    /**
     * The scopes the tools ask for, at the time of issue: a tool added later
     * with a new scope needs a new token, as it would from the command.
     *
     * @return list<string>
     */
    protected function levelScopes(string $level): array
    {
        return App::make(ManifestRepository::class)->scopes(readOnly: $level === 'view');
    }

    /** @param  list<string>  $scopes */
    protected function describe(array $scopes): string
    {
        return $scopes === [] ? 'No scope: only tools that declare none.' : implode(', ', $scopes);
    }

    /**
     * Through the panel guard's own provider, the way `mcp-bridge:token`
     * looks a user up: an email as a credential, anything else as the id.
     */
    protected function find(mixed $identifier): ?Model
    {
        $guard = Filament::auth();

        $provider = method_exists($guard, 'getProvider') ? $guard->getProvider() : null;

        if (! is_string($identifier) || $identifier === '' || ! $provider instanceof UserProvider) {
            return null;
        }

        $user = str_contains($identifier, '@')
            ? $provider->retrieveByCredentials(['email' => $identifier])
            : $provider->retrieveById($identifier);

        return $user instanceof Model ? $user : null;
    }

    /**
     * The tenant this panel is serving, when tokens are bound to tenants.
     * The tokens table belongs to no tenant, so without this an
     * administrator of one would see and revoke every other's tokens. A
     * panel that serves no tenant is the application's own, and sees all.
     */
    protected function tenant(): ?string
    {
        if (! App::bound(ResolvesTenant::class)) {
            return null;
        }

        $tenant = App::make(ResolvesTenant::class)->current();

        return $tenant === null || $tenant === '' ? null : (string) $tenant;
    }

    protected function label(mixed $owner): string
    {
        if (! $owner instanceof Model) {
            return 'deleted';
        }

        $name = $owner->getAttribute('email') ?? $owner->getAttribute('name');
        $key = $owner->getKey();

        return match (true) {
            is_string($name) => $name,
            is_string($key), is_int($key) => class_basename($owner)." {$key}",
            default => class_basename($owner),
        };
    }
}
