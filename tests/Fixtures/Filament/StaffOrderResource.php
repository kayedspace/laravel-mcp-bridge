<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\StaffOrderResource\ListStaffOrders;
use RuntimeException;
use UnitEnum;

/**
 * Orders as staff see them. The resource answers for itself, because the
 * model's policy serves another audience and has no answer for staff, the
 * way a panel beside a customer API often does.
 */
class StaffOrderResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static ?string $slug = 'staff-orders';

    protected static ?string $recordTitleAttribute = 'title';

    /** Set by a test, for a resource that cannot answer. */
    public static bool $throws = false;

    /** @var list<string|null> the panel each question was asked in */
    public static array $askedIn = [];

    public static function getAuthorizationResponse(string|UnitEnum $action, ?Model $record = null): Response
    {
        if (static::$throws) {
            throw new RuntimeException('The permission store is down.');
        }

        static::$askedIn[] = Filament::getCurrentPanel()?->getId();

        return Filament::auth()->user()?->getAttribute('is_admin') ? Response::allow() : Response::deny();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->required()->maxLength(50),
            TextInput::make('user_id')->numeric(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([TextColumn::make('title'), TextColumn::make('status')])
            ->recordActions([
                Action::make('touch')->action(fn (Order $record) => $record->update(['status' => 'touched'])),
                // A search over the model itself, which a tenant's scope must reach as well.
                Action::make('link')
                    ->schema([
                        Select::make('other')->searchable()
                            ->getSearchResultsUsing(fn (string $search): array => Order::query()->where('title', 'like', "%{$search}%")->pluck('title', 'id')->all())
                            ->getOptionLabelUsing(fn (mixed $value): ?string => Order::query()->find($value)?->title),
                    ])
                    ->action(fn () => null),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListStaffOrders::route('/')];
    }
}
