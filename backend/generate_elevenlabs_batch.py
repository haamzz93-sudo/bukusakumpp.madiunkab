"""
Batch Generator for 8 Welcome Tour Audios + 81 Official SOP Audios
Uses ElevenLabs Creator API with the cloned Bupati Madiun voice from .env
"""

import os
import re
import json
import time
import shutil
import urllib.request
from concurrent.futures import ThreadPoolExecutor, as_completed

BASE_DIR = os.path.dirname(os.path.abspath(__file__))
ROOT_DIR = os.path.dirname(BASE_DIR)
ENV_FILE = os.path.join(BASE_DIR, ".env")

STORAGE_DATA = os.path.join(BASE_DIR, "storage", "allPerizinan80.json")
STORAGE_AUDIO = os.path.join(BASE_DIR, "storage", "audio")
PUBLIC_AUDIO = os.path.join(BASE_DIR, "public", "api", "audio")
MAP_OUTPUT = os.path.join(BASE_DIR, "storage", "sop_audio_map.json")

TOUR_DIRS = [
    os.path.join(ROOT_DIR, "frontend", "public", "audio"),
    os.path.join(BASE_DIR, "public", "audio"),
]
DIST_AUDIO = os.path.join(ROOT_DIR, "frontend", "dist", "audio")
if os.path.isdir(os.path.dirname(DIST_AUDIO)):
    TOUR_DIRS.append(DIST_AUDIO)

for d in [STORAGE_AUDIO, PUBLIC_AUDIO, *TOUR_DIRS]:
    os.makedirs(d, exist_ok=True)


def load_env(path: str) -> dict:
    env = {}
    if os.path.exists(path):
        with open(path, "r", encoding="utf-8") as f:
            for line in f:
                line = line.strip()
                if not line or line.startswith("#") or "=" not in line:
                    continue
                k, v = line.split("=", 1)
                env[k.strip()] = v.strip().strip("\"'")
    return env


ENV = load_env(ENV_FILE)
API_KEY = os.environ.get("ELEVENLABS_API_KEY") or ENV.get("ELEVENLABS_API_KEY", "")
VOICE_ID = os.environ.get("ELEVENLABS_VOICE_ID") or ENV.get("ELEVENLABS_VOICE_ID", "")

if not API_KEY or not VOICE_ID:
    raise RuntimeError("Missing ELEVENLABS_API_KEY or ELEVENLABS_VOICE_ID in .env")

TOUR_SCRIPTS = [
    ("tour_auto_1_intro.mp3", "Halo, selamat datang di Buku Saku Digital Mal Pelayanan Publik Kabupaten Madiun. Saya adalah asisten suara resmi Anda. Mari kita lihat seluruh fitur layanan di web ini secara otomatis."),
    ("tour_auto_2_search.mp3", "Pertama, pada kolom pencarian ini, Anda dapat menanyakan persyaratan izin atau alur layanan cukup dengan mengetik atau berbicara langsung lewat tombol pesan suara."),
    ("tour_auto_3_chatdemo.mp3", "Berikut adalah contoh hasil jawaban resmi. Sistem langsung menyajikan rangkuman standar pelayanan yang akurat, lengkap dengan pemutar pesan suara resmi M P P."),
    ("tour_auto_4_stats.mp3", "Kedua, empat indikator ini menjamin lebih dari delapan puluh layanan resmi, seratus persen gratis tanpa perantara, dapat diakses dua puluh empat jam dengan respon cepat."),
    ("tour_auto_5_katalog.mp3", "Ketiga, ini adalah katalog resmi seluruh izin berusaha dan perizinan kependudukan. Dilengkapi filter instansi dan tombol cek detail dokumen persyaratan."),
    ("tour_auto_6_klaster.mp3", "Keempat, Anda dapat menjelajahi basis pengetahuan per klaster untuk melihat pertanyaan populer seputar izin usaha, pajak daerah, hingga administrasi kependudukan."),
    ("tour_auto_7_kontak.mp3", "Kelima, jika membutuhkan konsultasi atau verifikasi berkas langsung, alamat gedung M P P, telepon kantor, dan WhatsApp Helpdesk resmi siap membantu Anda."),
    ("tour_auto_8_finish.mp3", "Terakhir, tombol WhatsApp dan tombol pesan suara selalu melayang di kanan bawah untuk kemudahan akses Anda. Panduan selesai, selamat memanfaatkan layanan kami! Terima kasih."),
]


def clean_for_speech(text: str) -> str:
    text = re.sub(r'https?://\S+', '', text)
    text = re.sub(r'[*#_`\[\]\(\)\{\}\<\>\"\']+', ' ', text)

    replacements = [
        (r'\bKBLI\s*56303\b', 'KBLI lima enam tiga nol tiga'),
        (r'\bOSS[-\s]*RBA\b', 'O S S R B A'),
        (r'\bOSS\b', 'O S S'),
        (r'\bNIB\b', 'N I B'),
        (r'\bSKCK\b', 'S K C K'),
        (r'\bMPP\b', 'M P P'),
        (r'\bDPMPTSP\b', 'D P M P T S P'),
        (r'\bBPHTB\b', 'B P H T B'),
        (r'\bPBB[-\s]*P2\b', 'P B B P 2'),
        (r'\bSPPT\b', 'S P P T'),
        (r'\bKTP[-\s]*el\b', 'K T P elektronik'),
        (r'\bKTP\b', 'K T P'),
        (r'\bKK\b', 'Kartu Keluarga'),
        (r'\bKIA\b', 'K I A'),
        (r'\bIKD\b', 'I K D'),
        (r'\bNPWP\b', 'N P W P'),
        (r'\bNPWPD\b', 'N P W P D'),
        (r'\bHT[-\s]*el\b', 'Hak Tanggungan elektronik'),
        (r'\bPTSL\b', 'P T S L'),
        (r'\bSKPT\b', 'S K P T'),
        (r'\bSIM\s*A\b', 'S I M A'),
        (r'\bSIM\s*C\b', 'S I M C'),
        (r'\bSIM\b', 'S I M'),
        (r'\bCDOB\b', 'C D O B'),
        (r'\bCPKB\b', 'C P K B'),
        (r'\bCPOBAB\b', 'C P O B A B'),
        (r'\bIP[-\s]*CPPOB\b', 'I P C P P O B'),
        (r'\bBPOM\b', 'B P O M'),
        (r'\bLoka\s*POM\b', 'B P O M'),
        (r'\bDisdukcapil\b', 'Dinas Kependudukan dan Pencatatan Sipil'),
        (r'\bATR[/]BPN\b', 'Kantor Pertanahan A T R B P N'),
        (r'\b0\s*menit\b', 'langsung terbit atau nol menit'),
        (r'\b1\s*hari\b', 'satu hari kerja'),
        (r'\b2\s*hari\b', 'dua hari kerja'),
        (r'\b3\s*hari\b', 'tiga hari kerja'),
        (r'\b5\s*hari\b', 'lima hari kerja'),
        (r'\b7\s*hari\b', 'tujuh hari kerja'),
        (r'\b10\s*menit\b', 'sepuluh menit'),
        (r'\b15\s*menit\b', 'lima belas menit'),
        (r'\b20\s*menit\b', 'dua puluh menit'),
        (r'\b30\s*menit\b', 'tiga puluh menit'),
        (r'\bRp\.?\s*0\b', 'gratis seratus persen tanpa biaya retribusi'),
        (r'\bGratis\b', 'gratis seratus persen'),
        (r'\bRp\.?\s*10\.?000\b', 'sepuluh ribu rupiah'),
        (r'\bRp\.?\s*30\.?000\b', 'tiga puluh ribu rupiah'),
        (r'\bRp\.?\s*50\.?000\b', 'lima puluh ribu rupiah'),
        (r'\bRp\.?\s*75\.?000\b', 'tujuh puluh lima ribu rupiah'),
        (r'\bRp\.?\s*80\.?000\b', 'delapan puluh ribu rupiah'),
        (r'\bPNBP\b', 'P N B P resmi'),
        (r'\bs\/d\b', 'sampai dengan'),
        (r'\bdll\b', 'dan lain-lain'),
        (r'\s+', ' ')
    ]

    for pat, rep in replacements:
        text = re.sub(pat, rep, text, flags=re.IGNORECASE)

    return text.strip()


def clean_syarat_item(s: str) -> str:
    s = re.sub(r'^[0-9\.\-\*\s]+', '', s).strip()
    s = re.sub(r'\(.*?\)', '', s).strip()
    s = re.sub(r'https?://\S+', '', s).strip()
    return s[:40].strip()


def build_sop_script(item: dict) -> str:
    raw_title = item.get("title", "").strip()
    clean_t = re.sub(r'^(Izin|Pelayanan|Penerbitan)\s+', '', raw_title, flags=re.IGNORECASE).strip()
    inst = item.get("instansi", "").split("/")[0].split("•")[0].split("&")[0].strip()

    syarat_data = item.get("persyaratan", {})
    all_reqs = []
    if isinstance(syarat_data, dict):
        all_reqs.extend(syarat_data.get("administratif", []) or [])
        all_reqs.extend(syarat_data.get("teknis", []) or [])
    elif isinstance(syarat_data, list):
        all_reqs.extend(syarat_data)

    cleaned_reqs = []
    for r in all_reqs:
        c = clean_syarat_item(r)
        if c and len(c) > 3 and c not in cleaned_reqs:
            cleaned_reqs.append(c)
        if len(cleaned_reqs) >= 3:
            break

    req_phrase = ", ".join(cleaned_reqs) if cleaned_reqs else "dokumen pendukung terkait"

    waktu = clean_for_speech(item.get("waktuPelayanan", "cepat sesuai standar pelayanan").strip())
    biaya = item.get("biaya", "gratis tanpa biaya").split("•")[0].split("(")[0].strip()
    biaya = clean_for_speech(biaya)
    if not biaya or "0" in biaya or "gratis" in biaya.lower():
        biaya = "gratis seratus persen tanpa pungutan liar"

    script = (
        f"Halo Bapak dan Ibu warga Kabupaten Madiun. "
        f"Terkait pengurusan {clean_t} di {inst}, "
        f"silakan siapkan berkas {req_phrase}. "
        f"Waktu pelayanan {waktu} dengan biaya {biaya}. "
        f"Rincian selengkapnya dapat disimak pada teks panduan di layar. Terima kasih."
    )
    return clean_for_speech(script)


def call_elevenlabs(text: str) -> bytes:
    url = f"https://api.elevenlabs.io/v1/text-to-speech/{VOICE_ID}"
    payload = {
        "text": text,
        "model_id": "eleven_multilingual_v2",
        "voice_settings": {
            "stability": 0.55,
            "similarity_boost": 0.85,
            "style": 0.15,
            "use_speaker_boost": True
        }
    }
    req = urllib.request.Request(
        url,
        data=json.dumps(payload).encode("utf-8"),
        headers={
            "Content-Type": "application/json",
            "xi-api-key": API_KEY,
            "Accept": "audio/mpeg"
        }
    )
    with urllib.request.urlopen(req, timeout=45) as resp:
        return resp.read()


def process_tour(idx: int, filename: str, text: str):
    audio_bytes = call_elevenlabs(text)
    for d in TOUR_DIRS:
        with open(os.path.join(d, filename), "wb") as f:
            f.write(audio_bytes)
    print(f"[TOUR {idx}/{len(TOUR_SCRIPTS)}] OK {filename} ({len(audio_bytes)} bytes)", flush=True)
    return filename


def process_sop(idx: int, total: int, item: dict):
    slug = item["slug"]
    filename = f"sop_{slug}.mp3"
    script = build_sop_script(item)
    audio_bytes = call_elevenlabs(script)

    pub_file = os.path.join(PUBLIC_AUDIO, filename)
    sto_file = os.path.join(STORAGE_AUDIO, filename)
    with open(pub_file, "wb") as f:
        f.write(audio_bytes)
    with open(sto_file, "wb") as f:
        f.write(audio_bytes)

    print(f"[SOP {idx}/{total}] OK {slug} ({len(audio_bytes)} bytes)", flush=True)
    return {
        "id": item.get("id"),
        "slug": slug,
        "title": item.get("title"),
        "instansi": item.get("instansi"),
        "audio_url": f"/api/audio/{filename}",
        "filename": filename,
        "script": script,
        "engine": "elevenlabs-creator-cloned"
    }


def main():
    t0 = time.time()
    print(f"Starting ElevenLabs Batch Generation | Voice ID: {VOICE_ID}", flush=True)

    # 1. Generate 8 Welcome Tour audios
    with ThreadPoolExecutor(max_workers=3) as pool:
        futures = [pool.submit(process_tour, i, fn, txt) for i, (fn, txt) in enumerate(TOUR_SCRIPTS, 1)]
        for f in as_completed(futures):
            f.result()

    # 2. Generate 81 SOP audios
    with open(STORAGE_DATA, "r", encoding="utf-8") as f:
        sop_items = json.load(f)

    audio_map = {}
    ok_count = 0
    with ThreadPoolExecutor(max_workers=3) as pool:
        futures = {pool.submit(process_sop, i, len(sop_items), item): item for i, item in enumerate(sop_items, 1)}
        for f in as_completed(futures):
            try:
                res = f.result()
                if res:
                    audio_map[res["slug"]] = res
                    audio_map[res["title"].lower().strip()] = res
                    ok_count += 1
            except Exception as e:
                item = futures[f]
                print(f"[SOP ERROR] {item.get('slug')}: {e}", flush=True)

    with open(MAP_OUTPUT, "w", encoding="utf-8") as f:
        json.dump(audio_map, f, indent=2, ensure_ascii=False)

    print(f"\nDONE in {time.time()-t0:.1f}s! Tour: 8/8 | SOP: {ok_count}/{len(sop_items)}", flush=True)


if __name__ == "__main__":
    main()
