<?php

namespace App\Http\Controllers\Auction;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\TransactionType;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auction\UpdateAuctionRequest;
use App\Jobs\CloseAuctionJob;
use App\Models\Bid;
use App\Models\Category;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Order;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AuctionService;
use App\Services\GroupContextService;
use App\Services\SanctionService;
use App\Services\WalletService;
use Exception;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AuctionController extends Controller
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

        if ($group === null && $sanctionService->isBlocked($request->user())) {
            return response()->json([
                'message' => 'Anda sedang dalam jeda Kartu Kuning dan tidak dapat membuka lelang baru hingga ' . $request->user()->sanction->blocked_until->format('Y-m-d H:i'),
            ], 403);
        }

        $validated = $request->validate([
            'category_id'          => 'required|exists:categories,id',
            'estimated_weight'     => 'required|numeric|min:5',
            'photo_url'            => 'required|string|max:500',
            'photos'               => 'nullable|array|max:3',
            'photos.*'             => 'string|max:500',
            'latitude'             => 'required|numeric|between:-90,90',
            'longitude'            => 'required|numeric|between:-180,180',
            'address_notes'        => 'nullable|string|max:255',
            'base_price'           => 'required|numeric|min:1000',
            'duration_hours'       => ['required', 'integer', Rule::in([3, 6, 9, 12])],
            'anti_sniping_enabled' => 'nullable|boolean',
            'group_id'             => 'nullable|integer|exists:groups,id',
        ], [
            'duration_hours.in' => 'Durasi lelang wajib dipilih dari opsi yang tersedia: 3, 6, 9, atau 12 jam.',
        ]);

        $category           = Category::findOrFail($validated['category_id']);
        $lat                = (float) $validated['latitude'];
        $lng                = (float) $validated['longitude'];
        $endsAt             = now()->addHours((int) $validated['duration_hours']);
        $antiSnipingEnabled = (bool) ($validated['anti_sniping_enabled'] ?? false);

        $photos = !empty($validated['photos'])
            ? array_values(array_slice($validated['photos'], 0, 3))
            : [$validated['photo_url']];

        $order = Order::create([
            'creator_id'            => $request->user()->id,
            'creator_group_id'      => $group?->id,
            'category_id'           => $category->id,
            'order_type'            => OrderType::LELANG->value,
            'status'                => OrderStatus::BIDDING_ACTIVE->value,
            'estimated_weight'      => $validated['estimated_weight'],
            'price_per_kg_snapshot' => $category->price_per_kg,
            'photo_url'             => $photos[0],
            'photos'                => $photos,
            'address_notes'         => $validated['address_notes'] ?? null,
            'pickup_location'       => DB::raw("ST_SetSRID(ST_MakePoint({$lng}, {$lat}), 4326)"),
            'base_price'            => $validated['base_price'],
            'bid_increment'         => 5000,
            'auction_ends_at'       => $endsAt,
            'anti_sniping_enabled'  => $antiSnipingEnabled,
        ]);

        CloseAuctionJob::dispatch($order->id)->delay($endsAt);

        $freshOrder = Order::with(['category', 'creatorGroup:id,name'])
            ->select('*')
            ->selectRaw('ST_AsGeoJSON(pickup_location)::json as pickup_location_geojson')
            ->find($order->id);
        $freshOrder->makeHidden(['pickup_location']);

        return response()->json([
            'message' => 'Lelang berhasil dibuka hingga ' . $endsAt->format('Y-m-d H:i:s'),
            'data'    => $freshOrder,
        ], 201);
    }

    public function show(Request $request, $orderId)
        {
            $order = Order::with([
                    'category',
                    'creator:id,name,phone',
                    'creatorGroup:id,name',
                    'taker:id,name,phone',
                    'takerGroup:id,name',
                    'bids' => fn ($q) => $q
                        ->with(['taker:id,name,role', 'group:id,name'])
                        ->orderByDesc('bid_amount')
                        ->orderBy('id'),
                ])
                ->where('order_type', OrderType::LELANG->value)
                ->select('*')
                ->selectRaw('ST_Y(pickup_location::geometry) as latitude')
                ->selectRaw('ST_X(pickup_location::geometry) as longitude')
                ->selectRaw('ST_AsGeoJSON(pickup_location)::json as pickup_location_geojson')
                ->withCount('bids')
                ->withMax('bids as highest_bid', 'bid_amount')
                ->findOrFail((int) $orderId);
    
            $order->makeHidden(['pickup_location']);
    
            if (empty($order->photos) && !empty($order->photo_url)) {
                $order->photos = [$order->photo_url];
            }
    
            $isCreator   = $this->canManageCreatorAuction($order, $request->user());
            $statusValue = is_object($order->status) ? $order->status->value : $order->status;
            $hasNoBids   = (int) $order->bids_count === 0;
            $canModify   = $isCreator && $statusValue === OrderStatus::BIDDING_ACTIVE->value && $hasNoBids;
    
            return response()->json([
                'message' => 'Berhasil mengambil detail lelang.',
                'data'    => $order,
                'meta'    => [
                    'can_edit'               => $canModify,
                    'can_delete'             => $canModify,
                    'can_cancel_with_refund' => $isCreator && $statusValue === OrderStatus::BIDDING_ACTIVE->value && !$hasNoBids,
                ],
            ]);
        }   

    public function update(UpdateAuctionRequest $request, $orderId)
    {
        $validated     = $request->validated();
        $rescheduleEnd = null;

        try {
            $updatedOrder = DB::transaction(function () use ($request, $orderId, $validated, &$rescheduleEnd) {
                $lockedOrder = Order::where('id', (int) $orderId)
                    ->where('order_type', OrderType::LELANG->value)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (!$this->canManageCreatorAuction($lockedOrder, $request->user())) {
                    throw new AuthorizationException('Anda tidak berhak mengubah lelang ini.');
                }

                $statusValue = is_object($lockedOrder->status) ? $lockedOrder->status->value : $lockedOrder->status;
                if ($statusValue !== OrderStatus::BIDDING_ACTIVE->value) {
                    throw new AuthorizationException('Lelang sudah tidak aktif sehingga tidak dapat diubah.');
                }

                $bidsCount = Bid::where('order_id', $lockedOrder->id)->count();
                if ($bidsCount > 0) {
                    throw new AuthorizationException('Lelang tidak dapat diubah karena sudah ada penawaran masuk dari mitra/kelompok.');
                }

                if (array_key_exists('category_id', $validated)) {
                    $category = Category::findOrFail($validated['category_id']);
                    $lockedOrder->category_id           = $category->id;
                    $lockedOrder->price_per_kg_snapshot = $category->price_per_kg;
                }

                if (array_key_exists('estimated_weight', $validated)) {
                    $lockedOrder->estimated_weight = $validated['estimated_weight'];
                }

                if (array_key_exists('base_price', $validated)) {
                    $lockedOrder->base_price = $validated['base_price'];
                }

                if (array_key_exists('duration_hours', $validated)) {
                    $rescheduleEnd                = now()->addHours((int) $validated['duration_hours']);
                    $lockedOrder->auction_ends_at = $rescheduleEnd;
                }

                if (array_key_exists('anti_sniping_enabled', $validated)) {
                    $lockedOrder->anti_sniping_enabled = (bool) $validated['anti_sniping_enabled'];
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

            if ($rescheduleEnd) {
                CloseAuctionJob::dispatch($updatedOrder->id)->delay($rescheduleEnd);
            }

            $freshOrder = Order::with(['category', 'creatorGroup:id,name'])
                ->select('*')
                ->selectRaw('ST_AsGeoJSON(pickup_location)::json as pickup_location_geojson')
                ->find($updatedOrder->id);
            $freshOrder->makeHidden(['pickup_location']);

            return response()->json([
                'message' => 'Detail lelang berhasil diperbarui.',
                'data'    => $freshOrder,
            ]);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (Exception $e) {
            return response()->json(['message' => 'Gagal memperbarui lelang.', 'error' => $e->getMessage()], 400);
        }
    }

    public function destroy(Request $request, $orderId)
    {
        try {
            DB::transaction(function () use ($request, $orderId) {
                $lockedOrder = Order::where('id', (int) $orderId)
                    ->where('order_type', OrderType::LELANG->value)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (!$this->canManageCreatorAuction($lockedOrder, $request->user())) {
                    throw new AuthorizationException('Anda tidak berhak menghapus lelang ini.');
                }

                $statusValue = is_object($lockedOrder->status) ? $lockedOrder->status->value : $lockedOrder->status;
                if ($statusValue !== OrderStatus::BIDDING_ACTIVE->value) {
                    throw new AuthorizationException('Lelang sudah tidak aktif sehingga tidak dapat dihapus.');
                }

                $bidsCount = Bid::where('order_id', $lockedOrder->id)->count();
                if ($bidsCount > 0) {
                    throw new AuthorizationException('Lelang sudah memiliki penawaran masuk. Gunakan fitur pembatalan lelang resmi agar saldo escrow penawar tertinggi dikembalikan.');
                }

                $lockedOrder->delete();
            });

            return response()->json([
                'message' => 'Lelang berhasil dihapus tanpa penalti karena belum ada penawaran masuk.',
            ]);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (Exception $e) {
            return response()->json(['message' => 'Gagal menghapus lelang.', 'error' => $e->getMessage()], 400);
        }
    }

    public function cancelAuction(Request $request, $orderId, WalletService $walletService, SanctionService $sanctionService)
    {
        $validated = $request->validate([
            'cancel_reason' => 'required|string|max:255',
        ]);

        try {
            DB::transaction(function () use ($request, $orderId, $validated, $walletService, $sanctionService) {
                $lockedOrder = Order::where('id', (int) $orderId)
                    ->where('order_type', OrderType::LELANG->value)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (!$this->canManageCreatorAuction($lockedOrder, $request->user())) {
                    throw new AuthorizationException('Anda tidak berhak membatalkan lelang ini.');
                }

                $statusValue = is_object($lockedOrder->status) ? $lockedOrder->status->value : $lockedOrder->status;
                if ($statusValue !== OrderStatus::BIDDING_ACTIVE->value) {
                    throw new Exception('Lelang tidak dalam status aktif untuk dibatalkan.');
                }

                $highestBid = Bid::where('order_id', $lockedOrder->id)
                    ->orderByDesc('bid_amount')
                    ->orderBy('id')
                    ->first();

                if ($highestBid) {
                    $highestBidder      = User::where('id', $highestBid->taker_id)->lockForUpdate()->first();
                    $highestBidderGroup = $highestBid->group_id
                        ? Group::where('id', $highestBid->group_id)->lockForUpdate()->first()
                        : null;

                    $holdQuery = Transaction::where('order_id', $lockedOrder->id)
                        ->where('type', TransactionType::ESCROW_HOLD->value);
                    $relQuery  = Transaction::where('order_id', $lockedOrder->id)
                        ->where('type', TransactionType::ESCROW_RELEASE->value);

                    if ($highestBidderGroup) {
                        $holdQuery->where('group_id', $highestBidderGroup->id);
                        $relQuery->where('group_id', $highestBidderGroup->id);
                    } else {
                        $holdQuery->where('user_id', $highestBid->taker_id)->whereNull('group_id');
                        $relQuery->where('user_id', $highestBid->taker_id)->whereNull('group_id');
                    }

                    $heldAmount = max(0.0, round(abs((float) $holdQuery->sum('amount')) - abs((float) $relQuery->sum('amount')), 2));

                    if ($heldAmount > 0 && $highestBidder) {
                        $walletService->releaseEscrow(
                            $highestBidder,
                            $lockedOrder,
                            $heldAmount,
                            'Refund 100% pembatalan lelang oleh pembuat #' . $lockedOrder->id,
                            $highestBidderGroup
                        );
                    }

                    if (method_exists($sanctionService, 'recordViolation')) {
                        $sanctionService->recordViolation($request->user(), 'auction_canceled_with_bids');
                    } elseif (method_exists($sanctionService, 'applySanction')) {
                        $sanctionService->applySanction($request->user(), 'auction_canceled_with_bids');
                    }
                }

                $lockedOrder->status             = OrderStatus::CANCELED->value;
                $lockedOrder->canceled_by        = $request->user()->id;
                $lockedOrder->cancel_reason_code = 'creator_canceled_auction';
                $lockedOrder->cancel_reason      = $validated['cancel_reason'];
                $lockedOrder->save();
            });

            return response()->json([
                'message' => 'Lelang berhasil dibatalkan. Saldo escrow penawar tertinggi telah dikembalikan 100%.',
            ]);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (Exception $e) {
            return response()->json(['message' => 'Gagal membatalkan lelang.', 'error' => $e->getMessage()], 400);
        }
    }

    public function closeAuction(Request $request, $orderId, AuctionService $auctionService)
    {
        try {
            $order = Order::where('id', (int) $orderId)
                ->where('order_type', OrderType::LELANG->value)
                ->firstOrFail();

            $winningBid = Bid::where('order_id', $order->id)
                ->orderByDesc('bid_amount')
                ->orderBy('id')
                ->first();

            $userId       = (int) $request->user()->id;
            $isCreator    = $this->canManageCreatorAuction($order, $request->user());
            $isWinner     = $winningBid && (
                $winningBid->group_id
                    ? GroupMember::where('group_id', $winningBid->group_id)->where('user_id', $userId)->exists()
                    : $userId === (int) $winningBid->taker_id
            );
            $isEarlyClose = $order->auction_ends_at && now()->lt($order->auction_ends_at);

            if ($isEarlyClose && !$isCreator) {
                return response()->json([
                    'message' => 'Lelang belum berakhir. Hanya pembuat lelang yang dapat memilih pemenang lebih awal.',
                ], 403);
            }

            if (!$isCreator && !$isWinner) {
                return response()->json(['message' => 'Anda tidak berhak menutup lelang ini.'], 403);
            }

            $result = $auctionService->closeExpiredAuction((int) $orderId, $isEarlyClose);

            $detailOrder = Order::with(['creator:id,name,phone', 'creatorGroup:id,name', 'taker:id,name,phone', 'takerGroup:id,name', 'category'])
                ->select('*')
                ->when($result['won'], fn ($q) => $q->selectRaw('ST_AsGeoJSON(pickup_location)::json as pickup_location_geojson'))
                ->find($result['order_id']);

            $detailOrder->makeHidden(['pickup_location']);

            return response()->json([
                'message' => $result['won']
                    ? ($isEarlyClose
                        ? 'Lelang ditutup lebih awal oleh pembuat! Penawar tertinggi telah ditetapkan sebagai pemenang.'
                        : 'Lelang ditutup! Pemenang telah ditetapkan dan siap melakukan penjemputan.')
                    : 'Lelang ditutup tanpa penawar.',
                'data'    => $detailOrder,
            ]);
        } catch (Exception $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }
    }

    public function history(Request $request)
    {
        $userId = $request->user()->id;
        $group  = $this->groupContext->resolveGroup($request, requireVerified: false);

        $orders = Order::with(['category', 'creator:id,name', 'creatorGroup:id,name', 'taker:id,name', 'takerGroup:id,name'])
            ->where('order_type', OrderType::LELANG->value)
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
                'base_price',
                'total_price',
                'auction_ends_at',
                'anti_sniping_enabled',
                'photo_url',
                'photos',
                'created_at',
            ])
            ->orderBy('created_at', 'desc')
            ->paginate(20);

        return response()->json([
            'message' => 'Berhasil mengambil riwayat lelang',
            'data'    => $orders,
        ]);
    }

    public function availableAuctions(Request $request)
    {
        $group = $this->groupContext->resolveGroup($request, requireVerified: true);

        if ($group === null && $request->user()->role === UserRole::WARGA) {
            return response()->json([
                'message' => 'Akses bursa lelang hanya tersedia untuk Mitra atau Kelompok yang sudah diverifikasi.',
            ], 403);
        }

        $orders = Order::with(['creator:id,name', 'creatorGroup:id,name', 'category'])
            ->withMax('bids as highest_bid', 'bid_amount')
            ->where('order_type', OrderType::LELANG->value)
            ->where('status', OrderStatus::BIDDING_ACTIVE->value)
            ->when(
                $group !== null,
                fn ($q) => $q->where(fn ($sub) => $sub->whereNull('creator_group_id')->orWhere('creator_group_id', '!=', $group->id)),
                fn ($q) => $q->where('creator_id', '!=', $request->user()->id)
            )
            ->where('auction_ends_at', '>', now())
            ->select([
                'id',
                'creator_id',
                'creator_group_id',
                'category_id',
                'order_type',
                'status',
                'estimated_weight',
                'base_price',
                'bid_increment',
                'auction_ends_at',
                'anti_sniping_enabled',
                'photo_url',
                'photos',
                'created_at',
            ])
            ->orderBy('auction_ends_at', 'asc')
            ->paginate(20);

        return response()->json([
            'message' => 'Berhasil mengambil daftar lelang aktif',
            'data'    => $orders,
        ]);
    }

    private function canManageCreatorAuction(Order $order, User $user): bool
    {
        if ($order->creator_group_id) {
            return GroupMember::where('group_id', $order->creator_group_id)
                ->where('user_id', $user->id)
                ->exists();
        }

        return (int) $order->creator_id === (int) $user->id;
    }
}