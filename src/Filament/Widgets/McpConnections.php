<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Filament\Widgets;

use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Date;
use KayedSpace\McpBridge\Filament\Concerns\ReadsOwners;
use KayedSpace\McpBridge\Filament\Pages\ManageMcpTokens;
use KayedSpace\McpBridge\Filament\Pages\McpTokens;
use KayedSpace\McpBridge\Models\McpAuditEntry;
use KayedSpace\McpBridge\Security\OAuthServers;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;
use Livewire\Attributes\Locked;

/**
 * The OAuth connections beside the package's tokens, on the page that
 * lists them. An agent that signed in through Passport holds an access
 * token the tokens table never shows, and the person who would take a
 * connection back looks for it there. Revoking takes the client's grants
 * for that account, including any issued since the page was opened.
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
            ->query(fn (): Builder => $this->connections()
                ->where('revoked', false)
                ->where(fn (Builder $query) => $query
                    ->whereNull('expires_at')
                    ->orWhere('expires_at', '>', Date::now())
                    ->orWhereHas('refreshToken', fn (Builder $refresh) => $refresh
                        ->where('revoked', false)
                        ->where(fn (Builder $refresh) => $refresh->whereNull('expires_at')->orWhere('expires_at', '>', Date::now()))))
                ->latest())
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
                        App::make(OAuthServers::class)->revokeConnection($record, $this->connections());
                    }),
            ])
            ->emptyStateHeading(__('mcp-bridge::filament.connections.empty.heading'))
            ->emptyStateDescription(__('mcp-bridge::filament.connections.empty.description'));
    }

    /** @return Model|array<string, mixed>|null */
    protected function resolveTableRecord(?string $key): Model|array|null
    {
        // A refresh can revoke the displayed record before the action runs.
        return parent::resolveTableRecord($key)
            ?? ($key === null ? null : $this->connections()->where('revoked', true)->find($key));
    }

    /**
     * The page's account scope applies both to the visible rows and to
     * credentials issued to the same account and client between requests.
     *
     * @return Builder<Token>
     */
    protected function connections(): Builder
    {
        $page = $this->page;

        if (! $page::canAccess()) {
            return Passport::token()->newQuery()->whereRaw('1 = 0');
        }

        return (new $page)->connectionsQuery()->with('client');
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
