<?php

namespace App\Services;

class RateLimitService
{
    private string $storageDir;
    private int $maxChatPerDay = 300;
    private int $maxRequestsPerMinute = 30;
    private int $maxElevenLabsPerDay = 100;

    public function __construct()
    {
        $this->storageDir = __DIR__ . '/../../storage/rate_limits';
        if (!is_dir($this->storageDir)) {
            @mkdir($this->storageDir, 0775, true);
        }
    }

    private function getEnvValue(string $key): string
    {
        $val = getenv($key);
        if ($val !== false && $val !== '') {
            return trim((string)$val);
        }
        $envPath = __DIR__ . '/../../.env';
        if (file_exists($envPath)) {
            $lines = @file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            foreach ($lines as $line) {
                if (str_starts_with(trim($line), '#') || !str_contains($line, '=')) {
                    continue;
                }
                [$k, $v] = explode('=', $line, 2);
                if (trim($k) === $key) {
                    return trim($v, " \t\n\r\0\x0B\"'");
                }
            }
        }
        return '';
    }

    public function getClientIp(): string
    {
        return $_SERVER['HTTP_CF_CONNECTING_IP']
            ?? $_SERVER['HTTP_X_REAL_IP']
            ?? (isset($_SERVER['HTTP_X_FORWARDED_FOR']) ? trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]) : null)
            ?? $_SERVER['REMOTE_ADDR']
            ?? 'unknown';
    }

    private function isDeveloperBypass(): bool
    {
        if (strtolower($this->getEnvValue('RATE_LIMIT_ENABLED')) === 'false') {
            return true;
        }
        $ip = $this->getClientIp();
        if (in_array($ip, ['127.0.0.1', '::1'], true)) {
            return true;
        }
        $bypassList = $this->getEnvValue('RATE_LIMIT_BYPASS_IPS');
        if ($bypassList !== '') {
            $patterns = array_map('trim', explode(',', $bypassList));
            foreach ($patterns as $pat) {
                if ($pat === '') continue;
                if ($ip === $pat) {
                    return true;
                }
                if (str_ends_with($pat, '*') && str_starts_with($ip, rtrim($pat, '*'))) {
                    return true;
                }
            }
        }
        return false;
    }

    public function getClientKey(): string
    {
        $ip = $this->getClientIp();
        return substr(md5($ip . '_mpp_madiun'), 0, 16);
    }

    private function getTodayFile(): string
    {
        $today = date('Y-m-d');
        // Clean up files older than 2 days occasionally (1% chance)
        if (mt_rand(1, 100) === 1) {
            foreach (glob($this->storageDir . '/*.json') ?: [] as $f) {
                if (filemtime($f) < time() - 172800) {
                    @unlink($f);
                }
            }
        }
        return $this->storageDir . '/' . $today . '.json';
    }

    private function loadData(): array
    {
        $file = $this->getTodayFile();
        if (!file_exists($file)) {
            return [];
        }
        $raw = @file_get_contents($file);
        return $raw ? (json_decode($raw, true) ?: []) : [];
    }

    private function saveData(array $data): void
    {
        $file = $this->getTodayFile();
        @file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT), LOCK_EX);
    }

    /**
     * Check if user is allowed to send a chat/voice request (anti-spam + daily AI quota)
     * Returns ['allowed' => bool, 'error' => ?string, 'remaining_daily' => int]
     */
    public function checkAndConsumeChat(bool $countsTowardDaily = true): array
    {
        if ($this->isDeveloperBypass()) {
            return [
                'allowed' => true,
                'error' => null,
                'remaining_daily' => 9999
            ];
        }

        $key = $this->getClientKey();
        $now = time();
        $data = $this->loadData();

        $entry = $data[$key] ?? [
            'daily_chats' => 0,
            'daily_elevenlabs' => 0,
            'minute_timestamps' => []
        ];

        // Prune timestamps older than 60s
        $entry['minute_timestamps'] = array_values(array_filter(
            $entry['minute_timestamps'] ?? [],
            fn($ts) => ($now - (int)$ts) < 60
        ));

        if (count($entry['minute_timestamps']) >= $this->maxRequestsPerMinute) {
            return [
                'allowed' => false,
                'error' => 'Terlalu banyak permintaan dalam 1 menit. Mohon tunggu sebentar sebelum bertanya kembali.',
                'remaining_daily' => max(0, $this->maxChatPerDay - (int)$entry['daily_chats'])
            ];
        }

        if ($countsTowardDaily && (int)$entry['daily_chats'] >= $this->maxChatPerDay) {
            return [
                'allowed' => false,
                'error' => "Batas pertanyaan harian Anda ({$this->maxChatPerDay} pertanyaan AI/hari) telah tercapai untuk menghemat kuota layanan publik. Anda tetap dapat melihat Katalog 81 Perizinan di beranda atau menghubungi WhatsApp Helpdesk MPP 0811-3778-776.",
                'remaining_daily' => 0
            ];
        }

        $entry['minute_timestamps'][] = $now;
        if ($countsTowardDaily) {
            $entry['daily_chats'] = (int)$entry['daily_chats'] + 1;
        }

        $data[$key] = $entry;
        $this->saveData($data);

        return [
            'allowed' => true,
            'error' => null,
            'remaining_daily' => max(0, $this->maxChatPerDay - (int)$entry['daily_chats'])
        ];
    }

    /**
     * Check if user still has daily ElevenLabs fresh-synthesis quota (cached audio does NOT consume this)
     */
    public function canUseElevenLabs(): bool
    {
        if ($this->isDeveloperBypass()) {
            return true;
        }
        $key = $this->getClientKey();
        $data = $this->loadData();
        $used = (int)($data[$key]['daily_elevenlabs'] ?? 0);
        return $used < $this->maxElevenLabsPerDay;
    }

    /**
     * Record 1 fresh ElevenLabs generation for this user today
     */
    public function recordElevenLabsUsage(): void
    {
        if ($this->isDeveloperBypass()) {
            return;
        }
        $key = $this->getClientKey();
        $data = $this->loadData();
        if (!isset($data[$key])) {
            $data[$key] = [
                'daily_chats' => 0,
                'daily_elevenlabs' => 0,
                'minute_timestamps' => []
            ];
        }
        $data[$key]['daily_elevenlabs'] = (int)($data[$key]['daily_elevenlabs'] ?? 0) + 1;
        $this->saveData($data);
    }

    /**
     * Return real-time server-side IP quota snapshot for UI display (persists across browser refreshes)
     */
    public function getQuotaStatus(): array
    {
        if ($this->isDeveloperBypass()) {
            return [
                'unlimited' => true,
                'client_ip' => $this->getClientIp(),
                'daily_chat_used' => 0,
                'daily_chat_limit' => $this->maxChatPerDay,
                'daily_chat_remaining' => 9999,
                'daily_voice_used' => 0,
                'daily_voice_limit' => $this->maxElevenLabsPerDay,
                'daily_voice_remaining' => 9999,
                'reset_at' => '00:00 WIB'
            ];
        }

        $key = $this->getClientKey();
        $data = $this->loadData();
        $entry = $data[$key] ?? ['daily_chats' => 0, 'daily_elevenlabs' => 0];
        $chatUsed = (int)($entry['daily_chats'] ?? 0);
        $voiceUsed = (int)($entry['daily_elevenlabs'] ?? 0);

        return [
            'unlimited' => false,
            'client_ip' => $this->getClientIp(),
            'daily_chat_used' => $chatUsed,
            'daily_chat_limit' => $this->maxChatPerDay,
            'daily_chat_remaining' => max(0, $this->maxChatPerDay - $chatUsed),
            'daily_voice_used' => $voiceUsed,
            'daily_voice_limit' => $this->maxElevenLabsPerDay,
            'daily_voice_remaining' => max(0, $this->maxElevenLabsPerDay - $voiceUsed),
            'reset_at' => '00:00 WIB'
        ];
    }
}
