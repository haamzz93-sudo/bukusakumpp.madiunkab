<?php

namespace App\Services;

class RateLimitService
{
    private string $storageDir;
    private int $maxChatPerDay = 60;
    private int $maxRequestsPerMinute = 12;
    private int $maxElevenLabsPerDay = 20;

    public function __construct()
    {
        $this->storageDir = __DIR__ . '/../../storage/rate_limits';
        if (!is_dir($this->storageDir)) {
            @mkdir($this->storageDir, 0775, true);
        }
    }

    public function getClientKey(): string
    {
        $ip = $_SERVER['HTTP_CF_CONNECTING_IP']
            ?? (isset($_SERVER['HTTP_X_FORWARDED_FOR']) ? trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]) : null)
            ?? $_SERVER['REMOTE_ADDR']
            ?? 'unknown';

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
}
