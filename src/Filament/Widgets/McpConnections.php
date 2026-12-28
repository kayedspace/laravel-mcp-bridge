<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Filament\Widgets;

use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Date;
use KayedSpace\McpBridge\Filament\Concerns\ReadsOwners;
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
    use ReadsOwners;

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

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('mcp-bridge::filament.connections.heading'))
            ->query(fn (): Builder => $this->connections())
            ->columns([
                TextColumn::make('client.name')->label(__('mcp-bridge::filament.connections.columns.client')),
                TextColumn::make('person')
                    ->label(__('mcp-bridge::filament.connections.columns.person'))
                    ->state(fn (Token $record): string => $this->people('user_id')[$this->key($record->getAttribute('user_id'))] ?? __('mcp-bridge::filament.connections.placeholders.unknown'))
                    ->visible(fn (): bool => is_a($this->page, ManageMcpTokens::class, true)),
                TextColumn::make('created_at')->label(__('mcp-bridge::filament.connections.columns.created_at'))->dateTime(),
                TextColumn::make('last_used')
                    ->label(__('mcp-bridge::filament.connections.columns.last_used'))
                    ->state(fn (Token $record): ?string => $this->lastUsed()[$this->key($record->getKey())] ?? null)
                    ->dateTime()
                    ->placeholder(__('mcp-bridge::filament.connections.placeholders.never')),
                TextColumn::make('expires_at')->label(__('mcp-bridge::filament.connections.columns.expires_at'))->dateTime()->placeholder(__('mcp-bridge::filament.connections.placeholders.never')),
            ])
            ->recordActions([
                Action::make('revoke')
                    ->label(__('mcp-bridge::filament.tokens.actions.revoke'))
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(__('mcp-bridge::filament.connections.revoke_description'))
                    ->action(function (Token $record): void {
                        $record->revoke();
                        Passport::refreshToken()->newQuery()->where('access_token_id', $record->getKey())->update(['revoked' => true]);
                    }),
            ])
            ->emptyStateHeading(__('mcp-bridge::filament.connections.empty.heading'))
            ->emptyStateDescription(__('mcp-bridge::filament.connections.empty.description'));
    }

    /**
     * The live connections the page's own query allows, asked again on
     * every request. Revoke finds its record here, so a connection the page
     * does not show cannot be revoked from it.
     *
     * Live is an unrevoked access token that is unexpired or holds a refresh
     * token that can still renew it, as the connections API reads it: a
     * client idle past a short access token can still come back, so it
     * stays where it can be revoked.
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
            ->where(fn (Builder $query) => $query
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>', Date::now())
                ->orWhereHas('refreshToken', fn (Builder $refresh) => $refresh
                    ->where('revoked', false)
                    ->where(fn (Builder $refresh) => $refresh->whereNull('expires_at')->orWhere('expires_at', '>', Date::now()))))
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
}
