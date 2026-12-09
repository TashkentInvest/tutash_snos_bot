<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Kunlik analitik hisobotni maxfiy Google Drive papkasiga yuklash. Papka egasining Google akkaunti nomidan (OAuth
 * refresh token, «drive» huquqi bilan olingan) — fayllar egasiniki bo'ladi va papka kimga ochiq bo'lsa, faqat o'shalar ko'radi
 * (papka faqat egasiga ochiq qoldiriladi). Sozlanmagan bo'lsa — hech narsa yuborilmaydi.
 *
 * .env: GOOGLE_DRIVE_CLIENT_ID, GOOGLE_DRIVE_CLIENT_SECRET, GOOGLE_DRIVE_REFRESH_TOKEN, GOOGLE_DRIVE_FOLDER_ID
 */
class GoogleDrive
{
    public static function configured(): bool
    {
        $c = config('services.google_drive');

        return filled($c['client_id'] ?? null) && filled($c['client_secret'] ?? null) && filled($c['refresh_token'] ?? null) && filled($c['folder_id'] ?? null);
    }

    private static function accessToken(): string
    {
        return Cache::remember('google-drive.access-token', 3000, function () {
            $c = config('services.google_drive');
            $r = Http::asForm()->timeout(20)->post('https://oauth2.googleapis.com/token', [
                'client_id' => $c['client_id'], 'client_secret' => $c['client_secret'],
                'refresh_token' => $c['refresh_token'], 'grant_type' => 'refresh_token',
            ]);
            if (! $r->successful() || ! $r->json('access_token')) {
                throw new \RuntimeException('Google Drive: kirish tokeni olinmadi (HTTP '.$r->status().')');
            }

            return (string) $r->json('access_token');
        });
    }

    /** Papka ichida shu nomli papkani topadi yoki yaratadi (masalan sana bo'yicha). */
    public static function folder(string $name, ?string $parent = null): string
    {
        $parent ??= (string) config('services.google_drive.folder_id');
        $q = sprintf("name = '%s' and '%s' in parents and mimeType = 'application/vnd.google-apps.folder' and trashed = false", addslashes($name), $parent);
        $found = Http::withToken(self::accessToken())->timeout(20)
            ->get('https://www.googleapis.com/drive/v3/files', ['q' => $q, 'fields' => 'files(id)', 'supportsAllDrives' => 'true', 'includeItemsFromAllDrives' => 'true'])
            ->throw()->json('files.0.id');
        if ($found) {
            return $found;
        }

        return (string) Http::withToken(self::accessToken())->timeout(20)
            ->post('https://www.googleapis.com/drive/v3/files?supportsAllDrives=true', ['name' => $name, 'mimeType' => 'application/vnd.google-apps.folder', 'parents' => [$parent]])
            ->throw()->json('id');
    }

    /** Faylni yuklaydi; fayl id sini qaytaradi. */
    public static function upload(string $name, string $contents, string $mime, ?string $parent = null): string
    {
        $parent ??= (string) config('services.google_drive.folder_id');
        $boundary = 'snos'.bin2hex(random_bytes(8));
        $body = "--$boundary\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n"
            .json_encode(['name' => $name, 'parents' => [$parent]], JSON_UNESCAPED_UNICODE)."\r\n"
            ."--$boundary\r\nContent-Type: $mime\r\n\r\n".$contents."\r\n--$boundary--";

        return (string) Http::withToken(self::accessToken())->timeout(60)
            ->withBody($body, "multipart/related; boundary=$boundary")
            ->post('https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart&supportsAllDrives=true&fields=id')
            ->throw()->json('id');
    }
}
