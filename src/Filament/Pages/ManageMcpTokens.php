<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Filament\Pages;

use Closure;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Str;
use KayedSpace\McpBridge\Contracts\GrantsMcpScopes;
use KayedSpace\McpBridge\Contracts\ResolvesTenant;
use KayedSpace\McpBridge\Http\Middleware\Authorize;
use KayedSpace\McpBridge\Manifest\ManifestRepository;
use KayedSpace\McpBridge\Models\McpToken;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;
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
            ->pushColumns([
                TextColumn::make('owner')->state(fn (McpToken $record): string => $this->label($record->tokenable)),
            ])
            ->emptyStateDescription('Nobody holds a token yet.');
    }

    /**
     * Every token whose owner this administrator can see: through the owner
     * model's own query, global scopes included, so a user model scoped to
     * a tenant keeps another tenant's tokens off this page and out of reach
     * of revoke, which finds its record here. Bound to the tenant as well
     * when tokens are.
     *
     * @return Builder<McpToken>
     */
    protected function tokensQuery(): Builder
    {
        $query = McpToken::query()->whereHasMorph('tokenable', '*')->with('tokenable');
        $tenant = $this->tenant();

        return $tenant === null ? $query : $query->where('binding', $tenant);
    }

    /**
     * Everyone's OAuth connections whose person the owner model's own query
     * returns, as tokensQuery() reads owners.
     *
     * @return Builder<Token>
     */
    public function connectionsQuery(): Builder
    {
        $owners = $this->owners();

        return Passport::token()->newQuery()->whereIn('user_id', $owners->select($owners->getModel()->getQualifiedKeyName()));
    }

    /**
     * Everyone a token may be issued for: the panel guard's user model,
     * through its own query, global scopes included. Narrow it with
     * issuableTo().
     *
     * @return Builder<Model>
     */
    protected function owners(): Builder
    {
        $guard = Filament::auth();
        $provider = method_exists($guard, 'getProvider') ? $guard->getProvider() : null;
        $model = $provider instanceof EloquentUserProvider ? $provider->getModel() : null;

        if ($model === null) {
            throw new RuntimeException('Issuing a token for someone else needs an Eloquent user provider on the panel guard.');
        }

        /** @var Builder<Model> */
        return $model::query();
    }

    /**
     * Who this administrator may issue a token for, out of the owners. Every
     * owner, unless a subclass says otherwise, such as only those holding a
     * role in the current team. The search and the check before issuing
     * both go through it.
     *
     * @param  Builder<Model>  $owners
     * @return Builder<Model>
     */
    protected function issuableTo(Builder $owners): Builder
    {
        return $owners;
    }

    /** @return list<Component> */
    protected function issueFields(): array
    {
        return [
            Select::make('user')
                ->label('Person')
                ->required()
                ->searchable()
                ->getSearchResultsUsing(fn (string $search): array => $this->search($search))
                ->getOptionLabelUsing(fn (mixed $value): ?string => ($owner = $this->issuable($value)) === null ? null : $this->label($owner))
                ->helperText('Who the agent acts as. Search by email, name or exact id.')
                ->rules([fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                    $user = $this->issuable($value);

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
            ])
            ->rules([fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                $owner = $this->issuable($get('user'));

                if ($owner !== null && $this->levelScopes($value === 'change' ? 'change' : 'view') !== [] && $this->scopes(['user' => $get('user'), 'level' => $value]) === []) {
                    $fail('This person holds none of the scopes this level grants, so a token would let the agent do nothing.');
                }
            }]);
    }

    /** @param  array<mixed>  $data */
    protected function owner(array $data): Model
    {
        return $this->issuable($data['user'] ?? null)
            ?? throw new RuntimeException('No user matched.');
    }

    /**
     * The level's scopes, less any the person does not hold when the
     * application grants scopes per person: the gate would refuse those on
     * every call, so the token is not handed them.
     *
     * @param  array<mixed>  $data
     * @return list<string>
     */
    protected function scopes(array $data): array
    {
        $scopes = $this->levelScopes(($data['level'] ?? null) === 'change' ? 'change' : 'view');
        $owner = $this->issuable($data['user'] ?? null);
        $held = $owner === null ? null : $this->held($owner);

        return $held === null ? $scopes : array_values(array_filter($scopes, fn (string $scope): bool => Str::is($held, $scope)));
    }

    /**
     * What the person holds across the servers, as `GrantsMcpScopes` says.
     * Null when it is not bound, or when a server has no opinion, since the
     * token's own scopes then decide there.
     *
     * @return list<string>|null
     */
    protected function held(Model $owner): ?array
    {
        if (! App::bound(GrantsMcpScopes::class) || ! $owner instanceof Authenticatable) {
            return null;
        }

        $held = [];

        foreach (array_keys(App::make('config')->array('mcp-bridge.servers', [])) as $server) {
            $scopes = App::make(GrantsMcpScopes::class)->for($owner, (string) $server);

            if ($scopes === null) {
                return null;
            }

            $held = [...$held, ...$scopes];
        }

        return $held;
    }

    /**
     * Owners whose key is the text exactly, or whose email or name holds
     * it, fifty at most. A key is compared only when the text could be one,
     * so a word never reaches a uuid or integer column, which PostgreSQL
     * refuses to compare with text.
     *
     * @return array<string, string>
     */
    protected function search(string $search): array
    {
        $query = $this->issuableTo($this->owners());
        $model = $query->getModel();
        $schema = $model->getConnection()->getSchemaBuilder();
        $columns = array_values(array_filter(['email', 'name'], fn (string $column): bool => $schema->hasColumn($model->getTable(), $column)));
        $byKey = $this->couldBeKey(trim($search), $model);

        if (trim($search) === '' || (! $byKey && $columns === [])) {
            return [];
        }

        $query->where(function (Builder $query) use ($search, $model, $columns, $byKey): void {
            if ($byKey) {
                $query->orWhere($model->getQualifiedKeyName(), trim($search));
            }

            foreach ($columns as $column) {
                $query->orWhereLike($model->qualifyColumn($column), '%'.trim($search).'%');
            }
        });

        $options = [];

        foreach ($query->limit(50)->get() as $owner) {
            $key = $owner->getKey();

            if (is_int($key) || is_string($key)) {
                $options[(string) $key] = $this->label($owner);
            }
        }

        return $options;
    }

    /** The owner a key names, among those a token may be issued for. */
    protected function issuable(mixed $key): ?Model
    {
        if (! is_int($key) && ! is_string($key)) {
            return null;
        }

        $query = $this->issuableTo($this->owners());

        return $this->couldBeKey((string) $key, $query->getModel()) ? $query->whereKey($key)->first() : null;
    }

    protected function couldBeKey(string $value, Model $model): bool
    {
        $traits = class_uses_recursive($model);

        return match (true) {
            in_array(HasUlids::class, $traits, true) => Str::isUlid($value),
            in_array(HasUuids::class, $traits, true), $model->getKeyType() !== 'int' => Str::isUuid($value),
            default => $value !== '' && ctype_digit($value),
        };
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
