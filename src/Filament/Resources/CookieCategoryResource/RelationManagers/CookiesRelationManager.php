<?php

declare(strict_types=1);

namespace Modules\CookieConsent\Filament\Resources\CookieCategoryResource\RelationManagers;

use App\Filament\Actions\RowDetailsAction;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Modules\CookieConsent\Domain\Enums\CookieType;
use Modules\CookieConsent\Domain\Events\CookieConfigurationChanged;

class CookiesRelationManager extends RelationManager
{
    protected static string $relationship = 'cookies';

    protected static ?string $recordTitleAttribute = 'name';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('cookie-consent::cookie_consent.cookies.plural_label');
    }

    public static function getModelLabel(): string
    {
        return __('cookie-consent::cookie_consent.cookies.label');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label(__('cookie-consent::cookie_consent.cookies.fields.name'))
                    ->placeholder(__('cookie-consent::cookie_consent.cookies.placeholders.name'))
                    // The banner deletes them by name when their category is withdrawn
                    ->helperText(__('cookie-consent::cookie_consent.cookies.fields.name_help'))
                    ->required()
                    ->maxLength(255),

                TextInput::make('provider')
                    ->label(__('cookie-consent::cookie_consent.cookies.fields.provider'))
                    ->placeholder(__('cookie-consent::cookie_consent.cookies.placeholders.provider'))
                    ->required()
                    ->maxLength(255),

                TextInput::make('domain')
                    ->label(__('cookie-consent::cookie_consent.cookies.fields.domain'))
                    ->placeholder(__('cookie-consent::cookie_consent.cookies.placeholders.domain'))
                    ->maxLength(255),

                Select::make('type')
                    ->label(__('cookie-consent::cookie_consent.cookies.fields.type'))
                    ->options(CookieType::class)
                    ->default(CookieType::FirstParty->value)
                    ->required(),

                Textarea::make('purpose')
                    ->label(__('cookie-consent::cookie_consent.cookies.fields.purpose'))
                    ->required()
                    ->rows(2)
                    ->columnSpanFull(),

                TextInput::make('duration')
                    ->label(__('cookie-consent::cookie_consent.cookies.fields.duration'))
                    ->placeholder(__('cookie-consent::cookie_consent.cookies.placeholders.duration'))
                    ->maxLength(100),

                Toggle::make('is_active')
                    ->label(__('cookie-consent::cookie_consent.cookies.fields.is_active'))
                    ->default(true),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('cookie-consent::cookie_consent.cookies.fields.name'))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('provider')
                    ->label(__('cookie-consent::cookie_consent.cookies.fields.provider'))
                    ->searchable()
                    ->visibleFrom('md'),

                TextColumn::make('domain')
                    ->label(__('cookie-consent::cookie_consent.cookies.fields.domain'))
                    ->placeholder('-')
                    ->visibleFrom('xl'),

                TextColumn::make('type')
                    ->label(__('cookie-consent::cookie_consent.cookies.fields.type'))
                    ->badge()
                    ->formatStateUsing(fn (CookieType $state): string => $state->getLabel())
                    ->color(fn (CookieType $state): string => match ($state) {
                        CookieType::FirstParty => 'success',
                        CookieType::ThirdParty => 'warning',
                    })
                    ->visibleFrom('sm'),

                TextColumn::make('duration')
                    ->label(__('cookie-consent::cookie_consent.cookies.fields.duration'))
                    ->placeholder('-')
                    ->visibleFrom('xl'),

                IconColumn::make('is_active')
                    ->label(__('cookie-consent::cookie_consent.cookies.fields.is_active'))
                    ->boolean(),
            ])
            ->defaultSort('name')
            ->headerActions([
                CreateAction::make()
                    ->after(function ($record) {
                        event(new CookieConfigurationChanged(
                            changeType: 'created',
                            entityType: 'cookie',
                            entityId: $record->id,
                        ));
                    }),
            ])
            // One menu: two labelled actions made the table overflow its container
            ->recordActions([
                ActionGroup::make([
                    RowDetailsAction::make(),
                    EditAction::make()
                        ->after(function ($record) {
                            event(new CookieConfigurationChanged(
                                changeType: 'updated',
                                entityType: 'cookie',
                                entityId: $record->id,
                            ));
                        }),
                    DeleteAction::make()
                        ->after(function ($record) {
                            event(new CookieConfigurationChanged(
                                changeType: 'deleted',
                                entityType: 'cookie',
                                entityId: $record->id,
                            ));
                        }),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->after(function (Collection $records): void {
                            foreach ($records as $record) {
                                event(new CookieConfigurationChanged(
                                    changeType: 'deleted',
                                    entityType: 'cookie',
                                    entityId: (string) $record->getKey(),
                                ));
                            }
                        }),
                ]),
            ]);
    }
}
