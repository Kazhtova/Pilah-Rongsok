@echo off
title Pilah Rongsok Dev Launcher
echo Membersihkan proses lama jika masih berjalan...
taskkill /F /IM cloudflared.exe >nul 2>&1

echo Menyalakan Backend API, Queue Worker, Cloudflare Tunnel, dan Filament Admin...

start "Laravel-API-8000" /D "C:\Users\USER\Desktop\Pilah-Rongsok\pilah-rongsok-api" cmd /k "php artisan config:clear && php artisan serve --host=127.0.0.1 --port=8000"
timeout /t 2 /nobreak >nul

start "Queue-Worker" /D "C:\Users\USER\Desktop\Pilah-Rongsok\pilah-rongsok-api" cmd /k "php artisan queue:work --tries=3 --timeout=60"
timeout /t 1 /nobreak >nul

start "Cloudflare-Tunnel" cmd /k "cloudflared tunnel --config "%USERPROFILE%\.cloudflared\config.yml" run pilah-rongsok-api"
timeout /t 2 /nobreak >nul

start "Filament-Admin-8001" /D "C:\Users\USER\Desktop\Pilah-Rongsok\pilah-rongsok-admin" cmd /k "php artisan serve --host=127.0.0.1 --port=8001"

echo Semua 4 layanan berhasil dijalankan!