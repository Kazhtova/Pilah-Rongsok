<?php

namespace App\Filament\Resources\AdminAuditLogs;

use App\Filament\Resources\AdminAuditLogs\Pages;
use App\Models\AdminAuditLog;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class AdminAuditLogResource extends Resource
{
    protected static ?string $model = AdminAuditLog::class;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|\UnitEnum|null $navigationGroup = 'Sistem & Keamanan';

    protected static ?string $navigationLabel = 'Log Audit Aktivitas';

    protected static ?string $modelLabel = 'Log Audit';

    protected static ?int $navigationSort = 2;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Detail Aktivitas Admin')
                    ->schema([
                        TextEntry::make('created_at')->label('Waktu Kejadian')->dateTime('d M Y H:i:s'),
                        TextEntry::make('admin.name')->label('Eksekutor Admin')->placeholder('Sistem'),
                        TextEntry::make('action')->label('Kode Aksi')->badge()->color('info'),
                        TextEntry::make('subject_type')->label('Objek Target'),
                        TextEntry::make('subject_id')->label('ID Target')->prefix('#'),
                        TextEntry::make('ip_address')->label('Alamat IP')->placeholder('-'),
                    ])
                    ->columns(3),

                Section::make('Perubahan Data (Before vs After)')
                    ->schema([
                        KeyValueEntry::make('before')
                            ->label('Data Sebelumnya (Before)')
                            ->placeholder('Tidak ada data sebelumnya'),
                        KeyValueEntry::make('after')
                            ->label('Data Sesudahnya (After)')
                            ->placeholder('Tidak ada perubahan'),
                    ])
                    ->columns(2),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')
                    ->label('ID')
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('Waktu')
                    ->dateTime('d M Y H:i:s')
                    ->sortable(),
                TextColumn::make('admin.name')
                    ->label('Admin')
                    ->searchable()
                    ->placeholder('Sistem'),
                TextColumn::make('action')
                    ->label('Aksi')
                    ->badge()
                    ->color(fn (?string $state) => match (true) {
                        str_contains((string) $state, 'approved') || str_contains((string) $state, 'topup') => 'success',
                        str_contains((string) $state, 'rejected') || str_contains((string) $state, 'sanction') => 'danger',
                        default => 'info',
                    })
                    ->searchable(),
                TextColumn::make('subject_type')
                    ->label('Target')
                    ->formatStateUsing(fn (AdminAuditLog $record): string => class_basename((string) $record->subject_type) . ' #' . $record->subject_id),
                TextColumn::make('ip_address')
                    ->label('IP Address')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('action')
                    ->label('Filter Aksi')
                    ->options(fn () => AdminAuditLog::query()
                        ->distinct()
                        ->whereNotNull('action')
                        ->pluck('action', 'action')
                        ->toArray()),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAdminAuditLogs::route('/'),
            'view'  => Pages\ViewAdminAuditLog::route('/{record}'),
        ];
    }
}