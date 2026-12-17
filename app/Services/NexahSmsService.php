<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Envoi de SMS via NEXAH (smsvas.com), le fournisseur déjà utilisé par GFS.
 * Réponse attendue : { responsecode: 1, sms: [{ messageid, errorcode, status }] }
 */
class NexahSmsService
{
    /** Journal dédié storage/logs/sms-AAAA-MM-JJ.log (le journal principal ne garde que les erreurs). */
    public static function log(): \Psr\Log\LoggerInterface
    {
        return Log::build(['driver' => 'daily', 'path' => storage_path('logs/sms.log'), 'level' => 'info', 'days' => 30]);
    }

    public function isConfigured(): bool
    {
        return (string) config('services.nexah.user') !== '' && (string) config('services.nexah.password') !== '';
    }

    /** Crédit SMS restant sur le compte NEXAH, null si illisible. */
    public function credit(): ?int
    {
        try {
            $r = Http::acceptJson()->timeout(20)->post('https://smsvas.com/bulk/public/index.php/api/v1/smscredit', [
                'user'     => config('services.nexah.user'),
                'password' => config('services.nexah.password'),
            ]);
            $credit = $r->json('credit');
            return is_numeric($credit) ? (int) $credit : null;
        } catch (\Throwable $e) {
            self::log()->error('Lecture du crédit SMS impossible', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /** Numéro au format NEXAH : 237XXXXXXXXX (sans +) */
    public static function formatPhone(string $phone): ?string
    {
        $clean = preg_replace('/[\s\-.+]/', '', $phone);
        if (str_starts_with($clean, '237237')) $clean = substr($clean, 3);
        if (str_starts_with($clean, '00')) $clean = substr($clean, 2);
        if (preg_match('/^[62]\d{8}$/', $clean)) $clean = '237' . $clean;

        return preg_match('/^237[62]\d{8}$/', $clean) ? $clean : null;
    }

    /**
     * Envoie le même SMS à un ou plusieurs numéros. Retourne true si NEXAH l'a accepté.
     * @param string[] $phones
     */
    public function send(array $phones, string $message): bool
    {
        $mobiles = array_values(array_unique(array_filter(array_map(
            fn ($p) => self::formatPhone((string) $p), $phones
        ))));

        if (!$mobiles) {
            return false;
        }
        if (!$this->isConfigured()) {
            Log::info('[SMS non configuré] ' . implode(',', $mobiles) . ' : ' . $message);
            return false;
        }

        try {
            $response = Http::acceptJson()->timeout(20)->post(config('services.nexah.url'), [
                'user'     => config('services.nexah.user'),
                'password' => config('services.nexah.password'),
                'senderid' => substr((string) config('services.nexah.sender_id'), 0, 11),
                'sms'      => $message,
                'mobiles'  => implode(',', $mobiles),
            ]);

            $data  = $response->json() ?? [];
            $first = $data['sms'][0] ?? [];
            $ok = $response->successful()
                && (string) ($data['responsecode'] ?? '1') === '1'
                && (($first['errorcode'] ?? null) === null || (string) $first['errorcode'] === '0');

            // Chaque envoi est tracé avec la réponse brute de NEXAH (crédit épuisé, numéro refusé...)
            self::log()->log($ok ? 'info' : 'error', $ok ? 'SMS NEXAH envoyé' : 'Envoi SMS NEXAH refusé', [
                'mobiles' => $mobiles,
                'status'  => $response->status(),
                'body'    => mb_substr($response->body(), 0, 500),
            ]);
            return $ok;
        } catch (\Throwable $e) {
            self::log()->error('Envoi SMS NEXAH impossible', ['error' => $e->getMessage()]);
            return false;
        }
    }
}
