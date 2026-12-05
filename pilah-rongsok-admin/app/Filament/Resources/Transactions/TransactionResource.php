<?php

namespace App\Filament\Resources\Transactions;

use App\Filament\Resources\Transactions\Pages;
use App\Models\Transaction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class TransactionResource extends Resource
{
    protected static ?string $model = Transaction::class;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static string|\UnitEnum|null $navigationGroup = 'Keuangan & Buku Besar';

    protected static ?string $navigationLabel = 'Buku Besar Mutasi';

    protected static ?string $modelLabel = 'Mutasi Saldo';

    protected static ?int $navigationSort = 2;

    public static function canCreate(): bool
    {
        return false; // Append-only ledger: tidak boleh dibuat manual dari form biasa
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')
                    ->label('ID')
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('Waktu Transaksi')
                    ->dateTime('d M Y H:i:s')
                    ->sortable(),
                TextColumn::make('user.name')
                    ->label('Pengguna')
                    ->searchable()
                    ->sortable()
                    ->description(fn (Transaction $record): ?string => $record->user?->phone),
                TextColumn::make('type')
                    ->label('Jenis Mutasi')
                    ->badge()
                    ->formatStateUsing(fn (?string $state) => strtoupper(str_replace('_', ' ', (string) $state)))
                    ->color(fn (?string $state) => match (strtolower((string) $state)) {
                        'topup', 'credit', 'escrow_release', 'order_income', 'refund' => 'success',
                        'debit', 'escrow_lock', 'order_payment', 'bid_lock'          => 'danger',
                        default                                                      => 'info',
                    })
                    ->sortable(),
                TextColumn::make('amount')
                    ->label('Nominal Mutasi')
                    ->money('IDR')
                    ->sortable(),
                TextColumn::make('balance_after')
                    ->label('Saldo Akhir')
                    ->money('IDR')
                    ->sortable(),
                TextColumn::make('order_id')
                    ->label('ID Pesanan')
                    ->prefix('#')
                    ->placeholder('-')
                    ->sortable(),
                TextColumn::make('description')
                    ->label('Keterangan')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('idempotency_key')
                    ->label('Idempotency Key')
                    ->copyable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('type')
                    ->label('Filter Jenis Mutasi')
                    ->options(fn () => Transaction::query()
                        ->distinct()
                        ->whereNotNull('type')
                        ->pluck('type', 'type')
                        ->map(fn ($v) => strtoupper(str_replace('_', ' ', $v)))
                        ->toArray()),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTransactions::route('/'),
        ];
    }
}