<?php

namespace App\Filament\Resources\Orders\RelationManagers;

use App\Models\Bid;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class BidsRelationManager extends RelationManager
{
    protected static string $relationship = 'bids';

    protected static ?string $title = 'Riwayat Penawaran Lelang (Bids)';

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')
                    ->label('ID Bid')
                    ->sortable(),
                TextColumn::make('taker.name')
                    ->label('Penawar (Mitra / Kelompok / Warga)')
                    ->searchable()
                    ->description(fn (Bid $record): ?string => $record->taker?->phone),
                TextColumn::make('bid_amount')
                    ->label('Nominal Penawaran')
                    ->money('IDR')
                    ->sortable(),
                IconColumn::make('is_winner')
                    ->label('Pemenang Lelang')
                    ->boolean()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('Waktu Bid')
                    ->dateTime('d M Y H:i:s')
                    ->sortable(),
            ])
            ->defaultSort('bid_amount', 'desc');
    }
}