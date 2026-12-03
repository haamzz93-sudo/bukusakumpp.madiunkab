/**
 * Real-time Web Audio API vocal amplitude analyzer for Bupati VTuber Lip-Sync.
 * Connects safely once per HTMLAudioElement and emits 'bupati-vtuber-speech' events
 * with exact vocal energy level (0.0 to 1.0) on every animation frame.
 */

interface AudioBinding {
  ctx: AudioContext;
  analyser: AnalyserNode;
  data: Uint8Array;
}

const bindings = new WeakMap<HTMLAudioElement, AudioBinding>();

function ensureBinding(audio: HTMLAudioElement): AudioBinding | null {
  try {
    const existing = bindings.get(audio);
    if (existing) {
      if (existing.ctx.state === 'suspended') {
        existing.ctx.resume().catch(() => {});
      }
      return existing;
    }

    const AudioCtx = window.AudioContext || (window as unknown as { webkitAudioContext: typeof AudioContext }).webkitAudioContext;
    if (!AudioCtx) return null;

    const ctx = new AudioCtx();
    const source = ctx.createMediaElementSource(audio);
    const analyser = ctx.createAnalyser();
    analyser.fftSize = 256;
    analyser.smoothingTimeConstant = 0.45;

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

export function startVtuberAudioSync(audio: HTMLAudioElement | null, isActive: boolean): () => void {
  if (!audio || !isActive) {
    window.dispatchEvent(new CustomEvent('bupati-vtuber-speech', { detail: { isSpeaking: false, level: 0 } }));
    return () => {};
  }

  const binding = ensureBinding(audio);
  let rafId = 0;
  let stopped = false;

  const tick = () => {
    if (stopped) return;

    let level = 0;
    if (binding && !audio.paused && !audio.ended) {
      binding.analyser.getByteFrequencyData(binding.data);
      // Human voice fundamental + formants (~100Hz - 3500Hz -> bins 1..24 at 44.1kHz)
      let sum = 0;
      const startBin = 1;
      const endBin = Math.min(24, binding.data.length);
      for (let i = startBin; i < endBin; i++) {
        sum += binding.data[i];
      }
      const avg = sum / Math.max(1, endBin - startBin);
      // Normalize (silence ~0-8, normal speech ~25-95)
      level = Math.max(0, Math.min(1, (avg - 8) / 75));
    }

    window.dispatchEvent(
      new CustomEvent('bupati-vtuber-speech', {
        detail: { isSpeaking: !audio.paused && !audio.ended, level },
      })
    );

    rafId = requestAnimationFrame(tick);
  };

  rafId = requestAnimationFrame(tick);

  return () => {
    stopped = true;
    cancelAnimationFrame(rafId);
    window.dispatchEvent(new CustomEvent('bupati-vtuber-speech', { detail: { isSpeaking: false, level: 0 } }));
  };
}
