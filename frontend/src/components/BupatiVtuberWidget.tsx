import React, { useState, useEffect, useRef } from 'react';
import { ZoomIn, ZoomOut, Minimize2, Move, AudioLines } from 'lucide-react';
import type { VisemeCode } from '../utils/vtuberAudioSync';

export const BupatiVtuberWidget: React.FC = () => {
  const [isSpeaking, setIsSpeaking] = useState(false);
  const [isMinimized, setIsMinimized] = useState<boolean>(() => {
    if (typeof window !== 'undefined' && window.innerWidth < 640) return true;
    return false;
  });
  const [isBlinking, setIsBlinking] = useState(false);
  const [viseme, setViseme] = useState<VisemeCode>('C');
  const [zoom, setZoom] = useState<number>(() => {
    if (typeof window !== 'undefined' && window.innerWidth < 640) return 0.65;
    return 1.0;
  });

  // Preload all clean 2D Nano Banana VTuber viseme frames (Idle/C, Blink, A, O, E/I)
  useEffect(() => {
    const frames = [
      '/avatar/bupati_2d_idle.png?v=3',
      '/avatar/bupati_2d_blink.png?v=3',
      '/avatar/bupati_2d_viseme_A.png?v=4',
      '/avatar/bupati_2d_viseme_O.png?v=4',
      '/avatar/bupati_2d_viseme_E.png?v=4',
    ];
    frames.forEach((src) => {
      const img = new Image();
      img.src = src;
    });
  }, []);

  // Natural eye blink every 3.5 - 5 seconds
  useEffect(() => {
    let blinkTimeout: ReturnType<typeof setTimeout>;
    let unblinkTimeout: ReturnType<typeof setTimeout>;
    const scheduleBlink = () => {
      const delay = 3200 + Math.random() * 2200;
      blinkTimeout = setTimeout(() => {
        setIsBlinking(true);
        unblinkTimeout = setTimeout(() => {
          setIsBlinking(false);
          scheduleBlink();
        }, 150);
      }, delay);
    };
    scheduleBlink();
    return () => {
      clearTimeout(blinkTimeout);
      clearTimeout(unblinkTimeout);
    };
  }, []);

  // Real-time Web Audio API amplitude lip-sync (closed on pauses, half-open on soft speech, wide on stressed vowels)
  const [audioLevel, setAudioLevel] = useState(0);

  // Position from bottom-left (stored as left, bottom so it stays anchored on resize)
  const [pos, setPos] = useState<{ left: number; bottom: number }>({ left: 16, bottom: 16 });
  const [isDragging, setIsDragging] = useState(false);
  const dragStartRef = useRef<{ startX: number; startY: number; origLeft: number; origBottom: number } | null>(null);

  // Listen to global audio playback + exact A-I-U-E-O viseme events from VoiceNotePlayer & VoiceAiWelcomeTour
  useEffect(() => {
    const handleSpeech = (e: Event) => {
      const custom = e as CustomEvent<{ isSpeaking?: boolean; level?: number; viseme?: VisemeCode }>;
      const speaking = Boolean(custom.detail?.isSpeaking);
      const lvl = typeof custom.detail?.level === 'number' ? custom.detail.level : 0;
      const v: VisemeCode = custom.detail?.viseme ?? 'C';
      setIsSpeaking(speaking);
      setAudioLevel(lvl);
      setViseme(speaking ? v : 'C');
    };
    window.addEventListener('bupati-vtuber-speech', handleSpeech);
    return () => window.removeEventListener('bupati-vtuber-speech', handleSpeech);
  }, []);

  // Dragging handlers (mouse + touch via Pointer Events)
  useEffect(() => {
    if (!isDragging) return;

    const onPointerMove = (e: PointerEvent) => {
      if (!dragStartRef.current) return;
      const dx = e.clientX - dragStartRef.current.startX;
      const dy = e.clientY - dragStartRef.current.startY;
      const maxLeft = Math.max(20, window.innerWidth - 160);
      const maxBottom = Math.max(20, window.innerHeight - 180);

      setPos({
        left: Math.min(maxLeft, Math.max(8, dragStartRef.current.origLeft + dx)),
        bottom: Math.min(maxBottom, Math.max(8, dragStartRef.current.origBottom - dy)),
      });
    };

    const onPointerUp = () => {
      setIsDragging(false);
      dragStartRef.current = null;
    };

    window.addEventListener('pointermove', onPointerMove);
    window.addEventListener('pointerup', onPointerUp);
    window.addEventListener('pointercancel', onPointerUp);
    return () => {
      window.removeEventListener('pointermove', onPointerMove);
      window.removeEventListener('pointerup', onPointerUp);
      window.removeEventListener('pointercancel', onPointerUp);
    };
  }, [isDragging]);

  const handlePointerDown = (e: React.PointerEvent<HTMLDivElement>) => {
    // Do not start drag if clicking a control button
    if ((e.target as HTMLElement).closest('button')) return;
    e.preventDefault();
    setIsDragging(true);
    dragStartRef.current = {
      startX: e.clientX,
      startY: e.clientY,
      origLeft: pos.left,
      origBottom: pos.bottom,
    };
  };

  const handleWheelZoom = (e: React.WheelEvent<HTMLDivElement>) => {
    if (e.ctrlKey || e.shiftKey || isSpeaking || true) {
      const delta = e.deltaY < 0 ? 0.1 : -0.1;
      setZoom((prev) => Math.min(1.85, Math.max(0.6, Number((prev + delta).toFixed(2)))));
    }
  };

  if (isMinimized) {
    return (
      <button
        type="button"
        onClick={() => setIsMinimized(false)}
        style={{ left: `${pos.left}px`, bottom: `${pos.bottom}px` }}
        className="fixed z-40 flex items-center gap-2.5 pl-2 pr-3.5 py-1.5 rounded-full bg-slate-900/95 hover:bg-slate-800 border border-emerald-500/40 text-white shadow-xl backdrop-blur-md transition-all cursor-pointer group"
        title="Tampilkan Panduan Bupati Madiun"
      >
        <img
          src="/avatar/bupati_2d_idle.png?v=3"
          alt="H. Hari Wuryanto — Bupati Madiun"
          className="w-8 h-8 object-contain object-top rounded-full bg-emerald-950/60 border border-emerald-400/40"
        />
        <span className="text-xs font-bold text-emerald-300 group-hover:text-emerald-200">
          {isSpeaking ? 'Bupati Menyampaikan...' : 'Sapa Bupati Madiun'}
        </span>
        {isSpeaking && <AudioLines className="w-3.5 h-3.5 text-emerald-400 animate-pulse" />}
      </button>
    );
  }

  const effectiveScale = isSpeaking ? zoom * 1.06 : zoom;

  return (
    <div
      onPointerDown={handlePointerDown}
      onWheel={handleWheelZoom}
      style={{
        left: `${pos.left}px`,
        bottom: `${pos.bottom}px`,
        transform: `scale(${effectiveScale})`,
        transformOrigin: 'bottom left',
      }}
      className={`fixed z-40 select-none touch-none group transition-transform duration-300 ease-out ${
        isDragging ? 'cursor-grabbing scale-[1.02]' : 'cursor-grab'
      }`}
    >
      {/* Floating Control Bar (appears on hover or tap) */}
      <div className="absolute -top-9 left-1/2 -translate-x-1/2 flex items-center gap-1 px-2 py-1 rounded-full bg-slate-950/80 border border-white/15 backdrop-blur-md shadow-lg opacity-85 sm:opacity-0 sm:group-hover:opacity-100 transition-opacity z-20">
        <span className="text-[10px] text-white/60 px-1 flex items-center gap-1" title="Geser karakter">
          <Move className="w-3 h-3" />
        </span>
        <button
          type="button"
          onClick={() => setZoom((z) => Math.max(0.6, Number((z - 0.15).toFixed(2))))}
          className="p-1 rounded-full hover:bg-white/15 text-white/80 hover:text-white transition-colors cursor-pointer"
          title="Perkecil (Zoom Out)"
        >
          <ZoomOut className="w-3.5 h-3.5" />
        </button>
        <span className="text-[10px] font-bold text-emerald-300 min-w-[32px] text-center">
          {Math.round(zoom * 100)}%
        </span>
        <button
          type="button"
          onClick={() => setZoom((z) => Math.min(1.85, Number((z + 0.15).toFixed(2))))}
          className="p-1 rounded-full hover:bg-white/15 text-white/80 hover:text-white transition-colors cursor-pointer"
          title="Perbesar (Zoom In)"
        >
          <ZoomIn className="w-3.5 h-3.5" />
        </button>
        <button
          type="button"
          onClick={() => setIsMinimized(true)}
          className="p-1 rounded-full hover:bg-rose-500/30 text-white/70 hover:text-rose-200 transition-colors cursor-pointer"
          title="Sembunyikan"
        >
          <Minimize2 className="w-3.5 h-3.5" />
        </button>
      </div>

      {/* Transparent VTuber Character Container */}
      <div className="relative w-36 sm:w-44 flex flex-col items-center pointer-events-none">
        {/* Soft Emerald Aura Glow behind transparent silhouette when speaking */}
        {isSpeaking && (
          <div
            className="absolute inset-x-4 top-4 bottom-8 rounded-full blur-2xl opacity-55 animate-pulse pointer-events-none"
            style={{ background: 'radial-gradient(circle, rgba(16,185,129,0.7) 0%, transparent 70%)' }}
          />
        )}

        {/* Layered Transparent 2D Painted Portrait with Smooth Opacity Cross-Fade (Natural Live2D Lip-Sync + Blink) */}
        <div
          className={`relative w-full transition-transform duration-150 ${
            isSpeaking ? '' : 'vtuber-idle'
          }`}
          style={{
            transform: isSpeaking ? `translateY(${(-audioLevel * 2.2).toFixed(1)}px)` : undefined,
            filter: isSpeaking
              ? 'drop-shadow(0 0 14px rgba(16, 185, 129, 0.55)) drop-shadow(0 12px 20px rgba(0, 0, 0, 0.45))'
              : 'drop-shadow(0 10px 18px rgba(0, 0, 0, 0.4))',
          }}
        >
          <img
            src="/avatar/bupati_2d_idle.png?v=3"
            alt="H. Hari Wuryanto — Bupati Madiun"
            draggable={false}
            className="w-full h-auto object-contain block"
          />
          <img
            src="/avatar/bupati_2d_blink.png?v=3"
            alt=""
            aria-hidden="true"
            draggable={false}
            className={`absolute inset-0 w-full h-full object-contain transition-opacity duration-75 ${
              isBlinking && (!isSpeaking || viseme === 'C') ? 'opacity-100' : 'opacity-0'
            }`}
          />
          <img
            src="/avatar/bupati_2d_viseme_A.png?v=4"
            alt=""
            aria-hidden="true"
            draggable={false}
            className={`absolute inset-0 w-full h-full object-contain transition-opacity duration-75 ${
              isSpeaking && viseme === 'A' ? 'opacity-100' : 'opacity-0'
            }`}
          />
          <img
            src="/avatar/bupati_2d_viseme_O.png?v=4"
            alt=""
            aria-hidden="true"
            draggable={false}
            className={`absolute inset-0 w-full h-full object-contain transition-opacity duration-75 ${
              isSpeaking && viseme === 'O' ? 'opacity-100' : 'opacity-0'
            }`}
          />
          <img
            src="/avatar/bupati_2d_viseme_E.png?v=4"
            alt=""
            aria-hidden="true"
            draggable={false}
            className={`absolute inset-0 w-full h-full object-contain transition-opacity duration-75 ${
              isSpeaking && (viseme === 'E' || viseme === 'I') ? 'opacity-100' : 'opacity-0'
            }`}
          />
        </div>

        {/* Compact Floating Nameplate */}
        <div className="mt-[-10px] relative z-10 px-3 py-1 rounded-2xl bg-slate-950/90 border border-emerald-400/40 backdrop-blur-md shadow-lg flex items-center gap-2">
          <span
            className={`w-2 h-2 rounded-full shrink-0 ${
              isSpeaking ? 'bg-emerald-400 animate-ping' : 'bg-emerald-500'
            }`}
          />
          <div className="flex flex-col leading-tight">
            <span className="text-[10px] sm:text-[11px] font-bold text-white whitespace-nowrap">
              H. Hari Wuryanto, S.H., M.Ak.
            </span>
            <span className="text-[8.5px] font-semibold text-emerald-300 whitespace-nowrap">
              Bupati Madiun
            </span>
          </div>
          {isSpeaking && (
            <div className="flex items-end gap-0.5 h-2.5 ml-0.5">
              <span className="w-0.5 bg-emerald-400 rounded-full animate-[bounce_0.5s_infinite_0ms] h-2" />
              <span className="w-0.5 bg-emerald-300 rounded-full animate-[bounce_0.5s_infinite_150ms] h-2.5" />
              <span className="w-0.5 bg-emerald-400 rounded-full animate-[bounce_0.5s_infinite_300ms] h-1.5" />
            </div>
          )}
        </div>
      </div>

      <style>{`
        @keyframes vtuberIdle {
          0%, 100% { transform: translateY(0px) rotate(0deg); }
          50% { transform: translateY(-3px) rotate(0.4deg); }
        }
        @keyframes vtuberSpeak {
          0%, 100% { transform: translateY(0px) scale(1) rotate(0deg); }
          25% { transform: translateY(-3px) scale(1.015) rotate(-0.8deg); }
          50% { transform: translateY(-1px) scale(1.005) rotate(0.6deg); }
          75% { transform: translateY(-4px) scale(1.02) rotate(0.8deg); }
        }
        .vtuber-idle {
          animation: vtuberIdle 4s ease-in-out infinite;
        }
        .vtuber-speaking {
          animation: vtuberSpeak 0.65s ease-in-out infinite;
        }
      `}</style>
    </div>
  );
};
