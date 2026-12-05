<?php

namespace App\Http\Controllers\Order;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Order;
use App\Models\User;
use App\Services\WalletService;
use App\Services\GroupContextService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrderPoolController extends Controller
{
    protected WalletService $walletService;
        protected GroupContextService $groupContext;
    
        public function __construct(WalletService $walletService, GroupContextService $groupContext)
        {
            $this->walletService = $walletService;
            $this->groupContext  = $groupContext;
        }

    /**
     * Menampilkan Bursa Pesanan (Order Pool) dalam radius terdekat.
     * Warga: Hanya menampilkan tipe HIBAH dengan radius maksimal 2.000 meter (2 km).
     * Mitra / Kelompok: Menampilkan semua tipe pesanan dengan radius hingga 10 km.
     */
    public function index(Request $request)
        {
            $request->validate([
                'latitude'  => 'required|numeric|between:-90,90',
                'longitude' => 'required|numeric|between:-180,180',
                'radius'    => 'nullable|numeric|min:100|max:500000',
                'global'    => 'nullable|boolean',
                'group_id'  => 'nullable|integer|exists:groups,id',
            ]);
    
            $user     = $request->user();
            $group    = $this->groupContext->resolveGroup($request, requireVerified: true);
            $isWarga  = $group === null && $user->role === UserRole::WARGA;
            $isGlobal = !$isWarga && $request->boolean('global');
    
            $lat = (float) $request->latitude;
            $lng = (float) $request->longitude;
    
            $radius = $isWarga
                ? min((float) ($request->radius ?? 10000), 10000)
                : (float) ($request->radius ?? 10000);
    
            $pointGeography = "ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography";
    
            $orders = Order::with(['creator:id,name,phone', 'creatorGroup:id,name', 'category'])
                ->where('status', OrderStatus::PENDING->value)
                ->whereNull('taker_id')
                ->whereNull('taker_group_id')
                ->when(
                    $group !== null,
                    fn ($q) => $q->where(fn ($sub) => $sub->whereNull('creator_group_id')->orWhere('creator_group_id', '!=', $group->id)),
                    fn ($q) => $q->where('creator_id', '!=', $user->id)
                )
                ->when($isWarga, fn ($q) => $q->where('order_type', OrderType::HIBAH->value))
                ->when(!$isGlobal, fn ($q) => $q->whereRaw("ST_DWithin(pickup_location::geography, {$pointGeography}, ?)", [$lng, $lat, $radius]))
                ->select([
                    'id',
                    'creator_id',
                    'creator_group_id',
                    'category_id',
                    'order_type',
                    'status',
                    'estimated_weight',
                    'price_per_kg_snapshot',
                    'photo_url',
                    'photos',
                    'address_notes',
                    'created_at',
                ])
                ->selectRaw("ROUND(ST_Distance(pickup_location::geography, {$pointGeography})::numeric, 2) as distance_meters", [$lng, $lat])
                ->orderBy('distance_meters', 'asc')
                ->paginate(100);
    
            // Pastikan setiap item memiliki array photos dan photo_url yang konsisten
            $orders->getCollection()->transform(function ($order) {
                $photos = is_array($order->photos) ? array_values(array_filter($order->photos)) : [];
                if (empty($photos) && !empty($order->photo_url)) {
                    $photos = [$order->photo_url];
                }
                $order->photos = $photos;
                if (empty($order->photo_url) && !empty($photos)) {
                    $order->photo_url = $photos[0];
                }
                return $order;
            });
    
            return response()->json([
                'message' => 'Berhasil mengambil bursa pesanan',
                'data'    => $orders,
            ]);
        }
    /**
     * Menerima Pesanan (Atomic Acceptance & Escrow Hold / Zero Escrow untuk Hibah)
     */
    public function accept(Request $request, $orderId)
        {
            $request->validate([
                'group_id'  => 'nullable|integer|exists:groups,id',
                'latitude'  => 'nullable|numeric|between:-90,90',
                'longitude' => 'nullable|numeric|between:-180,180',
            ]);
    
            $user    = $request->user();
            $group   = $this->groupContext->resolveGroup($request, requireVerified: true);
            $isWarga = $group === null && $user->role === UserRole::WARGA;
    
            // Jika Warga personal yang mengambil, wajib mengirimkan koordinat posisinya untuk validasi jarak 2 km
            if ($isWarga) {
                $request->validate([
                    'latitude'  => 'required|numeric|between:-90,90',
                    'longitude' => 'required|numeric|between:-180,180',
                ]);
            }
    
            $orderCheck = Order::findOrFail($orderId);
    
            // Panggil Policy dengan menyertakan $group agar izin kelompok tervalidasi
            $this->authorize('accept', [$orderCheck, $group]);
    
            try {
                $acceptedOrder = DB::transaction(function () use ($request, $orderId, $user, $group, $isWarga) {
                    // 1. Kunci baris User (Taker) dan Group (jika ada) untuk mencegah race condition kuota & saldo
                    $taker       = User::where('id', $user->id)
                        ->lockForUpdate()
                        ->firstOrFail();
                    $lockedGroup = $group
                        ? \App\Models\Group::where('id', $group->id)->lockForUpdate()->firstOrFail()
                        : null;
    
                    // 2. Kunci baris Pesanan (Pessimistic Locking)
                    $order = Order::where('id', $orderId)
                        ->where('status', OrderStatus::PENDING->value)
                        ->lockForUpdate()
                        ->first();
    
                    if (!$order) {
                        throw new Exception("Pesanan sudah diambil pengguna lain atau telah dibatalkan.");
                    }
    
                    // 3. Validasi Jarak Maksimal 2 KM khusus untuk Warga personal secara presisi di database
                    if ($isWarga) {
                        $lat = (float) $request->latitude;
                        $lng = (float) $request->longitude;
                        $pointGeography = "ST_SetSRID(ST_MakePoint({$lng}, {$lat}), 4326)::geography";
    
                        $isWithinRadius = Order::where('id', $order->id)
                            ->whereRaw("ST_DWithin(pickup_location::geography, {$pointGeography}, 10000)")
                            ->exists();
    
                        if (!$isWithinRadius) {
                            throw new Exception("Lokasi Anda berada lebih dari 2 km dari titik penjemputan hibah.");
                        }
                    }
    
                    // 4. Cek batas kuota pesanan aktif berjalan berdasarkan konteks (Warga 1, Mitra/Kelompok 3)
                    $maxActiveOrders   = $isWarga ? 1 : 3;
                    $activeOrdersQuery = Order::whereIn('status', [OrderStatus::ACCEPTED->value, OrderStatus::ESCROW_LOCKED->value]);
    
                    if ($lockedGroup !== null) {
                        $activeOrdersQuery->where('taker_group_id', $lockedGroup->id);
                    } else {
                        $activeOrdersQuery->where('taker_id', $taker->id)->whereNull('taker_group_id');
                    }
    
                    if ($activeOrdersQuery->count() >= $maxActiveOrders) {
                        $roleLabel = $isWarga ? 'Warga' : ($lockedGroup ? 'Kelompok' : 'Mitra');
                        throw new Exception("Batas maksimal {$maxActiveOrders} pesanan berjalan untuk {$roleLabel} telah tercapai.");
                    }
    
                    // 5. Tahan Dana Escrow (Hanya untuk skema Jual Beli, Hibah bernilai 0 / Zero Escrow)
                    $orderType = is_object($order->order_type) ? $order->order_type->value : $order->order_type;
    
                    if ($orderType === OrderType::JUAL_BELI->value) {
                        $pricePerKg = $order->price_per_kg_snapshot;
                        if (is_null($pricePerKg)) {
                            $category                     = Category::findOrFail($order->category_id);
                            $pricePerKg                   = $category->price_per_kg;
                            $order->price_per_kg_snapshot = $pricePerKg;
                        }
    
                        $estimatedTotal = (float) $order->estimated_weight * (float) $pricePerKg;
                        $holdAmount     = ceil($estimatedTotal * 1.2);
    
                        $this->walletService->holdEscrow(
                            $taker,
                            $order,
                            $holdAmount,
                            'Escrow ditahan 120% (Estimasi: Rp ' . number_format($estimatedTotal, 0, ',', '.') . ')',
                            $lockedGroup
                        );
                    }
    
                    // 6. Update Status Order menjadi Diterima
                    $order->taker_id       = $taker->id;
                    $order->taker_group_id = $lockedGroup?->id;
                    $order->status         = OrderStatus::ACCEPTED->value;
                    $order->save();
    
                    return $order;
                });
    
                // Ambil ulang data beserta koordinat GeoJSON
                $detailOrder = Order::with(['creator:id,name,phone', 'creatorGroup:id,name', 'takerGroup:id,name', 'category'])
                    ->select('*')
                    ->selectRaw('ST_AsGeoJSON(pickup_location)::json as pickup_location_geojson')
                    ->find($acceptedOrder->id);
    
                $detailOrder->makeHidden(['pickup_location']);
    
                return response()->json([
                    'message' => 'Pesanan berhasil diambil! Silakan ikuti rute ke lokasi penjemputan.',
                    'data'    => $detailOrder,
                ]);
            } catch (Exception $e) {
                return response()->json([
                    'message' => 'Gagal menerima pesanan.',
                    'error'   => $e->getMessage(),
                ], 400);
            }
        }
}