<?php

namespace App\Filament\Resources\TopupRequests;

use App\Filament\Resources\TopupRequests\Pages;
use App\Models\AdminAuditLog;
use App\Models\TopupRequest;
use App\Models\User;
use App\Models\Transaction;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TopupRequestResource extends Resource
{
    protected static ?string $model = TopupRequest::class;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static string|\UnitEnum|null $navigationGroup = 'Keuangan & Buku Besar';

    protected static ?string $navigationLabel = 'Permintaan Top-Up';

    protected static ?string $modelLabel = 'Permintaan Top-Up';

    protected static ?int $navigationSort = 1;

    // public static function getNavigationBadge(): ?string
    // {
    //     $pending = static::getModel()::where('status', 'pending')->count();

    //     return $pending > 0 ? (string) $pending : null;
    // }

    // public static function getNavigationBadgeColor(): ?string
    // {
    //     return 'warning';
    // }

    public static function canCreate(): bool
    {
        return false; // Pembuatan top-up dilakukan via aksi header "Manual Top-Up Saldo"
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
                TextColumn::make('merchant_order_id')
                    ->label('No. Invoice')
                    ->searchable()
                    ->copyable()
                    ->description(fn (TopupRequest $record): ?string => $record->duitku_reference ? "Ref: {$record->duitku_reference}" : null),
                TextColumn::make('user.name')
                    ->label('Pengguna')
                    ->searchable()
                    ->sortable()
                    ->description(fn (TopupRequest $record): ?string => $record->user?->phone),
                TextColumn::make('payment_method')
                    ->label('Metode')
                    ->badge()
                    ->color('info'),
                TextColumn::make('amount')
                    ->label('Nominal Top-Up')
                    ->money('IDR')
                    ->sortable(),
                TextColumn::make('fee')
                    ->label('Biaya Admin')
                    ->money('IDR')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (?string $state) => strtoupper((string) $state))
                    ->color(fn (?string $state) => match (strtolower((string) $state)) {
                        'paid', 'success', 'settled' => 'success',
                        'pending'                    => 'warning',
                        'expired', 'failed', 'canceled' => 'danger',
                        default                      => 'gray',
                    })
                    ->sortable(),
                TextColumn::make('paid_at')
                    ->label('Dibayar Pada')
                    ->dateTime('d M Y H:i')
                    ->placeholder('-')
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('Dibuat')
                    ->dateTime('d M Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->label('Status Pembayaran')
                    ->options([
                        'pending' => 'Pending',
                        'paid'    => 'Paid / Lunas',
                        'expired' => 'Expired',
                        'failed'  => 'Failed',
                    ]),
            ])
            ->headerActions([
                Action::make('manual_topup')
                    ->label('Manual Top-Up Saldo')
                    ->icon(Heroicon::OutlinedPlusCircle)
                    ->color('success')
                    ->visible(fn (): bool => auth('admin')->user()?->isSuperAdmin() ?? false)
                    ->modalHeading('Tambah Saldo Dompet Pengguna (Manual Super Admin)')
                    ->modalDescription('Saldo pengguna akan langsung bertambah secara atomik dan tercatat permanen di Audit Log.')
                    ->schema([
                        Select::make('user_id')
                            ->label('Pilih Pengguna (Mitra / Kelompok / Warga)')
                            ->options(fn () => User::query()
                                ->orderBy('name')
                                ->get()
                                ->mapWithKeys(fn (User $u) => [
                                    $u->id => "{$u->name} ({$u->phone}) — Saldo: Rp " . number_format((float) $u->wallet_balance, 0, ',', '.'),
                                ]))
                            ->searchable()
                            ->required(),
                        TextInput::make('amount')
                            ->label('Nominal Top-Up (Rp)')
                            ->numeric()
                            ->minValue(10000)
                            ->maxValue(100000000)
                            ->prefix('Rp')
                            ->required(),
                        Textarea::make('notes')
                            ->label('Catatan / Keterangan Top-Up')
                            ->placeholder('Contoh: Setoran tunai / transfer manual untuk operasional Mitra.')
                            ->required()
                            ->maxLength(255),
                    ])
                    ->modalSubmitActionLabel('Proses Top-Up Sekarang')
                    ->action(function (array $data): void {
                                            $amount = (float) $data['amount'];
                    
                                            DB::transaction(function () use ($data, $amount): void {
                                                $user = User::whereKey($data['user_id'])->lockForUpdate()->firstOrFail();
                    
                                                $balanceBefore = (float) $user->wallet_balance;
                                                $balanceAfter  = $balanceBefore + $amount;
                    
                                                $user->wallet_balance = $balanceAfter;
                                                $user->save();
                    
                                                $invoiceId = 'TOPUP-ADM-' . now()->format('YmdHis') . '-' . strtoupper(Str::random(4));
                    
                                                $topup = TopupRequest::create([
                                                    'user_id'           => $user->id,
                                                    'merchant_order_id' => $invoiceId,
                                                    'duitku_reference'  => 'MANUAL-BY-ADMIN-' . auth('admin')->id(),
                                                    'payment_method'    => 'MANUAL_ADMIN',
                                                    'amount'            => $amount,
                                                    'fee'               => 0,
                                                    'status'            => 'paid',
                                                    'paid_at'           => now(),
                                                ]);
                    
                                                Transaction::create([
                                                    'user_id'         => $user->id,
                                                    'order_id'        => null,
                                                    'type'            => 'topup',
                                                    'amount'          => $amount,
                                                    'balance_after'   => $balanceAfter,
                                                    'description'     => "Top-Up Manual Admin ({$invoiceId}): {$data['notes']}",
                                                    'idempotency_key' => 'manual-topup-' . $invoiceId,
                                                    'created_at'      => now(),
                                                ]);
                    
                                                AdminAuditLog::record(
                                                    action: 'wallet.manual_topup',
                                                    subject: $topup,
                                                    before: ['wallet_balance' => $balanceBefore],
                                                    after: [
                                                        'wallet_balance'    => $balanceAfter,
                                                        'topup_amount'      => $amount,
                                                        'merchant_order_id' => $invoiceId,
                                                        'notes'             => $data['notes'],
                                                    ]
                                                );
                                            });
                    
                                            Notification::make()
                                                ->title('Manual Top-Up Berhasil')
                                                ->body('Saldo pengguna bertambah dan mutasi tercatat di Buku Besar Transaksi.')
                                                ->success()
                                                ->send();
                                        }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTopupRequests::route('/'),
        ];
    }
}