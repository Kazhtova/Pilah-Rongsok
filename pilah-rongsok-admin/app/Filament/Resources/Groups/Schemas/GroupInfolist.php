<?php

namespace App\Filament\Resources\Groups\Schemas;

use App\Models\Group;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class GroupInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Profil & Dompet Kelompok')
                    ->schema([
                        TextEntry::make('name')->label('Nama Kelompok'),
                        TextEntry::make('institution_type')
                            ->label('Jenis Institusi')
                            ->badge()
                            ->formatStateUsing(fn ($state) => strtoupper(str_replace('_', ' ', (string) $state))),
                        TextEntry::make('leader.name')->label('Ketua (Leader)'),
                        TextEntry::make('leader.phone')->label('No. HP Ketua'),
                        TextEntry::make('members_count')
                            ->label('Total Anggota')
                            ->state(fn (Group $record) => $record->members()->count() . ' Warga'),
                        TextEntry::make('wallet_balance')
                            ->label('Saldo Dompet Kelompok')
                            ->money('IDR'),
                        TextEntry::make('address_notes')
                            ->label('Alamat Sekretariat')
                            ->placeholder('-')
                            ->columnSpanFull(),
                    ])
                    ->columns(3),

                Section::make('Verifikasi Legalitas / SK')
                    ->schema([
                        TextEntry::make('kyc_status')
                            ->label('Status Verifikasi')
                            ->badge()
                            ->formatStateUsing(fn ($state) => strtoupper((string) $state))
                            ->color(fn ($state) => match ((string) $state) {
                                'approved'   => 'success',
                                'pending'    => 'warning',
                                'rejected'   => 'danger',
                                default      => 'gray',
                            }),
                        IconEntry::make('is_verified')
                            ->label('Aktif Bertransaksi')
                            ->boolean(),
                        TextEntry::make('kyc_rejection_reason')
                            ->label('Catatan Penolakan')
                            ->placeholder('-')
                            ->columnSpanFull(),
                        ImageEntry::make('kyc_document_url')
                            ->label('Dokumen SK / Legalitas Kelompok')
                            ->disk(fn (Group $record) => str_starts_with((string) $record->kyc_document_url, 'http') ? null : config('filesystems.default'))
                            ->height(320)
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
            ]);
    }
}