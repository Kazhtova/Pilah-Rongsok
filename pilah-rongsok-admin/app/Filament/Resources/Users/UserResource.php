<?php

namespace App\Filament\Resources\Users;

use App\Enums\KycStatus;
use App\Enums\UserRole;
use App\Filament\Resources\Users\Pages;
use App\Jobs\SendPushNotificationJob;
use App\Models\AdminAuditLog;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|\UnitEnum|null $navigationGroup = 'Manajemen Pengguna';

    protected static ?string $navigationLabel = 'Pengguna & KYC';

    protected static ?string $modelLabel = 'Pengguna';

    protected static ?int $navigationSort = 1;

    public static function getNavigationBadge(): ?string
    {
        $pendingCount = static::getModel()::where('kyc_status', KycStatus::PENDING)->count();

        return $pendingCount > 0 ? (string) $pendingCount : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Identitas & Peran Akun')
                    ->schema([
                        TextInput::make('name')
                            ->label('Nama Lengkap')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('phone')
                            ->label('Nomor HP / WhatsApp')
                            ->tel()
                            ->required()
                            ->unique(ignoreRecord: true),
                        TextInput::make('email')
                            ->label('Email')
                            ->email()
                            ->unique(ignoreRecord: true),
                        Select::make('role')
                            ->label('Peran (Role)')
                            ->options([
                                UserRole::WARGA->value => 'Warga',
                                UserRole::MITRA->value => 'Mitra Pengepul',
                            ])
                            ->required(),
                        Textarea::make('default_address_notes')
                            ->label('Catatan Alamat Utama')
                            ->columnSpanFull(),
                    ])
                    ->columns(2),

                Section::make('Status Verifikasi & KYC')
                    ->schema([
                        Select::make('kyc_status')
                            ->label('Status KYC')
                            ->options([
                                KycStatus::UNVERIFIED->value => 'Unverified',
                                KycStatus::PENDING->value    => 'Pending Review',
                                KycStatus::APPROVED->value   => 'Approved',
                                KycStatus::REJECTED->value   => 'Rejected',
                            ])
                            ->nullable(),
                        Toggle::make('is_verified')
                            ->label('Akun Terverifikasi (Lolos Transaksi)')
                            ->helperText('Warga membutuhkan flag ini; Mitra membutuhkan flag ini + KYC Approved.'),
                        FileUpload::make('kyc_document_url')
                            ->label('Dokumen KYC / KTP')
                            ->disk(config('filesystems.default'))
                            ->directory('kyc-documents')
                            ->image()
                            ->openable()
                            ->downloadable()
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Informasi Profil & Saldo')
                    ->schema([
                        TextEntry::make('name')->label('Nama Lengkap'),
                        TextEntry::make('phone')->label('Nomor HP'),
                        TextEntry::make('email')->label('Email')->placeholder('-'),
                        TextEntry::make('role')
                            ->label('Peran')
                            ->badge()
                            ->formatStateUsing(fn ($state) => strtoupper($state instanceof UserRole ? $state->value : (string) $state))
                            ->color(fn ($state) => match ($state instanceof UserRole ? $state->value : $state) {
                                'warga' => 'info',
                                'mitra' => 'success',
                                default => 'gray',
                            }),
                        TextEntry::make('wallet_balance')
                            ->label('Saldo Dompet')
                            ->money('IDR'),
                        TextEntry::make('default_address_notes')
                            ->label('Catatan Alamat')
                            ->placeholder('-')
                            ->columnSpanFull(),
                    ])
                    ->columns(3),

                Section::make('Status KYC & Sanksi')
                    ->schema([
                        TextEntry::make('kyc_status')
                            ->label('Status KYC')
                            ->badge()
                            ->formatStateUsing(fn ($state) => strtoupper($state instanceof KycStatus ? $state->value : (string) $state))
                            ->color(fn ($state) => match ($state instanceof KycStatus ? $state->value : $state) {
                                'approved'   => 'success',
                                'pending'    => 'warning',
                                'rejected'   => 'danger',
                                'unverified' => 'gray',
                                default      => 'gray',
                            }),
                        IconEntry::make('is_verified')
                            ->label('Status Terverifikasi')
                            ->boolean(),
                        TextEntry::make('sanction.objection_streak')
                            ->label('Streak Keberatan (Objection)')
                            ->default(0),
                        TextEntry::make('sanction.blocked_until')
                            ->label('Diblokir Hingga')
                            ->dateTime('d M Y H:i')
                            ->placeholder('Tidak diblokir'),
                        ImageEntry::make('kyc_document_url')
                            ->label('Dokumen KTP / Legalitas KYC')
                            ->disk(fn (User $record) => str_starts_with((string) $record->kyc_document_url, 'http') ? null : config('filesystems.default'))
                            ->height(320)
                            ->columnSpanFull(),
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
                TextColumn::make('name')
                    ->label('Nama')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('phone')
                    ->label('No. HP')
                    ->searchable()
                    ->copyable(),
                TextColumn::make('role')
                    ->label('Role')
                    ->badge()
                    ->formatStateUsing(fn ($state) => strtoupper($state instanceof UserRole ? $state->value : (string) $state))
                    ->color(fn ($state) => match ($state instanceof UserRole ? $state->value : $state) {
                        'warga' => 'info',
                        'mitra' => 'success',
                        default => 'gray',
                    }),
                TextColumn::make('kyc_status')
                    ->label('Status KYC')
                    ->badge()
                    ->formatStateUsing(fn ($state) => strtoupper($state instanceof KycStatus ? $state->value : (string) $state))
                    ->color(fn ($state) => match ($state instanceof KycStatus ? $state->value : $state) {
                        'approved'   => 'success',
                        'pending'    => 'warning',
                        'rejected'   => 'danger',
                        'unverified' => 'gray',
                        default      => 'gray',
                    })
                    ->sortable(),
                IconColumn::make('is_verified')
                    ->label('Verified')
                    ->boolean()
                    ->sortable(),
                TextColumn::make('wallet_balance')
                    ->label('Saldo')
                    ->money('IDR')
                    ->sortable(),
                TextColumn::make('sanction.blocked_until')
                    ->label('Status Blokir')
                    ->dateTime('d M Y H:i')
                    ->badge()
                    ->color('danger')
                    ->placeholder('Aktif'),
                TextColumn::make('created_at')
                    ->label('Terdaftar')
                    ->dateTime('d M Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('kyc_status')
                    ->label('Filter Status KYC')
                    ->options([
                        KycStatus::PENDING->value    => 'Pending Review',
                        KycStatus::APPROVED->value   => 'Approved',
                        KycStatus::REJECTED->value   => 'Rejected',
                        KycStatus::UNVERIFIED->value => 'Unverified',
                    ]),
                SelectFilter::make('role')
                    ->label('Filter Role')
                    ->options([
                        UserRole::WARGA->value => 'Warga',
                        UserRole::MITRA->value => 'Mitra',
                    ]),
                TernaryFilter::make('is_verified')
                    ->label('Status Terverifikasi'),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    EditAction::make(),

                    Action::make('approve_kyc')
                        ->label('Approve / ACC Akun')
                        ->icon(Heroicon::OutlinedCheckCircle)
                        ->color('success')
                        ->visible(fn (User $record): bool => $record->kyc_status !== KycStatus::APPROVED || ! $record->is_verified)
                        ->modalHeading(fn (User $record) => "Setujui Verifikasi: {$record->name}")
                        ->modalDescription(function (User $record): HtmlString {
                            if (! $record->kyc_document_url) {
                                return new HtmlString('<p class="text-sm text-amber-600">Pengguna ini belum mengunggah dokumen KYC (normal jika role Warga). Pastikan identitas valid sebelum menyetujui.</p>');
                            }

                            $url = str_starts_with($record->kyc_document_url, 'http')
                                ? $record->kyc_document_url
                                : Storage::disk(config('filesystems.default'))->url($record->kyc_document_url);

                            return new HtmlString(
                                '<div class="space-y-2">'
                                . '<p class="text-sm text-gray-500">Periksa dokumen KTP berikut sebelum menyetujui:</p>'
                                . '<img src="' . e($url) . '" alt="Dokumen KYC" class="max-h-72 rounded-lg border object-contain mx-auto" />'
                                . '</div>'
                            );
                        })
                        ->modalSubmitActionLabel('Ya, Setujui & Aktifkan Akun')
                        ->action(function (User $record): void {
                            DB::transaction(function () use ($record): void {
                                $locked = User::whereKey($record->id)->lockForUpdate()->firstOrFail();

                                $before = [
                                    'role'        => $locked->role instanceof \BackedEnum ? $locked->role->value : $locked->role,
                                    'kyc_status'  => $locked->kyc_status?->value,
                                    'is_verified' => $locked->is_verified,
                                ];

                                $locked->kyc_status  = KycStatus::APPROVED;
                                $locked->is_verified = true;

                                if ($locked->role === UserRole::WARGA && !empty($locked->kyc_document_url)) {
                                    $locked->role = UserRole::MITRA;
                                }

                                $locked->save();

                                AdminAuditLog::record(
                                    action: 'user.kyc_approved',
                                    subject: $locked,
                                    before: $before,
                                    after: [
                                        'role'        => $locked->role instanceof \BackedEnum ? $locked->role->value : $locked->role,
                                        'kyc_status'  => KycStatus::APPROVED->value,
                                        'is_verified' => true,
                                    ]
                                );

                                $finalRole = $locked->role instanceof \BackedEnum
                                    ? $locked->role->value
                                    : (string) $locked->role;

                                $roleLabel = $finalRole === UserRole::MITRA->value ? 'Mitra Pengepul' : 'Warga';

                                DB::afterCommit(function () use ($locked, $finalRole, $roleLabel): void {
                                    SendPushNotificationJob::dispatch(
                                        userId: $locked->id,
                                        title: 'Akun Berhasil Diverifikasi',
                                        body: "Selamat {$locked->name}, akun {$roleLabel} Anda telah dikonfirmasi Admin dan siap bertransaksi.",
                                        data: [
                                            'type'    => 'account_verified',
                                            'user_id' => (string) $locked->id,
                                            'role'    => $finalRole,
                                            'screen'  => 'Home',
                                        ]
                                    );
                                });
                            });

                            Notification::make()
                                ->title('Akun Berhasil Di-ACC')
                                ->body("Akun {$record->name} kini berstatus Approved & Verified.")
                                ->success()
                                ->send();
                        }),

                    Action::make('reject_kyc')
                        ->label('Tolak KYC')
                        ->icon(Heroicon::OutlinedXCircle)
                        ->color('danger')
                        ->visible(fn (User $record): bool => $record->kyc_status === KycStatus::PENDING)
                        ->schema([
                            Textarea::make('reason')
                                ->label('Alasan Penolakan')
                                ->placeholder('Contoh: Foto KTP buram / tidak terbaca, silakan unggah ulang.')
                                ->required()
                                ->maxLength(500),
                        ])
                        ->modalSubmitActionLabel('Tolak Dokumen KYC')
                        ->action(function (User $record, array $data): void {
                            DB::transaction(function () use ($record, $data): void {
                                $locked = User::whereKey($record->id)->lockForUpdate()->firstOrFail();

                                $before = [
                                    'kyc_status'  => $locked->kyc_status?->value,
                                    'is_verified' => $locked->is_verified,
                                ];

                                $locked->kyc_status  = KycStatus::REJECTED;
                                $locked->is_verified = false;
                                $locked->save();

                                AdminAuditLog::record(
                                    action: 'user.kyc_rejected',
                                    subject: $locked,
                                    before: $before,
                                    after: [
                                        'kyc_status'  => KycStatus::REJECTED->value,
                                        'is_verified' => false,
                                        'reason'      => $data['reason'],
                                    ]
                                );

                                $roleValue = $locked->role instanceof \BackedEnum
                                    ? $locked->role->value
                                    : (string) $locked->role;

                                DB::afterCommit(function () use ($locked, $roleValue, $data): void {
                                    SendPushNotificationJob::dispatch(
                                        userId: $locked->id,
                                        title: 'Pengajuan Verifikasi Ditolak',
                                        body: "Maaf {$locked->name}, pengajuan verifikasi Anda ditolak. Alasan: {$data['reason']}",
                                        data: [
                                            'type'    => 'account_rejected',
                                            'user_id' => (string) $locked->id,
                                            'role'    => $roleValue,
                                            'reason'  => (string) $data['reason'],
                                            'screen'  => 'Profile',
                                        ]
                                    );
                                });
                            });

                            Notification::make()
                                ->title('KYC Ditolak')
                                ->body("Pengajuan KYC {$record->name} telah ditolak dan dicatat di audit log.")
                                ->warning()
                                ->send();
                        }),

                    Action::make('manage_sanction')
                        ->label('Kelola Sanksi / Blokir')
                        ->icon(Heroicon::OutlinedShieldExclamation)
                        ->color('warning')
                        ->fillForm(fn (User $record): array => [
                            'objection_streak' => $record->sanction?->objection_streak ?? 0,
                            'blocked_until'    => $record->sanction?->blocked_until,
                        ])
                        ->schema([
                            TextInput::make('objection_streak')
                                ->label('Jumlah Streak Keberatan')
                                ->numeric()
                                ->minValue(0)
                                ->required(),
                            DateTimePicker::make('blocked_until')
                                ->label('Blokir Transaksi Hingga')
                                ->helperText('Kosongkan untuk mencabut pemblokiran akun.')
                                ->native(false),
                        ])
                        ->action(function (User $record, array $data): void {
                            DB::transaction(function () use ($record, $data): void {
                                $existing = $record->sanction;
                                $before = $existing ? [
                                    'objection_streak' => $existing->objection_streak,
                                    'blocked_until'    => $existing->blocked_until?->toIso8601String(),
                                ] : null;

                                $sanction = $record->sanction()->updateOrCreate(
                                    ['user_id' => $record->id],
                                    [
                                        'objection_streak' => (int) $data['objection_streak'],
                                        'blocked_until'    => $data['blocked_until'],
                                    ]
                                );

                                AdminAuditLog::record(
                                    action: 'user.sanction_updated',
                                    subject: $record,
                                    before: $before,
                                    after: [
                                        'objection_streak' => $sanction->objection_streak,
                                        'blocked_until'    => $sanction->blocked_until?->toIso8601String(),
                                    ]
                                );
                            });

                            Notification::make()
                                ->title('Sanksi Pengguna Diperbarui')
                                ->success()
                                ->send();
                        }),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index'  => Pages\ListUsers::route('/'),
            'create' => Pages\CreateUser::route('/create'),
            'view'   => Pages\ViewUser::route('/{record}'),
            'edit'   => Pages\EditUser::route('/{record}/edit'),
        ];
    }
}