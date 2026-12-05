# Pilah Rongsok API — Dokumentasi untuk Frontend React Native (Expo)

> **Versi dokumen:** 2.0.0  
> **Tanggal audit source:** 24 November 2026  
> **Sumber kontrak:** `routes/api.php`, seluruh controller, `app/Http/Requests`, `app/Models`, `app/Enums`, `database/migrations`, `app/Services`, job/command, middleware, dan `bootstrap/app.php`.  
> **Cakupan route:** 60 deklarasi route API: 46 endpoint mobile/user, 1 helper sandbox, 1 webhook Duitku, dan 12 endpoint admin.  
> **Penting:** proyek **tidak memiliki `app/Http/Resources`**. Response dibuat manual atau dengan serialisasi model Eloquent. Dokumentasi ini menggambarkan source saat ini, bukan rancangan endpoint yang belum ada.

---

## Daftar Isi

1. [Panduan Konfigurasi & Koneksi React Native (Expo)](#1-panduan-konfigurasi--koneksi-react-native-expo)
2. [Alur Bisnis, Isolasi Dompet & State Machine](#2-alur-bisnis-isolasi-dompet--state-machine)
3. [Referensi Lengkap Endpoint API](#3-referensi-lengkap-endpoint-api)
   - [3.1 Authentication & KYC](#31-authentication--kyc)
   - [3.2 Categories](#32-categories)
   - [3.3 Groups (Kelompok)](#33-groups-kelompok)
   - [3.4 Wallet & Duitku Top-Up](#34-wallet--duitku-top-up)
   - [3.5 Orders & Order Pool](#35-orders--order-pool-jual-beli--hibah)
   - [3.6 Auctions & Bidding](#36-auctions--bidding-lelang)
   - [3.7 Dev / Sandbox Helpers](#37-dev--sandbox-helpers)
   - [3.8 Webhook Duitku](#38-webhook-duitku)
   - [3.9 Admin API (Operasional, Bukan Mobile)](#39-admin-api-operasional-bukan-mobile)
4. [Tipe Data TypeScript Interfaces](#4-tipe-data-typescript-interfaces)
5. [Lampiran Sumber & Catatan Kontrak](#5-lampiran-sumber--catatan-kontrak)

---

# 1. Panduan Konfigurasi & Koneksi React Native (Expo)

## 1.1 Base URL & Environment

Semua path pada dokumen ini berada di bawah prefix `/api`.

```env
# .env proyek Expo

# Emulator Android
EXPO_PUBLIC_API_URL=http://10.0.2.2:8000/api

# Simulator iOS
# EXPO_PUBLIC_API_URL=http://localhost:8000/api

# Perangkat fisik dalam satu jaringan Wi-Fi
# EXPO_PUBLIC_API_URL=http://192.168.1.10:8000/api

# Ngrok Free Tunnel
# EXPO_PUBLIC_API_URL=https://contoh-tunnel.ngrok-free.app/api
```

Catatan:

- Gunakan alamat LAN perangkat, bukan `localhost`, saat Expo berjalan di HP fisik.
- URL harus menyertakan `/api`, tanpa slash akhir.
- Restart proses Expo setelah mengubah `EXPO_PUBLIC_*`.
- Untuk pembayaran Duitku, backend membutuhkan `DUITKU_CALLBACK_URL` dan `DUITKU_RETURN_URL` yang dapat diakses payment gateway. Keduanya dibaca oleh `config/services.php`.
- `APP_ENV=local` dan `DUITKU_SANDBOX=true` diperlukan agar route `POST /api/dev/simulate-duitku-pay` terdaftar.

## 1.2 Header Standar

| Header | Nilai | Kapan digunakan |
|---|---|---|
| `Accept` | `application/json` | **Selalu**, termasuk GET dan DELETE. Memastikan error framework dirender sebagai JSON. |
| `Content-Type` | `application/json` | Request body JSON, termasuk order/lelang yang mengirim URL foto. |
| `Content-Type` | `multipart/form-data` | Upload KTP/KYC, KYC kelompok, dan `POST /api/upload`. |
| `Authorization` | `Bearer <access_token>` | Semua endpoint dengan auth Sanctum atau guard admin. |
| `ngrok-skip-browser-warning` | `true` | Development melalui Ngrok Free. Tidak memengaruhi backend dan aman dikirim pada environment lain. |

Upload file langsung hanya didukung oleh:

- `POST /api/auth/register` ketika `role=mitra`, field `kyc_document`.
- `POST /api/auth/reupload-kyc`, field `kyc_document`.
- `POST /api/auth/upgrade-to-mitra`, field `kyc_document`; alternatifnya JSON dengan `kyc_document_url`.
- `POST /api/groups`, field `kyc_document`; alternatifnya JSON dengan `kyc_document_url`.
- `POST /api/groups/{groupId}/reupload-kyc`, field `kyc_document`.
- `POST /api/upload`, field `file`.

`POST /api/orders`, `POST /api/auctions`, `POST /api/orders/{id}/weigh`, `POST /api/orders/{id}/cancel`, dan `POST /api/orders/{id}/location` **bukan upload file**. Endpoint tersebut menerima string URL hasil `POST /api/upload`.

Simpan token user dengan `expo-secure-store`:

```typescript
import * as SecureStore from 'expo-secure-store';

export const TOKEN_KEY = 'pilah_rongsok_access_token';

export async function saveAccessToken(token: string): Promise<void> {
  await SecureStore.setItemAsync(TOKEN_KEY, token);
}

export async function clearAccessToken(): Promise<void> {
  await SecureStore.deleteItemAsync(TOKEN_KEY);
}
```

Jangan menyimpan token di `AsyncStorage` biasa.

## 1.3 Boilerplate Axios Client — React Native TypeScript

Contoh berikut memakai Axios 1.x dan token user Sanctum.

```typescript
import axios, {
  AxiosError,
  AxiosHeaders,
  InternalAxiosRequestConfig,
} from 'axios';
import * as SecureStore from 'expo-secure-store';

export const TOKEN_KEY = 'pilah_rongsok_access_token';

export const apiClient = axios.create({
  baseURL: process.env.EXPO_PUBLIC_API_URL,
  timeout: 20000,
  headers: {
    Accept: 'application/json',
    'Content-Type': 'application/json',
    'ngrok-skip-browser-warning': 'true',
  },
});

apiClient.interceptors.request.use(
  async (config: InternalAxiosRequestConfig) => {
    const token = await SecureStore.getItemAsync(TOKEN_KEY);

    if (token) {
      config.headers.set('Authorization', `Bearer ${token}`);
    }

    return config;
  },
  (error: unknown) => Promise.reject(error),
);

apiClient.interceptors.response.use(
  (response) => response,
  async (error: AxiosError) => {
    if (error.response?.status === 401) {
      await SecureStore.deleteItemAsync(TOKEN_KEY);
      // Arahkan navigasi aplikasi ke Login di lapisan UI.
    }

    return Promise.reject(error);
  },
);

export function getImageMimeType(uri: string): string {
  const extension = uri.split('.').pop()?.toLowerCase();

  if (extension === 'png') return 'image/png';
  if (extension === 'jpg' || extension === 'jpeg') return 'image/jpeg';
  return 'image/jpeg';
}

export async function uploadImage(
  uri: string,
  folder: 'orders' | 'weighings' | 'proofs' | 'kyc-documents' = 'orders',
): Promise<string> {
  const formData = new FormData();
  const filename = uri.split('/').pop() || `upload-${Date.now()}.jpg`;

  formData.append('file', {
    uri,
    name: filename,
    type: getImageMimeType(uri),
  } as unknown as Blob);
  formData.append('folder', folder);

  const response = await apiClient.post<{
    message: string;
    data: { path: string; url: string };
  }>('/upload', formData, {
    headers: { 'Content-Type': 'multipart/form-data' },
  });

  return response.data.data.url;
}

export function toFormData(fields: Record<string, string | number | boolean>): FormData {
  const formData = new FormData();

  Object.entries(fields).forEach(([key, value]) => {
    formData.append(key, String(value));
  });

  return formData;
}

export async function apiErrorMessage(error: unknown): Promise<string> {
  if (axios.isAxiosError(error)) {
    const data = error.response?.data as
      | { message?: string; error?: string }
      | undefined;

    return data?.message || data?.error || error.message;
  }

  return error instanceof Error ? error.message : 'Terjadi kesalahan tidak diketahui.';
}

export type ApiJsonHeaders = AxiosHeaders;
```

Contoh pemakaian URL upload pada payload JSON:

```typescript
const photoUrl = await uploadImage(imageUri, 'orders');

await apiClient.post('/orders', {
  order_type: 'jual_beli',
  category_id: 3,
  estimated_weight: 12.5,
  photo_url: photoUrl,
  photos: [photoUrl],
  latitude: -6.200000,
  longitude: 106.816666,
  address_notes: 'Depan pos ronda',
});
```

## 1.4 Format Response, Timestamp, dan Angka

### Envelope

Sebagian besar endpoint mengembalikan:

```json
{
  "message": "Pesan dari controller",
  "data": {}
}
```

Beberapa endpoint hanya mengembalikan `message`, beberapa menambahkan `meta`, dan `GET /api/wallet/topup/{merchantOrderId}` menambahkan `current_wallet_balance` di level atas.

### Timestamp

- Timezone aplikasi: `UTC` (`config/app.php`).
- Timestamp model Eloquent diserialisasi sebagai ISO-8601, contoh `2026-11-24T08:00:00.000000Z`.
- Frontend harus mengonversi ke zona waktu perangkat hanya untuk tampilan.
- Pesan validasi default menggunakan locale backend `en`, kecuali environment mengubah `APP_LOCALE`.

### Decimal

- Cast `decimal:2` menghasilkan **string dua desimal**, misalnya `"125000.00"`.
- Field tanpa cast decimal, misalnya `Category.price_per_kg`, `Order.price_per_kg_snapshot`, `Order.bid_increment`, `Bid.bid_amount`, dan `highest_bid`, dapat datang sebagai string atau number tergantung driver database.
- `saldo_tertahan` dihitung sebagai `float` dan dikirim sebagai number JSON.
- Jangan melakukan perbandingan uang dengan mengandalkan tipe number saja; gunakan helper integer rupiah atau library decimal.

### Paginator

Endpoint list membungkus paginator Laravel di dalam `data`, sehingga bentuk lengkapnya adalah:

```json
{
  "message": "Pesan list",
  "data": {
    "current_page": 1,
    "data": [],
    "first_page_url": "http://192.168.1.10:8000/api/contoh",
    "from": null,
    "last_page": 1,
    "last_page_url": "http://192.168.1.10:8000/api/contoh",
    "links": [
      {
        "url": null,
        "label": "&laquo; Previous",
        "page": null,
        "active": false
      },
      {
        "url": "http://192.168.1.10:8000/api/contoh",
        "label": "1",
        "page": 1,
        "active": true
      },
      {
        "url": null,
        "label": "Next &raquo;",
        "page": null,
        "active": false
      }
    ],
    "next_page_url": null,
    "path": "http://192.168.1.10:8000/api/contoh",
    "per_page": 20,
    "prev_page_url": null,
    "to": null,
    "total": 0
  }
}
```

Parameter `page` didukung oleh paginator walaupun tidak selalu divalidasi secara eksplisit oleh controller.

## 1.5 Format Error Response

`bootstrap/app.php` memakai `shouldRenderJsonWhen()` untuk request `api/*` atau request yang `expectsJson()`. Selalu kirim `Accept: application/json`.

### 400 Bad Request

Tidak ada satu schema error global. Controller bisnis biasanya mengembalikan:

```json
{
  "message": "Gagal menerima pesanan.",
  "error": "Saldo tidak mencukupi. Sisa saldo: Rp 50.000"
}
```

Atau hanya:

```json
{
  "message": "Lelang sudah ditutup."
}
```

### 401 Unauthenticated

Token tidak ada, tidak valid, atau dicabut:

```json
{
  "message": "Unauthenticated."
}
```

OTP salah atau kedaluwarsa:

```json
{
  "message": "Kode OTP tidak valid atau sudah kadaluarsa."
}
```

### 403 Forbidden

Pesan bergantung pada middleware, policy, atau guard controller.

| Kondisi | Response aktual |
|---|---|
| Warga belum `is_verified` | `{"message":"Akun Warga Anda belum diverifikasi. Anda belum dapat melakukan transaksi."}` |
| Mitra tanpa dokumen KYC | `{"message":"Dokumen KYC belum diunggah. Anda belum dapat mengakses fitur transaksi."}` |
| Mitra belum `approved` atau belum `is_verified` | `{"message":"Dokumen KYC dan akun Mitra Anda sedang menunggu persetujuan Admin."}` |
| Grup belum `approved`/`is_verified` | `{"message":"Dokumen legalitas kelompok belum disetujui Admin sehingga belum dapat bertransaksi."}` |
| Bukan anggota grup | `{"message":"Anda bukan anggota terdaftar dari kelompok ini."}` |
| Role non-Warga memakai `group_id` | `{"message":"Hanya akun ber-role Warga yang dapat bertindak atas nama kelompok."}` |
| Anti self-dealing personal | `{"message":"Anda tidak dapat mengambil atau menawar pesanan milik sendiri."}` |
| Anggota grup pembuat bertindak personal | `{"message":"Anda tidak dapat mengambil atau menawar pesanan yang dibuat oleh kelompok Anda sendiri."}` |
| Grup mengambil/menawar order grup sendiri | `{"message":"Kelompok tidak dapat mengambil atau menawar pesanan milik kelompok sendiri."}` |
| Warga personal mengambil non-hibah | `{"message":"Akun Warga hanya dapat mengambil pesanan Hibah. Upgrade akun menjadi Mitra atau gunakan Kelompok terverifikasi untuk membeli atau menawar lelang."}` |
| Bukan Leader kelompok | `{"message":"Aksi ini hanya dapat dilakukan oleh Leader kelompok."}` |
| Bukan pembuat/pengambil order | Pesan spesifik dari `ensureCanActAsCreator()` atau `ensureCanActAsTaker()`. |

### 404 Not Found

`findOrFail()` menghasilkan pesan framework, misalnya:

```json
{
  "message": "No query results for model [App\\Models\\Order] 999"
}
```

Route yang tidak cocok dengan constraint numerik juga dapat menghasilkan route-not-found.

### 422 Unprocessable Entity

Validasi `$request->validate()` atau FormRequest:

```json
{
  "message": "The category id field is required. (and 1 more error)",
  "errors": {
    "category_id": ["The category id field is required."],
    "estimated_weight": ["The estimated weight field is required."]
  }
}
```

Beberapa controller juga memakai 422 untuk kondisi bisnis, misalnya KYC yang sudah disetujui atau target anggota yang bukan Warga.

### 429 Too Many Requests

```json
{
  "message": "Too Many Attempts."
}
```

Gunakan header `Retry-After` dan header `X-RateLimit-*` bila tersedia.

### 500 dan 502

- SMTP gagal pada register/request OTP: HTTP 500 dengan `message` dan `error`.
- `GET /api/wallet/payment-methods` gagal menghubungi Duitku: HTTP 502.
- Exception framework pada production umumnya menjadi `{"message":"Server Error"}`. Jika `APP_DEBUG=true`, response dapat menambahkan `exception`, `file`, `line`, dan `trace`; jangan menampilkan detail tersebut ke pengguna akhir.

## 1.6 Rate Limit Eksplisit

Tidak ada throttle API global. Hanya route berikut yang memiliki throttle:

| Endpoint | Batas |
|---|---|
| `POST /api/auth/register` | 10 request/menit |
| `POST /api/auth/request-otp` | 5 request/menit |
| `POST /api/auth/verify-otp` | 10 request/menit |
| `POST /api/auth/upgrade-to-mitra` | 5 request/menit |
| `POST /api/upload` | 20 request/menit |
| `POST /api/webhooks/duitku` | 60 request/menit |
| `POST /api/admin/auth/login` | 5 request/menit |

Token Sanctum user tidak memiliki expiration otomatis pada `config/sanctum.php` (`expiration => null`). Logout hanya mencabut current access token.

---

# 2. Alur Bisnis, Isolasi Dompet & State Machine

## 2.1 Siklus Autentikasi & KYC

### Register dan OTP

```text
POST /api/auth/register
  ├─ role=warga
  │    └─ kyc_status=null, is_verified=false
  └─ role=mitra
       └─ kyc_document wajib, kyc_status=unverified, is_verified=false
  ↓
OTP enam digit dikirim ke email, berlaku 5 menit
  ↓
POST /api/auth/request-otp        # login berikutnya
POST /api/auth/verify-otp         # tukar OTP dengan Sanctum token
```

Register **tidak** mengembalikan user atau token. Response sukses hanya `message`; client harus memanggil `verify-otp` setelah pengguna memasukkan OTP.

### Status KYC aktual

| `kyc_status` | Arti dalam source |
|---|---|
| `unverified` | Dokumen Mitra baru dibuat atau Mitra mengunggah ulang dokumen. |
| `pending` | Pengajuan upgrade Warga atau dokumen kelompok menunggu tinjauan. |
| `approved` | Dokumen disetujui Admin. |
| `rejected` | Pengajuan ditolak Admin. |
| `null` | Normal untuk Warga yang belum mengajukan upgrade. |

### Syarat lolos `kyc.verified`

| Role | Syarat |
|---|---|
| `warga` | `is_verified === true`. KYC dokumen tidak wajib. |
| `mitra` | `kyc_document_url` tidak kosong, `kyc_status === approved`, dan `is_verified === true`. |

Endpoint yang terkunci oleh `kyc.verified`:

- Membuat, detail, update, hapus, accept, weigh, approve, objection, cancel, cancel-creator, dan update location order.
- Membuat, daftar, detail, update, hapus, cancel, bid, dan close lelang.

Endpoint yang **tidak** terkunci oleh `kyc.verified`:

- Register, OTP, login, logout.
- Reupload KYC dan upgrade Mitra.
- Upload file.
- Seluruh endpoint kelompok.
- Saldo, riwayat wallet, metode pembayaran, top-up, dan riwayat top-up.
- `GET /api/orders/history` dan `GET /api/auctions/history`.

### Reupload KYC

- Mitra: mengunggah `kyc_document` mengubah `kyc_status` menjadi `unverified` dan `is_verified=false`.
- Warga yang sedang/pernah mengajukan KYC: mengunggah ulang mengubah `kyc_status` menjadi `pending`; `is_verified` di-set `true`.
- Mitra atau Warga yang sudah `approved` dan `is_verified=true` mendapat 422.
- Warga dengan `kyc_status=null` mendapat 403.

### Upgrade Warga menjadi Mitra

1. Kirim file `kyc_document` melalui multipart, atau `kyc_document_url` melalui JSON.
2. Backend menyimpan dokumen dan mengubah `kyc_status` menjadi `pending`.
3. Role tetap `warga`; pengajuan pending tidak membuat akun kehilangan akses fitur Warga.
4. Admin menyetujui melalui endpoint admin. Jika role masih Warga dan dokumen ada, backend mengubah role menjadi `mitra`, `kyc_status=approved`, `is_verified=true`.
5. Jika ditolak, Warga dapat mengajukan ulang melalui `upgrade-to-mitra`; pengajuan yang masih `pending` ditolak dengan 400.

Tidak ada endpoint mobile `GET /api/auth/me`. Object user terakhir dapat disimpan dari response `verify-otp`, reupload KYC, upgrade, atau operasi admin yang mengembalikan user.

## 2.2 Konteks Peran dan Isolasi Dompet

### Role

- `users.role`: `warga` atau `mitra`. Role `kelompok` sudah tidak ada.
- Kelompok hanya dapat dibuat/diakui oleh akun `warga`.
- `group_members.member_role`: `leader` atau `member`.
- Untuk bertransaksi atas nama kelompok, cukup menjadi **anggota** kelompok; tidak harus Leader.
- Role `mitra` tidak boleh mengirim `group_id`.

### Parameter `group_id`

`GroupContextService` membaca `group_id` dari body, lalu query string.

| Endpoint | Lokasi `group_id` | Verifikasi grup |
|---|---|---|
| `GET /api/wallet/balance` | Query | Keanggotaan; verifikasi grup tidak wajib |
| `GET /api/wallet/history` | Query | Keanggotaan; verifikasi grup tidak wajib |
| `POST /api/wallet/topup` | Body JSON | Keanggotaan + `approved` + `is_verified` |
| `GET /api/wallet/topup-history` | Query | Keanggotaan + `approved` + `is_verified` |
| `GET /api/wallet/topup/{merchantOrderId}` | Query | Keanggotaan + `approved` + `is_verified` |
| `GET /api/orders/available` | Query | Keanggotaan + `approved` + `is_verified` |
| `POST /api/orders` | Body JSON | Keanggotaan + `approved` + `is_verified` |
| `GET /api/orders/history` | Query | Keanggotaan; verifikasi grup tidak wajib |
| `POST /api/orders/{id}/accept` | Body JSON | Keanggotaan + `approved` + `is_verified` |
| `POST /api/auctions` | Body JSON | Keanggotaan + `approved` + `is_verified` |
| `GET /api/auctions/history` | Query | Keanggotaan; verifikasi grup tidak wajib |
| `GET /api/auctions/available` | Query | Keanggotaan + `approved` + `is_verified` |
| `POST /api/auctions/{id}/bid` | Body JSON | Keanggotaan + `approved` + `is_verified` |

Jika `group_id` yang dikirim tidak ada di database, `GroupContextService` memakai `findOrFail()` dan menghasilkan **404** sebelum pemeriksaan keanggotaan. Error 422 untuk `group_id` hanya muncul pada endpoint yang memang memvalidasinya secara eksplisit; beberapa endpoint query meneruskannya langsung ke service. Non-anggota mendapat 403.

Aksi order setelah accept/close tidak memerlukan `group_id`; backend memakai `taker_group_id` atau `creator_group_id` pada order dan memeriksa keanggotaan aktor.

### Isolasi wallet

| Hal | Personal | Kelompok |
|---|---|---|
| Saldo | `users.wallet_balance` | `groups.wallet_balance` |
| Identitas aktor | `creator_id` / `taker_id` | Tetap `creator_id` / `taker_id` |
| Konteks wallet | `creator_group_id` / `taker_group_id` null | `creator_group_id` / `taker_group_id` berisi ID grup |
| Ledger | `transactions.group_id=null` | `transactions.group_id=<id>` |
| Top-up | `topup_requests.group_id=null` | `topup_requests.group_id=<id>` |

Jangan menjumlahkan saldo personal dan kelompok. Sebuah anggota grup dapat melihat saldo kelompok, tetapi top-up/escrow kelompok hanya mengubah `groups.wallet_balance`.

### Anti Self-Dealing

Dilarang:

1. Personal mengambil/menawar order yang `creator_id`-nya dirinya dan order bukan order kelompok.
2. Personal yang masih anggota grup pembuat mengambil/menawar order kelompok tersebut.
3. Satu kelompok mengambil/menawar order yang dibuat oleh kelompok itu sendiri.
4. Personal atau grup yang sudah menjadi bidder tertinggi menaikkan bidnya sendiri sebelum ada bidder lain.

## 2.3 Siklus Pesanan `jual_beli` dan `hibah`

### State aktual

```text
pending
  │  POST /orders/{id}/accept
  ▼
accepted
  ├─ actual_weight masih null
  │    ├─ POST /orders/{id}/weigh
  │    │    └─ actual_weight + weighed_at + weighing_photo_url terisi
  │    ├─ POST /orders/{id}/cancel-creator
  │    └─ POST /orders/{id}/cancel
  │
  └─ actual_weight sudah terisi
       ├─ POST /orders/{id}/approve     → completed
       ├─ POST /orders/{id}/objection   → canceled
       ├─ POST /orders/{id}/cancel      → canceled
       └─ scheduler 24 jam              → maksudnya auto-approve/auto-cancel
```

**Tidak ada status `weighed`.** Enum status hanya `pending`, `bidding_active`, `escrow_locked`, `accepted`, `completed`, dan `canceled`. Penimbangan tetap berstatus `accepted`.

`escrow_locked` ada di enum dan dibaca beberapa query, tetapi alur accept/close saat ini menulis status langsung `accepted`.

### Hak aksi

| Aksi | Aktor | Status/prasyarat |
|---|---|---|
| Create | User lolos KYC; grup harus approved | Body valid; personal Kartu Kuning hanya boleh membuat `hibah` |
| Edit/Delete | Creator personal atau anggota creator group | `pending`, `taker_id=null`, `taker_group_id=null` |
| Accept | Mitra personal, anggota grup approved, atau Warga personal untuk hibah | `pending`, anti self-dealing, kuota, jarak/saldo |
| Weigh | Taker personal atau anggota taker group | `accepted`, `actual_weight` masih null |
| Approve | Creator personal atau anggota creator group | `accepted`, `actual_weight` sudah terisi |
| Objection | Creator personal atau anggota creator group | `accepted`, `actual_weight` sudah terisi |
| Cancel oleh creator | Creator personal atau anggota creator group | `pending` atau `accepted`, `actual_weight` masih null |
| Cancel oleh taker | Taker personal atau anggota taker group | `accepted`; bukti pembatalan wajib |
| Update location | Taker personal atau anggota taker group | `accepted` |

### Escrow 120% untuk `jual_beli`

Saat accept:

```text
hold = ceil(estimated_weight × price_per_kg_snapshot × 1.2)
```

- `hold` dibulatkan ke atas ke rupiah penuh.
- Dana langsung dipotong dari wallet taker personal atau taker group.
- Snapshot harga kategori disimpan saat order dibuat/diubah.
- Saat weigh:

```text
total_price = floor(actual_weight × price_per_kg_snapshot)
```

Saat approve:

- Jika `total_price <= escrow_aktif`: bayar `total_price` ke creator, refund selisihnya ke taker.
- Jika `total_price > escrow_aktif`: tahan selisih tambahan dari taker, lalu bayar `total_price` ke creator.
- `escrow_aktif = sum(escrow_hold) - sum(escrow_release)` untuk order tersebut, minimal 0.
- Status menjadi `completed`.

### Zero Escrow untuk `hibah`

- Accept tidak memotong saldo.
- Saat weigh, `total_price=0`.
- Approve tidak mencairkan dana.
- Status menjadi `completed`.
- Pembatalan tidak melakukan refund karena tidak ada escrow.

### Pembatalan

| Endpoint | `cancel_reason_code` | Refund |
|---|---|---|
| `POST /orders/{id}/cancel-creator` | Server: `creator_canceled` | 100% sisa escrow untuk jual beli/lelang yang sudah accepted |
| `POST /orders/{id}/cancel` | String bebas dari client, maksimum 100 karakter | 100% sisa escrow untuk jual beli/lelang |
| `POST /orders/{id}/objection` | `seller_objection_weight`, `seller_objection_goods`, atau `seller_objection_other` | 100% sisa escrow untuk jual beli/lelang |

`cancel_proof_url` hanya diwajibkan pada `/cancel` oleh taker. `/objection` tidak meminta bukti.

### Flag UI dari `GET /api/orders/{id}`

```json
{
  "meta": {
    "can_edit": true,
    "can_delete": true
  }
}
```

Keduanya `true` hanya jika pemanggil adalah creator/anggota creator group, order bertipe `jual_beli` atau `hibah`, status `pending`, dan belum ada taker. Setelah accepted atau untuk order non-jual beli/hibah, keduanya `false`.

### Kuota dan radius

- Warga personal: maksimum 1 order `accepted`/`escrow_locked`; hanya melihat/mengambil hibah; radius accept dipaksa maksimal 2 km.
- Mitra personal dan kelompok: maksimum 3 order aktif; default radius bursa 5 km; input radius maksimum 10 km.
- Mitra/kelompok tidak mendapat pemeriksaan jarak accept di controller.

## 2.4 Siklus Lelang, Escrow Bid, dan Anti-Sniping

### State aktual

```text
POST /auctions
  ↓
bidding_active
  ├─ bids_count === 0
  │    ├─ edit/delete/toggle anti-sniping diperbolehkan
  │    └─ close lebih awal ditolak
  │
  ├─ bids_count > 0
  │    ├─ edit/delete ditolak
  │    ├─ cancel dengan refund diperbolehkan
  │    └─ close lebih awal hanya oleh creator
  │
  ├─ waktu habis / close oleh pihak berhak
  │    ├─ ada bidter tertinggi → accepted, taker dan total_price terisi
  │    └─ tidak ada bid       → canceled
  │
  └─ accepted
       ├─ weigh → approved → completed
       └─ cancel/objection → canceled
```

Detail lelang menambahkan `bids_count` dan `highest_bid`. Daftar lelang aktif menambahkan `highest_bid`, tetapi **tidak** menambahkan `bids_count`.

### Aturan bid

- Bid pertama minimum `base_price`.
- Bid berikutnya minimum `highest_bid + bid_increment`.
- `bid_increment` selalu ditetapkan server ke `5000`.
- Bid harus diproses sebelum `auction_ends_at`; waktu yang sama atau sudah lewat ditolak.
- Escrow yang ditahan adalah **100% dari `bid_amount`**.
- Ketika bidder baru mengalahkan bidder tertinggi, escrow bidder lama dikembalikan 100% sebelum escrow bidder baru ditahan.
- Response bid menyimpan `taker_id` dan `group_id`.
- `Bid.is_winner` tidak diperbarui oleh alur source. Pemenang ditentukan melalui bid tertinggi dan `Order.taker_id`/`taker_group_id`.

### Flag UI dari `GET /api/auctions/{id}`

| Flag | `true` ketika |
|---|---|
| `can_edit` | Creator/anggota creator group, status `bidding_active`, `bids_count=0` |
| `can_delete` | Sama dengan `can_edit` |
| `can_cancel_with_refund` | Creator/anggota creator group, status `bidding_active`, `bids_count>0` |

Flag `can_cancel_with_refund=false` pada lelang tanpa bid hanya merupakan petunjuk UI. Controller `/cancel` tetap mengizinkan creator membatalkan lelang aktif tanpa bid dan mengembalikan pesan sukses generik; endpoint `/delete` adalah opsi tanpa sanksi untuk kondisi tersebut.

### Penutupan lelang

- Sebelum waktu habis: hanya creator/anggota creator group yang boleh early close, dan harus ada bid.
- Setelah waktu habis: creator atau bidder tertinggi/anggota grup bidder tertinggi boleh memanggil `POST /api/auctions/{id}/close`.
- Jika tidak ada bid dan waktu habis, status menjadi `canceled`.
- Jika ada bid, bid terbesar menjadi pemenang; jika nominal sama, `AuctionService` memilih `id` bid terkecil.
- `CloseAuctionJob` dijadwalkan saat lelang dibuat, di-reschedule, atau diperpanjang anti-sniping. Queue worker harus berjalan agar otomasi berjalan.

### Anti-sniping

| Aspek | Implementasi aktual |
|---|---|
| Default | `false` |
| Toggle | Hanya melalui update lelang saat `bidding_active` dan `bids_count=0` |
| Trigger | Bid diterima ketika sisa waktu `<= 5` menit |
| Key Redis | `auction_extends:{order_id}` |
| Perpanjangan | `auction_ends_at` lama + 5 menit, bukan `now + 5 menit` |
| Maksimum | Counter `< 3`, sehingga maksimal tiga perpanjangan |
| TTL counter | 86.400 detik/24 jam, di-refresh setiap perpanjangan |

Catatan penting: operasi Redis tidak atomik dengan transaksi database. Error Redis ditangkap dan hanya dicatat ke log, sehingga backend dapat memperpanjang waktu tanpa counter bertambah atau sebaliknya. Frontend harus memperlakukan `auction_ends_at` dari response detail sebagai sumber kebenaran, bukan menghitung sendiri.

## 2.5 Siklus Dompet dan Top-Up Duitku

```text
GET /wallet/payment-methods?amount=100000
  ↓
POST /wallet/topup
  ↓
data.merchant_order_id + payment_url/va_number/qr_string
  ↓
Pengguna menyelesaikan pembayaran
  ↓
Polling GET /wallet/topup/{merchantOrderId}
  ├─ status pending → backend mengecek Duitku bila memungkinkan
  ├─ statusCode "00" → paid + saldo bertambah + paid_at terisi
  ├─ statusCode "02" → failed
  ├─ pending melewati expires_at → expired
  └─ paid → saldo sudah ditambahkan
```

- `POST /wallet/topup` membuat invoice dan record `topup_requests` berstatus `pending`.
- `payment_method` diubah menjadi uppercase sebelum dikirim ke Duitku; backend tidak membatasi ke enum tertentu.
- Default expiry invoice: 60 menit.
- `fee` selalu `0`.
- Polling hanya memanggil Duitku ketika status lokal masih `pending`.
- Error jaringan/parsing saat polling ditelan; endpoint tetap mengembalikan status lokal.
- `current_wallet_balance` berada di level atas response detail top-up.
- Callback Duitku dan polling menggunakan lock/status `paid` untuk mencegah kredit ganda pada alur normal.

### `saldo_tersedia` vs `saldo_tertahan`

- `saldo_tersedia` adalah saldo wallet yang sudah dikurangi hold.
- `saldo_tertahan` dihitung dari ledger order berstatus `accepted` atau `escrow_locked`.
- Escrow bid saat lelang masih `bidding_active` **tidak** dimasukkan ke `saldo_tertahan`, walaupun saldo sudah dipotong.

## 2.6 Catatan Implementasi yang Mempengaruhi UI

| Temuan source | Dampak untuk frontend |
|---|---|
| `orders:auto-approve` masih memakai relasi lama `$order->mitra` dan `$order->warga`, sedangkan model memiliki `creator`/`taker`. | Jangan mengandalkan auto-approve sebagai jaminan. Sediakan tombol approve manual dan refresh status. |
| Ada dua command dengan signature `auctions:close-expired` dan service berbeda. | Penutupan otomatis dapat berbeda tergantung command yang terpilih. Sediakan refresh dan aksi close oleh pihak berhak setelah waktu habis. |
| `AuctionSettlementService` tidak mengisi `taker_group_id`, sedangkan `AuctionService` mengisinya. | Pada settlement kelompok melalui command tertentu, detail order berikutnya dapat kehilangan konteks grup pemenang. |
| `Bid.is_winner` tidak pernah di-set. | Jangan menentukan pemenang dari flag ini. |
| `WalletService::releaseEscrow()` tidak memeriksa sisa hold atau idempotency ledger. | Backend bergantung pada lock/status controller. Client harus menonaktifkan tombol setelah response sukses dan menghindari retry buta pada aksi finansial. |
| Top-up grup menyimpan `group_id` setelah invoice Duitku dibuat. | Polling/callback sangat cepat setelah create berpotensi membaca record sebelum `group_id` terisi. |
| `POST /orders/{id}/location` memanggil `broadcast()`, tetapi konfigurasi broadcaster/channel tidak ditemukan pada source yang diaudit. | Jangan menjanjikan realtime location kepada pengguna tanpa konfigurasi transport terpisah. |
| Tidak ada route admin untuk memverifikasi kelompok. | Approval kelompok harus dilakukan melalui mekanisme di luar API yang terdaftar; UI mobile hanya dapat menampilkan status yang tersedia. |
| `POST /auth/register` tidak memvalidasi `phone` sebagai unique, meskipun kolom database unique. | Nomor telepon duplikat dapat menghasilkan exception database, bukan 422 yang rapi. Tangani 500 secara generik. |

---

# 3. Referensi Lengkap Endpoint API

Notasi bersama:

- **Public**: tidak membutuhkan token.
- **Sanctum**: membutuhkan `Authorization: Bearer <token>`.
- **Sanctum + KYC**: membutuhkan user yang lolos `kyc.verified` untuk role-nya.
- **Group context**: kirim `group_id` pada body untuk POST/PUT/PATCH atau query untuk GET.
- **Body JSON**: `Content-Type: application/json`.
- **Body multipart**: `Content-Type: multipart/form-data`; jangan menetapkan boundary secara manual.

---

## 3.1 Authentication & KYC

### `POST /api/auth/register` — Registrasi User

**Auth:** Public  
**Rate limit:** 10 request/menit  
**Body:** `multipart/form-data` jika ada file; JSON juga diterima untuk `role=warga`.

| Field | Tipe | Aturan |
|---|---|---|
| `role` | string | `required`, `in:warga,mitra` |
| `name` | string | `required`, `max:255` |
| `phone` | string | `required`, `max:20`; tidak divalidasi unique oleh controller |
| `email` | string | `required`, `email`, `unique:users,email` |
| `kyc_document` | file | `required` hanya untuk `role=mitra`; `image`, MIME `jpeg,png,jpg`, maksimum 2048 KiB |

**Response sukses — HTTP 200**

```json
{
  "message": "Registrasi berhasil. Kode OTP telah dikirim ke email Anda."
}
```

**Error:**

- 422 untuk validasi field.
- 500 jika pengiriman OTP gagal setelah user dibuat. Response memuat `message` dan `error`; user tetap tersimpan.
- Duplikasi `phone` dapat menjadi error database karena tidak ada validasi unique, walaupun kolom database unique.

**Catatan:** Endpoint ini tidak mengembalikan `data`, user, maupun token. Untuk Warga, `kyc_status=null` dan `is_verified=false`. Untuk Mitra, `kyc_status=unverified` dan `is_verified=false`. Verifikasi OTP menukar OTP dengan Sanctum token; token belum berarti user lolos KYC transaksi.

### `POST /api/auth/request-otp` — Minta OTP Login

**Auth:** Public  
**Rate limit:** 5 request/menit  
**Body JSON:**

| Field | Tipe | Aturan |
|---|---|---|
| `email` | string | `required`, `email`, `exists:users,email` |

**Response sukses — HTTP 200**

```json
{
  "message": "Kode OTP untuk login telah dikirim ke email Anda."
}
```

OTP enam digit disimpan di cache dengan key `otp_{email}` selama 5 menit.

**Error:**

- 422 jika email tidak valid atau tidak terdaftar.
- 500 `{"message":"Gagal mengirim email OTP. Silakan periksa koneksi atau konfigurasi SMTP.","error":"..."}` jika SMTP gagal.

### `POST /api/auth/verify-otp` — Login / Verifikasi OTP

**Auth:** Public  
**Rate limit:** 10 request/menit  
**Body JSON:**

| Field | Tipe | Aturan |
|---|---|---|
| `email` | string | `required`, `email`, `exists:users,email` |
| `otp` | string/number | `required`, `numeric`; tidak ada validasi tepat enam digit |

**Response sukses — HTTP 200**

```json
{
  "message": "Login / Verifikasi berhasil.",
  "access_token": "12|token_sanctum",
  "token_type": "Bearer",
  "user": {
    "id": 1,
    "name": "Nama User",
    "phone": "081234567890",
    "email": "user@example.com",
    "role": "warga",
    "kyc_document_url": null,
    "kyc_status": null,
    "is_verified": true,
    "wallet_balance": "0.00",
    "created_at": "2026-11-24T08:00:00.000000Z",
    "updated_at": "2026-11-24T08:00:00.000000Z",
    "deleted_at": null
  }
}
```

Objek `user` di atas adalah ilustrasi shape, bukan data user nyata; response sebenarnya adalah serialisasi lengkap model `User` dan atribut dapat bervariasi berdasarkan kolom yang dimuat database.

**Error:**

- 401 `{"message":"Kode OTP tidak valid atau sudah kadaluarsa."}`.
- 422 untuk validasi email/OTP.

OTP dihapus dari cache setelah berhasil. Token tidak memiliki masa berlaku otomatis dari konfigurasi Sanctum.

### `POST /api/auth/logout` — Logout

**Auth:** Sanctum  
**Body:** Tidak ada.

**Response — HTTP 200**

```json
{
  "message": "Berhasil logout."
}
```

Hanya token akses saat ini yang dihapus. Token perangkat lain tetap aktif. Client harus menghapus token dari SecureStore setelah response sukses.

### `POST /api/auth/reupload-kyc` — Unggah Ulang KYC

**Auth:** Sanctum  
**Body:** `multipart/form-data`.

| Field | Tipe | Aturan |
|---|---|---|
| `kyc_document` | file | `required`, `image`, MIME `jpeg,png,jpg`, maksimum 2048 KiB |

**Response sukses — HTTP 200**

```json
{
  "message": "Dokumen KYC baru berhasil diunggah. Menunggu peninjauan ulang oleh Admin.",
  "data": {
    "id": 1,
    "name": "Nama User",
    "role": "mitra",
    "kyc_document_url": "https://.../kyc-documents/...",
    "kyc_status": "unverified",
    "is_verified": false,
    "wallet_balance": "0.00"
  }
}
```

`data` adalah full fresh `User`.

**Error bisnis:**

- 403 `Role Warga tidak memerlukan unggah dokumen KYC.` untuk Warga dengan `kyc_status` kosong/null.
- 422 `Dokumen KYC Anda sudah disetujui Admin dan tidak perlu diunggah ulang.` jika sudah approved dan verified.
- 422 untuk validasi file.

Dokumen lama pada disk dihapus sebelum dokumen baru disimpan.

### `POST /api/auth/upgrade-to-mitra` — Pengajuan Upgrade Warga

**Auth:** Sanctum  
**Rate limit:** 5 request/menit  
**Body:** JSON dengan URL, atau `multipart/form-data` dengan file.

| Field | Tipe | Aturan |
|---|---|---|
| `kyc_document` | file | `required_without:kyc_document_url`; `image`, MIME `jpeg,png,jpg`, maksimum 2048 KiB |
| `kyc_document_url` | string | `required_without:kyc_document`; `max:500`; tidak divalidasi sebagai URL |

**Response sukses — HTTP 200**

```json
{
  "message": "Pengajuan upgrade ke Mitra berhasil dikirim. Selama menunggu verifikasi Admin, Anda tetap dapat menggunakan fitur Warga seperti biasa.",
  "data": {
    "id": 1,
    "name": "Nama User",
    "role": "warga",
    "kyc_document_url": "https://.../kyc-documents/...",
    "kyc_status": "pending",
    "is_verified": true,
    "wallet_balance": "0.00"
  }
}
```

**Error:**

- 403 `Hanya akun ber-role Warga yang dapat mengajukan upgrade ke Mitra.`
- 400 `Pengajuan upgrade Anda sedang ditinjau oleh Admin. Mohon menunggu persetujuan.`
- 422 jika tidak ada dokumen/file atau file tidak valid.

Backend mengubah `kyc_status=pending`, tetapi **tidak mengubah role** menjadi Mitra. Persetujuan Adminlah yang meng-upgrade role.

### `POST /api/upload` — Upload Gambar Umum

**Auth:** Sanctum  
**Rate limit:** 20 request/menit  
**Body:** `multipart/form-data`.

| Field | Tipe | Aturan |
|---|---|---|
| `file` | file | `required`, `image`, MIME `jpeg,png,jpg`, maksimum 2048 KiB |
| `folder` | string | `nullable`, `in:orders,weighings,proofs,kyc-documents`; default `orders` |

**Response sukses — HTTP 201**

```json
{
  "message": "File berhasil diunggah.",
  "data": {
    "path": "orders/AbCdEf1234.jpg",
    "url": "https://.../storage/orders/AbCdEf1234.jpg"
  }
}
```

Gunakan `data.url` untuk `photo_url`, `photos[]`, `weighing_photo_url`, atau `cancel_proof_url`. Tidak ada validasi bahwa URL tersebut benar-benar dapat diakses.

---

## 3.2 Categories

### `GET /api/categories` — Kategori Sampah Leaf Aktif

**Auth:** Public  
**Query:** Tidak ada.  
**Pagination:** Tidak ada; mengembalikan array langsung.

Controller hanya memilih kategori dengan:

- `parent_id IS NOT NULL`
- `is_active=true`
- `price_per_kg>0`

**Response — HTTP 200**

```json
{
  "message": "Berhasil mengambil katalog kategori",
  "data": [
    {
      "id": 3,
      "parent_id": 1,
      "name": "Plastik",
      "price_per_kg": 3000,
      "is_active": true,
      "created_at": "2026-11-24T08:00:00.000000Z",
      "updated_at": "2026-11-24T08:00:00.000000Z"
    }
  ]
}
```

`price_per_kg` tidak memiliki cast decimal pada model `Category`; TypeScript sebaiknya menggunakan `number | string`.

Tidak ada endpoint create/update/delete kategori yang terdaftar di `routes/api.php`.

---

## 3.3 Groups (Kelompok)

Semua endpoint kelompok membutuhkan **Sanctum**, tetapi tidak memakai middleware `kyc.verified`.

### `GET /api/groups` — Daftar Kelompok yang Diikuti

**Auth:** Sanctum; hanya role `warga`.  
**Query:** Tidak ada parameter.  
**Pagination:** Tidak ada.

**Response — HTTP 200**

```json
{
  "message": "Berhasil mengambil daftar kelompok.",
  "data": [
    {
      "id": 5,
      "leader_id": 1,
      "name": "Karang Taruna Melati",
      "institution_type": "karang_taruna",
      "address_notes": "Jl. Melati No. 1",
      "kyc_document_url": "https://.../group-documents/...",
      "kyc_status": "pending",
      "kyc_rejection_reason": null,
      "is_verified": false,
      "wallet_balance": "0.00",
      "created_at": "2026-11-24T08:00:00.000000Z",
      "updated_at": "2026-11-24T08:00:00.000000Z",
      "deleted_at": null,
      "leader": {
        "id": 1,
        "name": "Nama Leader",
        "phone": "081234567890",
        "email": "leader@example.com"
      },
      "members_count": 1,
      "latitude": -6.2,
      "longitude": 106.816666,
      "my_member_role": "leader",
      "needs_initial_member": true
    }
  ]
}
```

**Error:** 403 `Fitur kelompok hanya tersedia untuk akun ber-role Warga.` untuk role Mitra.

`base_location` disembunyikan model. `latitude`/`longitude` ditambahkan controller dari PostGIS.

### `POST /api/groups` — Buat Kelompok

**Auth:** Sanctum; hanya role `warga`.  
**Body:** `multipart/form-data` untuk file, atau JSON dengan `kyc_document_url`.

| Field | Tipe | Aturan |
|---|---|---|
| `name` | string | `required`, `max:255` |
| `institution_type` | string | `nullable`, `in:karang_taruna,bank_sampah,komunitas,lainnya`; default `karang_taruna` |
| `address_notes` | string | `required`, `max:500` |
| `latitude` | number | `required`, `-90..90` |
| `longitude` | number | `required`, `-180..180` |
| `kyc_document` | file | `required_without:kyc_document_url`; `image`, MIME `jpeg,png,jpg`, maksimum 2048 KiB |
| `kyc_document_url` | string | `required_without:kyc_document`; `max:500` |

**Response sukses — HTTP 201**

```json
{
  "message": "Kelompok berhasil dibuat. Langkah wajib berikutnya: tambahkan minimal 1 anggota warga.",
  "data": {
    "id": 5,
    "leader_id": 1,
    "name": "Karang Taruna Melati",
    "institution_type": "karang_taruna",
    "address_notes": "Jl. Melati No. 1",
    "kyc_document_url": "https://.../group-documents/...",
    "kyc_status": "pending",
    "kyc_rejection_reason": null,
    "is_verified": false,
    "wallet_balance": "0.00",
    "created_at": "2026-11-24T08:00:00.000000Z",
    "updated_at": "2026-11-24T08:00:00.000000Z",
    "deleted_at": null,
    "leader": { "id": 1, "name": "Nama Leader", "phone": "0812", "email": "leader@example.com" },
    "members": [
      {
        "id": 10,
        "group_id": 5,
        "user_id": 1,
        "member_role": "leader",
        "joined_at": "2026-11-24T08:00:00.000000Z",
        "created_at": "2026-11-24T08:00:00.000000Z",
        "updated_at": "2026-11-24T08:00:00.000000Z",
        "user": { "id": 1, "name": "Nama Leader", "phone": "0812", "email": "leader@example.com" }
      }
    ],
    "members_count": 1,
    "latitude": -6.2,
    "longitude": 106.816666
  },
  "meta": {
    "my_member_role": "leader",
    "needs_initial_member": true
  }
}
```

Backend membuat membership Leader secara otomatis. `members_count` dihitung dari database melalui `withCount()`.

**Error:**

- 403 `Hanya akun ber-role Warga yang dapat membentuk kelompok.`
- 422 untuk validasi body/file.

Status awal `kyc_status=pending`, `is_verified=false`, wallet `0`. `needs_initial_member=true` adalah flag UI agar client meminta tambahan anggota; backend tidak menambah anggota otomatis selain Leader.

### `GET /api/groups/{groupId}` — Detail Kelompok

**Auth:** Sanctum; pemanggil harus anggota kelompok.  
**Path:** `groupId` integer.

**Response — HTTP 200**

```json
{
  "message": "Berhasil mengambil detail kelompok.",
  "data": {
    "id": 5,
    "leader_id": 1,
    "name": "Karang Taruna Melati",
    "institution_type": "karang_taruna",
    "address_notes": "Jl. Melati No. 1",
    "kyc_document_url": "https://.../group-documents/...",
    "kyc_status": "approved",
    "kyc_rejection_reason": null,
    "is_verified": true,
    "wallet_balance": "500000.00",
    "created_at": "2026-11-24T08:00:00.000000Z",
    "updated_at": "2026-11-24T08:00:00.000000Z",
    "deleted_at": null,
    "leader": { "id": 1, "name": "Nama Leader", "phone": "0812", "email": "leader@example.com" },
    "members": [
      {
        "id": 10,
        "group_id": 5,
        "user_id": 1,
        "member_role": "leader",
        "joined_at": "2026-11-24T08:00:00.000000Z",
        "user": { "id": 1, "name": "Nama Leader", "phone": "0812", "email": "leader@example.com", "role": "warga" }
      }
    ],
    "members_count": 1,
    "latitude": -6.2,
    "longitude": 106.816666
  },
  "meta": {
    "my_member_role": "leader",
    "can_manage_members": true,
    "can_leave_group": false,
    "needs_initial_member": true,
    "can_transact_as_group": true
  }
}
```

**Error:**

- 404 jika kelompok tidak ditemukan.
- 403 `Anda bukan anggota dari kelompok ini.` jika bukan anggota.

Leader ditempatkan lebih dulu. `can_leave_group=false` untuk Leader. `can_transact_as_group` memerlukan `is_verified=true` dan `kyc_status=approved`.

### `GET /api/groups/{groupId}/search-candidates` — Cari Kandidat Warga

**Auth:** Sanctum; hanya Leader.  
**Query:**

| Field | Tipe | Aturan |
|---|---|---|
| `q` | string | `required`, `min:3`, `max:100`; dipakai `ilike` pada nama, phone, atau email |

**Response — HTTP 200**

```json
{
  "message": "Berhasil mencari kandidat anggota warga.",
  "data": [
    {
      "id": 2,
      "name": "Nama Kandidat",
      "phone": "081300000000",
      "email": "kandidat@example.com",
      "role": "warga"
    }
  ]
}
```

Maksimum 15 hasil. Anggota yang sudah ada dikeluarkan dari hasil. Tidak ada pagination.

**Error:** 404 jika grup tidak ada; 403 `Aksi ini hanya dapat dilakukan oleh Leader kelompok.`; 422 jika `q` tidak valid.

### `POST /api/groups/{groupId}/members` — Tambah Anggota

**Auth:** Sanctum; hanya Leader.  
**Body JSON:**

| Field | Tipe | Aturan |
|---|---|---|
| `user_id` | integer | `required_without:identifier`; `exists:users,id` |
| `identifier` | string | `required_without:user_id`; `max:100`; dicocokkan persis dengan phone atau email setelah trim |

Kirim salah satu dari `user_id` atau `identifier`.

**Response sukses — HTTP 201**

```json
{
  "message": "Nama Kandidat berhasil ditambahkan sebagai anggota kelompok.",
  "data": {
    "id": 11,
    "group_id": 5,
    "user_id": 2,
    "member_role": "member",
    "joined_at": "2026-11-24T08:00:00.000000Z",
    "user": {
      "id": 2,
      "name": "Nama Kandidat",
      "phone": "081300000000",
      "email": "kandidat@example.com",
      "role": "warga"
    }
  }
}
```

**Error bisnis:**

- 404 `Akun Warga dengan nomor HP atau email tersebut tidak ditemukan.`
- 422 `Hanya akun ber-role Warga yang dapat ditambahkan ke dalam kelompok.`
- 422 `Warga tersebut sudah terdaftar sebagai anggota kelompok ini.`
- 403 jika pemanggil bukan Leader.

### `DELETE /api/groups/{groupId}/members/{memberUserId}` — Keluarkan Anggota

**Auth:** Sanctum; hanya Leader.  
**Path:** `groupId` dan `memberUserId` integer.  
**Body:** Tidak ada.

**Response — HTTP 200**

```json
{
  "message": "Anggota berhasil dikeluarkan dari kelompok."
}
```

**Error:**

- 404 `Anggota tersebut tidak ditemukan dalam kelompok ini.`
- 422 `Leader tidak dapat mengeluarkan dirinya sendiri dari kelompok.`
- 422 `Anggota tidak dapat dikeluarkan karena masih terlibat dalam pesanan atau lelang aktif milik kelompok.`
- 403 jika pemanggil bukan Leader.

Status aktif yang diperiksa: `pending`, `accepted`, `escrow_locked`, `bidding_active`.

### `POST /api/groups/{groupId}/leave` — Keluar dari Kelompok

**Auth:** Sanctum; anggota non-Leader.  
**Body:** Tidak ada.

**Response — HTTP 200**

```json
{
  "message": "Anda telah keluar dari kelompok Karang Taruna Melati."
}
```

**Error:**

- 403 `Anda bukan anggota kelompok ini.`
- 403 `Leader tidak dapat keluar dari kelompok secara langsung.`
- 422 `Anda tidak dapat keluar dari kelompok selama masih terlibat dalam pesanan atau lelang aktif milik kelompok.`

### `POST /api/groups/{groupId}/reupload-kyc` — Unggah Ulang Legalitas Kelompok

**Auth:** Sanctum; hanya Leader.  
**Body:** `multipart/form-data`.

| Field | Tipe | Aturan |
|---|---|---|
| `kyc_document` | file | `required`, `image`, MIME `jpeg,png,jpg`, maksimum 2048 KiB |

**Response — HTTP 200**

```json
{
  "message": "Dokumen legalitas kelompok berhasil diunggah ulang. Menunggu peninjauan Admin.",
  "data": {
    "id": 5,
    "leader_id": 1,
    "name": "Karang Taruna Melati",
    "kyc_document_url": "https://.../group-documents/...",
    "kyc_status": "pending",
    "kyc_rejection_reason": null,
    "is_verified": false,
    "wallet_balance": "500000.00"
  }
}
```

`data` adalah `$group->fresh()`, sehingga **tidak** menambahkan `latitude`, `longitude`, `leader`, `members`, atau `members_count` seperti list/detail.

**Error:**

- 422 `Dokumen kelompok sudah disetujui Admin dan tidak perlu diunggah ulang.`
- 403 jika bukan Leader.
- 422 untuk validasi file.

Tidak ada endpoint API admin untuk approve/reject KYC kelompok dalam route yang terdaftar.

---

## 3.4 Wallet & Duitku Top-Up

Semua endpoint wallet membutuhkan **Sanctum**. Wallet pribadi dan kelompok dapat diakses tanpa `kyc.verified` pada balance/history, sedangkan alur top-up memverifikasi status kelompok.

### `GET /api/wallet/balance` — Saldo Dompet

**Auth:** Sanctum.  
**Query:** `group_id` opsional.

**Personal — HTTP 200**

```json
{
  "message": "Berhasil mengambil data dompet",
  "data": {
    "saldo_tersedia": "250000.00",
    "saldo_tertahan": 0,
    "label": "Saldo Simulasi"
  }
}
```

**Kelompok — HTTP 200**

```json
{
  "message": "Berhasil mengambil data dompet kelompok.",
  "data": {
    "group_id": 5,
    "group_name": "Karang Taruna Melati",
    "saldo_tersedia": "500000.00",
    "saldo_tertahan": 0,
    "label": "Saldo Dompet Kelompok"
  }
}
```

**Error:** 403 dari `GroupContextService` jika role/keanggotaan/akses konteks tidak valid. Verifikasi KYC kelompok tidak diwajibkan untuk endpoint ini.

`saldo_tertahan` hanya menghitung escrow order dengan status `accepted` atau `escrow_locked`. Bid escrow pada lelang `bidding_active` tidak dihitung.

### `GET /api/wallet/history` — Riwayat Transaksi Dompet

**Auth:** Sanctum.  
**Query:** `group_id` opsional; `page` opsional.  
**Pagination:** 20 item/halaman.

**Personal — HTTP 200**

```json
{
  "message": "Berhasil mengambil riwayat transaksi",
  "data": {
    "current_page": 1,
    "data": [
      {
        "id": 20,
        "user_id": 1,
        "group_id": null,
        "order_id": null,
        "type": "topup",
        "amount": "250000.00",
        "balance_after": "250000.00",
        "description": "Top-up otomatis via Duitku (BC) #TOPUP-1-...",
        "idempotency_key": null,
        "created_at": "2026-11-24T08:00:00.000000Z"
      }
    ],
    "total": 1,
    "per_page": 20,
    "current_page": 1,
    "last_page": 1,
    "from": 1,
    "to": 1,
    "next_page_url": null,
    "prev_page_url": null,
    "first_page_url": "http://.../api/wallet/history?page=1",
    "last_page_url": "http://.../api/wallet/history?page=1",
    "path": "http://.../api/wallet/history",
    "links": []
  }
}
```

**Kelompok:** Envelope dan paginator sama, tetapi `message` menjadi `Berhasil mengambil riwayat transaksi kelompok.` Setiap item memuat relasi `user` yang hanya berisi `id,name`.

`Transaction` yang dikembalikan controller memilih field dan **tidak** memuat `updated_at`.

**Nilai `type`:** `escrow_hold`, `escrow_release`, `topup`. Nominal disimpan positif; arah dana dibedakan oleh `type` dan saldo setelah transaksi.

### `GET /api/wallet/payment-methods` — Daftar Metode Pembayaran Duitku

**Auth:** Sanctum.  
**Query:**

| Field | Tipe | Aturan |
|---|---|---|
| `amount` | integer | `nullable`, minimum 10000, maksimum 50000000; default 10000 |

**Response — HTTP 200**

```json
{
  "message": "Berhasil mengambil daftar metode pembayaran.",
  "data": []
}
```

`data` adalah array mentah hasil `paymentFee` dari Duitku. Backend **tidak** menetapkan schema item. Frontend harus menangani setiap item sebagai `Record<string, unknown>` dan menampilkan field yang benar-benar dikirim gateway. Jangan mengarang field `paymentMethod`, `paymentName`, fee, atau URL jika tidak ada di response runtime.

**Error — HTTP 502**

```json
{
  "message": "Gagal memuat metode pembayaran dari payment gateway.",
  "error": "..."
}
```

### `POST /api/wallet/topup` — Buat Invoice Top-Up

**Auth:** Sanctum.  
**Body JSON:**

| Field | Tipe | Aturan |
|---|---|---|
| `amount` | integer | `required`, minimum 10000, maksimum 50000000 |
| `payment_method` | string | `required`, `max:20`; diubah menjadi uppercase; tidak divalidasi dengan enum |
| `group_id` | integer | `nullable`, `exists:groups,id`; membutuhkan grup verified dan aktor anggota Warga |

Contoh:

```json
{
  "amount": 100000,
  "payment_method": "BC",
  "group_id": null
}
```

**Response sukses — HTTP 201**

```json
{
  "message": "Invoice top-up berhasil dibuat. Silakan selesaikan pembayaran sebelum waktu habis.",
  "data": {
    "id": 30,
    "user_id": 1,
    "group_id": null,
    "merchant_order_id": "TOPUP-1-1763971200-A1B2",
    "duitku_reference": null,
    "payment_method": "BC",
    "amount": "100000.00",
    "fee": "0.00",
    "payment_url": "https://...",
    "va_number": "1234567890",
    "qr_string": "000201010...",
    "status": "pending",
    "expires_at": "2026-11-24T09:00:00.000000Z",
    "paid_at": null,
    "created_at": "2026-11-24T08:00:00.000000Z",
    "updated_at": "2026-11-24T08:00:00.000000Z"
  }
}
```

Nilai `payment_url`, `va_number`, dan `qr_string` bergantung metode dan response Duitku; field yang tidak disediakan dapat `null` atau tidak muncul. Untuk top-up kelompok, `message` menjadi `Invoice top-up dompet kelompok (<nama>) berhasil dibuat. Silakan selesaikan pembayaran sebelum waktu habis.`

**Error:**

- 422 untuk validasi.
- 403 dari group context.
- 400 `{"message":"Gagal membuat permintaan top-up.","error":"..."}` jika pembuatan invoice gagal.

Merchant order ID dibuat server dengan pola `TOPUP-{userId}-{timestamp}-{4 huruf kapital acak}`. Client tidak mengirim `merchant_order_id`.

### `GET /api/wallet/topup/{merchantOrderId}` — Detail dan Sinkronisasi Status Top-Up

**Auth:** Sanctum.  
**Path:** `merchantOrderId` string.  
**Query:** `group_id` opsional; wajib sesuai konteks invoice.

**Response — HTTP 200**

```json
{
  "message": "Detail status top-up berhasil diambil.",
  "data": {
    "id": 30,
    "user_id": 1,
    "group_id": null,
    "merchant_order_id": "TOPUP-1-1763971200-A1B2",
    "duitku_reference": "DUITKU-REF",
    "payment_method": "BC",
    "amount": "100000.00",
    "fee": "0.00",
    "payment_url": "https://...",
    "va_number": "1234567890",
    "qr_string": null,
    "status": "paid",
    "expires_at": "2026-11-24T09:00:00.000000Z",
    "paid_at": "2026-11-24T08:10:00.000000Z",
    "created_at": "2026-11-24T08:00:00.000000Z",
    "updated_at": "2026-11-24T08:10:00.000000Z"
  },
  "current_wallet_balance": "350000.00"
}
```

**Error:** 404 jika invoice tidak dimiliki pemanggil dalam konteks tersebut; 403 dari group context.

Perilaku status:

- Jika lokal `pending`, backend mengecek Duitku.
- `statusCode="00"`: invoice menjadi `paid`, `paid_at` diisi, saldo ditambahkan.
- `statusCode="02"`: invoice menjadi `failed`.
- Pending yang melewati `expires_at`: menjadi `expired`.
- Error Duitku/parsing ditelan; response status lokal tetap dikembalikan.

`current_wallet_balance` berada di level atas dan berupa string cast `decimal:2`.

### `GET /api/wallet/topup-history` — Riwayat Top-Up

**Auth:** Sanctum.  
**Query:** `group_id` opsional; `page` opsional.  
**Pagination:** 15 item/halaman.

**Response — HTTP 200**

```json
{
  "message": "Riwayat top-up berhasil diambil.",
  "data": {
    "current_page": 1,
    "data": [
      {
        "id": 30,
        "user_id": 1,
        "group_id": null,
        "merchant_order_id": "TOPUP-1-1763971200-A1B2",
        "duitku_reference": null,
        "payment_method": "BC",
        "amount": "100000.00",
        "fee": "0.00",
        "payment_url": "https://...",
        "va_number": "1234567890",
        "qr_string": null,
        "status": "pending",
        "expires_at": "2026-11-24T09:00:00.000000Z",
        "paid_at": null,
        "created_at": "2026-11-24T08:00:00.000000Z",
        "updated_at": "2026-11-24T08:00:00.000000Z"
      }
    ],
    "total": 1,
    "per_page": 15,
    "current_page": 1,
    "last_page": 1,
    "from": 1,
    "to": 1,
    "next_page_url": null,
    "prev_page_url": null
  }
}
```

Untuk riwayat kelompok, response memuat relasi `user` dengan field `id,name`; validasi grup termasuk `approved` dan `is_verified`.

**Error:** 403 dari group context; 404 jika `group_id` yang dikirim tidak ditemukan di database.

---

## 3.5 Orders & Order Pool (Jual Beli & Hibah)

### Shape data order

Endpoint order memakai model `Order` yang sama dengan lelang. Berikut field dasar yang dapat muncul pada response full `select('*')`:

| Field | Tipe JSON umum | Keterangan |
|---|---|---|
| `id` | integer | ID order |
| `creator_id` | integer | User pembuat; selalu user, bukan group ID |
| `creator_group_id` | integer/null | Konteks kelompok pembuat |
| `taker_id` | integer/null | User pengambil/pemenang |
| `taker_group_id` | integer/null | Konteks kelompok pengambil/pemenang |
| `category_id` | integer | Kategori |
| `order_type` | string | `jual_beli`, `hibah`, atau `lelang` |
| `status` | string | `pending`, `bidding_active`, `escrow_locked`, `accepted`, `completed`, `canceled` |
| `photo_url` | string/null | URL foto utama |
| `base_price` | string/null | Harga pembuka lelang; cast `decimal:2` |
| `bid_increment` | number/string/null | Kenaikan bid; tanpa cast decimal |
| `auction_ends_at` | ISO-8601/null | Akhir lelang, cast datetime UTC |
| `estimated_weight` | string/null | Cast `decimal:2` |
| `actual_weight` | string/null | Cast `decimal:2` |
| `price_per_kg_snapshot` | number/string/null | Harga/kg saat order dibuat/diubah; tanpa cast |
| `total_price` | string/null | Cast `decimal:2` |
| `address_notes` | string/null | Catatan lokasi |
| `canceled_by` | integer/null | User yang membatalkan |
| `cancel_reason` | string/null | Alasan pembatalan/keberatan |
| `cancel_reason_code` | string/null | Kode alasan |
| `weighing_photo_url` | string/null | URL bukti timbang |
| `weighed_at` | ISO-8601/null | Waktu input berat aktual |
| `cancel_proof_url` | string/null | URL bukti pembatalan oleh taker |
| `photos` | string[]/null | Cast array |
| `anti_sniping_enabled` | boolean | Cast boolean |
| `created_at`, `updated_at`, `deleted_at` | ISO-8601/null | Timestamp; `deleted_at` ada karena soft delete |

`pickup_location` adalah kolom PostGIS dan disembunyikan pada response detail/action. Controller dapat menambahkan:

- `latitude`, `longitude` pada `GET /orders/{id}`.
- `pickup_location_geojson` pada create/update/accept dan detail, serta close lelang jika menang.

GeoJSON Point memakai urutan `[longitude, latitude]`:

```json
{
  "type": "Point",
  "coordinates": [106.816666, -6.2]
}
```

Relasi yang dimuat berbeda per endpoint: `category`, `creator:id,name,phone`, `creatorGroup:id,name`, `taker:id,name,phone`, `takerGroup:id,name`. Relasi yang tidak dimuat tidak muncul sebagai atribut.

### `POST /api/orders` — Buat Pesanan Jual Beli / Hibah

**Auth:** Sanctum + KYC.  
**Body JSON:**

| Field | Tipe | Aturan |
|---|---|---|
| `order_type` | string | `required`, enum `OrderType`, lalu dibatasi `in:jual_beli,hibah` |
| `category_id` | integer | `required`, `exists:categories,id` |
| `estimated_weight` | number | `required`, minimum 1 kg |
| `photo_url` | string | `required`, `max:500` |
| `photos` | string[] | `nullable`, maksimum 3 item |
| `photos.*` | string | `max:500` |
| `latitude` | number | `required`, `-90..90` |
| `longitude` | number | `required`, `-180..180` |
| `address_notes` | string | `nullable`, `max:255` |
| `group_id` | integer | `nullable`, `exists:groups,id`; group context verified |

**Response sukses — HTTP 201**

```json
{
  "message": "Pesanan berhasil dibuat dan sedang disiarkan ke pengguna terdekat.",
  "data": {
    "id": 101,
    "creator_id": 1,
    "creator_group_id": null,
    "taker_id": null,
    "taker_group_id": null,
    "category_id": 3,
    "order_type": "jual_beli",
    "status": "pending",
    "photo_url": "https://.../orders/foto.jpg",
    "base_price": null,
    "bid_increment": null,
    "auction_ends_at": null,
    "estimated_weight": "12.50",
    "actual_weight": null,
    "price_per_kg_snapshot": 3000,
    "total_price": null,
    "address_notes": "Depan pos ronda",
    "canceled_by": null,
    "cancel_reason": null,
    "cancel_reason_code": null,
    "weighing_photo_url": null,
    "weighed_at": null,
    "cancel_proof_url": null,
    "photos": ["https://.../orders/foto.jpg"],
    "anti_sniping_enabled": false,
    "created_at": "2026-11-24T08:00:00.000000Z",
    "updated_at": "2026-11-24T08:00:00.000000Z",
    "deleted_at": null,
    "category": { "id": 3, "parent_id": 1, "name": "Plastik", "price_per_kg": 3000, "is_active": true },
    "creator_group": null,
    "pickup_location_geojson": { "type": "Point", "coordinates": [106.816666, -6.2] }
  }
}
```

**Error:**

- 422 untuk validasi.
- 403 dari policy/group context/Kartu Kuning.
- 403 `Anda sedang dalam jeda Kartu Kuning dan tidak dapat membuat pesanan baru hingga <tanggal>` jika personal non-hibah dan sedang terkena sanksi. Hibah tetap boleh.
- 404 jika kategori valid secara validation tetapi hilang saat query lanjutan.

`lelang` harus dibuat melalui `POST /api/auctions`. Jika `photos` kosong/tidak dikirim, backend memakai `[photo_url]`. Snapshot harga untuk `jual_beli` adalah harga kategori; untuk `hibah` adalah `0`.

### `GET /api/orders/{id}` — Detail Pesanan

**Auth:** Sanctum + KYC.  
**Path:** `id` integer.  
**Catatan akses:** tidak ada pembatasan creator/taker; user lolos KYC dapat membaca detail order mana pun yang ditemukan.

**Response — HTTP 200**

```json
{
  "message": "Berhasil mengambil detail pesanan.",
  "data": {
    "id": 101,
    "creator_id": 1,
    "creator_group_id": null,
    "taker_id": null,
    "taker_group_id": null,
    "category_id": 3,
    "order_type": "jual_beli",
    "status": "pending",
    "estimated_weight": "12.50",
    "actual_weight": null,
    "price_per_kg_snapshot": 3000,
    "total_price": null,
    "photo_url": "https://.../orders/foto.jpg",
    "photos": ["https://.../orders/foto.jpg"],
    "address_notes": "Depan pos ronda",
    "base_price": null,
    "bid_increment": null,
    "auction_ends_at": null,
    "anti_sniping_enabled": false,
    "canceled_by": null,
    "cancel_reason": null,
    "cancel_reason_code": null,
    "weighing_photo_url": null,
    "weighed_at": null,
    "cancel_proof_url": null,
    "created_at": "2026-11-24T08:00:00.000000Z",
    "updated_at": "2026-11-24T08:00:00.000000Z",
    "deleted_at": null,
    "latitude": -6.2,
    "longitude": 106.816666,
    "pickup_location_geojson": { "type": "Point", "coordinates": [106.816666, -6.2] },
    "creator": { "id": 1, "name": "Nama Pembuat", "phone": "0812" },
    "creator_group": null,
    "taker": null,
    "taker_group": null,
    "category": { "id": 3, "parent_id": 1, "name": "Plastik", "price_per_kg": 3000, "is_active": true }
  },
  "meta": {
    "can_edit": true,
    "can_delete": true
  }
}
```

**Error:** 404 jika ID tidak ditemukan; 403 dari middleware KYC.

Jika `photos` kosong tetapi `photo_url` ada, controller menambahkan `photos=[photo_url]`.

### `PUT /api/orders/{id}` dan `PATCH /api/orders/{id}` — Update Pesanan

**Auth:** Sanctum + KYC.  
**Handler/validasi:** Keduanya memakai `UpdateOrderRequest` dan `OrderController::update`.  
**Prasyarat:** creator/anggota creator group; status `pending`; `taker_id` dan `taker_group_id` null.

| Field | Tipe | Aturan |
|---|---|---|
| `category_id` | integer | `sometimes`, `required`, `exists:categories,id` |
| `estimated_weight` | number | `sometimes`, `required`, minimum 1 |
| `photo_url` | string | `sometimes`, `required`, `max:500` |
| `latitude` | number | `sometimes`, `required_with:longitude`, `-90..90` |
| `longitude` | number | `sometimes`, `required_with:latitude`, `-180..180` |
| `address_notes` | string | `sometimes`, `nullable`, `max:255` |

`photos` **tidak** ada di `rules()`, tetapi controller membacanya langsung dari request. Jika berupa array dan tidak kosong, hanya tiga item pertama dipakai untuk mengubah `photos` dan `photo_url`. Jika `photos` kosong dan `photo_url` dikirim, `photos` di-reset menjadi `[photo_url]`. Client tetap sebaiknya mengirim array string maksimal tiga item meskipun backend tidak memvalidasinya di update.

**Response sukses — HTTP 200**

```json
{
  "message": "Pesanan berhasil diperbarui.",
  "data": {
    "id": 101,
    "status": "pending",
    "category_id": 3,
    "estimated_weight": "15.00",
    "photo_url": "https://.../orders/foto-baru.jpg",
    "photos": ["https://.../orders/foto-baru.jpg"],
    "price_per_kg_snapshot": 3000,
    "address_notes": "Alamat baru",
    "category": { "id": 3, "name": "Plastik", "price_per_kg": 3000 },
    "creator_group": null,
    "pickup_location_geojson": { "type": "Point", "coordinates": [106.816666, -6.2] }
  }
}
```

Contoh `data` diringkas; response sebenarnya full model `Order` dengan field yang sama seperti create.

**Pesan validasi khusus:**

- `Kategori sampah yang dipilih tidak valid.`
- `Berat estimasi minimal adalah 1 kg.`
- `Latitude wajib diisi apabila longitude diperbarui.`
- `Longitude wajib diisi apabila latitude diperbarui.`

**Error bisnis:**

- 403 `Anda tidak berhak mengubah pesanan ini.`
- 403 `Pesanan baru saja diambil oleh mitra/kelompok sehingga tidak lagi dapat diubah.`
- 403 dari `OrderPolicy` untuk personal.
- 400 `{"message":"Gagal memperbarui pesanan.","error":"..."}` untuk exception transaksi.

### `DELETE /api/orders/{id}` — Hapus Pesanan

**Auth:** Sanctum + KYC.  
**Prasyarat:** creator/anggota creator group; `pending`; belum ada taker personal/grup.

**Response — HTTP 200**

```json
{
  "message": "Pesanan berhasil dihapus."
}
```

Ini soft delete. `deleted_at` diisi, tetapi data tidak muncul lagi pada query normal.

**Error:**

- 403 `Anda tidak berhak menghapus pesanan ini.`
- 403 `Pesanan baru saja diambil oleh mitra/kelompok sehingga tidak dapat dihapus.`
- 400 `{"message":"Gagal menghapus pesanan.","error":"..."}`.

### `GET /api/orders/history` — Riwayat Pesanan Personal / Kelompok

**Auth:** Sanctum; **tanpa** middleware KYC.  
**Query:** `group_id` opsional; `page` opsional.  
**Pagination:** 20 item/halaman, terbaru dulu.

**Response — HTTP 200**

```json
{
  "message": "Berhasil mengambil riwayat pesanan",
  "data": {
    "current_page": 1,
    "data": [
      {
        "id": 101,
        "creator_id": 1,
        "creator_group_id": null,
        "taker_id": null,
        "taker_group_id": null,
        "category_id": 3,
        "order_type": "jual_beli",
        "status": "completed",
        "estimated_weight": "12.50",
        "actual_weight": "12.30",
        "price_per_kg_snapshot": 3000,
        "total_price": "36900.00",
        "photo_url": "https://.../orders/foto.jpg",
        "photos": ["https://.../orders/foto.jpg"],
        "created_at": "2026-11-24T08:00:00.000000Z",
        "category": { "id": 3, "name": "Plastik", "price_per_kg": 3000 },
        "creator": { "id": 1, "name": "Nama Pembuat" },
        "creator_group": null,
        "taker": null,
        "taker_group": null
      }
    ],
    "total": 1,
    "per_page": 20,
    "current_page": 1,
    "last_page": 1,
    "from": 1,
    "to": 1,
    "next_page_url": null,
    "prev_page_url": null
  }
}
```

Query select hanya field yang ditunjukkan, sehingga tidak mengembalikan `base_price`, `bid_increment`, `auction_ends_at`, cancellation fields, `weighed_at`, `weighing_photo_url`, `updated_at`, atau GeoJSON. Relasi kategori/creator/taker/grup dimuat, tetapi ringkas.

**Error:** 403 dari group context jika role/keanggotaan tidak valid. Verifikasi KYC grup tidak diwajibkan pada history.

### `GET /api/orders/available` — Bursa Pesanan Terdekat

**Auth:** Sanctum + KYC.  
**Query:**

| Field | Tipe | Aturan |
|---|---|---|
| `latitude` | number | `required`, `-90..90` |
| `longitude` | number | `required`, `-180..180` |
| `radius` | number | `nullable`, minimum 100 meter, maksimum 10000 meter |
| `group_id` | integer | `nullable`, `exists:groups,id`; group context verified |

Aturan radius:

- Warga personal: default 2000 m dan dipaksa maksimum 2000 m.
- Mitra personal/kelompok: default 5000 m, maksimum sesuai input 10000 m.

**Response — HTTP 200**

```json
{
  "message": "Berhasil mengambil bursa pesanan",
  "data": {
    "current_page": 1,
    "data": [
      {
        "id": 102,
        "creator_id": 2,
        "creator_group_id": null,
        "category_id": 4,
        "order_type": "hibah",
        "status": "pending",
        "estimated_weight": "4.00",
        "price_per_kg_snapshot": 0,
        "photo_url": "https://.../orders/hibah.jpg",
        "created_at": "2026-11-24T08:00:00.000000Z",
        "distance_meters": 125.5,
        "creator": { "id": 2, "name": "Nama Pembuat" },
        "creator_group": null,
        "category": { "id": 4, "name": "Kaca", "price_per_kg": 1000, "is_active": true }
      }
    ],
    "total": 1,
    "per_page": 20,
    "current_page": 1,
    "last_page": 1,
    "from": 1,
    "to": 1,
    "next_page_url": null,
    "prev_page_url": null
  }
}
```

`distance_meters` dihitung `ST_Distance` dan dibulatkan dua desimal. Item list **tidak** memuat `photos`, `latitude`, `longitude`, `pickup_location_geojson`, actual weight, atau total price. Ambil detail sebelum menampilkan galeri/koordinat.

**Error:** 422 untuk validasi; 403 dari KYC/group context.

### `POST /api/orders/{id}/accept` — Ambil Pesanan

**Auth:** Sanctum + KYC.  
**Body JSON:**

| Field | Tipe | Aturan |
|---|---|---|
| `group_id` | integer | `nullable`, `exists:groups,id`; group context verified |
| `latitude` | number | `nullable` secara umum; `required` untuk Warga personal; `-90..90` |
| `longitude` | number | `nullable` secara umum; `required` untuk Warga personal; `-180..180` |

**Response sukses — HTTP 200**

```json
{
  "message": "Pesanan berhasil diambil! Silakan ikuti rute ke lokasi penjemputan.",
  "data": {
    "id": 101,
    "creator_id": 1,
    "creator_group_id": null,
    "taker_id": 2,
    "taker_group_id": null,
    "category_id": 3,
    "order_type": "jual_beli",
    "status": "accepted",
    "estimated_weight": "12.50",
    "actual_weight": null,
    "price_per_kg_snapshot": 3000,
    "total_price": null,
    "photo_url": "https://.../orders/foto.jpg",
    "photos": ["https://.../orders/foto.jpg"],
    "pickup_location_geojson": { "type": "Point", "coordinates": [106.816666, -6.2] },
    "creator": { "id": 1, "name": "Nama Pembuat", "phone": "0812" },
    "creator_group": null,
    "taker_group": null,
    "category": { "id": 3, "name": "Plastik", "price_per_kg": 3000 }
  }
}
```

Contoh `data` diringkas; response full model dengan field create/action.

**Error bisnis — HTTP 400**

```json
{
  "message": "Gagal menerima pesanan.",
  "error": "<penyebab>"
}
```

Pesan `error` yang mungkin:

- `Pesanan sudah diambil pengguna lain atau telah dibatalkan.`
- `Lokasi Anda berada lebih dari 2 km dari titik penjemputan hibah.`
- `Batas maksimal 1 pesanan berjalan untuk Warga telah tercapai.`
- `Batas maksimal 3 pesanan berjalan untuk Mitra telah tercapai.`
- `Batas maksimal 3 pesanan berjalan untuk Kelompok telah tercapai.`
- `Saldo tidak mencukupi. Sisa saldo: Rp ...`
- `Saldo kelompok (...) tidak mencukupi. Sisa saldo kelompok: Rp ...`

Policy/middleware dapat mengembalikan 403, bukan 400. 404 muncul jika order tidak ada pada pemeriksaan awal.

### `POST /api/orders/{id}/weigh` — Input Berat Aktual

**Auth:** Sanctum + KYC.  
**Aktor:** taker personal atau anggota taker group.  
**Body JSON:**

| Field | Tipe | Aturan |
|---|---|---|
| `actual_weight` | number | `required`, minimum 0.1 |
| `weighing_photo_url` | string | `required`, `max:500`; URL hasil upload |

**Response — HTTP 200**

```json
{
  "message": "Berat aktual berhasil disimpan. Menunggu persetujuan pembuat pesanan.",
  "data": {
    "id": 101,
    "status": "accepted",
    "actual_weight": "12.30",
    "weighed_at": "2026-11-24T08:20:00.000000Z",
    "weighing_photo_url": "https://.../weighings/timbang.jpg",
    "total_price": "36900.00",
    "taker": { "id": 2, "name": "Nama Pengambil", "phone": "0813" },
    "taker_group": null,
    "creator_group": null
  }
}
```

Response `data` adalah full fresh Order, tetapi hanya memuat relasi `taker`, `takerGroup`, `creatorGroup`; tidak memuat category, creator, `meta`, atau GeoJSON. `pickup_location` disembunyikan.

Status tetap `accepted`. Hibah mendapat `total_price=0`; lelang mempertahankan total harga bid.

**Error:**

- 403 `Anda bukan anggota kelompok pengambil pesanan ini.` atau `Anda tidak berhak melakukan aksi pengambil pada pesanan ini.`
- 400 `{"message":"Gagal menyimpan berat aktual.","error":"Berat aktual sudah pernah diinput dan sedang menunggu persetujuan pembuat pesanan."}`.
- 404 jika order tidak ada atau statusnya bukan accepted pada query awal.

### `POST /api/orders/{id}/approve` — Setujui Transaksi dan Cairkan Escrow

**Auth:** Sanctum + KYC.  
**Aktor:** creator personal atau anggota creator group.  
**Body:** Tidak ada.

**Response — HTTP 200**

```json
{
  "message": "Transaksi berhasil disetujui!"
}
```

**Error:**

- 400 `Pihak pengambil belum memasukkan berat aktual.` jika `actual_weight=null`.
- 400 `{"message":"Gagal menyetujui transaksi.","error":"..."}` untuk exception transaksi, termasuk saldo tambahan tidak cukup.
- 403 `Anda bukan anggota kelompok pembuat pesanan ini.` atau `Anda tidak berhak melakukan aksi pada pesanan milik pengguna lain.`
- 404 jika order tidak ada atau statusnya bukan accepted.

Endpoint tidak mengembalikan data order. Setelah sukses, ambil ulang detail/history.

### `POST /api/orders/{id}/objection` — Keberatan Pembuat

**Auth:** Sanctum + KYC.  
**Aktor:** creator personal atau anggota creator group.  
**Body JSON:**

| Field | Tipe | Aturan |
|---|---|---|
| `cancel_reason_code` | string | `required`, `in:seller_objection_weight,seller_objection_goods,seller_objection_other` |
| `cancel_reason` | string | `required`, `max:255` |

**Response — HTTP 200**

```json
{
  "message": "Transaksi dibatalkan via keberatan."
}
```

**Error:**

- 400 `Pesanan belum ditimbang atau status tidak valid.` jika actual weight kosong.
- 400 `{"message":"<exception>"}` untuk kegagalan lain; response catch tidak memuat key `error`.
- 403 jika bukan creator/anggota creator group.
- 404 jika order tidak ada/bukan accepted pada query awal.

Refund 100% sisa escrow untuk `jual_beli`/`lelang`. Hibah tidak punya escrow. Tiga keberatan personal dalam rentang sanksi memicu Kartu Kuning 24 jam; keberatan atas nama kelompok tidak mencatat sanksi personal.

### `POST /api/orders/{id}/cancel-creator` — Batalkan oleh Pembuat

**Auth:** Sanctum + KYC.  
**Aktor:** creator personal atau anggota creator group.  
**Body JSON:**

| Field | Tipe | Aturan |
|---|---|---|
| `cancel_reason` | string | `required`, `max:255` |

**Response — HTTP 200**

```json
{
  "message": "Pesanan berhasil dibatalkan oleh pembuat pesanan."
}
```

**Error:**

- 400 `Pesanan sudah ditimbang. Silakan gunakan fitur Ajukan Keberatan.`
- 400 `{"message":"Gagal membatalkan pesanan.","error":"..."}`.
- 403 `Anda tidak berhak membatalkan pesanan ini.`.
- 404 jika order tidak ada atau statusnya bukan pending/accepted pada query awal.

Server mengisi `cancel_reason_code=creator_canceled`. Jika order sudah accepted dan bertipe jual beli/lelang, sisa escrow aktif dikembalikan ke wallet taker.

### `POST /api/orders/{id}/cancel` — Pembatalan Zero Penalty oleh Pengambil

**Auth:** Sanctum + KYC.  
**Aktor:** taker personal atau anggota taker group.  
**Body JSON:**

| Field | Tipe | Aturan |
|---|---|---|
| `cancel_reason_code` | string | `required`, `max:100`; string bebas, bukan enum |
| `cancel_reason` | string | `required`, `max:255` |
| `cancel_proof_url` | string | `required`, `max:500`; URL hasil upload |

**Response — HTTP 200**

```json
{
  "message": "Pesanan berhasil dibatalkan tanpa denda (Zero Penalty)."
}
```

**Error:**

- 400 `{"message":"Gagal membatalkan","error":"<exception>"}`.
- 403 jika bukan taker/anggota taker group.
- 404 jika order tidak ada atau statusnya bukan accepted.
- 422 untuk validasi body.

Dapat dipanggil sebelum atau sesudah weigh. Refund 100% sisa escrow untuk jual beli/lelang; status menjadi `canceled`, `canceled_by` diisi user aktor.

### `POST /api/orders/{id}/location` — Pancarkan Lokasi Pengambil

**Auth:** Sanctum + KYC.  
**Aktor:** taker personal atau anggota taker group.  
**Body JSON:**

| Field | Tipe | Aturan |
|---|---|---|
| `latitude` | number | `required`, `-90..90` |
| `longitude` | number | `required`, `-180..180` |

**Response — HTTP 200**

```json
{
  "message": "Lokasi dipancarkan"
}
```

**Error:** 422 untuk validasi; 403 jika bukan taker/anggota taker group; 404 jika order tidak ada/bukan accepted.

Controller memanggil event `MitraLocationUpdated`. Dokumen ini tidak menetapkan channel, transport WebSocket/Pusher, atau format event karena konfigurasi tersebut tidak ditemukan di source. Frontend tidak boleh menganggap lokasi realtime tersedia hanya berdasarkan respons ini.

---

## 3.6 Auctions & Bidding (Lelang)

Semua endpoint lelang membutuhkan **Sanctum + KYC**. `GET /api/auctions/history` tetap memerlukan Sanctum tetapi tidak memakai middleware KYC.

### Shape data lelang

Lelang disimpan pada tabel `orders` dengan `order_type=lelang`. Selain field dasar order, response lelang menekankan:

- `base_price`: string cast `decimal:2`.
- `bid_increment`: server mengisi `5000` saat create; tipe JSON dapat number/string.
- `auction_ends_at`: ISO-8601 UTC.
- `anti_sniping_enabled`: boolean.
- `status`: awalnya `bidding_active`, lalu `accepted` jika ada pemenang atau `canceled` jika tidak ada bid/waktu habis.
- `bids_count`: hanya pada detail lelang.
- `highest_bid`: pada detail dan daftar lelang aktif; `null` jika belum ada bid; tipe number/string.

### `POST /api/auctions` — Buka Lelang

**Body JSON:**

| Field | Tipe | Aturan |
|---|---|---|
| `category_id` | integer | `required`, `exists:categories,id` |
| `estimated_weight` | number | `required`, minimum 5; **tanpa** maximum saat create |
| `photo_url` | string | `required`, `max:500` |
| `photos` | string[] | `nullable`, maksimum 3 item |
| `photos.*` | string | `max:500` |
| `latitude` | number | `required`, `-90..90` |
| `longitude` | number | `required`, `-180..180` |
| `address_notes` | string | `nullable`, `max:255` |
| `base_price` | number | `required`, minimum 1000 |
| `duration_hours` | integer | `required`, `in:3,6,9,12` |
| `anti_sniping_enabled` | boolean | `nullable`; default false |
| `group_id` | integer | `nullable`, `exists:groups,id`; group context verified |

**Response sukses — HTTP 201**

```json
{
  "message": "Lelang berhasil dibuka hingga 2026-11-24 12:00:00",
  "data": {
    "id": 201,
    "creator_id": 2,
    "creator_group_id": null,
    "taker_id": null,
    "taker_group_id": null,
    "category_id": 3,
    "order_type": "lelang",
    "status": "bidding_active",
    "estimated_weight": "10.00",
    "actual_weight": null,
    "price_per_kg_snapshot": 3000,
    "total_price": null,
    "base_price": "100000.00",
    "bid_increment": 5000,
    "auction_ends_at": "2026-11-24T12:00:00.000000Z",
    "anti_sniping_enabled": true,
    "photo_url": "https://.../orders/lelang.jpg",
    "photos": ["https://.../orders/lelang.jpg"],
    "address_notes": "Depan pos ronda",
    "category": { "id": 3, "name": "Plastik", "price_per_kg": 3000 },
    "creator_group": null,
    "pickup_location_geojson": { "type": "Point", "coordinates": [106.816666, -6.2] }
  }
}
```

**Error:**

- 422 untuk validasi. Pesan durasi: `Durasi lelang wajib dipilih dari opsi yang tersedia: 3, 6, 9, atau 12 jam.`
- 403 dari policy/group context/Kartu Kuning. Kartu Kuning memblokir pembuatan lelang personal, tetapi tidak memblokir pembuatan atas nama kelompok.

Backend menghitung `auction_ends_at` dari waktu server dan mengirim delayed `CloseAuctionJob`.

### `GET /api/auctions/{id}` — Detail Lelang

**Path:** `id` integer; query hanya mengambil `order_type=lelang`.

**Response — HTTP 200**

```json
{
  "message": "Berhasil mengambil detail lelang.",
  "data": {
    "id": 201,
    "creator_id": 2,
    "creator_group_id": null,
    "taker_id": null,
    "taker_group_id": null,
    "category_id": 3,
    "order_type": "lelang",
    "status": "bidding_active",
    "estimated_weight": "10.00",
    "actual_weight": null,
    "price_per_kg_snapshot": 3000,
    "total_price": null,
    "base_price": "100000.00",
    "bid_increment": 5000,
    "auction_ends_at": "2026-11-24T12:00:00.000000Z",
    "anti_sniping_enabled": true,
    "photo_url": "https://.../orders/lelang.jpg",
    "photos": ["https://.../orders/lelang.jpg"],
    "bids_count": 2,
    "highest_bid": 110000,
    "latitude": -6.2,
    "longitude": 106.816666,
    "pickup_location_geojson": { "type": "Point", "coordinates": [106.816666, -6.2] },
    "creator": { "id": 2, "name": "Nama Pembuat", "phone": "0812" },
    "creator_group": null,
    "taker": null,
    "taker_group": null,
    "category": { "id": 3, "name": "Plastik", "price_per_kg": 3000 }
  },
  "meta": {
    "can_edit": false,
    "can_delete": false,
    "can_cancel_with_refund": true
  }
}
```

**Error:** 404 jika ID tidak ada atau bukan lelang; 403 dari middleware KYC.

`highest_bid` dapat berupa number/string dan bernilai null sebelum ada bid. Response detail **tidak** memuat daftar bid; tidak ada endpoint list bid yang terdaftar.

### `PUT /api/auctions/{id}` dan `PATCH /api/auctions/{id}` — Update Lelang

**Handler/validasi:** `UpdateAuctionRequest` dan `AuctionController::update`.  
**Prasyarat:** creator/anggota creator group; `bidding_active`; `bids_count=0`.

| Field | Tipe | Aturan |
|---|---|---|
| `category_id` | integer | `sometimes`, `required`, `exists:categories,id` |
| `estimated_weight` | number | `sometimes`, `required`, minimum 5, maksimum 10000 |
| `base_price` | number | `sometimes`, `required`, minimum 1000 |
| `duration_hours` | integer | `sometimes`, `required`, `in:3,6,9,12` |
| `anti_sniping_enabled` | boolean | `sometimes`, boolean |
| `photo_url` | string | `sometimes`, `required`, `max:500` |
| `latitude` | number | `sometimes`, `required_with:longitude`, `-90..90` |
| `longitude` | number | `sometimes`, `required_with:latitude`, `-180..180` |
| `address_notes` | string | `sometimes`, `nullable`, `max:255` |

`photos` tidak divalidasi FormRequest, tetapi dibaca langsung, dipotong maksimum tiga item, dan mengubah `photos` serta `photo_url` jika array tidak kosong.

**Response — HTTP 200**

```json
{
  "message": "Detail lelang berhasil diperbarui.",
  "data": {
    "id": 201,
    "status": "bidding_active",
    "base_price": "120000.00",
    "estimated_weight": "12.00",
    "anti_sniping_enabled": false,
    "auction_ends_at": "2026-11-24T15:00:00.000000Z",
    "photo_url": "https://.../orders/lelang-baru.jpg",
    "photos": ["https://.../orders/lelang-baru.jpg"],
    "category": { "id": 3, "name": "Plastik", "price_per_kg": 3000 },
    "creator_group": null,
    "pickup_location_geojson": { "type": "Point", "coordinates": [106.816666, -6.2] }
  }
}
```

Contoh `data` diringkas; response full Order.

Perubahan `duration_hours` menghitung ulang `auction_ends_at = now() + duration`, bukan menambahkan waktu ke end lama. Job close baru didispatch jika duration diubah.

**Pesan validasi khusus:**

- `Kategori sampah yang dipilih tidak valid.`
- `Berat estimasi minimal untuk lelang adalah 5 kg.`
- `Harga pembuka lelang minimal adalah Rp 1.000.`
- `Durasi lelang wajib dipilih dari opsi yang tersedia: 3, 6, 9, atau 12 jam.`
- `Nilai pengaturan anti-sniping harus berupa boolean (true/false).`
- `Latitude wajib diisi apabila longitude diperbarui.`
- `Longitude wajib diisi apabila latitude diperbarui.`

**Error bisnis:**

- 403 `Anda tidak berhak mengubah lelang ini.`
- 403 `Lelang sudah tidak aktif sehingga tidak dapat diubah.`
- 403 `Lelang tidak dapat diubah karena sudah ada penawaran masuk dari mitra/kelompok.`
- 400 `{"message":"Gagal memperbarui lelang.","error":"..."}`, termasuk jika ID lelang tidak ditemukan karena `firstOrFail()` berada di dalam `try`.

### `DELETE /api/auctions/{id}` — Hapus Lelang Tanpa Bid

**Auth:** Sanctum + KYC.  
**Prasyarat:** creator/anggota creator group; `bidding_active`; `bids_count=0`.

**Response — HTTP 200**

```json
{
  "message": "Lelang berhasil dihapus tanpa penalti karena belum ada penawaran masuk."
}
```

**Error:**

- 403 `Anda tidak berhak menghapus lelang ini.`
- 403 `Lelang sudah tidak aktif sehingga tidak dapat dihapus.`
- 403 `Lelang sudah memiliki penawaran masuk. Gunakan fitur pembatalan lelang resmi agar saldo escrow penawar tertinggi dikembalikan.`
- 400 `{"message":"Gagal menghapus lelang.","error":"..."}`, termasuk jika ID lelang tidak ditemukan karena `firstOrFail()` berada di dalam `try`.

Ini soft delete.

### `POST /api/auctions/{id}/cancel` — Batalkan Lelang Aktif dan Refund Bid

**Auth:** Sanctum + KYC.  
**Aktor:** creator personal atau anggota creator group.  
**Body JSON:**

| Field | Tipe | Aturan |
|---|---|---|
| `cancel_reason` | string | `required`, `max:255` |

**Response — HTTP 200**

```json
{
  "message": "Lelang berhasil dibatalkan. Saldo escrow penawar tertinggi telah dikembalikan 100%."
}
```

**Error:**

- 403 `Anda tidak berhak membatalkan lelang ini.`
- 400 `Lelang tidak dalam status aktif untuk dibatalkan.`
- 400 `{"message":"Gagal membatalkan lelang.","error":"..."}`, termasuk jika ID lelang tidak ditemukan karena `firstOrFail()` berada di dalam `try`.

Server mengisi `cancel_reason_code=creator_canceled_auction`. Sisa escrow bidder tertinggi dikembalikan ke wallet personal atau kelompoknya. Endpoint ini tidak mewajibkan adanya bid; tanpa bid, status langsung `canceled` dan pesan sukses tetap sama. Panggilan pencatatan sanksi di source bersifat kondisional `method_exists()`, tetapi `SanctionService` tidak memiliki `recordViolation`/`applySanction`; akibatnya sanksi tidak dipanggil.

### `POST /api/auctions/{id}/bid` — Ajukan Bid

**Body JSON:**

| Field | Tipe | Aturan |
|---|---|---|
| `bid_amount` | number | `required`, minimum 1 |
| `group_id` | integer | `nullable`, `exists:groups,id`; group context verified |

**Response — HTTP 200**

```json
{
  "message": "Tawaran berhasil diajukan dan dana escrow ditahan!",
  "data": {
    "id": 50,
    "order_id": 201,
    "taker_id": 3,
    "group_id": null,
    "bid_amount": 110000,
    "is_winner": false,
    "created_at": "2026-11-24T09:00:00.000000Z",
    "taker": { "id": 3, "name": "Nama Penawar" },
    "group": null
  }
}
```

`is_winner` dapat tidak muncul pada response create karena Eloquent tidak selalu memuat DB default setelah `create()`. `group` dapat `null`. `bid_amount` tidak memiliki cast dan dapat number/string.

**Error bisnis — HTTP 400**

```json
{
  "message": "Tawaran harus minimal Rp 105.000"
}
```

Pesan lain:

- `Lelang sudah ditutup.`
- `Anda sudah menjadi penawar tertinggi saat ini.`
- `Kelompok Anda sudah menjadi penawar tertinggi saat ini.`
- Pesan saldo tidak cukup dari `WalletService`.

**Error lain:**

- 403 dari policy/group context.
- 403 `Anda tidak dapat menawar lelang yang dibuat oleh kelompok Anda sendiri.`
- 403 `Kelompok tidak dapat menawar lelang yang dibuat oleh kelompok sendiri.`
- 404 jika order tidak ditemukan atau tidak `bidding_active` pada query awal.
- 422 untuk validasi body.

Bid baru hanya diterima jika `now() < auction_ends_at`. Minimum efektif adalah `base_price` untuk bid pertama atau `highest_bid + bid_increment` untuk bid berikutnya. Backend mengembalikan escrow bidder tertinggi sebelumnya lalu menahan escrow bid baru 100%.

### `POST /api/auctions/{id}/close` — Tutup Lelang / Tentukan Pemenang

**Auth:** Sanctum + KYC.  
**Body:** Tidak ada.

**Hak akses:**

- Sebelum `auction_ends_at`: hanya creator/anggota creator group.
- Setelah `auction_ends_at`: creator atau bidder tertinggi/anggota grup bidder tertinggi.

**Response jika ada pemenang — HTTP 200**

```json
{
  "message": "Lelang ditutup! Pemenang telah ditetapkan dan siap melakukan penjemputan.",
  "data": {
    "id": 201,
    "creator_id": 2,
    "creator_group_id": null,
    "taker_id": 3,
    "taker_group_id": null,
    "order_type": "lelang",
    "status": "accepted",
    "estimated_weight": "10.00",
    "actual_weight": null,
    "base_price": "100000.00",
    "bid_increment": 5000,
    "total_price": "110000.00",
    "auction_ends_at": "2026-11-24T12:00:00.000000Z",
    "anti_sniping_enabled": true,
    "photo_url": "https://.../orders/lelang.jpg",
    "photos": ["https://.../orders/lelang.jpg"],
    "creator": { "id": 2, "name": "Nama Pembuat", "phone": "0812" },
    "creator_group": null,
    "taker": { "id": 3, "name": "Nama Pemenang", "phone": "0813" },
    "taker_group": null,
    "category": { "id": 3, "name": "Plastik", "price_per_kg": 3000 },
    "pickup_location_geojson": { "type": "Point", "coordinates": [106.816666, -6.2] }
  }
}
```

Contoh `data` diringkas; response full Order.

**Response jika tidak ada bid — HTTP 200**

```json
{
  "message": "Lelang ditutup tanpa penawar.",
  "data": {
    "id": 201,
    "order_type": "lelang",
    "status": "canceled",
    "cancel_reason_code": "auction_expired_no_bids",
    "creator": { "id": 2, "name": "Nama Pembuat", "phone": "0812" },
    "creator_group": null,
    "taker": null,
    "taker_group": null,
    "category": { "id": 3, "name": "Plastik", "price_per_kg": 3000 }
  }
}
```

Response no-bid **tidak** menambahkan `pickup_location_geojson`.

**Error:**

- 403 `Lelang belum berakhir. Hanya pembuat lelang yang dapat memilih pemenang lebih awal.`
- 403 `Anda tidak berhak menutup lelang ini.`
- 400 `Belum ada penawaran masuk. Lelang kosong tidak dapat ditutup lebih awal; gunakan fitur hapus lelang jika ingin membatalkan.`
- 400 `{"message":"<exception>"}` untuk kegagalan service/race.
- 400 `{"message":"<pesan exception>"}` jika ID lelang tidak ditemukan, karena `firstOrFail()` berada di dalam `try`.

Early close dengan bid mengisi `auction_ends_at=now()`. Setelah close, alur lanjutan memakai endpoint order: `weigh`, `approve`, `objection`, atau `cancel`.

### `GET /api/auctions/history` — Riwayat Lelang Personal / Kelompok

**Auth:** Sanctum; **tanpa** middleware KYC.  
**Query:** `group_id` opsional; `page` opsional.  
**Pagination:** 20 item/halaman, terbaru dulu.

**Response — HTTP 200**

```json
{
  "message": "Berhasil mengambil riwayat lelang",
  "data": {
    "current_page": 1,
    "data": [
      {
        "id": 201,
        "creator_id": 2,
        "creator_group_id": null,
        "taker_id": 3,
        "taker_group_id": null,
        "category_id": 3,
        "order_type": "lelang",
        "status": "accepted",
        "estimated_weight": "10.00",
        "actual_weight": null,
        "base_price": "100000.00",
        "total_price": "110000.00",
        "auction_ends_at": "2026-11-24T12:00:00.000000Z",
        "anti_sniping_enabled": true,
        "photo_url": "https://.../orders/lelang.jpg",
        "photos": ["https://.../orders/lelang.jpg"],
        "created_at": "2026-11-24T08:00:00.000000Z",
        "category": { "id": 3, "name": "Plastik", "price_per_kg": 3000 },
        "creator": { "id": 2, "name": "Nama Pembuat" },
        "creator_group": null,
        "taker": { "id": 3, "name": "Nama Pemenang" },
        "taker_group": null
      }
    ],
    "total": 1,
    "per_page": 20,
    "current_page": 1,
    "last_page": 1,
    "from": 1,
    "to": 1,
    "next_page_url": null,
    "prev_page_url": null
  }
}
```

Select history tidak memuat `bid_increment`, `price_per_kg_snapshot`, cancellation fields, `updated_at`, atau GeoJSON.

### `GET /api/auctions/available` — Bursa Lelang Aktif

**Auth:** Sanctum + KYC.  
**Akses:** Mitra personal atau anggota kelompok verified. Warga personal mendapat 403.  
**Query:** `group_id` opsional; `page` opsional.  
**Pagination:** 20 item/halaman, `auction_ends_at` paling dekat dulu.

**Response — HTTP 200**

```json
{
  "message": "Berhasil mengambil daftar lelang aktif",
  "data": {
    "current_page": 1,
    "data": [
      {
        "id": 201,
        "creator_id": 2,
        "creator_group_id": null,
        "category_id": 3,
        "order_type": "lelang",
        "status": "bidding_active",
        "estimated_weight": "10.00",
        "base_price": "100000.00",
        "bid_increment": 5000,
        "auction_ends_at": "2026-11-24T12:00:00.000000Z",
        "anti_sniping_enabled": true,
        "photo_url": "https://.../orders/lelang.jpg",
        "photos": ["https://.../orders/lelang.jpg"],
        "created_at": "2026-11-24T08:00:00.000000Z",
        "highest_bid": 110000,
        "creator": { "id": 2, "name": "Nama Pembuat" },
        "creator_group": null,
        "category": { "id": 3, "name": "Plastik", "price_per_kg": 3000 }
      }
    ],
    "total": 1,
    "per_page": 20,
    "current_page": 1,
    "last_page": 1,
    "from": 1,
    "to": 1,
    "next_page_url": null,
    "prev_page_url": null
  }
}
```

Query hanya memuat lelang `bidding_active` dengan `auction_ends_at > now()` dan mengeluarkan konteks creator pemanggil. Tidak ada filter radius/lokasi. `highest_bid` dapat null. Item list tidak memuat `bids_count`, `total_price`, actual weight, cancellation fields, atau GeoJSON.

**Error:** 403 `Akses bursa lelang hanya tersedia untuk Mitra atau Kelompok yang sudah diverifikasi.`; 403 dari group context; 404 jika `group_id` tidak ditemukan di database.

---

## 3.7 Dev / Sandbox Helpers

### `POST /api/dev/simulate-duitku-pay` — Simulasi Pembayaran Duitku

**Auth:** Public.  
**Rate limit:** Tidak ada throttle eksplisit.  
**Availability:** Route hanya didaftarkan jika `APP_ENV=local` dan `DUITKU_SANDBOX=true`. Controller juga memeriksa kedua kondisi tersebut.  
**Body JSON:**

| Field | Tipe | Aturan |
|---|---|---|
| `merchant_order_id` | string | `required`, `exists:topup_requests,merchant_order_id` |

**Response jika invoice belum paid — HTTP 200**

```json
{
  "message": "Simulasi pelunasan Duitku berhasil diproses melalui webhook asli.",
  "webhook_status": 200,
  "merchant_order_id": "TOPUP-1-1763971200-A1B2",
  "amount": "100000.00"
}
```

Helper membuat signature callback dari konfigurasi Duitku, memanggil handler webhook internal, lalu selalu membungkus response luar dengan HTTP 200. Karena itu, periksa `webhook_status`: nilai 400/404/500 menunjukkan webhook gagal walaupun HTTP luar 200.

**Response jika invoice sudah paid — HTTP 200**

```json
{
  "message": "Transaksi ini sudah berstatus lunas (paid).",
  "data": {
    "id": 30,
    "user_id": 1,
    "group_id": null,
    "merchant_order_id": "TOPUP-1-1763971200-A1B2",
    "amount": "100000.00",
    "status": "paid"
  }
}
```

**Error:**

- 422 jika `merchant_order_id` tidak valid/tidak ada.
- 403 `Endpoint simulasi hanya tersedia pada mode local & sandbox.` jika handler dipanggil di environment yang tidak memenuhi syarat.
- Di production, route umumnya tidak terdaftar sehingga menghasilkan 404, bukan 403.

Jangan memanggil endpoint ini dari build production. Endpoint ini dapat mengubah saldo dan tidak membutuhkan autentikasi ketika aktif.

---

## 3.8 Webhook Duitku

### `POST /api/webhooks/duitku` — Callback Pembayaran

**Auth:** Public dengan validasi signature internal.  
**Rate limit:** 60 request/menit.  
**Content-Type:** Duitku dapat mengirim `application/x-www-form-urlencoded` atau JSON; controller membaca `$request->input()`.

| Field | Tipe | Aturan/pemakaian |
|---|---|---|
| `merchantCode` | string | Wajib non-empty |
| `amount` | string/number | Wajib non-empty; dibandingkan dengan invoice menggunakan cast integer |
| `merchantOrderId` | string | Wajib non-empty |
| `signature` | string | Wajib non-empty |
| `resultCode` | string | Opsional; hanya string `"00"` yang dianggap sukses |
| `reference` | string | Opsional; disimpan sebagai `duitku_reference` jika tersedia |
| `productDetail`, `additionalParam`, `paymentCode`, `merchantUserId` | string | Dapat dikirim Duitku, tetapi tidak dibaca handler callback |

Signature:

```text
MD5(merchantCode + amount + merchantOrderId + apiKey)
```

Backend memakai `DUITKU_MERCHANT_CODE` dan `DUITKU_API_KEY`. Mobile tidak boleh menyimpan API key atau menghitung signature.

**Response:**

| Kondisi | HTTP | JSON |
|---|---:|---|
| Payload wajib kosong | 400 | `{"message":"Payload callback tidak lengkap."}` |
| Signature salah | 403 | `{"message":"Invalid signature."}` |
| Invoice tidak ada | 404 | `{"message":"Transaksi dengan merchantOrderId <id> tidak ditemukan."}` |
| Invoice sudah paid | 200 | `{"message":"Callback sudah diproses sebelumnya (Idempotent OK)."}` |
| Amount berbeda | 400 | `{"message":"Nominal callback (<amount>) tidak sesuai dengan invoice (<amount>)."}` |
| `resultCode="00"` | 200 | `{"message":"Pembayaran berhasil dikonfirmasi dan saldo ditambahkan."}` |
| `resultCode` lain/kosong | 200 | `{"message":"Status transaksi diperbarui menjadi gagal."}` |
| Exception lain | 500 | `{"message":"<exception message>"}` |

Catatan:

- Guard idempotency `paid` dilakukan **sebelum** validasi amount.
- Callback sukses dapat memproses invoice yang sebelumnya `failed` atau `expired`, karena hanya `paid` yang ditolak sebagai duplikat.
- Callback non-`"00"` mengubah invoice menjadi `failed`, bukan `pending` atau `expired`.
- `amount` dibandingkan sebagai integer, sehingga perbedaan pecahan di luar dua desimal tidak diperiksa oleh kondisi tersebut.
- Kredit saldo dilakukan dalam transaksi database dengan row lock user/grup/topup.

Webhook bukan endpoint yang dipanggil aplikasi mobile. Mobile cukup melakukan polling ke `GET /api/wallet/topup/{merchantOrderId}`.

---

## 3.9 Admin API (Operasional, Bukan Mobile)

Bagian ini disertakan agar seluruh route source terpetakan. Gunakan guard/token terpisah:

- Header: `Authorization: Bearer <admin_access_token>`.
- Login: `POST /api/admin/auth/login`.
- Guard: `auth:admin`.
- Middleware `admin.role`: admin harus aktif.
- Middleware `admin.role:super_admin`: hanya role `super_admin`.
- Role admin: `super_admin`, `operator`.

Token admin tidak dapat digunakan sebagai token user pada guard Sanctum meskipun keduanya memakai tabel token personal access token dengan guard berbeda.

### `POST /api/admin/auth/login` — Login Admin

**Auth:** Public.  
**Rate limit:** 5 request/menit.  
**Body JSON:**

| Field | Tipe | Aturan |
|---|---|---|
| `email` | string | `required`, `email` |
| `password` | string | `required` |

**Response — HTTP 200**

```json
{
  "message": "Login Admin berhasil.",
  "access_token": "13|admin_token",
  "token_type": "Bearer",
  "admin": {
    "id": 1,
    "name": "Nama Admin",
    "email": "admin@example.com",
    "admin_role": "super_admin",
    "is_active": true,
    "two_factor_confirmed_at": null,
    "last_login_at": "2026-11-24T08:00:00.000000Z",
    "created_at": "2026-11-24T08:00:00.000000Z",
    "updated_at": "2026-11-24T08:00:00.000000Z",
    "remember_token": null
  }
}
```

`password`, `two_factor_secret`, dan `two_factor_recovery_codes` disembunyikan. `remember_token` **tidak** ada di `$hidden` dan dapat muncul.

**Error:**

- 401 `Email atau password tidak valid.`
- 403 `Akun Admin Anda telah dinonaktifkan. Hubungi Super Admin.`
- 422 untuk validasi login.

### `GET /api/admin/auth/me` — Admin Aktif

**Auth:** Admin + active admin.

**Response — HTTP 200**

```json
{
  "admin": {
    "id": 1,
    "name": "Nama Admin",
    "email": "admin@example.com",
    "admin_role": "super_admin",
    "is_active": true
  }
}
```

Tidak ada `message` pada response ini.

### `POST /api/admin/auth/logout` — Logout Admin

**Auth:** Admin + active admin.

**Response — HTTP 200**

```json
{
  "message": "Berhasil logout dari sesi Admin."
}
```

### `GET /api/admin/users` — Daftar User

**Auth:** Admin + active admin; operator dan super_admin.  
**Query:**

| Field | Aturan |
|---|---|
| `role` | `nullable`, `in:warga,mitra` |
| `is_verified` | `nullable`, `in:true,false,1,0` |
| `kyc_status` | `nullable`, `in:unverified,pending,approved,rejected` |
| `search` | `nullable`, string `max:100`; nama/email/phone `ilike` |
| `per_page` | `nullable`, integer 5..100; default 15 |
| `page` | Paginator Laravel |

**Response — HTTP 200**

```json
{
  "message": "Berhasil mengambil daftar pengguna.",
  "data": {
    "current_page": 1,
    "data": [
      {
        "id": 1,
        "name": "Nama User",
        "phone": "081234567890",
        "email": "user@example.com",
        "role": "mitra",
        "kyc_document_url": "https://.../kyc-documents/...",
        "kyc_status": "pending",
        "is_verified": false,
        "wallet_balance": "0.00",
        "created_at": "2026-11-24T08:00:00.000000Z",
        "updated_at": "2026-11-24T08:00:00.000000Z",
        "deleted_at": null
      }
    ],
    "total": 1,
    "per_page": 15,
    "current_page": 1,
    "last_page": 1
  }
}
```

Mengembalikan full model User yang tidak memiliki `$hidden`.

### `GET /api/admin/users/{id}` — Detail User untuk Verifikasi

**Auth:** Admin + active admin.

**Response — HTTP 200**

```json
{
  "message": "Berhasil mengambil detail pengguna.",
  "data": {
    "id": 1,
    "name": "Nama User",
    "phone": "081234567890",
    "email": "user@example.com",
    "role": "warga",
    "kyc_document_url": "kyc-documents/file.jpg",
    "kyc_status": "pending",
    "is_verified": true,
    "wallet_balance": "0.00",
    "created_at": "2026-11-24T08:00:00.000000Z",
    "updated_at": "2026-11-24T08:00:00.000000Z",
    "deleted_at": null,
    "sanction": null,
    "created_orders_count": 0,
    "taken_orders_count": 0,
    "kyc_document_full_url": "https://.../storage/kyc-documents/file.jpg"
  }
}
```

`sanction` dapat berupa model `SellerSanction` atau null. `kyc_document_full_url` memakai URL asli jika sudah diawali `http`, atau `Storage::url()` untuk path relatif.

### `POST /api/admin/assisted-register` — Registrasi Dibantu

**Auth:** Admin + active admin.  
**Body JSON:**

| Field | Tipe | Aturan |
|---|---|---|
| `phone` | string | `required`, `max:20`, `unique:users,phone` |
| `email` | string | `required`, `email`, `unique:users,email` |
| `role` | string | `required`, enum `warga,mitra` |
| `name` | string | `required`, `max:255` |

**Response — HTTP 201**

```json
{
  "message": "Pendaftaran dibantu berhasil. Pengguna dapat langsung login dengan menekan Request OTP via Email.",
  "data": {
    "name": "Nama User",
    "phone": "081234567890",
    "email": "user@example.com",
    "role": "warga",
    "kyc_status": null,
    "is_verified": false,
    "id": 2,
    "created_at": "2026-11-24T08:00:00.000000Z",
    "updated_at": "2026-11-24T08:00:00.000000Z"
  }
}
```

Response memakai objek hasil `create()`; atribut DB default seperti `wallet_balance`, `kyc_document_url`, atau `deleted_at` dapat tidak dimuat. Ambil detail admin/user bila membutuhkan field lengkap.

Mitra dibuat dengan `kyc_status=unverified`, `is_verified=false`, tanpa dokumen KYC. Tidak ada OTP yang dikirim otomatis oleh endpoint ini.

### `POST /api/admin/users/{id}/verify` — Approve / Reject KYC

**Auth:** Admin + active admin.  
**Body JSON:**

| Field | Tipe | Aturan |
|---|---|---|
| `status` | string | `nullable`, `in:approved,rejected` |
| `action` | string | `nullable`, `in:approve,reject` |
| `notes` | string | `nullable`, `max:255`; divalidasi tetapi tidak disimpan |

`status` didahulukan daripada `action` jika keduanya dikirim.

**Response — HTTP 200**

```json
{
  "message": "Status verifikasi pengguna berhasil diperbarui.",
  "data": {
    "id": 1,
    "name": "Nama User",
    "role": "mitra",
    "kyc_document_url": "https://.../kyc-documents/...",
    "kyc_status": "approved",
    "is_verified": true,
    "wallet_balance": "0.00",
    "created_at": "2026-11-24T08:00:00.000000Z",
    "updated_at": "2026-11-24T08:00:00.000000Z"
  }
}
```

**Error jika status/action kosong — HTTP 422**

```json
{
  "message": "The status or action field is required.",
  "errors": {
    "status": ["The status field is required."]
  }
}
```

- Approve: `kyc_status=approved`, `is_verified=true`; Warga yang memiliki dokumen KYC diubah menjadi Mitra.
- Reject: `kyc_status=rejected`, `is_verified=false`; role tidak diubah.
- 404 jika user tidak ditemukan.

### `POST /api/admin/topup` — Top-Up Saldo User oleh Admin

**Auth:** Super admin + active admin.  
**Body JSON:**

| Field | Tipe | Aturan |
|---|---|---|
| `user_id` | integer | `required`, `exists:users,id` |
| `amount` | number | `required`, minimum 1000 |

**Response — HTTP 200**

```json
{
  "message": "Top-up berhasil.",
  "data": {
    "id": 1,
    "name": "Nama User",
    "email": "user@example.com",
    "role": "warga",
    "kyc_status": null,
    "is_verified": true,
    "wallet_balance": "250000.00"
  }
}
```

`data` adalah full fresh User. Endpoint hanya menambah wallet personal; tidak menerima `group_id`.

**Error:** 400 `{"message":"Top-up gagal.","error":"..."}`; 422 untuk validasi.

### `GET /api/admin/audit-logs` — Log Audit Admin

**Auth:** Super admin + active admin.  
**Query:** `action` opsional, `subject_id` opsional, `page` opsional. Filter tidak divalidasi.  
**Pagination:** 20 item/halaman.

**Response — HTTP 200**

```json
{
  "message": "Berhasil mengambil log audit admin.",
  "data": {
    "current_page": 1,
    "data": [
      {
        "id": 1,
        "admin_id": 1,
        "action": "user.kyc_approve",
        "subject_type": "App\\Models\\User",
        "subject_id": 1,
        "before": { "role": "warga", "kyc_status": "pending", "is_verified": true },
        "after": { "role": "mitra", "kyc_status": "approved", "is_verified": true },
        "ip_address": "127.0.0.1",
        "created_at": "2026-11-24T08:00:00.000000Z",
        "admin": { "id": 1, "name": "Nama Admin", "email": "admin@example.com", "admin_role": "super_admin" }
      }
    ],
    "total": 1,
    "per_page": 20,
    "current_page": 1,
    "last_page": 1
  }
}
```

Model mematikan timestamps Laravel dan hanya memiliki `created_at`; tidak ada `updated_at`.

### `GET /api/admin/admins` — Daftar Akun Admin

**Auth:** Super admin + active admin.  
**Query:** `admin_role` opsional, `is_active` opsional, `page` opsional; filter tidak divalidasi.  
**Pagination:** 20 item/halaman.

**Response — HTTP 200**

```json
{
  "message": "Berhasil mengambil daftar akun admin.",
  "data": {
    "current_page": 1,
    "data": [
      {
        "id": 2,
        "name": "Nama Operator",
        "email": "operator@example.com",
        "admin_role": "operator",
        "is_active": true,
        "created_at": "2026-11-24T08:00:00.000000Z",
        "updated_at": "2026-11-24T08:00:00.000000Z",
        "remember_token": null
      }
    ],
    "total": 1,
    "per_page": 20,
    "current_page": 1,
    "last_page": 1
  }
}
```

### `POST /api/admin/admins` — Buat Akun Admin

**Auth:** Super admin + active admin.  
**Body JSON:**

| Field | Tipe | Aturan |
|---|---|---|
| `name` | string | `required`, `max:255` |
| `email` | string | `required`, `email`, `unique:admins,email` |
| `password` | string | `required`, minimum 8 karakter |
| `admin_role` | string | `required`, enum `super_admin,operator` |
| `is_active` | boolean | `nullable`; default true |

**Response — HTTP 201**

```json
{
  "message": "Akun admin baru berhasil dibuat.",
  "data": {
    "name": "Nama Operator",
    "email": "operator@example.com",
    "admin_role": "operator",
    "is_active": true,
    "id": 2,
    "created_at": "2026-11-24T08:00:00.000000Z",
    "updated_at": "2026-11-24T08:00:00.000000Z"
  }
}
```

Password di-hash otomatis oleh cast model dan tidak muncul. Response create dapat tidak memuat atribut DB default lain.

### `PATCH /api/admin/admins/{id}/status` — Aktifkan / Nonaktifkan Admin

**Auth:** Super admin + active admin.  
**Body JSON:**

| Field | Tipe | Aturan |
|---|---|---|
| `is_active` | boolean | `required` |

**Response — HTTP 200**

```json
{
  "message": "Akun admin berhasil dinonaktifkan dan seluruh sesinya telah dicabut.",
  "data": {
    "id": 2,
    "name": "Nama Operator",
    "email": "operator@example.com",
    "admin_role": "operator",
    "is_active": false
  }
}
```

Jika `is_active=true`, pesan menjadi `Akun admin berhasil diaktifkan.` Deaktivasi menghapus seluruh token target.

**Error:**

- 422 `Anda tidak dapat menonaktifkan akun Anda sendiri.` Pemeriksaan self-target tetap terjadi meskipun nilai yang dikirim `true`.
- 404 jika target tidak ditemukan.
- 422 untuk validasi boolean.
- 403 `Akses ditolak. Anda tidak memiliki hak akses (super_admin) untuk tindakan ini.` untuk operator.

---

# 4. Tipe Data TypeScript Interfaces

Salin tipe response ini ke aplikasi Expo. Tipe sengaja membedakan field yang selalu ada, field relasi yang hanya dimuat pada endpoint tertentu, dan decimal yang dapat dikirim sebagai string atau number.

```typescript
export type IsoDateTime = string;
export type DecimalString = string;
export type DecimalLike = string | number;

export type UserRole = 'warga' | 'mitra';
export type KycStatus = 'unverified' | 'pending' | 'approved' | 'rejected';
export type GroupMemberRole = 'leader' | 'member';
export type AdminRole = 'super_admin' | 'operator';
export type OrderType = 'jual_beli' | 'hibah' | 'lelang';
export type OrderStatus =
  | 'pending'
  | 'bidding_active'
  | 'escrow_locked'
  | 'accepted'
  | 'completed'
  | 'canceled';
export type TransactionType = 'escrow_hold' | 'escrow_release' | 'topup';
export type TopupStatus = 'pending' | 'paid' | 'expired' | 'failed';

export interface GeoJsonPoint {
  type: 'Point';
  coordinates: [number, number];
}

export interface ApiErrorResponse {
  message: string;
  errors?: Record<string, string[]>;
  error?: string;
}

export interface ApiResponse<T> {
  message?: string;
  data: T;
}

export interface PaginationLink {
  url: string | null;
  label: string;
  page: number | null;
  active: boolean;
}

export interface PaginatedResponse<T> {
  current_page: number;
  data: T[];
  first_page_url: string | null;
  from: number | null;
  last_page: number | null;
  last_page_url: string | null;
  links: PaginationLink[];
  next_page_url: string | null;
  path: string;
  per_page: number;
  prev_page_url: string | null;
  to: number | null;
  total: number;
}

export interface User {
  id: number;
  name: string;
  institution_name?: string | null;
  phone: string;
  email: string | null;
  role: UserRole;
  kyc_document_url: string | null;
  kyc_status: KycStatus | null;
  is_verified: boolean;
  wallet_balance: DecimalString;
  default_location?: unknown;
  default_address_notes?: string | null;
  created_at: IsoDateTime;
  updated_at: IsoDateTime;
  deleted_at: IsoDateTime | null;
}

export interface UserSummary {
  id: number;
  name: string;
  phone?: string;
  email?: string | null;
  role?: UserRole;
}

export interface AuthVerifyResponse {
  message: string;
  access_token: string;
  token_type: 'Bearer';
  user: User;
}

export interface Category {
  id: number;
  parent_id: number | null;
  name: string;
  price_per_kg: DecimalLike;
  is_active: boolean;
  created_at: IsoDateTime;
  updated_at: IsoDateTime;
}

export interface Group {
  id: number;
  leader_id: number;
  name: string;
  institution_type: 'karang_taruna' | 'bank_sampah' | 'komunitas' | 'lainnya' | string;
  address_notes: string | null;
  kyc_document_url: string | null;
  kyc_status: KycStatus;
  kyc_rejection_reason: string | null;
  is_verified: boolean;
  wallet_balance: DecimalString;
  created_at: IsoDateTime;
  updated_at: IsoDateTime;
  deleted_at: IsoDateTime | null;
  latitude?: DecimalLike;
  longitude?: DecimalLike;
  leader?: UserSummary | null;
  members?: GroupMember[];
  members_count?: number;
  my_member_role?: GroupMemberRole;
  needs_initial_member?: boolean;
}

export interface GroupMember {
  id: number;
  group_id: number;
  user_id: number;
  member_role: GroupMemberRole;
  joined_at: IsoDateTime;
  created_at?: IsoDateTime;
  updated_at?: IsoDateTime;
  user?: UserSummary | null;
}

export interface GroupDetailMeta {
  my_member_role: GroupMemberRole;
  can_manage_members: boolean;
  can_leave_group: boolean;
  needs_initial_member: boolean;
  can_transact_as_group: boolean;
}

export interface GroupDetailResponse {
  message: string;
  data: Group;
  meta: GroupDetailMeta;
}

export interface WalletBalance {
  saldo_tersedia: DecimalString;
  saldo_tertahan: number;
  label: 'Saldo Simulasi' | 'Saldo Dompet Kelompok';
  group_id?: number;
  group_name?: string;
}

export interface Transaction {
  id: number;
  user_id: number;
  group_id: number | null;
  order_id: number | null;
  type: TransactionType;
  amount: DecimalString;
  balance_after: DecimalString | null;
  description: string | null;
  idempotency_key: string | null;
  created_at: IsoDateTime;
  user?: UserSummary;
}

export interface TopupRequest {
  id: number;
  user_id: number;
  group_id?: number | null;
  merchant_order_id: string;
  duitku_reference: string | null;
  payment_method: string;
  amount: DecimalString;
  fee: DecimalString;
  payment_url: string | null;
  va_number: string | null;
  qr_string: string | null;
  status: TopupStatus;
  expires_at: IsoDateTime | null;
  paid_at: IsoDateTime | null;
  created_at: IsoDateTime;
  updated_at: IsoDateTime;
  user?: UserSummary;
}

export interface TopupDetailResponse {
  message: string;
  data: TopupRequest;
  current_wallet_balance: DecimalString;
}

export type DuitkuPaymentMethod = Record<string, unknown>;

export interface Order {
  id: number;
  creator_id: number;
  creator_group_id: number | null;
  taker_id: number | null;
  taker_group_id: number | null;
  category_id: number;
  order_type: OrderType;
  status: OrderStatus;
  photo_url: string | null;
  base_price: DecimalString | null;
  bid_increment: DecimalLike | null;
  auction_ends_at: IsoDateTime | null;
  estimated_weight: DecimalString | null;
  actual_weight: DecimalString | null;
  price_per_kg_snapshot: DecimalLike | null;
  total_price: DecimalString | null;
  address_notes: string | null;
  canceled_by: number | null;
  cancel_reason: string | null;
  cancel_reason_code: string | null;
  weighing_photo_url: string | null;
  weighed_at: IsoDateTime | null;
  cancel_proof_url: string | null;
  photos: string[] | null;
  anti_sniping_enabled: boolean;
  created_at: IsoDateTime;
  updated_at: IsoDateTime;
  deleted_at: IsoDateTime | null;
  latitude?: DecimalLike;
  longitude?: DecimalLike;
  pickup_location_geojson?: GeoJsonPoint;
  category?: Category;
  creator?: UserSummary;
  creatorGroup?: GroupSummary | null;
  taker?: UserSummary | null;
  takerGroup?: GroupSummary | null;
}

export interface GroupSummary {
  id: number;
  name: string;
}

export interface OrderMeta {
  can_edit: boolean;
  can_delete: boolean;
}

export interface OrderDetailResponse {
  message: string;
  data: Order;
  meta: OrderMeta;
}

export interface OrderHistoryItem {
  id: number;
  creator_id: number;
  creator_group_id: number | null;
  taker_id: number | null;
  taker_group_id: number | null;
  category_id: number;
  order_type: OrderType;
  status: OrderStatus;
  estimated_weight: DecimalString | null;
  actual_weight: DecimalString | null;
  price_per_kg_snapshot: DecimalLike | null;
  total_price: DecimalString | null;
  photo_url: string | null;
  photos: string[] | null;
  created_at: IsoDateTime;
  category?: Category;
  creator?: UserSummary;
  creatorGroup?: GroupSummary | null;
  taker?: UserSummary | null;
  takerGroup?: GroupSummary | null;
}

export interface OrderPoolItem {
  id: number;
  creator_id: number;
  creator_group_id: number | null;
  category_id: number;
  order_type: OrderType;
  status: OrderStatus;
  estimated_weight: DecimalString | null;
  price_per_kg_snapshot: DecimalLike | null;
  photo_url: string | null;
  created_at: IsoDateTime;
  distance_meters: DecimalLike;
  creator?: UserSummary;
  creatorGroup?: GroupSummary | null;
  category?: Category;
}

export interface Auction extends Order {
  order_type: 'lelang';
  base_price: DecimalString;
  bid_increment: DecimalLike;
  auction_ends_at: IsoDateTime;
}

export interface AuctionDetail extends Auction {
  bids_count: number;
  highest_bid: DecimalLike | null;
}

export interface AuctionMeta {
  can_edit: boolean;
  can_delete: boolean;
  can_cancel_with_refund: boolean;
}

export interface AuctionDetailResponse {
  message: string;
  data: AuctionDetail;
  meta: AuctionMeta;
}

export interface AuctionHistoryItem {
  id: number;
  creator_id: number;
  creator_group_id: number | null;
  taker_id: number | null;
  taker_group_id: number | null;
  category_id: number;
  order_type: 'lelang';
  status: OrderStatus;
  estimated_weight: DecimalString | null;
  actual_weight: DecimalString | null;
  base_price: DecimalString | null;
  total_price: DecimalString | null;
  auction_ends_at: IsoDateTime | null;
  anti_sniping_enabled: boolean;
  photo_url: string | null;
  photos: string[] | null;
  created_at: IsoDateTime;
  category?: Category;
  creator?: UserSummary;
  creatorGroup?: GroupSummary | null;
  taker?: UserSummary | null;
  takerGroup?: GroupSummary | null;
}

export interface AuctionListItem {
  id: number;
  creator_id: number;
  creator_group_id: number | null;
  category_id: number;
  order_type: 'lelang';
  status: OrderStatus;
  estimated_weight: DecimalString | null;
  base_price: DecimalString;
  bid_increment: DecimalLike;
  auction_ends_at: IsoDateTime;
  anti_sniping_enabled: boolean;
  photo_url: string | null;
  photos: string[] | null;
  created_at: IsoDateTime;
  highest_bid: DecimalLike | null;
  creator?: UserSummary;
  creatorGroup?: GroupSummary | null;
  category?: Category;
}

export interface Bid {
  id: number;
  order_id: number;
  taker_id: number;
  group_id?: number | null;
  bid_amount: DecimalLike;
  is_winner?: boolean;
  created_at: IsoDateTime;
  taker?: UserSummary;
  group?: GroupSummary | null;
}

export interface SellerSanction {
  id: number;
  user_id: number;
  objection_streak: number;
  blocked_until: IsoDateTime | null;
  created_at: IsoDateTime;
  updated_at: IsoDateTime;
}

export interface Admin {
  id: number;
  name: string;
  email: string;
  admin_role: AdminRole;
  is_active: boolean;
  two_factor_confirmed_at?: IsoDateTime | null;
  last_login_at?: IsoDateTime | null;
  created_at: IsoDateTime;
  updated_at: IsoDateTime;
  remember_token?: string | null;
}

export interface AdminLoginResponse {
  message: string;
  access_token: string;
  token_type: 'Bearer';
  admin: Admin;
}

export interface AdminAuditLog {
  id: number;
  admin_id: number | null;
  action: string;
  subject_type: string;
  subject_id: number;
  before: Record<string, unknown> | null;
  after: Record<string, unknown> | null;
  ip_address: string | null;
  created_at: IsoDateTime;
  admin?: UserSummary & { admin_role?: AdminRole } | null;
}

export interface UploadResponse {
  message: string;
  data: {
    path: string;
    url: string;
  };
}

export interface MessageResponse {
  message: string;
}
```

## 4.1 Interface Request Mobile

```typescript
export interface RegisterRequest {
  role: UserRole;
  name: string;
  phone: string;
  email: string;
  kyc_document?: Blob;
}

export interface RequestOtpRequest {
  email: string;
}

export interface VerifyOtpRequest {
  email: string;
  otp: string;
}

export interface CreateGroupRequest {
  name: string;
  institution_type?: 'karang_taruna' | 'bank_sampah' | 'komunitas' | 'lainnya';
  address_notes: string;
  latitude: number;
  longitude: number;
  kyc_document?: Blob;
  kyc_document_url?: string;
}

export interface AddGroupMemberRequest {
  user_id?: number;
  identifier?: string;
}

export interface CreateTopupRequest {
  amount: number;
  payment_method: string;
  group_id?: number | null;
}

export interface CreateOrderRequest {
  order_type: 'jual_beli' | 'hibah';
  category_id: number;
  estimated_weight: number;
  photo_url: string;
  photos?: string[];
  latitude: number;
  longitude: number;
  address_notes?: string | null;
  group_id?: number | null;
}

export interface UpdateOrderRequest {
  category_id?: number;
  estimated_weight?: number;
  photo_url?: string;
  photos?: string[];
  latitude?: number;
  longitude?: number;
  address_notes?: string | null;
}

export interface AcceptOrderRequest {
  group_id?: number | null;
  latitude?: number;
  longitude?: number;
}

export interface WeighOrderRequest {
  actual_weight: number;
  weighing_photo_url: string;
}

export type ObjectionReasonCode =
  | 'seller_objection_weight'
  | 'seller_objection_goods'
  | 'seller_objection_other';

export interface ObjectionRequest {
  cancel_reason_code: ObjectionReasonCode;
  cancel_reason: string;
}

export interface CancelCreatorRequest {
  cancel_reason: string;
}

export interface TakerCancelRequest {
  cancel_reason_code: string;
  cancel_reason: string;
  cancel_proof_url: string;
}

export interface UpdateLocationRequest {
  latitude: number;
  longitude: number;
}

export interface CreateAuctionRequest {
  category_id: number;
  estimated_weight: number;
  photo_url: string;
  photos?: string[];
  latitude: number;
  longitude: number;
  address_notes?: string | null;
  base_price: number;
  duration_hours: 3 | 6 | 9 | 12;
  anti_sniping_enabled?: boolean;
  group_id?: number | null;
}

export interface UpdateAuctionRequest {
  category_id?: number;
  estimated_weight?: number;
  base_price?: number;
  duration_hours?: 3 | 6 | 9 | 12;
  anti_sniping_enabled?: boolean;
  photo_url?: string;
  photos?: string[];
  latitude?: number;
  longitude?: number;
  address_notes?: string | null;
}

export interface PlaceBidRequest {
  bid_amount: number;
  group_id?: number | null;
}

export interface CancelAuctionRequest {
  cancel_reason: string;
}
```

## 4.2 Catatan Penggunaan Tipe

1. `Order` mendefinisikan full response select. Endpoint list/history memakai interface terpisah karena select field-nya lebih sedikit.
2. `creator`, `taker`, `creatorGroup`, `takerGroup`, `category`, `latitude`, `longitude`, dan `pickup_location_geojson` bersifat opsional karena dimuat hanya oleh endpoint tertentu.
3. `decimal:2` direpresentasikan sebagai `DecimalString`. Field decimal tanpa cast dan aggregate database direpresentasikan `DecimalLike`.
4. `User.default_location` memakai `unknown` karena model tidak menetapkan cast/representasi GeoJSON untuk field tersebut.
5. `TopupRequest.group_id` dan `Bid.group_id` opsional/nullable karena response create dapat tidak memuat atribut DB default atau relasi.
6. `Bid.is_winner` opsional dan tidak boleh dipakai untuk menentukan pemenang.
7. `DuitkuPaymentMethod` sengaja `Record<string, unknown>` karena backend meneruskan schema gateway tanpa transformasi.
8. Paginator mobile selalu berada di `response.data.data` untuk endpoint list, kecuali `GET /api/groups` yang mengembalikan array non-paginated di `response.data`.

---

# 5. Lampiran Sumber & Catatan Kontrak

## 5.1 Source yang Digunakan

| Area | Source utama |
|---|---|
| Route, prefix, middleware, throttling | `routes/api.php` |
| Exception JSON | `bootstrap/app.php` |
| Auth & KYC | `app/Http/Controllers/AuthController.php`, `app/Http/Middleware/EnsureAccountEligible.php` |
| Group context & policy | `app/Services/GroupContextService.php`, `app/Policies/OrderPolicy.php` |
| Group | `app/Http/Controllers/GroupController.php` |
| Wallet & Duitku | `app/Http/Controllers/WalletController.php`, `app/Http/Controllers/WalletTopupController.php`, `app/Services/WalletService.php`, `app/Services/DuitkuService.php` |
| Order | `app/Http/Controllers/Order/OrderController.php`, `app/Http/Controllers/Order/OrderPoolController.php`, `app/Http/Controllers/Order/OrderActionController.php`, `app/Http/Requests/Order/UpdateOrderRequest.php` |
| Lelang | `app/Http/Controllers/Auction/AuctionController.php`, `app/Http/Controllers/Auction/BidController.php`, `app/Http/Requests/Auction/UpdateAuctionRequest.php`, `app/Services/AuctionService.php`, `app/Jobs/CloseAuctionJob.php` |
| Upload & kategori | `app/Http/Controllers/UploadController.php`, `app/Http/Controllers/CategoryController.php` |
| Webhook & sandbox | `app/Http/Controllers/DuitkuWebhookController.php` |
| Admin | `app/Http/Controllers/AdminAuthController.php`, `app/Http/Controllers/AdminController.php`, `app/Http/Controllers/AdminManagementController.php`, `app/Http/Middleware/EnsureAdminRole.php` |
| Model & enum | Seluruh `app/Models`, `app/Enums` |
| Schema & cast | Seluruh `database/migrations` |
| Konfigurasi | `config/app.php`, `config/cors.php`, `config/services.php`, `config/sanctum.php`, `config/filesystems.php`, `config/queue.php` |
| Scheduler & command | `routes/console.php`, `app/Console/Commands` |

## 5.2 Matriks Cakupan 60 Route

### 46 endpoint mobile/user termasuk kategori publik

| # | Method & path |
|---:|---|
| 1 | `GET /api/categories` |
| 2 | `POST /api/auth/register` |
| 3 | `POST /api/auth/request-otp` |
| 4 | `POST /api/auth/verify-otp` |
| 5 | `POST /api/auth/logout` |
| 6 | `POST /api/auth/reupload-kyc` |
| 7 | `POST /api/auth/upgrade-to-mitra` |
| 8 | `POST /api/upload` |
| 9 | `GET /api/groups` |
| 10 | `POST /api/groups` |
| 11 | `GET /api/groups/{groupId}` |
| 12 | `GET /api/groups/{groupId}/search-candidates` |
| 13 | `POST /api/groups/{groupId}/members` |
| 14 | `DELETE /api/groups/{groupId}/members/{memberUserId}` |
| 15 | `POST /api/groups/{groupId}/leave` |
| 16 | `POST /api/groups/{groupId}/reupload-kyc` |
| 17 | `GET /api/wallet/balance` |
| 18 | `GET /api/wallet/history` |
| 19 | `GET /api/wallet/payment-methods` |
| 20 | `POST /api/wallet/topup` |
| 21 | `GET /api/wallet/topup-history` |
| 22 | `GET /api/wallet/topup/{merchantOrderId}` |
| 23 | `GET /api/orders/history` |
| 24 | `POST /api/orders` |
| 25 | `GET /api/orders/available` |
| 26 | `GET /api/orders/{id}` |
| 27 | `PUT /api/orders/{id}` |
| 28 | `PATCH /api/orders/{id}` |
| 29 | `DELETE /api/orders/{id}` |
| 30 | `POST /api/orders/{id}/accept` |
| 31 | `POST /api/orders/{id}/weigh` |
| 32 | `POST /api/orders/{id}/approve` |
| 33 | `POST /api/orders/{id}/objection` |
| 34 | `POST /api/orders/{id}/cancel-creator` |
| 35 | `POST /api/orders/{id}/location` |
| 36 | `POST /api/orders/{id}/cancel` |
| 37 | `POST /api/auctions` |
| 38 | `GET /api/auctions/available` |
| 39 | `GET /api/auctions/{id}` |
| 40 | `PUT /api/auctions/{id}` |
| 41 | `PATCH /api/auctions/{id}` |
| 42 | `DELETE /api/auctions/{id}` |
| 43 | `POST /api/auctions/{id}/cancel` |
| 44 | `POST /api/auctions/{id}/bid` |
| 45 | `POST /api/auctions/{id}/close` |
| 46 | `GET /api/auctions/history` |

### 1 helper sandbox bersyarat

| # | Method & path |
|---:|---|
| 47 | `POST /api/dev/simulate-duitku-pay` |

### 1 webhook publik

| # | Method & path |
|---:|---|
| 48 | `POST /api/webhooks/duitku` |

### 12 endpoint admin

| # | Method & path |
|---:|---|
| 49 | `POST /api/admin/auth/login` |
| 50 | `GET /api/admin/auth/me` |
| 51 | `POST /api/admin/auth/logout` |
| 52 | `GET /api/admin/users` |
| 53 | `GET /api/admin/users/{id}` |
| 54 | `POST /api/admin/assisted-register` |
| 55 | `POST /api/admin/users/{id}/verify` |
| 56 | `POST /api/admin/topup` |
| 57 | `GET /api/admin/audit-logs` |
| 58 | `GET /api/admin/admins` |
| 59 | `POST /api/admin/admins` |
| 60 | `PATCH /api/admin/admins/{id}/status` |

## 5.3 Signature Duitku yang Dihitung Backend

Informasi ini untuk audit/debugging, bukan untuk diimplementasikan di mobile:

| Operasi | Formula |
|---|---|
| Payment methods | `SHA256(merchantCode + amount + datetime + apiKey)` |
| Inquiry/create invoice | `MD5(merchantCode + merchantOrderId + paymentAmount + apiKey)` |
| Callback | `MD5(merchantCode + amount + merchantOrderId + apiKey)` |
| Transaction status | `MD5(merchantCode + merchantOrderId + apiKey)` |

Base URL Duitku dipilih backend dari konfigurasi sandbox. Mobile tidak boleh memanggil Duitku langsung.

## 5.4 Operasional yang Harus Dijalankan Server

- Queue default aplikasi adalah database. `CloseAuctionJob` membutuhkan queue worker agar delayed job berjalan.
- Scheduler memanggil setiap menit:

```php
Schedule::command('orders:auto-approve')->everyMinute();
Schedule::command('auctions:close-expired')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground();
```

- Jalankan scheduler Laravel dan worker secara terpisah sesuai deployment.
- `orders:auto-approve` saat ini menggunakan relasi model lama `mitra`/`warga`, sehingga implementasi otomatis tidak dapat diandalkan sampai source diperbaiki.
- Ada dua command `auctions:close-expired` dengan implementasi berbeda. Detailnya dijelaskan pada bagian 2.6.
- Tidak ada API Resources; jangan mengharapkan wrapper `data` yang distandarisasi oleh Laravel Resource.
- Tidak ada endpoint mobile `me`, daftar bid, approval KYC grup, atau upload langsung pada order/lelang/weigh/cancel.
- CORS mengizinkan seluruh origin/method/header dengan `allow_credentials=false`. Ini bukan pengganti autentikasi token.
- Rate limit tidak diterapkan global; endpoint yang tidak tercantum pada bagian 1.6 tidak memiliki throttle eksplisit di route.

## 5.5 Catatan Schema yang Mempengaruhi Klien

- Validasi API menerima URL gambar/dokumen hingga 500 karakter pada sejumlah endpoint, sedangkan kolom `orders.photo_url`, `orders.weighing_photo_url`, dan `orders.cancel_proof_url` dibuat sebagai `string()`/`varchar(255)`. URL sangat panjang dapat lolos validasi tetapi gagal pada database; disarankan client membatasi URL order maksimum 255 karakter.
- `users.email` ditambahkan melalui migrasi terpisah sebagai nullable/unique, walaupun register mewajibkan email. Karena itu `User.email` dan `UserSummary.email` memodelkan `null`.
- `requested_role` ada pada `$fillable` model User tetapi tidak memiliki kolom pada migration yang diperiksa; klien tidak boleh mengirim atau mengandalkan field ini.
- Migration email menghapus tabel `user_pins`, tetapi model `App\Models\UserPin` masih ada di source. Autentikasi mobile saat ini memakai OTP cache, bukan PIN atau tabel tersebut.
- Beberapa migration mengizinkan timestamp/description nullable pada model ledger. Data yang dibuat melalui aplikasi normalnya mengisi timestamp, tetapi `Transaction.description` secara skema dapat `null`.

## 5.6 Checklist Integrasi Mobile

- [ ] Base URL mencakup `/api` dan dapat dijangkau perangkat.
- [ ] `Accept: application/json` selalu dikirim.
- [ ] Token disimpan di SecureStore dan dikirim sebagai Bearer.
- [ ] Response 401 menghapus token dan mengarahkan ke login.
- [ ] Response 422 ditangani sebagai error field, bukan hanya toast.
- [ ] Kategori `price_per_kg` dan angka gateway ditangani sebagai number/string.
- [ ] Paginator dibaca dari `response.data.data`.
- [ ] Upload gambar menghasilkan URL yang dipakai pada body JSON.
- [ ] `group_id` selalu dikirim sesuai konteks personal/kelompok.
- [ ] Saldo personal dan kelompok tidak dicampur.
- [ ] State order memakai enum aktual dan tidak mengenal `weighed`.
- [ ] Bid minimum dihitung dari base price/highest bid + increment.
- [ ] Timer lelang disinkronkan ulang dari `auction_ends_at` response.
- [ ] Top-up melakukan polling dan memeriksa `status` serta `current_wallet_balance`.
- [ ] Aksi finansial tidak diretry buta setelah timeout; refresh detail/history terlebih dahulu.
- [ ] UI tidak mengandalkan auto-approve, realtime location, atau settlement grup yang belum terverifikasi operasionalnya.
- [ ] Helper sandbox tidak pernah diaktifkan/dipanggil pada build production.

---

**Akhir dokumen.**

