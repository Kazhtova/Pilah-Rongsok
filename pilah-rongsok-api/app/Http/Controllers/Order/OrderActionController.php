<?php

namespace App\Http\Controllers\Order;

use App\Enums\OrderStatus;
use App\Enums\TransactionType;
use App\Events\MitraLocationUpdated;
use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Order;
use App\Models\Transaction;
use App\Models\User;
use App\Services\SanctionService;
use App\Services\WalletService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class OrderActionController extends Controller
{
    protected WalletService $walletService;

    public function __construct(WalletService $walletService)
    {
        $this->walletService = $walletService;
    }

    /**
     * FR-F1: Pihak Pengambil (Taker / Anggota Kelompok Pengambil) memasukkan / memperbarui berat aktual di lokasi
     */
    public function inputWeight(Request $request, $orderId)
    {
        $orderId = (int) $orderId;

        $request->validate([
            'actual_weight'      => 'required|numeric|min:0.1',
            'weighing_photo_url' => 'required|string|max:500',
        ]);

        $order = Order::where('id', $orderId)
            ->where('status', OrderStatus::ACCEPTED->value)
            ->firstOrFail();

        $this->ensureCanActAsTaker($order, $request->user());

        $oldPhotoUrlToDelete = null;

        try {
            $updatedOrder = DB::transaction(function () use ($request, $orderId, &$oldPhotoUrlToDelete) {
                $lockedOrder = Order::where('id', $orderId)
                    ->where('status', OrderStatus::ACCEPTED->value)
                    ->lockForUpdate()
                    ->firstOrFail();

                $isReweigh = !is_null($lockedOrder->actual_weight);

                if (
                    $isReweigh &&
                    !empty($lockedOrder->weighing_photo_url) &&
                    $lockedOrder->weighing_photo_url !== $request->weighing_photo_url
                ) {
                    $oldPhotoUrlToDelete = $lockedOrder->weighing_photo_url;
                }

                $orderType = is_object($lockedOrder->order_type)
                    ? $lockedOrder->order_type->value
                    : $lockedOrder->order_type;

                if ($orderType === 'jual_beli') {
                    $totalPrice               = $request->actual_weight * $lockedOrder->price_per_kg_snapshot;
                    $lockedOrder->total_price = floor($totalPrice);
                } elseif ($orderType === 'hibah') {
                    $lockedOrder->total_price = 0;
                }

                $lockedOrder->actual_weight      = $request->actual_weight;
                $lockedOrder->weighed_at         = now();
                $lockedOrder->weighing_photo_url = $request->weighing_photo_url;
                $lockedOrder->save();

                return $lockedOrder;
            });

            // Hapus file foto timbangan lama dari storage jika diganti foto baru saat timbang ulang
            if ($oldPhotoUrlToDelete) {
                $this->deleteOldWeighingPhoto($oldPhotoUrlToDelete);
            }

            $freshOrder = Order::with(['taker:id,name,phone', 'takerGroup:id,name', 'creatorGroup:id,name'])
                ->find($updatedOrder->id);
            $freshOrder?->makeHidden(['pickup_location']);

            return response()->json([
                'message' => 'Berat aktual berhasil disimpan. Menunggu persetujuan pembuat pesanan.',
                'data'    => $freshOrder,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'message' => 'Gagal menyimpan berat aktual.',
                'error'   => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * FR-F4: Pembatalan Zero Penalty Berbukti oleh Pengambil (Taker / Anggota Kelompok Pengambil)
     */
    public function cancelOrder(Request $request, $orderId)
    {
        $orderId = (int) $orderId;

        $request->validate([
            'cancel_reason_code' => 'required|string|max:100',
            'cancel_reason'      => 'required|string|max:255',
            'cancel_proof_url'   => 'required|string|max:500',
        ]);

        $order = Order::where('id', $orderId)
            ->where('status', OrderStatus::ACCEPTED->value)
            ->firstOrFail();

        $this->ensureCanActAsTaker($order, $request->user());

        try {
            DB::transaction(function () use ($request, $orderId) {
                $lockedOrder = Order::where('id', $orderId)
                    ->where('status', OrderStatus::ACCEPTED->value)
                    ->lockForUpdate()
                    ->firstOrFail();

                $actor      = User::where('id', $request->user()->id)->lockForUpdate()->firstOrFail();
                $takerGroup = $lockedOrder->taker_group_id
                    ? Group::where('id', $lockedOrder->taker_group_id)->lockForUpdate()->first()
                    : null;

                $orderType = is_object($lockedOrder->order_type) ? $lockedOrder->order_type->value : $lockedOrder->order_type;
                if (in_array($orderType, ['jual_beli', 'lelang'], true)) {
                    $heldAmount = $this->getActiveHeldEscrow($lockedOrder->id);

                    if ($heldAmount > 0) {
                        $this->walletService->releaseEscrow(
                            $actor,
                            $lockedOrder,
                            $heldAmount,
                            'Refund 100% pembatalan pesanan #' . $lockedOrder->id,
                            $takerGroup
                        );
                    }
                }

                $lockedOrder->status             = OrderStatus::CANCELED->value;
                $lockedOrder->canceled_by        = $actor->id;
                $lockedOrder->cancel_reason_code = $request->cancel_reason_code;
                $lockedOrder->cancel_reason      = $request->cancel_reason;
                $lockedOrder->cancel_proof_url   = $request->cancel_proof_url;
                $lockedOrder->save();
            });

            return response()->json(['message' => 'Pesanan berhasil dibatalkan tanpa denda (Zero Penalty).']);
        } catch (Exception $e) {
            return response()->json(['message' => 'Gagal membatalkan', 'error' => $e->getMessage()], 400);
        }
    }

    /**
     * Update Lokasi Pengambil secara real-time
     */
    public function updateLocation(Request $request, $orderId)
    {
        $orderId = (int) $orderId;

        $request->validate([
            'latitude'  => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
        ]);

        $order = Order::where('id', $orderId)
            ->where('status', OrderStatus::ACCEPTED->value)
            ->firstOrFail();

        $this->ensureCanActAsTaker($order, $request->user());

        broadcast(new MitraLocationUpdated($orderId, $request->latitude, $request->longitude));

        return response()->json(['message' => 'Lokasi dipancarkan']);
    }

    /**
     * FR-F2 & FR-F3: Pembuat (Creator / Anggota Kelompok Pembuat) Menyetujui Harga & Settle DB Transaction
     */
    public function approveAndSettle(Request $request, $orderId, SanctionService $sanctionService)
    {
        $orderCheck = Order::where('id', (int) $orderId)
            ->where('status', OrderStatus::ACCEPTED->value)
            ->firstOrFail();

        $this->ensureCanActAsCreator($orderCheck, $request->user());

        try {
            DB::transaction(function () use ($request, $orderId, $sanctionService) {
                $order = Order::where('id', (int) $orderId)
                    ->where('status', OrderStatus::ACCEPTED->value)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (is_null($order->actual_weight)) {
                    throw new Exception("Pihak pengambil belum memasukkan berat aktual.");
                }

                // Cegah Deadlock: Lock User ID dari terkecil ke terbesar
                $userIds = array_values(array_unique(array_filter([
                    $order->creator_id,
                    $order->taker_id,
                    $request->user()->id,
                ])));
                sort($userIds);

                $lockedUsers = User::whereIn('id', $userIds)->lockForUpdate()->get()->keyBy('id');
                $creator     = $lockedUsers[$order->creator_id];
                $taker       = $lockedUsers[$order->taker_id];
                $actor       = $lockedUsers[$request->user()->id];

                // Cegah Deadlock: Lock Group ID (jika ada) dari terkecil ke terbesar
                $groupIds = array_values(array_unique(array_filter([
                    $order->creator_group_id,
                    $order->taker_group_id,
                ])));
                sort($groupIds);

                $lockedGroups = !empty($groupIds)
                    ? Group::whereIn('id', $groupIds)->lockForUpdate()->get()->keyBy('id')
                    : collect();

                $creatorGroup = $order->creator_group_id ? $lockedGroups->get($order->creator_group_id) : null;
                $takerGroup   = $order->taker_group_id ? $lockedGroups->get($order->taker_group_id) : null;

                $orderType = is_object($order->order_type) ? $order->order_type->value : $order->order_type;

                if ($orderType === 'jual_beli') {
                    $holdAmount = $this->getActiveHeldEscrow($order->id);
                    $totalPrice = (float) $order->total_price;

                    if ($totalPrice <= $holdAmount) {
                        $this->walletService->releaseEscrow(
                            $creatorGroup ? $actor : $creator,
                            $order,
                            $totalPrice,
                            'Pembayaran rongsok #' . $order->id,
                            $creatorGroup
                        );

                        $sisa = round($holdAmount - $totalPrice, 2);
                        if ($sisa > 0) {
                            $this->walletService->releaseEscrow(
                                $taker,
                                $order,
                                $sisa,
                                'Kembalian escrow #' . $order->id,
                                $takerGroup
                            );
                        }
                    } else {
                        $selisih = round($totalPrice - $holdAmount, 2);
                        $this->walletService->holdEscrow(
                            $takerGroup ? $actor : $taker,
                            $order,
                            $selisih,
                            'Tambahan escrow untuk selisih berat #' . $order->id,
                            $takerGroup
                        );
                        $this->walletService->releaseEscrow(
                            $creatorGroup ? $actor : $creator,
                            $order,
                            $totalPrice,
                            'Pembayaran rongsok (penyesuaian berat) #' . $order->id,
                            $creatorGroup
                        );
                    }
                } elseif ($orderType === 'lelang') {
                    $payoutAmount = (float) $order->total_price > 0
                        ? (float) $order->total_price
                        : $this->getActiveHeldEscrow($order->id);

                    if ($payoutAmount > 0) {
                        $this->walletService->releaseEscrow(
                            $creatorGroup ? $actor : $creator,
                            $order,
                            $payoutAmount,
                            'Pembayaran hasil lelang #' . $order->id,
                            $creatorGroup
                        );
                    }
                }

                $order->status = OrderStatus::COMPLETED->value;
                $order->save();

                if (!$creatorGroup) {
                    $sanctionService->resetObjection($creator);
                }
            });

            return response()->json(['message' => 'Transaksi berhasil disetujui!']);
        } catch (Exception $e) {
            return response()->json(['message' => 'Gagal menyetujui transaksi.', 'error' => $e->getMessage()], 400);
        }
    }

    /**
     * FR-F10: Keberatan Pembuat (Creator / Anggota Kelompok Pembuat) (Zero Penalty untuk Pengambil)
     */
    public function objection(Request $request, $id, SanctionService $sanctionService)
    {
        $request->validate([
            'cancel_reason_code' => 'required|in:seller_objection_weight,seller_objection_goods,seller_objection_other',
            'cancel_reason'      => 'required|string|max:255',
        ]);

        $orderCheck = Order::where('id', (int) $id)
            ->where('status', OrderStatus::ACCEPTED->value)
            ->firstOrFail();

        $this->ensureCanActAsCreator($orderCheck, $request->user());

        try {
            DB::transaction(function () use ($id, $request, $sanctionService) {
                $order = Order::where('id', (int) $id)
                    ->where('status', OrderStatus::ACCEPTED->value)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (is_null($order->actual_weight)) {
                    throw new Exception('Pesanan belum ditimbang atau status tidak valid.');
                }

                $orderType = is_object($order->order_type) ? $order->order_type->value : $order->order_type;
                if (in_array($orderType, ['jual_beli', 'lelang'], true) && ($order->taker_id || $order->taker_group_id)) {
                    $taker      = $order->taker_id ? User::where('id', $order->taker_id)->lockForUpdate()->first() : null;
                    $takerGroup = $order->taker_group_id ? Group::where('id', $order->taker_group_id)->lockForUpdate()->first() : null;
                    $heldAmount = $this->getActiveHeldEscrow($order->id);

                    if ($heldAmount > 0 && ($taker || $takerGroup)) {
                        $this->walletService->releaseEscrow(
                            $taker ?? $request->user(),
                            $order,
                            $heldAmount,
                            'Refund 100% (Keberatan Pembuat) #' . $order->id,
                            $takerGroup
                        );
                    }
                }

                $order->update([
                    'status'             => OrderStatus::CANCELED->value,
                    'canceled_by'        => $request->user()->id,
                    'cancel_reason_code' => $request->cancel_reason_code,
                    'cancel_reason'      => $request->cancel_reason,
                ]);

                if (empty($order->creator_group_id)) {
                    $sanctionService->recordObjection($request->user());
                }
            });

            return response()->json(['message' => 'Transaksi dibatalkan via keberatan.']);
        } catch (Exception $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }
    }

    /**
     * Validasi apakah user berhak bertindak sebagai Pembuat Pesanan (personal atau anggota kelompok pembuat)
     */
    private function ensureCanActAsCreator(Order $order, User $user): void
    {
        if ($order->creator_group_id) {
            $isMember = GroupMember::where('group_id', $order->creator_group_id)
                ->where('user_id', $user->id)
                ->exists();

            if (!$isMember) {
                abort(403, 'Anda bukan anggota kelompok pembuat pesanan ini.');
            }

            return;
        }

        if ((int) $order->creator_id !== (int) $user->id) {
            abort(403, 'Anda tidak berhak melakukan aksi pada pesanan milik pengguna lain.');
        }
    }

    /**
     * Validasi apakah user berhak bertindak sebagai Pengambil Pesanan (Mitra personal atau anggota kelompok pengambil)
     */
    private function ensureCanActAsTaker(Order $order, User $user): void
    {
        if ($order->taker_group_id) {
            $isMember = GroupMember::where('group_id', $order->taker_group_id)
                ->where('user_id', $user->id)
                ->exists();

            if (!$isMember) {
                abort(403, 'Anda bukan anggota kelompok pengambil pesanan ini.');
            }

            return;
        }

        if ((int) $order->taker_id !== (int) $user->id) {
            abort(403, 'Anda tidak berhak melakukan aksi pengambil pada pesanan ini.');
        }
    }

    private function deleteOldWeighingPhoto(string $photoUrl): void
        {
            try {
                $parsedPath = parse_url($photoUrl, PHP_URL_PATH) ?: $photoUrl;
                $relativePath = ltrim(preg_replace('#^/storage/#', '', $parsedPath), '/');
    
                if ($relativePath !== '' && str_starts_with($relativePath, 'weighings/')) {
                    Storage::delete($relativePath);
                }
            } catch (\Throwable $e) {
                // Abaikan jika file lama sudah tidak ada di storage
            }
        }

    /**
     * Menghitung sisa dana escrow yang benar-benar masih tertahan (Total Hold - Total Release)
     */
    private function getActiveHeldEscrow(int $orderId): float
    {
        $totalHold = abs((float) Transaction::where('order_id', $orderId)
            ->where('type', TransactionType::ESCROW_HOLD->value)
            ->sum('amount'));

        $totalRelease = abs((float) Transaction::where('order_id', $orderId)
            ->where('type', TransactionType::ESCROW_RELEASE->value)
            ->sum('amount'));

        return max(0.0, round($totalHold - $totalRelease, 2));
    }
}