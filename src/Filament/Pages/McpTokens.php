<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Filament\Pages;

use BackedEnum;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Filament\Widgets\WidgetConfiguration;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\URL;
use KayedSpace\McpBridge\Exceptions\TokenCannotBeBound;
use KayedSpace\McpBridge\Filament\Widgets\McpConnections;
use KayedSpace\McpBridge\Http\Middleware\Authorize;
use KayedSpace\McpBridge\Manifest\ManifestRepository;
use KayedSpace\McpBridge\Models\McpToken;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;
use RuntimeException;

/**
 * A user's own agent tokens, on a panel page.
 *
 * `mcp-bridge:token` issues a token for anyone, which is an operator's job.
 * This page issues one for the person looking at it and only for them,
 * because a token is the credential an agent acts with, and the person it
 * acts as is the one who should hand it out and take it back.
 */
class McpTokens extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static ?string $slug = 'mcp-tokens';

    protected string $view = 'mcp-bridge::filament.pages.mcp-tokens';

    // Methods rather than properties: a property cannot call the translator.
    /** A subclass's own `$navigationLabel` wins over the translation, as on any Filament page. */
    public static function getNavigationLabel(): string
    {
        return static::$navigationLabel ?? __('mcp-bridge::filament.tokens.title');
    }

    public function getTitle(): string|Htmlable
    {
        return static::$title ?? __('mcp-bridge::filament.tokens.title');
    }

    /** The token panel's own rule, `viewMcpBridge`, so the two screens agree on who manages tokens. */
    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return App::make(Authorize::class)->allows($user instanceof Authenticatable ? $user : null);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->tokensQuery()->latest())
            ->columns([
                TextColumn::make('name')->label(__('mcp-bridge::filament.tokens.columns.name')),
                TextColumn::make('scopes')->label(__('mcp-bridge::filament.tokens.columns.scopes')),
                TextColumn::make('client')->label(__('mcp-bridge::filament.tokens.columns.client'))->placeholder(__('mcp-bridge::filament.tokens.placeholders.client')),
                TextColumn::make('last_used_at')->label(__('mcp-bridge::filament.tokens.columns.last_used_at'))->dateTime()->placeholder(__('mcp-bridge::filament.tokens.placeholders.never')),
                TextColumn::make('expires_at')->label(__('mcp-bridge::filament.tokens.columns.expires_at'))->dateTime()->placeholder(__('mcp-bridge::filament.tokens.placeholders.never')),
                TextColumn::make('revoked_at')->label(__('mcp-bridge::filament.tokens.columns.revoked_at'))->dateTime()->placeholder(__('mcp-bridge::filament.tokens.placeholders.active')),
            ])
            ->recordActions([
                Action::make('revoke')
                    ->label(__('mcp-bridge::filament.tokens.actions.revoke'))
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(__('mcp-bridge::filament.tokens.actions.revoke_description'))
                    ->visible(fn (McpToken $record): bool => $record->isUsable())
                    ->action(fn (McpToken $record) => $record->revoke()),
            ])
            ->emptyStateHeading(__('mcp-bridge::filament.tokens.empty.heading'))
            ->emptyStateDescription(__('mcp-bridge::filament.tokens.empty.description'));
    }

    /**
     * The tokens this page lists, and so the only ones it can revoke: a row
     * action finds its record through this query. Override it in a
     * subclass, registered with `McpBridgePlugin::make()->pages()`, to
     * narrow it further.
     *
     * @return Builder<McpToken>
     */
    protected function tokensQuery(): Builder
    {
        return McpToken::query()->whereMorphedTo('tokenable', $this->user());
    }

    /**
     * The OAuth connections the footer lists and revokes, when Passport is
     * installed: the signed-in person's own access tokens. Public, because
     * the widget asks; override it as tokensQuery() is.
     *
     * @return Builder<Token>
     */
    public function connectionsQuery(): Builder
    {
        return Passport::token()->newQuery()->where('user_id', $this->user()->getKey());
    }

    /** @return list<WidgetConfiguration> */
    protected function getFooterWidgets(): array
    {
        return class_exists(Passport::class) ? [McpConnections::make(['page' => static::class])] : [];
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('issue')
                ->label(__('mcp-bridge::filament.tokens.actions.issue'))
                ->icon(Heroicon::OutlinedPlus)
                ->schema($this->issueFields())
                ->action(
                    function (array $data): void {
                        // The binding is the current tenant's, never a field:
                        // a form that named one would let a person choose
                        // where the token works.
                        try {
                            $plain = McpToken::issue(
                                tokenable: $this->owner($data),
                                name: is_string($data['name'] ?? null) ? $data['name'] : 'Agent token',
                                scopes: $this->scopes($data),
                                expiresAt: $this->expiry($data['expires_at'] ?? null),
                                client: is_string($data['client'] ?? null) && $data['client'] !== '' ? $data['client'] : null,
                            )->plainText;
                        } catch (TokenCannotBeBound $refused) {
                            Notification::make()->title(__('mcp-bridge::filament.tokens.notifications.refused'))->body($refused->getMessage())->danger()->send();

                            return;
                        }

                        // The only moment the plain token exists. Persistent, so it
                        // is not gone before it was copied, and beside the address
                        // of each server, on this host, that an agent connects to.
                        $servers = [];

                        foreach (App::make('config')->array('mcp-bridge.servers', []) as $server) {
                            if (is_array($server) && is_string($server['path'] ?? null) && $server['path'] !== '') {
                                $servers[] = e(__('mcp-bridge::filament.tokens.notifications.server', [
                                    'name' => is_string($server['name'] ?? null) ? $server['name'] : '',
                                    'url' => URL::to($server['path']),
                                ]));
                            }
                        }

                        Notification::make()
                            ->title(__('mcp-bridge::filament.tokens.notifications.issued'))
                            ->body(implode('<br>', ['<code>'.e($plain).'</code>', ...$servers]))
                            ->success()
                            ->persistent()
                            ->send();
                    }),
        ];
    }

    /** @return list<Component> */
    protected function issueFields(): array
    {
        return [
            TextInput::make('name')
                ->label(__('mcp-bridge::filament.tokens.fields.name'))
                ->required()
                ->placeholder(__('mcp-bridge::filament.tokens.fields.name_placeholder'))
                ->helperText(__('mcp-bridge::filament.tokens.fields.name_help')),
            $this->scopeField(),
            TextInput::make('client')
                ->label(__('mcp-bridge::filament.tokens.fields.client'))
                ->placeholder(__('mcp-bridge::filament.tokens.fields.client_placeholder'))
                ->helperText(__('mcp-bridge::filament.tokens.fields.client_help')),
            DateTimePicker::make('expires_at')
                ->label(__('mcp-bridge::filament.tokens.fields.expires_at'))
                ->default(fn (): DateTimeInterface => McpToken::capped(Carbon::now()->addDays(90)) ?? Carbon::now()->addDays(90))
                ->required(fn (): bool => McpToken::capped(null) !== null)
                ->maxDate(fn (): ?DateTimeInterface => McpToken::capped(null))
                ->helperText(fn (): string => McpToken::capped(null) === null
                    ? __('mcp-bridge::filament.tokens.fields.expires_open_help')
                    : __('mcp-bridge::filament.tokens.fields.expires_capped_help')),
        ];
    }

    /**
     * No default: a token starts holding nothing, and every scope it holds
     * was picked by the person handing it out.
     */
    protected function scopeField(): Component
    {
        return TagsInput::make('scopes')
            ->label(__('mcp-bridge::filament.tokens.fields.scopes'))
            ->suggestions(fn (): array => App::make(ManifestRepository::class)->scopes())
            ->placeholder(__('mcp-bridge::filament.tokens.fields.scopes_placeholder'))
            ->helperText(__('mcp-bridge::filament.tokens.fields.scopes_help'));
    }

    /** @param  array<mixed>  $data */
    protected function owner(array $data): Model
    {
        return $this->user();
    }

    /**
     * @param  array<mixed>  $data
     * @return list<string>
     */
    protected function scopes(array $data): array
    {
        $scopes = $data['scopes'] ?? null;

        if (! is_array($scopes)) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn (mixed $scope): string => is_string($scope) ? trim($scope) : '',
            $scopes,
        ), fn (string $scope): bool => $scope !== ''));
    }

    protected function expiry(mixed $expires): ?Carbon
    {
        if ($expires instanceof Carbon) {
            return $expires;
        }

        return is_string($expires) && $expires !== '' ? Carbon::parse($expires) : null;
    }

    /**
     * Whoever is signed in to the panel. A token belongs to a model, so a
     * panel whose user is not one has nothing here to attach a token to.
     */
    protected function user(): Model
    {
        $user = Filament::auth()->user();

        if (! $user instanceof Model) {
            throw new RuntimeException('The MCP tokens page needs a signed-in Eloquent user to issue tokens for.');
        }

        return $user;
    }
}
