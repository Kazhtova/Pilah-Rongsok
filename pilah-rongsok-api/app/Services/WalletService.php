<?php

namespace App\Services;

use App\Enums\TransactionType;
use App\Models\Group;
use App\Models\Order;
use App\Models\Transaction;
use App\Models\User;
use Exception;
use Illuminate\Support\Facades\DB;

class WalletService
{
    public function topup(User $user, float $amount, string $description = 'Topup Saldo Simulasi', ?Group $group = null)
    {
        if ($amount <= 0) {
            throw new Exception("Nominal top-up harus lebih besar dari 0.");
        }

        return DB::transaction(function () use ($user, $amount, $description, $group) {
            $formattedAmt = number_format($amount, 2, '.', '');

            if ($group !== null) {
                $lockedGroup                 = Group::where('id', $group->id)->lockForUpdate()->firstOrFail();
                $lockedGroup->wallet_balance = bcadd((string) $lockedGroup->wallet_balance, $formattedAmt, 2);
                $lockedGroup->save();

                return Transaction::create([
                    'user_id'       => $user->id,
                    'group_id'      => $lockedGroup->id,
                    'type'          => TransactionType::TOPUP,
                    'amount'        => $amount,
                    'balance_after' => $lockedGroup->wallet_balance,
                    'description'   => $description,
                ]);
            }

            $lockedUser                 = User::where('id', $user->id)->lockForUpdate()->firstOrFail();
            $lockedUser->wallet_balance = bcadd((string) $lockedUser->wallet_balance, $formattedAmt, 2);
            $lockedUser->save();

            return Transaction::create([
                'user_id'       => $lockedUser->id,
                'group_id'      => null,
                'type'          => TransactionType::TOPUP,
                'amount'        => $amount,
                'balance_after' => $lockedUser->wallet_balance,
                'description'   => $description,
            ]);
        });
    }

    public function holdEscrow(User $actor, Order $order, float $amount, string $description = 'Dana ditahan', ?Group $group = null)
    {
        if ($amount <= 0) {
            throw new Exception("Nominal escrow hold harus lebih besar dari 0.");
        }

        return DB::transaction(function () use ($actor, $order, $amount, $description, $group) {
            $formattedAmt = number_format($amount, 2, '.', '');

            if ($group !== null) {
                $lockedGroup = Group::where('id', $group->id)->lockForUpdate()->firstOrFail();

                if (bccomp((string) $lockedGroup->wallet_balance, $formattedAmt, 2) < 0) {
                    throw new Exception("Saldo kelompok ({$lockedGroup->name}) tidak mencukupi. Sisa saldo kelompok: Rp " . number_format((float) $lockedGroup->wallet_balance, 0, ',', '.'));
                }

                $lockedGroup->wallet_balance = bcsub((string) $lockedGroup->wallet_balance, $formattedAmt, 2);
                $lockedGroup->save();

                return Transaction::create([
                    'user_id'       => $actor->id,
                    'group_id'      => $lockedGroup->id,
                    'order_id'      => $order->id,
                    'type'          => TransactionType::ESCROW_HOLD,
                    'amount'        => $amount,
                    'balance_after' => $lockedGroup->wallet_balance,
                    'description'   => $description,
                ]);
            }

            $lockedUser = User::where('id', $actor->id)->lockForUpdate()->firstOrFail();

            if (bccomp((string) $lockedUser->wallet_balance, $formattedAmt, 2) < 0) {
                throw new Exception("Saldo tidak mencukupi. Sisa saldo: Rp " . number_format((float) $lockedUser->wallet_balance, 0, ',', '.'));
            }

            $lockedUser->wallet_balance = bcsub((string) $lockedUser->wallet_balance, $formattedAmt, 2);
            $lockedUser->save();

            return Transaction::create([
                'user_id'       => $lockedUser->id,
                'group_id'      => null,
                'order_id'      => $order->id,
                'type'          => TransactionType::ESCROW_HOLD,
                'amount'        => $amount,
                'balance_after' => $lockedUser->wallet_balance,
                'description'   => $description,
            ]);
        });
    }

    public function releaseEscrow(User $recipientActor, Order $order, float $amount, string $description = 'Dana dicairkan', ?Group $group = null)
    {
        if ($amount <= 0) {
            throw new Exception("Nominal pencairan escrow harus lebih besar dari 0.");
        }

        return DB::transaction(function () use ($recipientActor, $order, $amount, $description, $group) {
            $formattedAmt = number_format($amount, 2, '.', '');

            if ($group !== null) {
                $lockedGroup                 = Group::where('id', $group->id)->lockForUpdate()->firstOrFail();
                $lockedGroup->wallet_balance = bcadd((string) $lockedGroup->wallet_balance, $formattedAmt, 2);
                $lockedGroup->save();

                return Transaction::create([
                    'user_id'       => $recipientActor->id,
                    'group_id'      => $lockedGroup->id,
                    'order_id'      => $order->id,
                    'type'          => TransactionType::ESCROW_RELEASE,
                    'amount'        => $amount,
                    'balance_after' => $lockedGroup->wallet_balance,
                    'description'   => $description,
                ]);
            }

            $lockedUser                 = User::where('id', $recipientActor->id)->lockForUpdate()->firstOrFail();
            $lockedUser->wallet_balance = bcadd((string) $lockedUser->wallet_balance, $formattedAmt, 2);
            $lockedUser->save();

            return Transaction::create([
                'user_id'       => $lockedUser->id,
                'group_id'      => null,
                'order_id'      => $order->id,
                'type'          => TransactionType::ESCROW_RELEASE,
                'amount'        => $amount,
                'balance_after' => $lockedUser->wallet_balance,
                'description'   => $description,
            ]);
        });
    }
}