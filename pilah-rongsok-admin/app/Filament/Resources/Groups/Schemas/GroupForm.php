<?php

namespace App\Filament\Resources\Groups\Schemas;

use App\Enums\KycStatus;
use App\Enums\UserRole;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class GroupForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Identitas Kelompok / Institusi')
                    ->schema([
                        TextInput::make('name')
                            ->label('Nama Kelompok / Institusi')
                            ->placeholder('Contoh: Karang Taruna RW 05')
                            ->required()
                            ->maxLength(255),
                        Select::make('institution_type')
                            ->label('Jenis Institusi')
                            ->options([
                                'karang_taruna' => 'Karang Taruna',
                                'bank_sampah'   => 'Bank Sampah',
                                'komunitas'     => 'Komunitas Lingkungan',
                                'lainnya'       => 'Lainnya',
                            ])
                            ->default('karang_taruna')
                            ->required(),
                        Select::make('leader_id')
                            ->label('Ketua Kelompok (Warga)')
                            ->relationship('leader', 'name', fn ($query) => $query->where('role', UserRole::WARGA->value))
                            ->searchable()
                            ->preload()
                            ->required(),
                        Textarea::make('address_notes')
                            ->label('Alamat Sekretariat / Basecamp')
                            ->columnSpanFull(),
                    ])
                    ->columns(3),

                Section::make('Status Legalitas & Verifikasi')
                    ->schema([
                        Select::make('kyc_status')
                            ->label('Status Verifikasi Dokumen')
                            ->options([
                                KycStatus::UNVERIFIED->value => 'Unverified',
                                KycStatus::PENDING->value    => 'Pending Review',
                                KycStatus::APPROVED->value   => 'Approved',
                                KycStatus::REJECTED->value   => 'Rejected',
                            ])
                            ->default(KycStatus::PENDING->value)
                            ->required(),
                        Toggle::make('is_verified')
                            ->label('Kelompok Terverifikasi (Aktif Bertransaksi)')
                            ->helperText('Wajib aktif bersama status Approved agar anggota kelompok dapat bertransaksi atas nama kelompok.'),
                        Textarea::make('kyc_rejection_reason')
                            ->label('Alasan Penolakan (Jika Ditolak)')
                            ->columnSpanFull(),
                        FileUpload::make('kyc_document_url')
                            ->label('Dokumen Legalitas / SK Kelompok')
                            ->disk(config('filesystems.default'))
                            ->directory('group-documents')
                            ->image()
                            ->openable()
                            ->downloadable()
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
            ]);
    }
}