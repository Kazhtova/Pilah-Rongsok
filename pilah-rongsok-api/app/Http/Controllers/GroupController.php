<?php

namespace App\Http\Controllers;

use App\Enums\GroupMemberRole;
use App\Enums\KycStatus;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Order;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class GroupController extends Controller
{
    private const MAX_CREATED_GROUPS = 3;
    private const MAX_JOINED_GROUPS = 10;

    /**
     * GET /api/groups
     * Menampilkan daftar kelompok yang diikuti oleh Warga (baik sebagai leader maupun member).
     */
    public function index(Request $request)
    {
        $user = $request->user();

        if ($user->role !== UserRole::WARGA) {
            return response()->json([
                'message' => 'Fitur kelompok hanya tersedia untuk akun ber-role Warga.',
            ], 403);
        }

        $groups = Group::with([
            'leader:id,name,phone,email',
            'members' => fn ($q) => $q->where('user_id', $user->id),
        ])
            ->withCount('members')
            ->whereHas('members', fn ($q) => $q->where('user_id', $user->id))
            ->select('*')
            ->selectRaw('ST_Y(base_location::geometry) as latitude')
            ->selectRaw('ST_X(base_location::geometry) as longitude')
            ->orderByDesc('created_at')
            ->get()
            ->map(function (Group $group) {
                $membership = $group->members->first();

                $roleValue = $membership?->member_role instanceof GroupMemberRole
                    ? $membership->member_role->value
                    : (string) ($membership?->member_role ?? 'member');

                $group->unsetRelation('members');
                $group->setAttribute('my_member_role', $roleValue);
                $group->setAttribute('needs_initial_member', $group->members_count <= 1);

                return $group;
            });

        return response()->json([
            'message' => 'Berhasil mengambil daftar kelompok.',
            'data'    => $groups,
        ]);
    }

    /**
     * POST /api/groups
     * Warga membuat kelompok/institusi baru dan otomatis menjadi Leader (maksimal 3 kelompok per user).
     */
    public function store(Request $request)
    {
        $user = $request->user();

        if ($user->role !== UserRole::WARGA) {
            return response()->json([
                'message' => 'Hanya akun ber-role Warga yang dapat membentuk kelompok.',
            ], 403);
        }

        $validated = $request->validate([
            'name'             => 'required|string|max:255',
            'institution_type' => [
                'nullable',
                'string',
                'in:bank_sampah,karang_taruna,komunitas,rt_rw,pkk_dasawisma,koperasi,sekolah_kampus,masjid_tempat_ibadah,umkm_pengepul,yayasan_lsm,lainnya',
            ],
            'address_notes'    => 'required|string|max:500',
            'latitude'         => 'required|numeric|between:-90,90',
            'longitude'        => 'required|numeric|between:-180,180',
            'kyc_document'     => 'required_without:kyc_document_url|image|mimes:jpeg,png,jpg|max:2048',
            'kyc_document_url' => 'required_without:kyc_document|string|max:500',
        ]);

        $disk         = config('filesystems.default', 'public');
        $uploadedPath = null;

        if ($request->hasFile('kyc_document')) {
            $uploadedPath   = $request->file('kyc_document')->store('group-documents', $disk);
            $kycDocumentUrl = Storage::disk($disk)->url($uploadedPath);
        } else {
            $kycDocumentUrl = $validated['kyc_document_url'];
        }

        try {
            $group = DB::transaction(function () use ($user, $validated, $kycDocumentUrl) {
                $lockedUser = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

                // 1. Batas maksimal membuat kelompok (3 kelompok aktif)
                $createdGroupsCount = $lockedUser->ledGroups()->count();
                if ($createdGroupsCount >= self::MAX_CREATED_GROUPS) {
                    throw ValidationException::withMessages([
                        'group' => ['Anda telah mencapai batas maksimal pembuatan kelompok (maksimal ' . self::MAX_CREATED_GROUPS . ' kelompok).'],
                    ]);
                }

                // 2. Pastikan total keanggotaan aktif user tidak melebihi batas 10 kelompok
                $activeMembershipsCount = GroupMember::where('user_id', $lockedUser->id)
                    ->whereHas('group')
                    ->count();

                if ($activeMembershipsCount >= self::MAX_JOINED_GROUPS) {
                    throw ValidationException::withMessages([
                        'group' => ['Anda telah mencapai batas maksimal keanggotaan kelompok (maksimal ' . self::MAX_JOINED_GROUPS . ' kelompok).'],
                    ]);
                }

                $lat = (float) $validated['latitude'];
                $lng = (float) $validated['longitude'];

                $createdGroup = Group::create([
                    'leader_id'        => $lockedUser->id,
                    'name'             => $validated['name'],
                    'institution_type' => $validated['institution_type'] ?? 'karang_taruna',
                    'address_notes'    => $validated['address_notes'],
                    'kyc_document_url' => $kycDocumentUrl,
                    'kyc_status'       => KycStatus::PENDING,
                    'is_verified'      => false,
                    'wallet_balance'   => 0,
                    'base_location'    => DB::raw("ST_SetSRID(ST_MakePoint({$lng}, {$lat}), 4326)"),
                ]);

                GroupMember::create([
                    'group_id'    => $createdGroup->id,
                    'user_id'     => $lockedUser->id,
                    'member_role' => GroupMemberRole::LEADER,
                    'joined_at'   => now(),
                ]);

                return $createdGroup;
            });
        } catch (\Throwable $e) {
            if ($uploadedPath !== null && Storage::disk($disk)->exists($uploadedPath)) {
                Storage::disk($disk)->delete($uploadedPath);
            }

            throw $e;
        }

        $detailGroup = Group::with(['leader:id,name,phone,email', 'members.user:id,name,phone,email'])
            ->withCount('members')
            ->select('*')
            ->selectRaw('ST_Y(base_location::geometry) as latitude')
            ->selectRaw('ST_X(base_location::geometry) as longitude')
            ->findOrFail($group->id);

        return response()->json([
            'message' => 'Kelompok berhasil dibuat. Langkah wajib berikutnya: tambahkan minimal 1 anggota warga.',
            'data'    => $detailGroup,
            'meta'    => [
                'my_member_role'       => GroupMemberRole::LEADER->value,
                'needs_initial_member' => true,
            ],
        ], 201);
    }

    /**
     * GET /api/groups/{groupId}
     * Detail kelompok beserta seluruh daftar anggota dan flag hak akses UI.
     */
    public function show(Request $request, $groupId)
    {
        $user = $request->user();

        $group = Group::with([
            'leader:id,name,phone,email',
            'members' => fn ($q) => $q->with('user:id,name,phone,email,role')
                ->orderByRaw("CASE WHEN member_role = 'leader' THEN 0 ELSE 1 END")
                ->orderBy('joined_at'),
        ])
            ->withCount('members')
            ->select('*')
            ->selectRaw('ST_Y(base_location::geometry) as latitude')
            ->selectRaw('ST_X(base_location::geometry) as longitude')
            ->findOrFail((int) $groupId);

        $membership = $group->members->firstWhere('user_id', $user->id);

        if (!$membership) {
            return response()->json([
                'message' => 'Anda bukan anggota dari kelompok ini.',
            ], 403);
        }

        $myRole   = $membership->member_role instanceof GroupMemberRole
            ? $membership->member_role->value
            : (string) $membership->member_role;
        $isLeader = $myRole === GroupMemberRole::LEADER->value;

        return response()->json([
            'message' => 'Berhasil mengambil detail kelompok.',
            'data'    => $group,
            'meta'    => [
                'my_member_role'        => $myRole,
                'can_manage_members'    => $isLeader,
                'can_leave_group'       => !$isLeader,
                'needs_initial_member'  => $group->members_count <= 1,
                'can_transact_as_group' => (bool) $group->is_verified && $group->kyc_status === KycStatus::APPROVED,
            ],
        ]);
    }

    /**
         * PUT/PATCH /api/groups/{groupId}
         * Hanya Leader kelompok yang dapat memperbarui profil dan lokasi kelompok.
         */
        public function update(Request $request, $groupId)
        {
            $user  = $request->user();
            $group = Group::findOrFail((int) $groupId);
    
            // 1. Otorisasi ketat: hanya Leader sah yang boleh mengedit
            $this->ensureIsLeader($group, $user);
    
            // 2. Validasi input (gunakan 'sometimes' agar mendukung edit parsial maupun penuh)
            $validated = $request->validate([
                'name'             => 'sometimes|required|string|max:255',
                'institution_type' => [
                    'sometimes',
                    'required',
                    'string',
                    'in:bank_sampah,karang_taruna,komunitas,rt_rw,pkk_dasawisma,koperasi,sekolah_kampus,masjid_tempat_ibadah,umkm_pengepul,yayasan_lsm,lainnya',
                ],
                'address_notes'    => 'sometimes|required|string|max:500',
                'latitude'         => 'sometimes|required_with:longitude|numeric|between:-90,90',
                'longitude'        => 'sometimes|required_with:latitude|numeric|between:-180,180',
            ]);
    
            if (empty($validated)) {
                return response()->json([
                    'message' => 'Tidak ada perubahan data yang dikirimkan.',
                ], 422);
            }
    
            $updateData = collect($validated)
                ->only(['name', 'institution_type', 'address_notes'])
                ->toArray();
    
            // 3. Perbarui titik koordinat PostGIS jika latitude & longitude dikirim
            if (isset($validated['latitude'], $validated['longitude'])) {
                $lat = (float) $validated['latitude'];
                $lng = (float) $validated['longitude'];
                $updateData['base_location'] = DB::raw("ST_SetSRID(ST_MakePoint({$lng}, {$lat}), 4326)");
            }
    
            $group->update($updateData);
    
            // 4. Ambil ulang data lengkap dengan ekstrak koordinat latitude/longitude seperti di show()
            $updatedGroup = Group::with([
                'leader:id,name,phone,email',
                'members' => fn ($q) => $q->with('user:id,name,phone,email,role')
                    ->orderByRaw("CASE WHEN member_role = 'leader' THEN 0 ELSE 1 END")
                    ->orderBy('joined_at'),
            ])
                ->withCount('members')
                ->select('*')
                ->selectRaw('ST_Y(base_location::geometry) as latitude')
                ->selectRaw('ST_X(base_location::geometry) as longitude')
                ->findOrFail($group->id);
    
            return response()->json([
                'message' => 'Data kelompok berhasil diperbarui.',
                'data'    => $updatedGroup,
                'meta'    => [
                    'my_member_role'        => GroupMemberRole::LEADER->value,
                    'can_manage_members'    => true,
                    'can_leave_group'       => false,
                    'needs_initial_member'  => $updatedGroup->members_count <= 1,
                    'can_transact_as_group' => (bool) $updatedGroup->is_verified && $updatedGroup->kyc_status === KycStatus::APPROVED,
                ],
            ]);
        }

    /**
     * GET /api/groups/{groupId}/search-candidates?q=0812...
     * Pencarian kandidat Warga (oleh Leader) untuk ditambahkan ke dalam kelompok.
     */
    public function searchCandidateWarga(Request $request, $groupId)
    {
        $user  = $request->user();
        $group = Group::findOrFail((int) $groupId);

        $this->ensureIsLeader($group, $user);

        $validated = $request->validate([
            'q' => 'required|string|min:3|max:100',
        ]);

        $keyword = trim($validated['q']);

        $existingMemberIds = GroupMember::where('group_id', $group->id)->pluck('user_id');

        $candidates = User::where('role', UserRole::WARGA->value)
            ->whereNotIn('id', $existingMemberIds)
            ->where(function ($query) use ($keyword) {
                $query->where('phone', 'ilike', "%{$keyword}%")
                    ->orWhere('email', 'ilike', "%{$keyword}%")
                    ->orWhere('name', 'ilike', "%{$keyword}%");
            })
            ->select(['id', 'name', 'phone', 'email', 'role'])
            ->limit(15)
            ->get();

        return response()->json([
            'message' => 'Berhasil mencari kandidat anggota warga.',
            'data'    => $candidates,
        ]);
    }

    /**
     * POST /api/groups/{groupId}/members
     * Hanya Leader yang dapat menambahkan anggota ber-role Warga ke kelompok (maksimal 10 kelompok per Warga).
     */
    public function addMember(Request $request, $groupId)
    {
        $user  = $request->user();
        $group = Group::findOrFail((int) $groupId);

        $this->ensureIsLeader($group, $user);

        $validated = $request->validate([
            'user_id'    => 'required_without:identifier|exists:users,id',
            'identifier' => 'required_without:user_id|string|max:100',
        ]);

        $targetUser = isset($validated['user_id'])
            ? User::findOrFail((int) $validated['user_id'])
            : User::where('phone', trim($validated['identifier']))
                ->orWhere('email', trim($validated['identifier']))
                ->first();

        if (!$targetUser) {
            return response()->json([
                'message' => 'Akun Warga dengan nomor HP atau email tersebut tidak ditemukan.',
            ], 404);
        }

        if ($targetUser->role !== UserRole::WARGA) {
            return response()->json([
                'message' => 'Hanya akun ber-role Warga yang dapat ditambahkan ke dalam kelompok.',
            ], 422);
        }

        $member = DB::transaction(function () use ($group, $targetUser) {
            $lockedTargetUser = User::whereKey($targetUser->id)->lockForUpdate()->firstOrFail();

            $alreadyMember = GroupMember::where('group_id', $group->id)
                ->where('user_id', $lockedTargetUser->id)
                ->exists();

            if ($alreadyMember) {
                throw ValidationException::withMessages([
                    'user_id' => ['Warga tersebut sudah terdaftar sebagai anggota kelompok ini.'],
                ]);
            }

            // Batas maksimal masuk/bergabung kelompok (10 kelompok aktif per Warga)
            $joinedGroupsCount = GroupMember::where('user_id', $lockedTargetUser->id)
                ->whereHas('group')
                ->count();

            if ($joinedGroupsCount >= self::MAX_JOINED_GROUPS) {
                throw ValidationException::withMessages([
                    'user_id' => ["{$lockedTargetUser->name} telah mencapai batas maksimal keanggotaan kelompok (maksimal " . self::MAX_JOINED_GROUPS . ' kelompok).'],
                ]);
            }

            return GroupMember::create([
                'group_id'    => $group->id,
                'user_id'     => $lockedTargetUser->id,
                'member_role' => GroupMemberRole::MEMBER,
                'joined_at'   => now(),
            ]);
        });

        return response()->json([
            'message' => "{$targetUser->name} berhasil ditambahkan sebagai anggota kelompok.",
            'data'    => $member->load('user:id,name,phone,email,role'),
        ], 201);
    }

    /**
     * DELETE /api/groups/{groupId}/members/{memberUserId}
     * Hanya Leader yang dapat mengeluarkan anggota (member) dari kelompok.
     */
    public function removeMember(Request $request, $groupId, $memberUserId)
    {
        $user  = $request->user();
        $group = Group::findOrFail((int) $groupId);

        $this->ensureIsLeader($group, $user);

        $targetUserId = (int) $memberUserId;

        if ($targetUserId === (int) $group->leader_id) {
            return response()->json([
                'message' => 'Leader tidak dapat mengeluarkan dirinya sendiri dari kelompok.',
            ], 422);
        }

        $membership = GroupMember::where('group_id', $group->id)
            ->where('user_id', $targetUserId)
            ->first();

        if (!$membership) {
            return response()->json([
                'message' => 'Anggota tersebut tidak ditemukan dalam kelompok ini.',
            ], 404);
        }

        if ($this->hasActiveGroupTransactionsForUser($group->id, $targetUserId)) {
            return response()->json([
                'message' => 'Anggota tidak dapat dikeluarkan karena masih terlibat dalam pesanan atau lelang aktif milik kelompok.',
            ], 422);
        }

        $membership->delete();

        return response()->json([
            'message' => 'Anggota berhasil dikeluarkan dari kelompok.',
        ]);
    }

    /**
     * POST /api/groups/{groupId}/leave
     * Member keluar secara mandiri dari kelompok (Leader tidak diizinkan menggunakan endpoint ini).
     */
    public function leaveGroup(Request $request, $groupId)
    {
        $user  = $request->user();
        $group = Group::findOrFail((int) $groupId);

        $membership = GroupMember::where('group_id', $group->id)
            ->where('user_id', $user->id)
            ->first();

        if (!$membership) {
            return response()->json([
                'message' => 'Anda bukan anggota kelompok ini.',
            ], 403);
        }

        $roleValue = $membership->member_role instanceof GroupMemberRole
            ? $membership->member_role->value
            : (string) $membership->member_role;

        if ($roleValue === GroupMemberRole::LEADER->value || (int) $group->leader_id === (int) $user->id) {
            return response()->json([
                'message' => 'Leader tidak dapat keluar dari kelompok secara langsung.',
            ], 403);
        }

        if ($this->hasActiveGroupTransactionsForUser($group->id, (int) $user->id)) {
            return response()->json([
                'message' => 'Anda tidak dapat keluar dari kelompok selama masih terlibat dalam pesanan atau lelang aktif milik kelompok.',
            ], 422);
        }

        $membership->delete();

        return response()->json([
            'message' => 'Anda telah keluar dari kelompok ' . $group->name . '.',
        ]);
    }

    /**
     * POST /api/groups/{groupId}/reupload-kyc
     * Leader mengunggah ulang dokumen legalitas/SK kelompok jika pengajuan ditolak Admin.
     */
    public function reuploadKyc(Request $request, $groupId)
    {
        $user  = $request->user();
        $group = Group::findOrFail((int) $groupId);

        $this->ensureIsLeader($group, $user);

        if ($group->kyc_status === KycStatus::APPROVED && $group->is_verified) {
            return response()->json([
                'message' => 'Dokumen kelompok sudah disetujui Admin dan tidak perlu diunggah ulang.',
            ], 422);
        }

        $request->validate([
            'kyc_document' => 'required|image|mimes:jpeg,png,jpg|max:2048',
        ]);

        $disk = config('filesystems.default', 'public');

        if (!empty($group->kyc_document_url)) {
            $urlPath         = (string) parse_url($group->kyc_document_url, PHP_URL_PATH);
            $bucketPrefix    = '/storage/v1/object/public/' . config('filesystems.disks.s3.bucket') . '/';
            $oldRelativePath = str_starts_with($urlPath, $bucketPrefix)
                ? substr($urlPath, strlen($bucketPrefix))
                : ltrim(str_replace('/storage/', '', $urlPath), '/');

            if ($oldRelativePath !== '' && Storage::disk($disk)->exists($oldRelativePath)) {
                Storage::disk($disk)->delete($oldRelativePath);
            }
        }

        $path           = $request->file('kyc_document')->store('group-documents', $disk);
        $kycDocumentUrl = Storage::disk($disk)->url($path);

        $group->update([
            'kyc_document_url'     => $kycDocumentUrl,
            'kyc_status'           => KycStatus::PENDING,
            'kyc_rejection_reason' => null,
            'is_verified'          => false,
        ]);

        return response()->json([
            'message' => 'Dokumen legalitas kelompok berhasil diunggah ulang. Menunggu peninjauan Admin.',
            'data'    => $group->fresh(),
        ]);
    }

    /**
     * Guard internal: memastikan requester adalah Leader sah dari kelompok terkait.
     */
    private function ensureIsLeader(Group $group, User $user): void
    {
        $isLeader = (int) $group->leader_id === (int) $user->id
            && GroupMember::where('group_id', $group->id)
                ->where('user_id', $user->id)
                ->where('member_role', GroupMemberRole::LEADER->value)
                ->exists();

        if (!$isLeader) {
            abort(403, 'Aksi ini hanya dapat dilakukan oleh Leader kelompok.');
        }
    }

    /**
     * Cek apakah anggota masih terlibat sebagai pelaku/pengambil pada pesanan atau lelang aktif kelompok.
     */
    private function hasActiveGroupTransactionsForUser(int $groupId, int $userId): bool
    {
        $activeStatuses = [
            OrderStatus::PENDING->value,
            OrderStatus::ACCEPTED->value,
            OrderStatus::ESCROW_LOCKED->value,
            OrderStatus::BIDDING_ACTIVE->value,
        ];

        return Order::whereIn('status', $activeStatuses)
            ->where(function ($query) use ($groupId, $userId) {
                $query->where(fn ($q) => $q->where('creator_group_id', $groupId)->where('creator_id', $userId))
                    ->orWhere(fn ($q) => $q->where('taker_group_id', $groupId)->where('taker_id', $userId));
            })
            ->exists();
    }
}