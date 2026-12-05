<?php

namespace App\Policies;

use App\Enums\KycStatus;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\UserRole;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Order;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class OrderPolicy
{
    public function create(User $user): Response
    {
        if (!$user->is_verified) {
            return Response::deny('Akun Anda belum terverifikasi untuk membuat pesanan.', 403);
        }

        return Response::allow();
    }

    /**
     * Aturan pengambilan pesanan (accept) dan penawaran lelang (bid):
     * - Wajib terverifikasi & anti self-dealing (baik personal maupun antar-kelompok sendiri).
     * - Warga (mode personal): HANYA diizinkan mengambil pesanan bertipe HIBAH.
     * - Warga (bertindak atas nama Kelompok terverifikasi) atau Mitra: Diizinkan untuk semua skema (Jual Beli, Hibah, dan Lelang).
     */
    public function accept(User $user, Order $order, ?Group $group = null): Response
    {
        if (!$user->is_verified) {
            return Response::deny('Akun Anda belum terverifikasi.', 403);
        }

        if ($group !== null) {
            if ($user->role !== UserRole::WARGA) {
                return Response::deny('Hanya akun ber-role Warga yang dapat bertindak atas nama kelompok.', 403);
            }

            $isMember = GroupMember::where('group_id', $group->id)
                ->where('user_id', $user->id)
                ->exists();

            if (!$isMember) {
                return Response::deny('Anda bukan anggota terdaftar dari kelompok ini.', 403);
            }

            if (!$group->is_verified || $group->kyc_status !== KycStatus::APPROVED) {
                return Response::deny('Dokumen legalitas kelompok belum disetujui Admin sehingga belum dapat bertransaksi.', 403);
            }

            if ((int) $order->creator_group_id === (int) $group->id) {
                return Response::deny('Kelompok tidak dapat mengambil atau menawar pesanan milik kelompok sendiri.', 403);
            }

            return Response::allow();
        }

        if ((int) $user->id === (int) $order->creator_id && is_null($order->creator_group_id)) {
            return Response::deny('Anda tidak dapat mengambil atau menawar pesanan milik sendiri.', 403);
        }

        if (!is_null($order->creator_group_id)) {
            $isCreatorGroupMember = GroupMember::where('group_id', $order->creator_group_id)
                ->where('user_id', $user->id)
                ->exists();

            if ($isCreatorGroupMember) {
                return Response::deny('Anda tidak dapat mengambil atau menawar pesanan yang dibuat oleh kelompok Anda sendiri.', 403);
            }
        }

        $orderType = is_object($order->order_type) ? $order->order_type->value : $order->order_type;

        if ($user->role === UserRole::WARGA) {
            if ($orderType !== OrderType::HIBAH->value) {
                return Response::deny(
                    'Akun Warga hanya dapat mengambil pesanan Hibah. Upgrade akun menjadi Mitra atau gunakan Kelompok terverifikasi untuk membeli atau menawar lelang.',
                    403
                );
            }

            return Response::allow();
        }

        if ($user->role === UserRole::MITRA) {
            return Response::allow();
        }

        return Response::deny('Role akun Anda tidak memiliki izin untuk mengambil pesanan atau menawar lelang.', 403);
    }

    public function interact(User $user, Order $order): Response
    {
        if ($order->creator_group_id) {
            $isMember = GroupMember::where('group_id', $order->creator_group_id)
                ->where('user_id', $user->id)
                ->exists();

            return $isMember
                ? Response::allow()
                : Response::deny('Anda bukan anggota kelompok pembuat pesanan ini.', 403);
        }

        return (int) $user->id === (int) $order->creator_id
            ? Response::allow()
            : Response::deny('Anda tidak memiliki akses ke pesanan ini.', 403);
    }

    public function weigh(User $user, Order $order): Response
    {
        if ($order->taker_group_id) {
            $isMember = GroupMember::where('group_id', $order->taker_group_id)
                ->where('user_id', $user->id)
                ->exists();

            return $isMember
                ? Response::allow()
                : Response::deny('Anda bukan anggota kelompok pengambil pesanan ini.', 403);
        }

        return (int) $user->id === (int) $order->taker_id
            ? Response::allow()
            : Response::deny('Hanya pengambil pesanan yang dapat melakukan tindakan ini.', 403);
    }

    /**
     * Pembuat (personal atau anggota kelompok pembuat) dapat mengedit order jual_beli atau hibah selama status masih pending.
     */
    public function update(User $user, Order $order): Response
    {
        if ($order->creator_group_id) {
            $isMember = GroupMember::where('group_id', $order->creator_group_id)
                ->where('user_id', $user->id)
                ->exists();

            if (!$isMember) {
                return Response::deny('Anda bukan anggota kelompok pembuat pesanan ini.', 403);
            }
        } elseif ((int) $user->id !== (int) $order->creator_id) {
            return Response::deny('Anda tidak berhak mengubah pesanan milik pengguna lain.', 403);
        }

        $orderType = is_object($order->order_type) ? $order->order_type->value : $order->order_type;
        if (!in_array($orderType, [OrderType::JUAL_BELI->value, OrderType::HIBAH->value], true)) {
            return Response::deny('Perubahan melalui endpoint ini hanya berlaku untuk pesanan jual beli dan hibah.', 403);
        }

        $status = is_object($order->status) ? $order->status->value : $order->status;
        if ($status !== OrderStatus::PENDING->value || !is_null($order->taker_id) || !is_null($order->taker_group_id)) {
            return Response::deny('Pesanan tidak dapat diubah karena sudah diambil oleh mitra/kelompok atau sedang diproses.', 403);
        }

        return Response::allow();
    }

    /**
     * Pembuat (personal atau anggota kelompok pembuat) dapat menghapus order jual_beli atau hibah selama status masih pending.
     */
    public function delete(User $user, Order $order): Response
    {
        if ($order->creator_group_id) {
            $isMember = GroupMember::where('group_id', $order->creator_group_id)
                ->where('user_id', $user->id)
                ->exists();

            if (!$isMember) {
                return Response::deny('Anda bukan anggota kelompok pembuat pesanan ini.', 403);
            }
        } elseif ((int) $user->id !== (int) $order->creator_id) {
            return Response::deny('Anda tidak berhak menghapus pesanan milik pengguna lain.', 403);
        }

        $orderType = is_object($order->order_type) ? $order->order_type->value : $order->order_type;
        if (!in_array($orderType, [OrderType::JUAL_BELI->value, OrderType::HIBAH->value], true)) {
            return Response::deny('Penghapusan melalui endpoint ini hanya berlaku untuk pesanan jual beli dan hibah.', 403);
        }

        $status = is_object($order->status) ? $order->status->value : $order->status;
        if ($status !== OrderStatus::PENDING->value || !is_null($order->taker_id) || !is_null($order->taker_group_id)) {
            return Response::deny('Pesanan tidak dapat dihapus karena sudah diambil oleh mitra/kelompok atau sedang diproses.', 403);
        }

        return Response::allow();
    }
}