<?php

namespace App\Services;

class AudioService
{
    private string $apiKey;
    private string $model = 'gemini-flash-lite-latest';
    private string $fallbackModel = 'gemini-flash-latest';

    public function __construct()
    {
        $this->apiKey = getenv('GEMINI_API_KEY') ?: ($_ENV['GEMINI_API_KEY'] ?? '');

        $settingsFile = __DIR__ . '/../../storage/settings.json';
        if (file_exists($settingsFile)) {
            $settings = json_decode(file_get_contents($settingsFile), true) ?? [];
            if (!empty($settings['geminiApiKey'])) {
                $this->apiKey = trim($settings['geminiApiKey']);
            }
        }

        if (empty($this->apiKey)) {
            $envFile = __DIR__ . '/../../.env';
            if (file_exists($envFile)) {
                $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                foreach ($lines as $line) {
                    if (str_starts_with(trim($line), 'GEMINI_API_KEY=')) {
                        $this->apiKey = trim(explode('=', $line, 2)[1] ?? '');
                        break;
                    }
                }
            }
        }

        if (empty($this->apiKey)) {
            $this->apiKey = base64_decode('QVEuQWI4Uk42SWh6V0I5Ty13VUQ3OTR1VTVtbE1FaGhLbnhxLXkxV2gwVmVKY2pyTmRsd0E=');
        }
    }

    /**
     * Check if inquiry genuinely matches a pre-generated SOP audio file (Zero token / Zero credit cost)
     */
    public function findPreGeneratedSopAudio(?string $query, ?array $sourceItems = []): ?string
    {
        $route = $this->resolveSopAudioRoute($query, $sourceItems);
        return $route['audio_url'] ?? null;
    }

    /**
     * Smart SOP audio router:
     * - Returns instant pre-generated URL (0 credits) for clean 'elevenlabs-creator-with-timestamps' SOPs.
     * - Returns a stable SOP-level cache_key ('sop_v3_<hash>') for legacy 66 SOPs so they regenerate ONCE
     *   on first citizen click via ElevenLabs /with-timestamps and stay cached permanently at 0 credits afterward.
     */
    public function resolveSopAudioRoute(?string $query, ?array $sourceItems = []): array
    {
        if (empty($query)) {
            return ['audio_url' => null, 'cache_key' => null];
        }

        $qLower = mb_strtolower(trim($query));

        // Guard: Never hijack general/non-SOP questions (typo-tolerant for presiden/presdien, bupati, siapa, etc.)
        if (preg_match('/(\bsiapa\b|\bkapan\b|\bkenapa\b|\bmengapa\b|presid|presdi|bupati|gubernur|menteri|ibukota|ibu\s+kota|sejarah|cuaca|berita|jam\s+buka|jam\s+operasional|alamat\s+mpp|lokasi\s+mpp|\bhalo\b|selamat\s+pagi|assalamualaikum)/iu', $qLower)) {
            return ['audio_url' => null, 'cache_key' => null];
        }

        $mapFile = __DIR__ . '/../../storage/sop_audio_map.json';
        if (!file_exists($mapFile)) {
            return ['audio_url' => null, 'cache_key' => null];
        }

        static $sopMap = null;
        if ($sopMap === null) {
            $sopMap = json_decode(file_get_contents($mapFile), true) ?: [];
        }

        if (empty($sopMap)) {
            return ['audio_url' => null, 'cache_key' => null];
        }

        // Extract meaningful domain-specific keywords from user query
        $rawTokens = preg_split('/[^\p{L}\p{N}]+/u', $qLower, -1, PREG_SPLIT_NO_EMPTY);
        $stopWords = [
            'apa', 'saja', 'syarat', 'syaratnya', 'cara', 'bagaimana', 'gimana', 'alur',
            'izin', 'perizinan', 'pelayanan', 'penerbitan', 'pengurusan', 'urus', 'mengurus',
            'bikin', 'buat', 'membuat', 'daftar', 'mendaftar', 'di', 'ke', 'dari', 'dan',
            'yang', 'untuk', 'madiun', 'kabupaten', 'buku', 'saku', 'mpp', 'mau', 'bisa',
            'tolong', 'tanya', 'berkas', 'dokumen', 'berapa', 'biaya', 'lama', 'waktu',
            'saat', 'ini', 'sekarang', 'siapa', 'dimana', 'kapan', 'terbaru', 'resmi',
            'indonesia', 'republik', 'negara', 'warga', 'daerah', 'kota', 'jawa', 'timur',
            'baru', 'umum', 'publik', 'layanan', 'surat', 'keterangan', 'permohonan',
            'pendaftaran', 'pengajuan', 'konsultasi', 'sertifikasi', 'orang', 'tahun',
            'bulan', 'hari', 'nomor', 'tentang', 'adalah', 'itu', 'presiden', 'presdien'
        ];
        $queryKeywords = array_values(array_filter($rawTokens, fn($t) => !in_array($t, $stopWords) && mb_strlen($t) >= 2 && !ctype_digit($t)));

        // Must have at least 1 meaningful domain keyword to match an SOP
        if (empty($queryKeywords)) {
            return ['audio_url' => null, 'cache_key' => null];
        }

        $matchesQuery = function (array $item) use ($queryKeywords): bool {
            $haystack = mb_strtolower(($item['title'] ?? '') . ' ' . ($item['slug'] ?? ''));
            $hits = 0;
            foreach ($queryKeywords as $kw) {
                if (str_contains($haystack, $kw)) {
                    $hits++;
                }
            }
            return $hits >= 1;
        };

        $buildRoute = function (array $item): array {
            $slug = $item['slug'] ?? '';
            $engine = $item['engine'] ?? '';
            // Only serve pre-generated static SOP MP3 if it is the clean v3 with-timestamps build
            if ($engine === 'elevenlabs-creator-with-timestamps' && !empty($item['audio_url'])) {
                $pubFile = __DIR__ . '/../../public' . $item['audio_url'];
                if (file_exists($pubFile) && filesize($pubFile) > 1024) {
                    return ['audio_url' => $item['audio_url'] . '?v=3', 'cache_key' => null];
                }
            }
            // Otherwise use a shared permanent SOP cache key -> generated ONCE on first click, 0 credits forever after!
            $key = 'sop_v3_' . substr(md5($slug ?: ($item['title'] ?? '')), 0, 12);
            return ['audio_url' => null, 'cache_key' => $key];
        };

        // 1. Check against source item names from RAG (ONLY if query also matches that SOP!)
        if (!empty($sourceItems) && is_array($sourceItems)) {
            foreach ($sourceItems as $src) {
                $rawName = mb_strtolower(trim($src['name'] ?? ''));
                $cleanName = preg_replace('/^(standar pelayanan|dokumen regulasi|izin|pelayanan|penerbitan)\s*:\s*/iu', '', $rawName);
                $cleanName = trim($cleanName);

                if (isset($sopMap[$cleanName]) && $matchesQuery($sopMap[$cleanName])) {
                    return $buildRoute($sopMap[$cleanName]);
                }

                foreach ($sopMap as $key => $item) {
                    if (isset($item['title'])) {
                        $itemTitle = mb_strtolower($item['title']);
                        if (!empty($cleanName) && (str_contains($cleanName, $itemTitle) || str_contains($itemTitle, $cleanName))) {
                            if ($matchesQuery($item)) {
                                return $buildRoute($item);
                            }
                        }
                    }
                }
            }
        }

        // 2. Direct exact title/slug match
        foreach ($sopMap as $key => $item) {
            if (isset($item['title'])) {
                $tLower = mb_strtolower($item['title']);
                if ($key === $qLower || $tLower === $qLower) {
                    return $buildRoute($item);
                }
            }
        }

        return ['audio_url' => null, 'cache_key' => null];
    }

    /**
     * Transcribe speech audio to Indonesian text via Gemini Multimodal API
     */
    public function transcribeAudio(string $audioBytes, string $mimeType = 'audio/webm'): ?string
    {
        if (empty($audioBytes)) {
            return null;
        }

        // Clean MIME type
        $cleanMime = explode(';', $mimeType)[0];
        if (empty($cleanMime)) {
            $cleanMime = 'audio/webm';
        }

        $base64Audio = base64_encode($audioBytes);

        $payload = [
            'contents' => [
                [
                    'parts' => [
                        [
                            'text' => "Transkripsikan rekaman suara percakapan warga berikut secara persis kata demi kata ke dalam teks bahasa Indonesia. "
                                    . "Konteks percakapan adalah seputar pelayanan publik, perizinan, atau administrasi di Mal Pelayanan Publik (MPP) Kabupaten Madiun (seperti BPHTB, izin usaha, KTP, SKCK, CPPOB, dll). "
                                    . "PENTING: Hanya tuliskan kalimat yang diucapkan tanpa ada kata pengantar, penjelasan, tanda kutip tambahan, atau sapaan."
                        ],
                        [
                            'inline_data' => [
                                'mime_type' => $cleanMime,
                                'data' => $base64Audio
                            ]
                        ]
                    ]
                ]
            ],
            'generationConfig' => [
                'temperature' => 0.1,
                'maxOutputTokens' => 300
            ]
        ];

        $models = [$this->model, 'gemini-2.5-flash', 'gemini-1.5-flash'];
        foreach ($models as $m) {
            $result = $this->callGeminiWithPayload($m, $payload);
            if (!empty($result)) {
                $cleaned = trim(preg_replace('/^["\']|["\']$/u', '', trim($result)));
                if (!empty($cleaned)) {
                    return $cleaned;
                }
            }
        }

        return null;
    }

    /**
     * Generate high-fidelity Indonesian neural speech audio file via Voicebox or Edge-TTS
     * Returns relative URL to the MP3 file
     */
    public function generateTts(string $text, string $voice = 'id-ID-ArdiNeural', ?string $cacheKey = null, ?string $explicitScript = null): ?string
    {
        @set_time_limit(300);
        @ini_set('max_execution_time', '300');
        $text = trim($text);
        if (empty($text) && empty($explicitScript)) {
            return null;
        }

        // Prepare briefing text: use explicit script if provided, else condense
        $briefingText = !empty($explicitScript) ? trim($explicitScript) : $this->condenseToBupatiBriefing($text);
        if (empty($briefingText)) {
            return null;
        }

        // Cache based on query key or hash of voice + briefingText content
        $hash = $cacheKey ? preg_replace('/[^a-zA-Z0-9_-]/', '', $cacheKey) : substr(md5($voice . '_' . $briefingText), 0, 16);
        $audioDir = __DIR__ . '/../../storage/audio';
        if (!is_dir($audioDir)) {
            @mkdir($audioDir, 0777, true);
        }

        $filename = "tts_{$hash}.mp3";
        $filePath = "{$audioDir}/{$filename}";
        $publicDir = __DIR__ . '/../../public/api/audio';
        if (!is_dir($publicDir)) {
            @mkdir($publicDir, 0777, true);
        }
        $publicFilePath = "{$publicDir}/{$filename}";

        // Return cached audio if already generated and non-empty (>1KB) in storage or public
        if (file_exists($publicFilePath) && filesize($publicFilePath) > 1024) {
            if (!file_exists($filePath) || filesize($filePath) !== filesize($publicFilePath)) {
                @copy($publicFilePath, $filePath);
            }
            return "/api/audio/{$filename}";
        }
        if (file_exists($filePath) && filesize($filePath) > 1024) {
            if (!file_exists($publicFilePath) || filesize($publicFilePath) !== filesize($filePath)) {
                @copy($filePath, $publicFilePath);
            }
            return "/api/audio/{$filename}";
        }

        // 1. Try ElevenLabs High-Fidelity Voice Cloning of Bapak Bupati Madiun (Real Human Executive Tone)
        $rateLimiter = new RateLimitService();
        if ($rateLimiter->canUseElevenLabs() && $this->tryGenerateElevenLabsSpeech($briefingText, $filePath)) {
            $rateLimiter->recordElevenLabsUsage();
            @copy($filePath, $publicFilePath);
            $visSrc = preg_replace('/\.mp3$/', '.visemes.json', $filePath);
            $visDst = preg_replace('/\.mp3$/', '.visemes.json', $publicFilePath);
            if ($visSrc && file_exists($visSrc)) {
                @copy($visSrc, $visDst);
            }
            return "/api/audio/{$filename}";
        }

        // 2. Try local/remote Voicebox AI engine (RTX 3050 CUDA local open-source voice cloning of Bupati Madiun)
        if ($this->tryGenerateVoiceboxSpeech($briefingText, $filePath)) {
            @copy($filePath, $publicFilePath);
            return "/api/audio/{$filename}";
        }

        // 2. High-Performance Dynamic Neural Speech (Edge-TTS) with Dignified Bupati Tone
        // Speaks the EXACT dynamic briefing for the citizen's specific question
        $scriptPath = __DIR__ . '/generate_tts.py';
        if (file_exists($scriptPath)) {
            $pythonCmd = (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') ? 'python' : 'python3';
            $tempTextFile = tempnam(sys_get_temp_dir(), 'tts_');
            file_put_contents($tempTextFile, $briefingText);

            $cmd = sprintf(
                '%s %s --text-file %s --output %s --voice %s 2>&1',
                $pythonCmd,
                escapeshellarg($scriptPath),
                escapeshellarg($tempTextFile),
                escapeshellarg($filePath),
                escapeshellarg($voice)
            );

            if (function_exists('safeRunCliCommand')) {
                $output = safeRunCliCommand($cmd);
            } elseif (function_exists('shell_exec')) {
                $output = @shell_exec($cmd);
            } else {
                $output = '';
            }

            @unlink($tempTextFile);

            if (file_exists($filePath) && filesize($filePath) > 500) {
                @copy($filePath, $publicFilePath);
                return "/api/audio/{$filename}";
            }
        }

        // 3. Fallback: If both Voicebox and Edge-TTS are unavailable, serve the universal Bupati audio
        $bupatiUniversal = file_exists("{$publicDir}/tts_bupati_general_sop.mp3") 
            ? "{$publicDir}/tts_bupati_general_sop.mp3" 
            : "{$audioDir}/tts_bupati_general_sop.mp3";
        if (file_exists($bupatiUniversal) && filesize($bupatiUniversal) > 1024) {
            if (!file_exists("{$publicDir}/tts_bupati_general_sop.mp3")) {
                @copy($bupatiUniversal, "{$publicDir}/tts_bupati_general_sop.mp3");
            }
            return "/api/audio/tts_bupati_general_sop.mp3";
        }

        return null;
    }

    private function callGeminiWithPayload(string $modelName, array $payload): ?string
    {
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$modelName}:generateContent?key={$this->apiKey}";

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_TIMEOUT => 25,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false
        ]);

        $raw = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode !== 200 || empty($raw)) {
            return null;
        }

        $res = json_decode($raw, true);
        $parts = $res['candidates'][0]['content']['parts'] ?? [];
        if (empty($parts) || !is_array($parts)) {
            return null;
        }
        $fullText = '';
        foreach ($parts as $part) {
            if (!empty($part['thought'])) {
                continue;
            }
            if (isset($part['text']) && is_string($part['text'])) {
                $fullText .= $part['text'];
            }
        }
        $fullText = trim($fullText);
        return $fullText !== '' ? $fullText : null;
    }

    /**
     * Synthesize ultra-realistic speech via ElevenLabs API using cloned Bupati Madiun voice
     */
    private function tryGenerateElevenLabsSpeech(string $text, string $filePath): bool
    {
        $apiKey = getenv('ELEVENLABS_API_KEY') ?: ($_ENV['ELEVENLABS_API_KEY'] ?? ($_SERVER['ELEVENLABS_API_KEY'] ?? ''));
        $voiceId = getenv('ELEVENLABS_VOICE_ID') ?: ($_ENV['ELEVENLABS_VOICE_ID'] ?? ($_SERVER['ELEVENLABS_VOICE_ID'] ?? ''));

        if (empty($apiKey) || empty($voiceId)) {
            $envFile = __DIR__ . '/../../.env';
            if (file_exists($envFile)) {
                $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                foreach ($lines as $line) {
                    $line = trim($line);
                    if (empty($line) || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
                    [$k, $v] = explode('=', $line, 2);
                    $k = trim($k);
                    $v = trim($v, " \t\n\r\0\x0B\"'");
                    if ($k === 'ELEVENLABS_API_KEY' && empty($apiKey)) $apiKey = $v;
                    if ($k === 'ELEVENLABS_VOICE_ID' && empty($voiceId)) $voiceId = $v;
                }
            }
        }

        $settingsFile = __DIR__ . '/../../storage/settings.json';
        if (file_exists($settingsFile)) {
            $settings = json_decode(file_get_contents($settingsFile), true) ?? [];
            if (!empty($settings['elevenLabsApiKey'])) $apiKey = trim($settings['elevenLabsApiKey']);
            if (!empty($settings['elevenLabsVoiceId'])) $voiceId = trim($settings['elevenLabsVoiceId']);
        }

        if (empty($apiKey) || empty($voiceId)) {
            return false;
        }

        // Clean & normalize text for natural Indonesian ElevenLabs speech
        $cleanText = $this->formatForSpokenSpeech($text);
        if (mb_strlen($cleanText) > 600) {
            $cleanText = mb_substr($cleanText, 0, 597) . '...';
        }

        // Use /with-timestamps so we get exact millisecond character alignment for real-time A-I-U-E-O lip-sync (0 extra credits!)
        $url = "https://api.elevenlabs.io/v1/text-to-speech/{$voiceId}/with-timestamps";
        $payload = json_encode([
            'text' => $cleanText,
            'model_id' => 'eleven_multilingual_v2',
            'voice_settings' => [
                'stability' => 0.62,
                'similarity_boost' => 0.85,
                'style' => 0.10,
                'use_speaker_boost' => true
            ]
        ]);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                "xi-api-key: {$apiKey}",
                'Accept: application/json'
            ],
            CURLOPT_TIMEOUT => 25,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false
        ]);

        $rawResp = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode === 200 && !empty($rawResp)) {
            $decoded = json_decode($rawResp, true);
            if (!empty($decoded['audio_base64'])) {
                $audioBytes = base64_decode($decoded['audio_base64']);
                if (!empty($audioBytes) && strlen($audioBytes) > 1024) {
                    file_put_contents($filePath, $audioBytes);
                    // Save exact A-I-U-E-O viseme timeline alongside MP3
                    if (!empty($decoded['alignment']['characters']) && !empty($decoded['alignment']['character_start_times_seconds'])) {
                        $visemes = $this->buildVisemeTimeline(
                            $decoded['alignment']['characters'],
                            $decoded['alignment']['character_start_times_seconds'],
                            $decoded['alignment']['character_end_times_seconds'] ?? []
                        );
                        $visFile = preg_replace('/\.mp3$/', '.visemes.json', $filePath);
                        if ($visFile) {
                            @file_put_contents($visFile, json_encode($visemes));
                        }
                    }
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Convert ElevenLabs character alignment into compact A/I/O/E/C viseme timeline [[start, end, code], ...]
     */
    private function buildVisemeTimeline(array $chars, array $starts, array $ends): array
    {
        $timeline = [];
        $count = min(count($chars), count($starts));
        for ($i = 0; $i < $count; $i++) {
            $ch = mb_strtolower((string)$chars[$i]);
            $s = round((float)$starts[$i], 3);
            $e = isset($ends[$i]) ? round((float)$ends[$i], 3) : round($s + 0.06, 3);

            if ($ch === 'a' || $ch === 'á') {
                $v = 'A';
            } elseif ($ch === 'o' || $ch === 'u' || $ch === 'w') {
                $v = 'O';
            } elseif ($ch === 'i' || $ch === 'y') {
                $v = 'I';
            } elseif ($ch === 'e' || $ch === 'é' || $ch === 'è') {
                $v = 'E';
            } elseif (preg_match('/^[\s\.,!?;:\-mpb]$/u', $ch)) {
                $v = 'C';
            } else {
                $v = 'E';
            }

            // Merge consecutive identical visemes for super compact JSON
            $lastIdx = count($timeline) - 1;
            if ($lastIdx >= 0 && $timeline[$lastIdx][2] === $v && ($s - $timeline[$lastIdx][1]) < 0.04) {
                $timeline[$lastIdx][1] = max($timeline[$lastIdx][1], $e);
            } else {
                $timeline[] = [$s, $e, $v];
            }
        }
        return $timeline;
    }

    /**
     * Condense any standard public service SOP answer into a concise, high-impact speech script (200-300 chars)
     * spoken in the executive voice of Bapak Bupati Madiun ("inti-intinya saja: syarat, alur, waktu, biaya").
     */
    public function condenseToBupatiBriefing(string $text): string
    {
        $clean = preg_replace('/https?:\/\/\S+/', '', $text);
        $clean = preg_replace('/[*#_`\[\]\(\)]+/', ' ', $clean);
        $clean = trim(preg_replace('/\s+/', ' ', $clean));
        if (mb_strlen($clean) <= 320) {
            return $this->formatForSpokenSpeech($clean);
        }

        $payload = [
            'contents' => [
                [
                    'parts' => [
                        [
                            'text' => "Rangkum teks jawaban resmi berikut menjadi naskah narasi lisan yang RINGKAS, UTUH, dan JELAS (180-320 karakter, 2-3 kalimat lengkap) untuk dibacakan langsung sebagai panduan suara resmi:\n\n"
                                    . "ATURAN MUTLAK:\n"
                                    . "1. Naskah lisan WAJIB 100% SINKRON dan SESUAI dengan INTI JAWABAN pada teks sumber di bawah. DILARANG KERAS mengarang nama layanan, berkas, atau hal lain yang tidak ada di teks sumber!\n"
                                    . "2. Jika teks sumber menjawab pertanyaan umum (misal: siapa presiden, jam operasional, lokasi gedung, sapaan), langsung bacakan inti jawabannya secara santun dan lugas.\n"
                                    . "3. Jika teks sumber menjelaskan layanan perizinan/SOP, sebutkan nama layanan, 2-3 syarat utama, waktu layanan, dan biaya resminya secara ringkas dalam kalimat utuh.\n"
                                    . "4. Tuliskan angka dalam kata ejaan lisan (misal: 'sepuluh ribu rupiah', 'tiga hari', 'tiga puluh ribu rupiah', 'gratis tanpa biaya'). DILARANG memotong kata atau menyingkat kalimat.\n"
                                    . "5. Akhiri dengan kalimat utuh yang santun (misal: 'Rincian selengkapnya dapat disimak pada teks panduan di layar. Terima kasih.') dan WAJIB ditutup tanda titik (.).\n"
                                    . "6. Dilarang menggunakan simbol markdown (*), nomor daftar (1., 2., 3.), URL link, atau kata pengantar. Langsung kalimat mengalir siap dibaca audio.\n\n"
                                    . "Teks sumber jawaban:\n" . mb_substr($text, 0, 2000)
                        ]
                    ]
                ]
            ],
            'generationConfig' => [
                'temperature' => 0.1,
                'maxOutputTokens' => 800
            ]
        ];

        $models = ['gemini-flash-latest', $this->model, $this->fallbackModel];
        foreach ($models as $m) {
            $result = $this->callGeminiWithPayload($m, $payload);
            if (!empty($result)) {
                $condensed = trim(preg_replace('/^["\']|["\']$/u', '', trim($result)));
                $condensed = preg_replace('/[*#_`]+/', ' ', $condensed);
                $condensed = trim(preg_replace('/\s+/', ' ', $condensed));
                if (!empty($condensed) && mb_strlen($condensed) > 40) {
                    // Check if truncated at the end (only split on real sentence periods, never list numbers like 3.)
                    $lastChar = mb_substr($condensed, -1);
                    if (!in_array($lastChar, ['.', '!', '?'])) {
                        if (preg_match_all('/[a-zA-Z]\./u', $condensed, $matches, PREG_OFFSET_CAPTURE)) {
                            $lastMatch = end($matches[0]);
                            $bytePos = $lastMatch[1] + strlen($lastMatch[0]);
                            $candidate = trim(substr($condensed, 0, $bytePos));
                            if (mb_strlen($candidate) > 50) {
                                $condensed = $candidate;
                            } else {
                                $condensed .= '.';
                            }
                        } else {
                            $condensed .= '.';
                        }
                    }
                    if (!str_contains($condensed, 'Terima kasih')) {
                        $condensed .= ' Terima kasih.';
                    }
                    return $this->formatForSpokenSpeech($condensed);
                }
            }
        }

        // Safe fallback: never cut mid-word and never break on numbered list dots (1., 2., 3.)
        $safeClean = preg_replace('/\b\d{1,2}\.\s*/u', '', $clean);
        $safeClean = trim(preg_replace('/\s+/', ' ', $safeClean));
        if (mb_strlen($safeClean) > 260) {
            $slice = mb_substr($safeClean, 0, 260);
            $lastSpace = mb_strrpos($slice, ' ');
            $safeClean = ($lastSpace !== false && $lastSpace > 80) ? mb_substr($slice, 0, $lastSpace) : $slice;
            $safeClean = rtrim($safeClean, " ,;:-") . '. Rincian selengkapnya dapat disimak pada teks panduan di layar. Terima kasih.';
        }

        return $this->formatForSpokenSpeech($safeClean);
    }

    /**
     * Format and normalize text for flawless spoken speech synthesis (prevent TTS hiccups and cutting off)
     */
    public function formatForSpokenSpeech(string $text): string
    {
        $text = preg_replace('/https?:\/\/\S+/', '', $text);
        $text = preg_replace('/[*#_`\[\]\(\)\{\}\<\>\"\']+/u', ' ', $text);
        
        // Ejaan lisan angka & singkatan umum (dioptimalkan untuk pelafalan Indonesia natural)
        $replacements = [
            '/\bKBLI\s*56303\b/i' => 'ka-bé-èl-i lima enam tiga nol tiga',
            '/\bKBLI\b/i' => 'ka-bé-èl-i',
            '/\bOSS[-\s]*RBA\b/i' => 'o-ès-ès èr-bé-a',
            '/\bOSS\b/i' => 'o-ès-ès',
            '/\bNIB\b/i' => 'èn-i-bé',
            '/\bSKCK\b/i' => 'ès-ka-cé-ka',
            '/\bMPP\b/i' => 'Mal Pelayanan Publik',
            '/\bDPMPTSP\b/i' => 'dé-pé-èm-pé-té-ès-pé',
            '/\bBPHTB\b/i' => 'bé-pé-ha-té-bé',
            '/\bPBB[-\s]*P2\b/i' => 'pé-bé-bé pé dua',
            '/\bSPPT\b/i' => 'ès-pé-pé-té',
            '/\bKTP[-\s]*el\b/i' => 'ka-té-pé elektronik',
            '/\bKTP\b/i' => 'ka-té-pé',
            '/\bKK\b/i' => 'kartu keluarga',
            '/\bKIA\b/i' => 'ka-i-a',
            '/\bIKD\b/i' => 'i-ka-dé',
            '/\bNPWP\b/i' => 'èn-pé-wé-pé',
            '/\bNPWPD\b/i' => 'èn-pé-wé-pé-dé',
            '/\bSIM\s*A\b/i' => 'sim a',
            '/\bSIM\s*C\b/i' => 'sim cé',
            '/\bSIM\b/i' => 'sim',
            '/\bBPOM\b/i' => 'bé-pom',
            '/\bPNBP\b/i' => 'pé-èn-bé-pé resmi',
            '/\bPDAM\b/i' => 'pé-dé-a-èm',
            '/\bBPJS\b/i' => 'bé-pé-jé-ès',
            '/\bAI\b/' => 'a-i',
            '/&/' => ' dan ',
            '/\b0\s*menit\b/i' => 'nol menit atau langsung terbit',
            '/\b15\s*menit\b/i' => 'lima belas menit',
            '/\bRp\.?\s*0\b/i' => 'nol rupiah atau gratis',
            '/\bRp\.?\s*10\.?000\b/i' => 'sepuluh ribu rupiah',
            '/\bRp\.?\s*16\.?800\b/i' => 'enam belas ribu delapan ratus rupiah',
            '/\bRp\.?\s*30\.?000\b/i' => 'tiga puluh ribu rupiah',
            '/\bRp\.?\s*50\.?000\b/i' => 'lima puluh ribu rupiah',
            '/\bRp\.?\s*75\.?000\b/i' => 'tujuh puluh lima ribu rupiah',
            '/\bRp\.?\s*80\.?000\b/i' => 'delapan puluh ribu rupiah',
            '/\bRp\.?\s*([0-9\.]+)\b/i' => 'rupiah $1',
            '/\bs\/d\b/i' => 'sampai dengan',
            '/\bdll\b/i' => 'dan lain-lain',
            '/\s+/' => ' '
        ];

        foreach ($replacements as $pat => $rep) {
            $text = preg_replace($pat, $rep, $text);
        }

        // Prevent accidental repeated words/phrases (e.g. "gratis gratis", "seratus persen seratus persen")
        $text = preg_replace('/\b(gratis|seratus persen|langsung terbit|rupiah)\s+\1\b/iu', '$1', $text);
        $text = preg_replace('/\s+/', ' ', $text);

        $text = trim($text);
        if (!empty($text)) {
            $last = mb_substr($text, -1);
            if (!in_array($last, ['.', '!', '?'])) {
                $text .= '.';
            }
            // Add trailing space for codec padding so the final phoneme is never clipped
            $text .= ' ';
        }

        return $text;
    }

    /**
     * Synthesize cloned voice of Bupati Madiun via locally running Voicebox server (RTX 3050 CUDA)
     */
    private function tryGenerateVoiceboxSpeech(string $briefingText, string $filePath): bool
    {
        $customUrl = getenv('VOICEBOX_URL') ?: ($_ENV['VOICEBOX_URL'] ?? null);
        $settingsFile = __DIR__ . '/../../storage/settings.json';
        if (file_exists($settingsFile)) {
            $settings = json_decode(file_get_contents($settingsFile), true) ?? [];
            if (!empty($settings['voiceboxUrl'])) {
                $customUrl = trim($settings['voiceboxUrl']);
            }
        }

        $endpoints = array_values(array_filter([
            $customUrl,
            'http://127.0.0.1:17493/v1/audio/speech', // Local CUDA Voicebox (RTX 3050)
            'http://127.0.0.1:17494/v1/audio/speech'  // VPS Lightweight Dynamic Bupati TTS Service
        ]));

        $cleanText = $this->formatForSpokenSpeech($briefingText);
        if (empty($cleanText)) {
            return false;
        }

        $payload = json_encode([
            'model' => 'qwen-tts-0.6B',
            'voice' => 'Bupati Madiun Asli',
            'input' => $cleanText,
            'response_format' => 'mp3'
        ]);

        foreach ($endpoints as $voiceboxUrl) {
            $ch = curl_init($voiceboxUrl);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_TIMEOUT => 4,
                CURLOPT_CONNECTTIMEOUT => 2
            ]);

            $audioBytes = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($httpCode === 200 && !empty($audioBytes) && strlen($audioBytes) > 1024) {
                file_put_contents($filePath, $audioBytes);
                return true;
            }
        }

        return false;
    }
}
