<?php
/**
 * =============================================
 * TOTP (Google Authenticator) 2FA Library
 * Pure PHP implementation - no external dependencies
 *
 * อ้างอิง: RFC 6238 (TOTP), RFC 4226 (HOTP)
 * =============================================
 * สำนักงานสาธารณสุขอำเภอเทพา
 */

// Base32 อักขระ (RFC 4648)
define('BASE32_CHARS', 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567');

/**
 * 編碼 bytes เป็น Base32 สตริง
 */
function base32_encode($bytes) {
    $encoded = '';
    $bits = 0;
    $accum = 0;
    for ($i = 0; $i < strlen($bytes); $i++) {
        $accum = ($accum << 8) | ord($bytes[$i]);
        $bits += 8;
        while ($bits >= 5) {
            $bits -= 5;
            $encoded .= BASE32_CHARS[($accum >> $bits) & 0x1F];
        }
    }
    if ($bits > 0) {
        $encoded .= BASE32_CHARS[($accum << (5 - $bits)) & 0x1F];
    }
    // เติมเท่า 8 ตัวอักษร
    $padding = (8 - (strlen($encoded) % 8)) % 8;
    if ($padding) {
        $encoded .= str_repeat('=', $padding);
    }
    return $encoded;
}

/**
 * ถอด Base32 สตริงเป็น bytes
 */
function base32_decode($str) {
    $str = strtoupper(trim($str));
    $str = str_replace('=', '', $str);
    $decoded = '';
    $bits = 0;
    $accum = 0;
    for ($i = 0; $i < strlen($str); $i++) {
        $position = strpos(BASE32_CHARS, $str[$i]);
        if ($position === false) {
            continue;
        }
        $accum = ($accum << 5) | $position;
        $bits += 5;
        while ($bits >= 8) {
            $bits -= 8;
            $decoded .= chr(($accum >> $bits) & 0xFF);
        }
    }
    return $decoded;
}

/**
 * สร้าง Secret Key สุ่มสำหรับ TOTP (32 ตัวอักษร Base32 = 20 ไบต์)
 * @param int $byteLength ความยาวของไบต์สุ่ม (เริ่มต้น 20)
 * @return string Secret Key ในรูปแบบ Base32
 */
function generateTOTPSecret($byteLength = 20) {
    return base32_encode(random_bytes($byteLength));
}

/**
 * คำนวณ HOTP โค้ด (RFC 4226) - ฐาน HMAC-SHA1
 * @param string $secret Secret Key (Base32)
 * @param int $counter ค่า counter
 * @return string รหัส 6 หลัก
 */
function hotp_sha1($secret, $counter) {
    $secret_bytes = base32_decode($secret);

    // แป็ก counter เป็น 8 ไบต์ big-endian
    if (PHP_INT_SIZE >= 8) {
        // 64-bit PHP
        $counter_bytes = pack('J', $counter);
    } else {
        // 32-bit PHP (fallback)
        $counter_bytes = pack('N*', 0) . pack('N*', $counter);
    }

    // คำนวณ HMAC-SHA1
    $hash = hash_hmac('sha1', $counter_bytes, $secret_bytes, true);

    // Dynamic Truncation (RFC 4226)
    $offset = ord($hash[19]) & 0x0F;
    $truncated = (
        ((ord($hash[$offset]) & 0x7F) << 24) |
        ((ord($hash[$offset + 1]) & 0xFF) << 16) |
        ((ord($hash[$offset + 2]) & 0xFF) << 8) |
        (ord($hash[$offset + 3]) & 0xFF)
    );

    // หัก 6 หลัก
    return str_pad((string)($truncated % 1000000), 6, '0', STR_PAD_LEFT);
}

/**
 * สร้าง TOTP โค้ดสำหรับเวลาปัจจุบัน (RFC 6238)
 * @param string $secret Secret Key (Base32)
 * @param int|null $time 時間 Unix (null = ปัจจุบัน)
 * @param int $period ระยะเวลาต่อโค้ด (30 วินาที)
 * @return string รหัส 6 หลัก
 */
function getTOTPCode($secret, $time = null, $period = 30) {
    if ($time === null) {
        $time = time();
    }
    $counter = (int)floor($time / $period);
    return hotp_sha1($secret, $counter);
}

/**
 * ตรวจสอบ TOTP โค้ดพร้อมรับรองช่วงเวลา (time window) เพื่อปรับความล่าช้าของนาฬิกา
 * @param string $secret Secret Key (Base32)
 * @param string $code รหัสที่ผู้ใช้กรอก
 * @param int $window จำนวนช่วงเวลาที่ยอมรับ (±n * period)
 * @param int $period ระยะเวลาต่อโค้ด (30 วินาที)
 * @return bool true = โค้ดถูกต้อง
 */
function verifyTOTPCode($secret, $code, $window = 2, $period = 30) {
    $code = trim($code);
    // ตรวจสอบรูปแบบ 6 หลักตัวเลข
    if (!preg_match('/^[0-9]{6}$/', $code)) {
        return false;
    }

    $current_counter = (int)floor(time() / $period);

    // ตรวจสอบในช่วงเวลาที่กำหนด
    for ($i = -$window; $i <= $window; $i++) {
        $counter = $current_counter + $i;
        $expected_code = hotp_sha1($secret, $counter);
        if (hash_equals($expected_code, $code)) {
            return true;
        }
    }
    return false;
}

/**
 * สร้าง URL สำหรับ QR Code (otpauth:// provisioning URI)
 * ผู้ใช้สแกน QR Code ด้วยแอป Google Authenticator/Microsoft Authenticator
 * @param string $secret Secret Key (Base32)
 * @param string $label ป้ายกำกับ (account name)
 * @param string $issuer ชื่อองค์กร/แอป
 * @return string otpauth:// URL
 */
function getQRCodeUrl($secret, $label, $issuer = 'SOPHONA 2FA') {
    // สร้าง path: rawurlencode(issuer):rawurlencode(account)
    $path = rawurlencode($issuer) . ':' . rawurlencode($label);
    $issuer_enc = rawurlencode($issuer);
    return "otpauth://totp/{$path}?secret={$secret}&issuer={$issuer_enc}&algorithm=SHA1&digits=6&period=30";
}

/**
 * สร้าง URL รูปภาพ QR Code โดยใช้ QR Server API
 * @param string $otpauth_url URL จาก getQRCodeUrl()
 * @param int $size ขนาด QR Code (พิกเซล)
 * @return string URL รูปภาพ QR Code
 */
function getQRCodeImage($otpauth_url, $size = 200) {
    $encoded_url = rawurlencode($otpauth_url);
    return "https://api.qrserver.com/v1/create-qr-code/?size={$size}x{$size}&data={$encoded_url}&color=000000&bgcolor=FFFFFF";
}

/**
 * ตรวจสอบว่า secret เป็น Base32 ที่ถูกต้องหรือไม่
 * @param string $secret
 * @return bool
 */
function isValidTOTPSecret($secret) {
    $secret = trim($secret);
    return (bool)preg_match('/^[A-Z2-7]+=*$/', $secret);
}

/**
 * ตัดเสริม secret ให้เป็นรูปแบบ Base32 มาตรฐาน (ใช้สำหรับการนำเข้า)
 * @param string $secret
 * @return string
 */
function normalizeTOTPSecret($secret) {
    $secret = trim(strtoupper($secret));
    $secret = str_replace(' ', '', $secret);
    // ตรวจสอบและเติม base32 padding หากจำเป็น
    $len = strlen($secret);
    if ($len % 8 !== 0) {
        $secret .= str_repeat('=', 8 - ($len % 8));
    }
    return $secret;
}