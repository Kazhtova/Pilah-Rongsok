<?php

namespace App\Http\Controllers\Order;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\TransactionType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Order\UpdateOrderRequest;
use App\Models\Category;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Order;
use App\Models\Transaction;
use App\Models\User;
use App\Services\GroupContextService;
use App\Services\SanctionService;
use App\Services\WalletService;
use Exception;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Enum;

class OrderController extends Controller
{
    protected GroupContextService $groupContext;

    public function __construct(GroupContextService $groupContext)
    {
        $this->groupContext = $groupContext;
    }

    public function store(Request $request, SanctionService $sanctionService)
    {
        $this->authorize('create', Order::class);

        $group = $this->groupContext->resolveGroup($request, requireVerified: true);

        $validated = $request->validate([
            'order_type'       => ['required', new Enum(OrderType::class), 'in:jual_beli,hibah'],
            'category_id'      => 'required|exists:categories,id',
            'estimated_weight' => 'required|numeric|min:1',
            'photo_url'        => 'required|string|max:500',
            'photos'           => 'nullable|array|max:3',
            'photos.*'         => 'string|max:500',
            'latitude'         => 'required|numeric|between:-90,90',
            'longitude'        => 'required|numeric|between:-180,180',
            'address_notes'    => 'nullable|string|max:255',
            'group_id'         => 'nullable|integer|exists:groups,id',
        ]);

        // FR-K2: Cegah buat pesanan Jual Beli personal jika sedang Kartu Kuning (Hibah tetap diizinkan)
        if ($group === null && $validated['order_type'] !== 'hibah' && $sanctionService->isBlocked($request->user())) {
            return response()->json([
                'message' => 'Anda sedang dalam jeda Kartu Kuning dan tidak dapat membuat pesanan baru hingga ' . $request->user()->sanction->blocked_until->format('Y-m-d H:i'),
            ], 403);
        }

        $category = Category::findOrFail($validated['category_id']);
        $lat      = (float) $validated['latitude'];
        $lng      = (float) $validated['longitude'];

        $photos = !empty($validated['photos'])
            ? array_values(array_slice($validated['photos'], 0, 3))
            : [$validated['photo_url']];

        $order = Order::create([
            'creator_id'            => $request->user()->id,
            'creator_group_id'      => $group?->id,
            'category_id'           => $category->id,
            'order_type'            => $validated['order_type'],
            'status'                => OrderStatus::PENDING,
            'estimated_weight'      => $validated['estimated_weight'],
            'price_per_kg_snapshot' => $validated['order_type'] === 'jual_beli' ? $category->price_per_kg : 0,
            'photo_url'             => $photos[0],
            'photos'                => $photos,
            'address_notes'         => $validated['address_notes'] ?? null,
            'pickup_location'       => DB::raw("ST_SetSRID(ST_MakePoint({$lng}, {$lat}), 4326)"),
        ]);

        $freshOrder = Order::with(['category', 'creatorGroup:id,name'])
            ->select('*')
            ->selectRaw('ST_AsGeoJSON(pickup_location)::json as pickup_location_geojson')
            ->find($order->id);
        $freshOrder->makeHidden(['pickup_location']);

        return response()->json([
            'message' => 'Pesanan berhasil dibuat dan sedang disiarkan ke pengguna terdekat.',
            'data'    => $freshOrder,
        ], 201);
    }

    /**
     * Mengambil detail pesanan tunggal untuk kebutuhan tampilan detail maupun pengisian awal form edit.
     */
    public function show(Request $request, $orderId)
    {
        $order = Order::with(['category', 'creator:id,name,phone', 'creatorGroup:id,name', 'taker:id,name,phone', 'takerGroup:id,name'])
            ->select('*')
            ->selectRaw('ST_Y(pickup_location::geometry) as latitude')
            ->selectRaw('ST_X(pickup_location::geometry) as longitude')
            ->selectRaw('ST_AsGeoJSON(pickup_location)::json as pickup_location_geojson')
            ->findOrFail((int) $orderId);

        $order->makeHidden(['pickup_location']);

        if (empty($order->photos) && !empty($order->photo_url)) {
            $order->photos = [$order->photo_url];
        }

        $isCreator   = $this->canManageCreatorOrder($order, $request->user());
        $statusValue = is_object($order->status) ? $order->status->value : $order->status;
        $orderType   = is_object($order->order_type) ? $order->order_type->value : $order->order_type;

        $isEditableType = in_array($orderType, [OrderType::JUAL_BELI->value, OrderType::HIBAH->value], true);
        $canModify      = $isCreator
            && $isEditableType
            && $statusValue === OrderStatus::PENDING->value
            && is_null($order->taker_id)
            && is_null($order->taker_group_id);

        return response()->json([
            'message' => 'Berhasil mengambil detail pesanan.',
            'data'    => $order,
            'meta'    => [
                'can_edit'   => $canModify,
                'can_delete' => $canModify,
            ],
        ]);
    }

    /**
     * Edit pesanan jual_beli atau hibah selama status masih pending (belum di-accept).
     */
    public function update(UpdateOrderRequest $request, $orderId)
    {
        $order = Order::findOrFail((int) $orderId);

        if (!$this->canManageCreatorOrder($order, $request->user())) {
            return response()->json(['message' => 'Anda tidak berhak mengubah pesanan ini.'], 403);
        }

        if (is_null($order->creator_group_id)) {
            $this->authorize('update', $order);
        }

        $validated = $request->validated();

        try {
            $updatedOrder = DB::transaction(function () use ($order, $request, $validated) {
                $lockedOrder = Order::where('id', $order->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $statusValue = is_object($lockedOrder->status) ? $lockedOrder->status->value : $lockedOrder->status;
                if (
                    $statusValue !== OrderStatus::PENDING->value
                    || !is_null($lockedOrder->taker_id)
                    || !is_null($lockedOrder->taker_group_id)
                ) {
                    throw new AuthorizationException('Pesanan baru saja diambil oleh mitra/kelompok sehingga tidak lagi dapat diubah.');
                }

                $orderType = is_object($lockedOrder->order_type) ? $lockedOrder->order_type->value : $lockedOrder->order_type;

                if (array_key_exists('category_id', $validated)) {
                    $category = Category::findOrFail($validated['category_id']);
                    $lockedOrder->category_id           = $category->id;
                    $lockedOrder->price_per_kg_snapshot = $orderType === 'jual_beli' ? $category->price_per_kg : 0;
                }

                if (array_key_exists('estimated_weight', $validated)) {
                    $lockedOrder->estimated_weight = $validated['estimated_weight'];
                }

                $inputPhotos = $validated['photos'] ?? $request->input('photos');
                if (is_array($inputPhotos) && count($inputPhotos) > 0) {
                    $photos                 = array_values(array_slice($inputPhotos, 0, 3));
                    $lockedOrder->photos    = $photos;
                    $lockedOrder->photo_url = $photos[0];
                } elseif (array_key_exists('photo_url', $validated)) {
                    $lockedOrder->photo_url = $validated['photo_url'];
                    $lockedOrder->photos    = [$validated['photo_url']];
                }

                if (array_key_exists('address_notes', $validated)) {
                    $lockedOrder->address_notes = $validated['address_notes'];
                }

                if (isset($validated['latitude'], $validated['longitude'])) {
                    $lat = (float) $validated['latitude'];
                    $lng = (float) $validated['longitude'];
                    $lockedOrder->pickup_location = DB::raw("ST_SetSRID(ST_MakePoint({$lng}, {$lat}), 4326)");
                }

                $lockedOrder->save();

                return $lockedOrder;
            });

            $freshOrder = Order::with(['category', 'creatorGroup:id,name'])
                ->select('*')
                ->selectRaw('ST_AsGeoJSON(pickup_location)::json as pickup_location_geojson')
                ->find($updatedOrder->id);
            $freshOrder->makeHidden(['pickup_location']);

            return response()->json([
                'message' => 'Pesanan berhasil diperbarui.',
                'data'    => $freshOrder,
            ]);
        } catch (AuthorizationException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 403);
        } catch (Exception $e) {
            return response()->json([
                'message' => 'Gagal memperbarui pesanan.',
                'error'   => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Hapus pesanan jual_beli atau hibah selama status masih pending (belum di-accept).
     */
    public function destroy(Request $request, $orderId)
    {
        $order = Order::findOrFail((int) $orderId);

        if (!$this->canManageCreatorOrder($order, $request->user())) {
            return response()->json(['message' => 'Anda tidak berhak menghapus pesanan ini.'], 403);
        }

        if (is_null($order->creator_group_id)) {
            $this->authorize('delete', $order);
        }

        try {
            DB::transaction(function () use ($order) {
                $lockedOrder = Order::where('id', $order->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $statusValue = is_object($lockedOrder->status) ? $lockedOrder->status->value : $lockedOrder->status;
                if (
                    $statusValue !== OrderStatus::PENDING->value
                    || !is_null($lockedOrder->taker_id)
                    || !is_null($lockedOrder->taker_group_id)
                ) {
                    throw new AuthorizationException('Pesanan baru saja diambil oleh mitra/kelompok sehingga tidak dapat dihapus.');
                }

                $lockedOrder->delete();
            });

            return response()->json([
                'message' => 'Pesanan berhasil dihapus.',
            ]);
        } catch (AuthorizationException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 403);
        } catch (Exception $e) {
            return response()->json([
                'message' => 'Gagal menghapus pesanan.',
                'error'   => $e->getMessage(),
            ], 400);
        }
    }

    public function history(Request $request)
    {
        $userId = $request->user()->id;
        $group  = $this->groupContext->resolveGroup($request, requireVerified: false);

        $orders = Order::with(['category', 'creator:id,name', 'creatorGroup:id,name', 'taker:id,name', 'takerGroup:id,name'])
            ->when(
                $group !== null,
                fn ($q) => $q->where(fn ($sub) => $sub->where('creator_group_id', $group->id)->orWhere('taker_group_id', $group->id)),
                fn ($q) => $q->where(function ($sub) use ($userId) {
                    $sub->where(fn ($c) => $c->where('creator_id', $userId)->whereNull('creator_group_id'))
                        ->orWhere(fn ($t) => $t->where('taker_id', $userId)->whereNull('taker_group_id'));
                })
            )
            ->select([
                'id',
                'creator_id',
                'creator_group_id',
                'taker_id',
                'taker_group_id',
                'category_id',
                'order_type',
                'status',
                'estimated_weight',
                'actual_weight',
                'price_per_kg_snapshot',
                'total_price',
                'photo_url',
                'photos',
                'created_at',
            ])
            ->orderBy('created_at', 'desc')
            ->paginate(20);

        return response()->json([
            'message' => 'Berhasil mengambil riwayat pesanan',
            'data'    => $orders,
        ]);
    }

    public function cancelByCreator(Request $request, $orderId, WalletService $walletService)
    {
        $validated = $request->validate([
            'cancel_reason' => 'required|string|max:255',
        ]);

        try {
            DB::transaction(function () use ($request, $orderId, $validated, $walletService) {
                $order = Order::where('id', (int) $orderId)
                    ->whereIn('status', [OrderStatus::PENDING->value, OrderStatus::ACCEPTED->value])
                    ->lockForUpdate()
                    ->firstOrFail();

                if (!$this->canManageCreatorOrder($order, $request->user())) {
                    throw new AuthorizationException('Anda tidak berhak membatalkan pesanan ini.');
                }

                if (!is_null($order->actual_weight)) {
                    throw new Exception('Pesanan sudah ditimbang. Silakan gunakan fitur Ajukan Keberatan.');
                }

                $statusValue = is_object($order->status) ? $order->status->value : $order->status;
                $orderType   = is_object($order->order_type) ? $order->order_type->value : $order->order_type;

                // Jika sudah di-accept Taker pada transaksi berbayar (jual_beli / lelang), refund 100% sisa escrow aktif
                if ($statusValue === OrderStatus::ACCEPTED->value && in_array($orderType, ['jual_beli', 'lelang'], true) && ($order->taker_id || $order->taker_group_id)) {
                    $taker      = $order->taker_id ? User::where('id', $order->taker_id)->lockForUpdate()->first() : $request->user();
                    $takerGroup = $order->taker_group_id ? Group::where('id', $order->taker_group_id)->lockForUpdate()->first() : null;

                    $holdQuery = Transaction::where('order_id', $order->id)
                        ->where('type', TransactionType::ESCROW_HOLD->value);
                    $relQuery  = Transaction::where('order_id', $order->id)
                        ->where('type', TransactionType::ESCROW_RELEASE->value);

                    if ($takerGroup) {
                        $holdQuery->where('group_id', $takerGroup->id);
                        $relQuery->where('group_id', $takerGroup->id);
                    } else {
                        $holdQuery->where('user_id', $order->taker_id)->whereNull('group_id');
                        $relQuery->where('user_id', $order->taker_id)->whereNull('group_id');
                    }

                    $heldAmount = max(0.0, round(abs((float) $holdQuery->sum('amount')) - abs((float) $relQuery->sum('amount')), 2));

                    if ($heldAmount > 0 && ($taker || $takerGroup)) {
                        $walletService->releaseEscrow(
                            $taker ?? $request->user(),
                            $order,
                            $heldAmount,
                            'Refund 100% pembatalan oleh pembuat pesanan #' . $order->id,
                            $takerGroup
                        );
                    }
                }

                $order->status             = OrderStatus::CANCELED->value;
                $order->canceled_by        = $request->user()->id;
                $order->cancel_reason_code = 'creator_canceled';
                $order->cancel_reason      = $validated['cancel_reason'];
                $order->save();
            });

            return response()->json(['message' => 'Pesanan berhasil dibatalkan oleh pembuat pesanan.']);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (Exception $e) {
            return response()->json(['message' => 'Gagal membatalkan pesanan.', 'error' => $e->getMessage()], 400);
        }
    }

    private function canManageCreatorOrder(Order $order, User $user): bool
    {
        if ($order->creator_group_id) {
            return GroupMember::where('group_id', $order->creator_group_id)
                ->where('user_id', $user->id)
                ->exists();
        }

        return (int) $order->creator_id === (int) $user->id;
    }
}