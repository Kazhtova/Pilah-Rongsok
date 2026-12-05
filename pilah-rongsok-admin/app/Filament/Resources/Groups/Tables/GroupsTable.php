<?php

namespace App\Filament\Resources\Groups\Tables;

use App\Enums\KycStatus;
use App\Models\AdminAuditLog;
use App\Models\Group;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;

class GroupsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')
                    ->label('ID')
                    ->sortable(),
                TextColumn::make('name')
                    ->label('Nama Kelompok')
                    ->searchable()
                    ->sortable()
                    ->description(fn (Group $record): string => strtoupper(str_replace('_', ' ', (string) $record->institution_type))),
                TextColumn::make('leader.name')
                    ->label('Ketua (Leader)')
                    ->searchable()
                    ->description(fn (Group $record): ?string => $record->leader?->phone),
                TextColumn::make('members_count')
                    ->label('Anggota')
                    ->counts('members')
                    ->badge()
                    ->color('info'),
                TextColumn::make('kyc_status')
                    ->label('Status SK')
                    ->badge()
                    ->formatStateUsing(fn ($state) => strtoupper((string) $state))
                    ->color(fn ($state) => match ((string) $state) {
                        'approved' => 'success',
                        'pending'  => 'warning',
                        'rejected' => 'danger',
                        default    => 'gray',
                    })
                    ->sortable(),
                IconColumn::make('is_verified')
                    ->label('Verified')
                    ->boolean()
                    ->sortable(),
                TextColumn::make('wallet_balance')
                    ->label('Saldo Kelompok')
                    ->money('IDR')
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('Dibentuk')
                    ->dateTime('d M Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('kyc_status')
                    ->label('Status Verifikasi')
                    ->options([
                        KycStatus::PENDING->value    => 'Pending Review',
                        KycStatus::APPROVED->value   => 'Approved',
                        KycStatus::REJECTED->value   => 'Rejected',
                        KycStatus::UNVERIFIED->value => 'Unverified',
                    ]),
                TernaryFilter::make('is_verified')
                    ->label('Status Terverifikasi'),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    EditAction::make(),

                    Action::make('approve_group')
                        ->label('Approve / ACC Kelompok')
                        ->icon(Heroicon::OutlinedCheckCircle)
                        ->color('success')
                        ->visible(fn (Group $record): bool => $record->kyc_status !== KycStatus::APPROVED->value || ! $record->is_verified)
                        ->modalHeading(fn (Group $record) => "Setujui Kelompok: {$record->name}")
                        ->modalDescription(function (Group $record): HtmlString {
                            if (! $record->kyc_document_url) {
                                return new HtmlString('<p class="text-sm text-amber-600">Kelompok ini belum mengunggah dokumen SK / Legalitas.</p>');
                            }

                            $url = str_starts_with($record->kyc_document_url, 'http')
                                ? $record->kyc_document_url
                                : Storage::disk(config('filesystems.default'))->url($record->kyc_document_url);

                            return new HtmlString(
                                '<div class="space-y-2">'
                                . '<p class="text-sm text-gray-500">Periksa dokumen SK / Legalitas kelompok sebelum menyetujui:</p>'
                                . '<img src="' . e($url) . '" alt="Dokumen SK Kelompok" class="max-h-72 rounded-lg border object-contain mx-auto" />'
                                . '</div>'
                            );
                        })
                        ->modalSubmitActionLabel('Ya, Setujui & Aktifkan Kelompok')
                        ->action(function (Group $record): void {
                            DB::transaction(function () use ($record): void {
                                $locked = Group::whereKey($record->id)->lockForUpdate()->firstOrFail();

                                $before = [
                                    'kyc_status'  => $locked->kyc_status,
                                    'is_verified' => $locked->is_verified,
                                ];

                                $locked->kyc_status           = KycStatus::APPROVED->value;
                                $locked->is_verified          = true;
                                $locked->kyc_rejection_reason = null;
                                $locked->save();

                                AdminAuditLog::record(
                                    action: 'group.kyc_approved',
                                    subject: $locked,
                                    before: $before,
                                    after: [
                                        'kyc_status'  => KycStatus::APPROVED->value,
                                        'is_verified' => true,
                                    ]
                                );
                            });

                            Notification::make()
                                ->title('Kelompok Berhasil Di-ACC')
                                ->body("Kelompok {$record->name} kini aktif untuk menjalankan seluruh skema transaksi.")
                                ->success()
                                ->send();
                        }),

                    Action::make('reject_group')
                        ->label('Tolak Legalitas')
                        ->icon(Heroicon::OutlinedXCircle)
                        ->color('danger')
                        ->visible(fn (Group $record): bool => $record->kyc_status === KycStatus::PENDING->value)
                        ->schema([
                            Textarea::make('reason')
                                ->label('Alasan Penolakan')
                                ->placeholder('Contoh: Surat keterangan RT/RW belum bertanda tangan atau foto buram.')
                                ->required()
                                ->maxLength(500),
                        ])
                        ->modalSubmitActionLabel('Tolak Dokumen Kelompok')
                        ->action(function (Group $record, array $data): void {
                            DB::transaction(function () use ($record, $data): void {
                                $locked = Group::whereKey($record->id)->lockForUpdate()->firstOrFail();

                                $before = [
                                    'kyc_status'  => $locked->kyc_status,
                                    'is_verified' => $locked->is_verified,
                                ];

                                $locked->kyc_status           = KycStatus::REJECTED->value;
                                $locked->is_verified          = false;
                                $locked->kyc_rejection_reason = $data['reason'];
                                $locked->save();

                                AdminAuditLog::record(
                                    action: 'group.kyc_rejected',
                                    subject: $locked,
                                    before: $before,
                                    after: [
                                        'kyc_status'  => KycStatus::REJECTED->value,
                                        'is_verified' => false,
                                        'reason'      => $data['reason'],
                                    ]
                                );
                            });

                            Notification::make()
                                ->title('Legalitas Kelompok Ditolak')
                                ->body("Pengajuan kelompok {$record->name} telah ditolak.")
                                ->warning()
                                ->send();
                        }),
                ]),
            ]);
    }
}