<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Filament\Widgets;

use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Date;
use KayedSpace\McpBridge\Filament\Pages\ManageMcpTokens;
use KayedSpace\McpBridge\Filament\Pages\McpTokens;
use KayedSpace\McpBridge\Models\McpAuditEntry;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;
use Livewire\Attributes\Locked;

/**
 * The OAuth connections beside the package's tokens, on the page that
 * lists them. An agent that signed in through Passport holds an access
 * token the tokens table never shows, and the person who would take a
 * token back looks for it there. Revoking takes the refresh token with it,
 * or the client would mint a new access token at once.
 */
class McpConnections extends TableWidget
{
    /**
     * The tokens page this sits on, which decides whose connections show.
     * Locked, so a browser cannot swap in the page for everyone's.
     *
     * @var class-string<McpTokens>
     */
    #[Locked]
    public string $page = McpTokens::class;

    protected int|string|array $columnSpan = 'full';

    /** @var array<string, string>|null the latest audited call of each connection shown */
    protected ?array $lastUsed = null;

    /** @var array<string, string>|null the person each connection shown belongs to */
    protected ?array $people = null;

    public function table(Table $table): Table
    {
        return $table
            ->heading('OAuth connections')
            ->query(fn (): Builder => $this->connections())
            ->columns([
                TextColumn::make('client.name')->label('Client'),
                TextColumn::make('person')
                    ->state(fn (Token $record): string => $this->people()[$this->key($record->getAttribute('user_id'))] ?? 'unknown')
                    ->visible(fn (): bool => is_a($this->page, ManageMcpTokens::class, true)),
                TextColumn::make('created_at')->label('Connected')->dateTime(),
                TextColumn::make('last_used')
                    ->state(fn (Token $record): ?string => $this->lastUsed()[$this->key($record->getKey())] ?? null)
                    ->dateTime()
                    ->placeholder('never'),
                TextColumn::make('expires_at')->dateTime()->placeholder('never'),
            ])
            ->recordActions([
                Action::make('revoke')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('The client stops at its next request, and cannot use its refresh token to come back.')
                    ->action(function (Token $record): void {
                        $record->revoke();
                        Passport::refreshToken()->newQuery()->where('access_token_id', $record->getKey())->update(['revoked' => true]);
                    }),
            ])
            ->emptyStateHeading('No OAuth connections')
            ->emptyStateDescription('A client that signs in with OAuth shows here until its access is revoked or expires.');
    }

    /**
     * The live access tokens the page's own query allows, asked again on
     * every request. Revoke finds its record here, so a connection the page
     * does not show cannot be revoked from it.
     *
     * @return Builder<Token>
     */
    protected function connections(): Builder
    {
        $page = $this->page;

        if (! $page::canAccess()) {
            return Passport::token()->newQuery()->whereRaw('1 = 0');
        }

        return (new $page)->connectionsQuery()
            ->with('client')
            ->where('revoked', false)
            ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', Date::now()))
            ->latest();
    }

    /**
     * One query for the rows on screen, rather than one per row.
     *
     * @return array<string, string>
     */
    protected function lastUsed(): array
    {
        if ($this->lastUsed !== null) {
            return $this->lastUsed;
        }

        $this->lastUsed = [];

        foreach (McpAuditEntry::query()
            ->where('token_type', Passport::token()->getMorphClass())
            ->whereIn('token_id', $this->shown()->modelKeys())
            ->groupBy('token_id')
            ->selectRaw('token_id, max(created_at) as used')
            ->pluck('used', 'token_id') as $token => $used) {
            $this->lastUsed[$this->key($token)] = $this->key($used);
        }

        return $this->lastUsed;
    }

    /**
     * Read through the panel guard's user model, global scopes included, as
     * the page reads owners.
     *
     * @return array<string, string>
     */
    protected function people(): array
    {
        if ($this->people !== null) {
            return $this->people;
        }

        $guard = Filament::auth();
        $provider = method_exists($guard, 'getProvider') ? $guard->getProvider() : null;
        $model = $provider instanceof EloquentUserProvider ? $provider->getModel() : null;
        $this->people = [];

        if ($model === null) {
            return $this->people;
        }

        foreach ($model::query()->whereKey($this->shown()->pluck('user_id')->filter()->all())->get() as $person) {
            $label = $person->getAttribute('email') ?? $person->getAttribute('name') ?? $person->getKey();
            $this->people[$this->key($person->getKey())] = is_scalar($label) ? (string) $label : class_basename($person);
        }

        return $this->people;
    }

    /** @return Collection<int, Model> */
    protected function shown(): Collection
    {
        $records = $this->getTableRecords();
        $items = $records instanceof SupportCollection ? $records->all() : $records->items();

        return new Collection(array_values(array_filter($items, fn (mixed $item): bool => $item instanceof Model)));
    }

    protected function key(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
