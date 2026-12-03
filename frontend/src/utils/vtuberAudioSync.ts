/**
 * Real-time 60fps Viseme + Web Audio API Lip-Sync engine for Bupati VTuber.
 * Combines ElevenLabs character-timestamp viseme timelines (.visemes.json)
 * with live Web Audio API vocal amplitude gating (forces closed lips on silences).
 */

export type VisemeCode = 'C' | 'A' | 'O' | 'I' | 'E';

type VisemeEntry = [number, number, VisemeCode];

interface AudioBinding {
  ctx: AudioContext;
  analyser: AnalyserNode;
  data: Uint8Array;
}

const bindings = new WeakMap<HTMLAudioElement, AudioBinding>();
const visemeCache = new Map<string, VisemeEntry[] | null>();

function ensureBinding(audio: HTMLAudioElement): AudioBinding | null {
  try {
    const existing = bindings.get(audio);
    if (existing) {
      if (existing.ctx.state === 'suspended') {
        existing.ctx.resume().catch(() => {});
      }
      return existing;
    }

    const AudioCtx =
      window.AudioContext ||
      (window as unknown as { webkitAudioContext: typeof AudioContext }).webkitAudioContext;
    if (!AudioCtx) return null;

    const ctx = new AudioCtx();
    const source = ctx.createMediaElementSource(audio);
    const analyser = ctx.createAnalyser();
    analyser.fftSize = 256;
    analyser.smoothingTimeConstant = 0.4;

    source.connect(analyser);
    analyser.connect(ctx.destination);

    const data = new Uint8Array(analyser.frequencyBinCount);
    const binding = { ctx, analyser, data };
    bindings.set(audio, binding);
    return binding;
  } catch {
    return null;
  }
}

async function fetchVisemesForAudio(audioUrl: string): Promise<VisemeEntry[] | null> {
  if (!audioUrl || !audioUrl.includes('.mp3')) return null;
  const visUrl = audioUrl.replace(/\.mp3(\?.*)?$/, '.visemes.json');
  if (visemeCache.has(visUrl)) {
    return visemeCache.get(visUrl) ?? null;
  }
  try {
    const res = await fetch(visUrl);
    if (!res.ok) {
      visemeCache.set(visUrl, null);
      return null;
    }
    const data = (await res.json()) as VisemeEntry[];
    if (Array.isArray(data) && data.length > 0) {
      visemeCache.set(visUrl, data);
      return data;
    }
  } catch {
    // ignore missing timeline
  }
  visemeCache.set(visUrl, null);
  return null;
}

function lookupViseme(timeline: VisemeEntry[], timeSec: number): VisemeCode {
  // Binary search for current timeSec
  let lo = 0;
  let hi = timeline.length - 1;
  while (lo <= hi) {
    const mid = (lo + hi) >> 1;
    const [s, e, code] = timeline[mid];
    if (timeSec < s) {
      hi = mid - 1;
    } else if (timeSec > e) {
      lo = mid + 1;
    } else {
      return code;
    }
  }
  return 'C';
}

export function startVtuberAudioSync(audio: HTMLAudioElement | null, isActive: boolean): () => void {
  if (!audio || !isActive) {
    window.dispatchEvent(
      new CustomEvent('bupati-vtuber-speech', { detail: { isSpeaking: false, level: 0, viseme: 'C' } })
    );
    return () => {};
  }

  const binding = ensureBinding(audio);
  let rafId = 0;
  let stopped = false;
  let timeline: VisemeEntry[] | null = null;
  let lastViseme: VisemeCode = 'C';
  let lastVisemeAt = 0;

  const srcUrl = audio.currentSrc || audio.getAttribute('src') || '';
  fetchVisemesForAudio(srcUrl).then((loaded) => {
    if (!stopped) timeline = loaded;
  });

  const tick = () => {
    if (stopped) return;

    const playing = !audio.paused && !audio.ended;
    let level = 0;
    if (binding && playing) {
      binding.analyser.getByteFrequencyData(binding.data);
      let sum = 0;
      const startBin = 1;
      const endBin = Math.min(24, binding.data.length);
      for (let i = startBin; i < endBin; i++) {
        sum += binding.data[i];
      }
      const avg = sum / Math.max(1, endBin - startBin);
      level = Math.max(0, Math.min(1, (avg - 8) / 75));
    }

    let viseme: VisemeCode = 'C';
    if (playing) {
      if (binding && level < 0.035) {
        // Real audio pause/silence -> close lips cleanly
        viseme = 'C';
      } else if (timeline && timeline.length > 0) {
        const lastEnd = timeline[timeline.length - 1][1];
        const dur = Number.isFinite(audio.duration) && audio.duration > 1 ? audio.duration : lastEnd;
        const mappedTime = lastEnd > 1 && Math.abs(dur - lastEnd) > 1.5
          ? audio.currentTime * (lastEnd / dur)
          : audio.currentTime;
        viseme = lookupViseme(timeline, mappedTime);
        // Never freeze lips closed while real audio amplitude is actively speaking
        if (viseme === 'C' && level >= 0.08) {
          viseme = level >= 0.28 ? 'A' : level >= 0.16 ? 'O' : 'E';
        }
      } else {
        // Fallback amplitude mapping when no timeline is available
        viseme = level >= 0.25 ? 'A' : level >= 0.15 ? 'O' : level >= 0.06 ? 'E' : 'C';
      }
    }

    // Smooth viseme transitions (hold each mouth shape >= 65ms so lips glide naturally without jitter)
    const nowMs = performance.now();
    if (!playing) {
      lastViseme = 'C';
      lastVisemeAt = nowMs;
    } else if (viseme !== lastViseme) {
      if (nowMs - lastVisemeAt >= 65) {
        lastViseme = viseme;
        lastVisemeAt = nowMs;
      } else {
        viseme = lastViseme;
      }
    }

    window.dispatchEvent(
      new CustomEvent('bupati-vtuber-speech', {
        detail: { isSpeaking: playing, level, viseme },
      })
    );

    rafId = requestAnimationFrame(tick);
  };

  rafId = requestAnimationFrame(tick);

  return () => {
    stopped = true;
    cancelAnimationFrame(rafId);
    window.dispatchEvent(
      new CustomEvent('bupati-vtuber-speech', { detail: { isSpeaking: false, level: 0, viseme: 'C' } })
    );
  };
}
