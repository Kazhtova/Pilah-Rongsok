<?php

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Enums\TransactionType;
use App\Models\Transaction;
use App\Services\GroupContextService;
use Illuminate\Http\Request;

class WalletController extends Controller
{
    public function getBalance(Request $request, GroupContextService $groupContext)
    {
        $user  = $request->user();
        $group = $groupContext->resolveGroup($request, requireVerified: false);

        if ($group !== null) {
            $heldBalance = Transaction::where('group_id', $group->id)
                ->whereHas('order', function ($query) {
                    $query->whereIn('status', [OrderStatus::ACCEPTED, OrderStatus::ESCROW_LOCKED]);
                })
                ->where('type', TransactionType::ESCROW_HOLD)
                ->sum('amount');

            $releasedBalance = Transaction::where('group_id', $group->id)
                ->whereHas('order', function ($query) {
                    $query->whereIn('status', [OrderStatus::ACCEPTED, OrderStatus::ESCROW_LOCKED]);
                })
                ->where('type', TransactionType::ESCROW_RELEASE)
                ->sum('amount');

            $saldoTertahan = max(0, (float) $heldBalance - (float) $releasedBalance);

            return response()->json([
                'message' => 'Berhasil mengambil data dompet kelompok.',
                'data'    => [
                    'group_id'       => $group->id,
                    'group_name'     => $group->name,
                    'saldo_tersedia' => $group->wallet_balance,
                    'saldo_tertahan' => $saldoTertahan,
                    'label'          => 'Saldo Dompet Kelompok',
                ],
            ]);
        }

        $heldBalance = Transaction::where('user_id', $user->id)
            ->whereNull('group_id')
            ->whereHas('order', function ($query) {
                $query->whereIn('status', [OrderStatus::ACCEPTED, OrderStatus::ESCROW_LOCKED]);
            })
            ->where('type', TransactionType::ESCROW_HOLD)
            ->sum('amount');

        $releasedBalance = Transaction::where('user_id', $user->id)
            ->whereNull('group_id')
            ->whereHas('order', function ($query) {
                $query->whereIn('status', [OrderStatus::ACCEPTED, OrderStatus::ESCROW_LOCKED]);
            })
            ->where('type', TransactionType::ESCROW_RELEASE)
            ->sum('amount');

        $saldoTertahan = max(0, (float) $heldBalance - (float) $releasedBalance);

        return response()->json([
            'message' => 'Berhasil mengambil data dompet',
            'data'    => [
                'saldo_tersedia' => $user->wallet_balance,
                'saldo_tertahan' => $saldoTertahan,
                'label'          => 'Saldo Simulasi',
            ],
        ]);
    }

    public function getHistory(Request $request, GroupContextService $groupContext)
    {
        $group = $groupContext->resolveGroup($request, requireVerified: false);

        $query = Transaction::orderBy('created_at', 'desc');

        if ($group !== null) {
            $query->with('user:id,name')
                ->where('group_id', $group->id);
        } else {
            $query->where('user_id', $request->user()->id)
                ->whereNull('group_id');
        }

        return response()->json([
            'message' => 'Berhasil mengambil riwayat transaksi',
            'data'    => $query->paginate(20),
        ]);
    }
}