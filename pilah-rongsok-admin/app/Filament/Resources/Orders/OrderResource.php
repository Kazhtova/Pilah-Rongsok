<?php

namespace App\Filament\Resources\Orders;

use App\Filament\Resources\Orders\Pages;
use App\Filament\Resources\Orders\RelationManagers\BidsRelationManager;
use App\Models\Order;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class OrderResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingBag;

    protected static string|\UnitEnum|null $navigationGroup = 'Operasional Marketplace';

    protected static ?string $navigationLabel = 'Pesanan & Lelang';

    protected static ?string $modelLabel = 'Pesanan';

    protected static ?int $navigationSort = 2;

    public static function canCreate(): bool
    {
        return false; // Pesanan hanya dibuat melalui aplikasi mobile pengguna
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Ringkasan Transaksi')
                    ->schema([
                        TextEntry::make('id')->label('ID Pesanan')->prefix('#'),
                        TextEntry::make('order_type')
                            ->label('Skema Transaksi')
                            ->badge()
                            ->formatStateUsing(fn ($state) => strtoupper($state instanceof BackedEnum ? (string) $state->value : (string) $state))
                            ->color(fn ($state) => match ($state instanceof BackedEnum ? $state->value : $state) {
                                'jual_beli', 'direct' => 'info',
                                'hibah', 'donation'   => 'success',
                                'lelang', 'auction'   => 'warning',
                                default               => 'gray',
                            }),
                        TextEntry::make('status')
                            ->label('Status Pesanan')
                            ->badge()
                            ->formatStateUsing(fn ($state) => strtoupper(str_replace('_', ' ', $state instanceof BackedEnum ? (string) $state->value : (string) $state))),
                        TextEntry::make('category.name')->label('Kategori Rongsok'),
                        TextEntry::make('creator.name')
                            ->label('Pembuat Pesanan (Penjual)')
                            ->helperText(fn (Order $record): ?string => $record->creator?->phone),
                        TextEntry::make('taker.name')
                            ->label('Pengambil / Pemenang')
                            ->placeholder('Belum diambil')
                            ->helperText(fn (Order $record): ?string => $record->taker?->phone),
                    ])
                    ->columns(3),

                Section::make('Detail Berat, Harga & Jadwal Lelang')
                    ->schema([
                        TextEntry::make('estimated_weight')
                            ->label('Estimasi Berat')
                            ->suffix(' kg')
                            ->placeholder('-'),
                        TextEntry::make('actual_weight')
                            ->label('Berat Aktual Timbangan')
                            ->suffix(' kg')
                            ->placeholder('Belum ditimbang'),
                        TextEntry::make('base_price')
                            ->label('Harga Dasar / Open Bid')
                            ->money('IDR')
                            ->placeholder('-'),
                        TextEntry::make('total_price')
                            ->label('Total Nilai Transaksi')
                            ->money('IDR')
                            ->placeholder('-'),
                        TextEntry::make('auction_ends_at')
                            ->label('Batas Waktu Lelang')
                            ->dateTime('d M Y H:i')
                            ->placeholder('Bukan skema lelang'),
                        TextEntry::make('created_at')
                            ->label('Dibuat Pada')
                            ->dateTime('d M Y H:i'),
                        TextEntry::make('address_notes')
                            ->label('Alamat / Catatan Lokasi')
                            ->placeholder('-')
                            ->columnSpanFull(),
                    ])
                    ->columns(3),

                Section::make('Dokumentasi Foto Rongsok, Timbangan & Bukti Pembatalan')
                    ->schema([
                        ImageEntry::make('photos')
                            ->label('Foto Barang Rongsok (Maks. 3 Foto)')
                            ->state(function (Order $record): array {
                                $photos = is_array($record->photos) ? array_filter($record->photos) : [];

                                if (!empty($photos)) {
                                    return array_values($photos);
                                }

                                return !empty($record->photo_url) ? [$record->photo_url] : [];
                            })
                            ->disk(function (Order $record): ?string {
                                $firstPhoto = is_array($record->photos) && !empty($record->photos)
                                    ? (string) reset($record->photos)
                                    : (string) ($record->photo_url ?? '');

                                return str_starts_with($firstPhoto, 'http') ? null : config('filesystems.default');
                            })
                            ->height(220)
                            ->placeholder('Tidak ada foto barang')
                            ->columnSpanFull(),
                        ImageEntry::make('weighing_photo_url')
                            ->label('Foto Bukti Timbangan')
                            ->disk(fn (Order $record) => str_starts_with((string) ($record->weighing_photo_url ?? ''), 'http') ? null : config('filesystems.default'))
                            ->height(240)
                            ->placeholder('Belum ada foto timbangan'),
                        ImageEntry::make('cancel_proof_url')
                            ->label('Foto Bukti Pembatalan')
                            ->disk(fn (Order $record) => str_starts_with((string) ($record->cancel_proof_url ?? ''), 'http') ? null : config('filesystems.default'))
                            ->height(240)
                            ->visible(fn (Order $record): bool => filled($record->cancel_proof_url)),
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
                    ->prefix('#')
                    ->sortable(),
                TextColumn::make('order_type')
                    ->label('Skema')
                    ->badge()
                    ->formatStateUsing(fn ($state) => strtoupper($state instanceof BackedEnum ? (string) $state->value : (string) $state))
                    ->color(fn ($state) => match ($state instanceof BackedEnum ? $state->value : $state) {
                        'jual_beli', 'direct' => 'info',
                        'hibah', 'donation'   => 'success',
                        'lelang', 'auction'   => 'warning',
                        default               => 'gray',
                    })
                    ->sortable(),
                TextColumn::make('category.name')
                    ->label('Kategori')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('creator.name')
                    ->label('Pembuat')
                    ->searchable()
                    ->description(fn (Order $record): ?string => $record->creator?->phone),
                TextColumn::make('taker.name')
                    ->label('Mitra / Pemenang')
                    ->searchable()
                    ->placeholder('-'),
                TextColumn::make('actual_weight')
                    ->label('Berat (Est / Akt)')
                    ->formatStateUsing(fn (Order $record): string => ($record->estimated_weight ?? 0) . ' kg / ' . ($record->actual_weight ? $record->actual_weight . ' kg' : '-')),
                TextColumn::make('total_price')
                    ->label('Total Harga')
                    ->money('IDR')
                    ->sortable(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn ($state) => strtoupper(str_replace('_', ' ', $state instanceof BackedEnum ? (string) $state->value : (string) $state)))
                    ->color(fn ($state) => match ($state instanceof BackedEnum ? $state->value : $state) {
                        'completed', 'settled'       => 'success',
                        'pending', 'open', 'bidding' => 'warning',
                        'cancelled', 'disputed'      => 'danger',
                        default                      => 'info',
                    })
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('Tanggal')
                    ->dateTime('d M Y H:i')
                    ->sortable(),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('order_type')
                    ->label('Filter Skema')
                    ->options(fn () => Order::query()
                        ->distinct()
                        ->whereNotNull('order_type')
                        ->pluck('order_type', 'order_type')
                        ->map(fn ($v) => strtoupper($v instanceof BackedEnum ? (string) $v->value : (string) $v))
                        ->toArray()),
                SelectFilter::make('status')
                    ->label('Filter Status')
                    ->options(fn () => Order::query()
                        ->distinct()
                        ->whereNotNull('status')
                        ->pluck('status', 'status')
                        ->map(fn ($v) => strtoupper(str_replace('_', ' ', $v instanceof BackedEnum ? (string) $v->value : (string) $v)))
                        ->toArray()),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            BidsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOrders::route('/'),
            'view'  => Pages\ViewOrder::route('/{record}'),
        ];
    }
}