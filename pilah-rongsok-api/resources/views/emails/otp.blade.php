<!DOCTYPE html>
<html>
<head>
    <title>Kode OTP Anda</title>
    <style>
        body { font-family: Arial, sans-serif; background-color: #f4f4f4; padding: 20px; }
        .container { background-color: #ffffff; padding: 30px; border-radius: 8px; max-width: 500px; margin: 0 auto; box-shadow: 0 2px 4px rgba(0,0,0,0.1); }
        .header { text-align: center; color: #0284c7; margin-bottom: 20px; }
        .otp-box { text-align: center; background-color: #f0f9ff; padding: 15px; font-size: 32px; font-weight: bold; color: #0369a1; letter-spacing: 5px; border-radius: 6px; margin: 20px 0; }
        .footer { text-align: center; font-size: 12px; color: #64748b; margin-top: 30px; }
    </style>
</head>
<body>
    <div class="container">
        <h2 class="header">PilahRongsok</h2>
        <p>Halo,</p>
        <p>Ini adalah kode OTP Anda untuk mengakses sistem PilahRongsok. Kode ini hanya berlaku selama <strong>5 menit</strong>.</p>
        
        <div class="otp-box">
            {{ $otpCode }}
        </div>
        
        <p>Jangan berikan kode ini kepada siapapun, termasuk pihak PilahRongsok.</p>
        
        <div class="footer">
            <p>&copy; {{ date('Y') }} PilahRongsok. All rights reserved.</p>
        </div>
    </div>
</body>
</html>