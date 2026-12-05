<?php

namespace App\Filament\Resources\Groups\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class MembersRelationManager extends RelationManager
{
    protected static string $relationship = 'members';

    protected static ?string $title = 'Daftar Anggota Kelompok';

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('user.name')
                    ->label('Nama Warga')
                    ->searchable(),
                TextColumn::make('user.phone')
                    ->label('No. HP')
                    ->copyable(),
                TextColumn::make('user.email')
                    ->label('Email'),
                TextColumn::make('member_role')
                    ->label('Peran di Kelompok')
                    ->badge()
                    ->formatStateUsing(fn ($state) => strtoupper((string) $state))
                    ->color(fn ($state) => (string) $state === 'leader' ? 'warning' : 'info'),
                TextColumn::make('joined_at')
                    ->label('Bergabung Sejak')
                    ->dateTime('d M Y H:i'),
            ])
            ->defaultSort('joined_at', 'asc');
    }
}