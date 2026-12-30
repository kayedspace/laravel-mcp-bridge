<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Filament\Pages;

use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use KayedSpace\McpBridge\Enums\Outcome;
use KayedSpace\McpBridge\Filament\Concerns\ReadsOwners;
use KayedSpace\McpBridge\Models\McpAuditEntry;

/**
 * What agents did, for whoever the `manageMcpTokens` gate allows: the audit
 * trail of everyone the owner model's own query returns, so the person who
 * takes a token back can see what it was used for first, without a shell.
 */
class McpActivity extends Page implements HasTable
{
    use InteractsWithTable;
    use ReadsOwners {
        owners as protected currentOwners;
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static ?string $slug = 'mcp-activity';

    protected string $view = 'mcp-bridge::filament.pages.mcp-tokens';

    /** A subclass's own `$navigationLabel` wins over the translation, as on any Filament page. */
    public static function getNavigationLabel(): string
    {
        return static::$navigationLabel ?? __('mcp-bridge::filament.activity.title');
    }

    public function getTitle(): string|Htmlable
    {
        return static::$title ?? __('mcp-bridge::filament.activity.title');
    }

    public static function canAccess(): bool
    {
        return ManageMcpTokens::canAccess();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->entriesQuery())
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('actor')->label(__('mcp-bridge::filament.activity.columns.actor'))->state(fn (McpAuditEntry $record): string => $this->people('actor_id')[$this->key($record->getAttribute('actor_id'))] ?? __('mcp-bridge::filament.owners.deleted')),
                TextColumn::make('tool')->label(__('mcp-bridge::filament.activity.columns.tool'))->searchable(),
                TextColumn::make('outcome')
                    ->label(__('mcp-bridge::filament.activity.columns.outcome'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __('mcp-bridge::filament.activity.outcomes.'.$state))
                    ->color(fn (string $state): string => match ($state) {
                        Outcome::Allowed->value => 'success',
                        Outcome::Refused->value => 'warning',
                        default => 'danger',
                    })
                    ->description(fn (McpAuditEntry $record): ?string => is_string($code = $record->getAttribute('error_code')) ? $code : null),
                TextColumn::make('client')->label(__('mcp-bridge::filament.activity.columns.client'))->placeholder(__('mcp-bridge::filament.activity.unknown')),
                TextColumn::make('created_at')->label(__('mcp-bridge::filament.activity.columns.created_at'))->dateTime()->sortable(),
            ])
            ->filters([
                // Found by email, name or key, as the person is when a token is issued for them.
                SelectFilter::make('actor_id')
                    ->label(__('mcp-bridge::filament.activity.columns.actor'))
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => $this->ownersMatching($search, $this->owners()))
                    ->getOptionLabelUsing(fn (mixed $value): ?string => ($owner = $this->ownerKeyed($value, $this->owners())) === null ? null : $this->label($owner)),
                SelectFilter::make('outcome')->label(__('mcp-bridge::filament.activity.columns.outcome'))->options(array_column(array_map(
                    fn (Outcome $outcome): array => [$outcome->value, __('mcp-bridge::filament.activity.outcomes.'.$outcome->value)],
                    Outcome::cases(),
                ), 1, 0)),
            ])
            ->emptyStateHeading(__('mcp-bridge::filament.activity.empty.heading'))
            ->emptyStateDescription(__('mcp-bridge::filament.activity.empty.description'));
    }

    /**
     * Deleted people as well, because what someone's agents did is asked
     * most often once they have left. Only the soft delete scope goes, so a
     * person another scope hides stays hidden. The token pages keep theirs:
     * nobody issues a token to a person who was deleted.
     *
     * @return Builder<Model>
     */
    protected function owners(): Builder
    {
        return $this->currentOwners()->withoutGlobalScope(SoftDeletingScope::class);
    }

    /**
     * The calls of everyone the owner model's own query returns, global
     * scopes included, so another tenant's activity stays off this page.
     * `actor_id` is a string column, and PostgreSQL will not compare one to
     * an integer or uuid key, so the keys are cast in the subquery. When the
     * audit table is on another connection, the subquery cannot reach the
     * owners, and their keys are read first instead: one more query, and a
     * list as long as the owners.
     *
     * @return Builder<McpAuditEntry>
     */
    protected function entriesQuery(): Builder
    {
        $owners = $this->owners();
        $model = $owners->getModel();
        $entries = McpAuditEntry::query()->where('actor_type', $model::class);
        $connection = $model->getConnection();
        $text = match ($connection->getDriverName()) {
            'pgsql', 'sqlite' => 'TEXT',
            'mysql', 'mariadb' => 'CHAR',
            'sqlsrv' => 'NVARCHAR(255)',
            default => null,
        };

        if ($text !== null && $connection->getName() === $entries->getModel()->getConnection()->getName()) {
            $cast = 'CAST('.$connection->getQueryGrammar()->wrap($model->getQualifiedKeyName())." AS {$text})";

            // @phpstan-ignore argument.type (the model's own key column, wrapped by the grammar: nothing a caller sends reaches it)
            return $entries->whereIn('actor_id', $owners->selectRaw($cast));
        }

        return $entries->whereIn('actor_id', $owners->pluck($model->getKeyName())->map(fn (mixed $key): string => is_scalar($key) ? (string) $key : '')->all());
    }
}
