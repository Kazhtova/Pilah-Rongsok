<?php

namespace App\Filament\Resources\Admins;

use App\Enums\AdminRole;
use App\Filament\Resources\Admins\Pages;
use App\Models\Admin;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class AdminResource extends Resource
{
    protected static ?string $model = Admin::class;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static string|\UnitEnum|null $navigationGroup = 'Sistem & Keamanan';

    protected static ?string $navigationLabel = 'Manajemen Admin';

    protected static ?string $modelLabel = 'Akun Admin';

    protected static ?int $navigationSort = 1;

    private const SUPER_ADMIN_EMAIL = 'admin@pilahrongsok.my.id';
    private const OPERATOR_EMAIL    = 'support@pilahrongsok.my.id';
    private const DEFAULT_OP_PASS   = 'password12345';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Kredensial & Hak Akses Admin')
                    ->schema([
                        // 1. Dropdown Peran Admin diletakkan paling atas agar menjadi pemicu form lainnya
                        Select::make('admin_role')
                            ->label('Peran Admin')
                            ->options(function (string $operation): array {
                                $options = [
                                    AdminRole::OPERATOR->value => 'Operator (Verifikasi KYC & Operasional)',
                                ];

                                // Sembunyikan opsi Super Admin saat Create jika sudah ada Super Admin terdaftar
                                $superAdminExists = Admin::where('admin_role', AdminRole::SUPER_ADMIN->value)->exists();
                                if ($operation === 'edit' || !$superAdminExists) {
                                    $options = [
                                        AdminRole::SUPER_ADMIN->value => 'Super Admin (Akses Penuh & Keuangan)',
                                    ] + $options;
                                }

                                return $options;
                            })
                            ->required()
                            ->live()
                            ->afterStateUpdated(function (?string $state, string $operation, Set $set): void {
                                if ($operation !== 'create') {
                                    return;
                                }

                                if ($state === AdminRole::OPERATOR->value) {
                                    $set('email', self::OPERATOR_EMAIL);
                                    $set('password', self::DEFAULT_OP_PASS);
                                } elseif ($state === AdminRole::SUPER_ADMIN->value) {
                                    $set('email', self::SUPER_ADMIN_EMAIL);
                                    $set('password', null);
                                } else {
                                    $set('email', null);
                                    $set('password', null);
                                }
                            })
                            ->disabled(fn (?Admin $record): bool => $record !== null && $record->id === auth('admin')->id())
                            ->dehydrated(fn (?Admin $record): bool => $record === null || $record->id !== auth('admin')->id())
                            ->columnSpanFull(),

                        // 2. Kolom di bawah ini otomatis muncul setelah Peran Admin dipilih (atau saat mode Edit)
                        TextInput::make('name')
                            ->label('Nama Lengkap / Username Login')
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true)
                            ->validationMessages([
                                'unique' => 'Nama admin/operator ini sudah terdaftar. Gunakan nama yang unik.',
                            ])
                            ->visible(fn (Get $get, string $operation): bool => $operation === 'edit' || filled($get('admin_role'))),

                        TextInput::make('email')
                            ->label('Email Login')
                            ->email()
                            ->required()
                            ->readOnly(fn (Get $get): bool => filled($get('admin_role')))
                            ->helperText(fn (Get $get): ?string => $get('admin_role') === AdminRole::OPERATOR->value
                                ? 'Email operator dikunci otomatis ke support@pilahrongsok.my.id.'
                                : null)
                            ->visible(fn (Get $get, string $operation): bool => $operation === 'edit' || filled($get('admin_role'))),

                        TextInput::make('password')
                            ->label('Password')
                            ->password()
                            ->revealable()
                            ->dehydrated(fn (?string $state): bool => filled($state))
                            ->required(fn (string $operation): bool => $operation === 'create')
                            ->helperText(fn (string $operation, Get $get): string => $operation === 'create' && $get('admin_role') === AdminRole::OPERATOR->value
                                ? 'Terisi otomatis dengan password12345 (klik ikon mata untuk melihat atau ubah jika perlu).'
                                : 'Kosongkan saat edit jika tidak ingin mengubah password.')
                            ->visible(fn (Get $get, string $operation): bool => $operation === 'edit' || filled($get('admin_role'))),

                        Toggle::make('is_active')
                            ->label('Status Akun Aktif')
                            ->default(true)
                            ->disabled(fn (?Admin $record): bool => $record !== null && $record->id === auth('admin')->id())
                            ->dehydrated(fn (?Admin $record): bool => $record === null || $record->id !== auth('admin')->id())
                            ->helperText('Nonaktifkan untuk mencabut akses login admin ini.')
                            ->visible(fn (Get $get, string $operation): bool => $operation === 'edit' || filled($get('admin_role'))),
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
                    ->label('Nama Admin')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('email')
                    ->label('Email')
                    ->searchable()
                    ->copyable(),
                TextColumn::make('admin_role')
                    ->label('Role')
                    ->badge()
                    ->formatStateUsing(fn ($state) => strtoupper(str_replace('_', ' ', $state instanceof BackedEnum ? (string) $state->value : (string) $state)))
                    ->color(fn ($state) => ($state instanceof BackedEnum ? $state->value : $state) === AdminRole::SUPER_ADMIN->value ? 'danger' : 'info')
                    ->sortable(),
                IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean()
                    ->sortable(),
                TextColumn::make('last_login_at')
                    ->label('Login Terakhir')
                    ->dateTime('d M Y H:i')
                    ->placeholder('-')
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('Dibuat')
                    ->dateTime('d M Y')
                    ->sortable(),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index'  => Pages\ListAdmins::route('/'),
            'create' => Pages\CreateAdmin::route('/create'),
            'edit'   => Pages\EditAdmin::route('/{record}/edit'),
        ];
    }
}