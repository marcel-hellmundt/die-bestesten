import { Component, DestroyRef, HostListener, computed, effect, inject, signal } from '@angular/core';
import { Location } from '@angular/common';
import { ActivatedRoute, Router } from '@angular/router';
import { HttpErrorResponse } from '@angular/common/http';
import { ApiService } from '../core/api.service';
import { AuthService } from '../auth/auth.service';
import { ThemeService } from '../core/theme.service';
import { Wrapped, WrappedService } from '../core/wrapped.service';
import { WrappedSlide, buildSlides } from './wrapped-slides';
import { renderShareCard } from './share-card';
import { environment } from '../../environments/environment';

/**
 * Farbe der Browser-Leiste (meta theme-color) je Slide = Farbe der Karte ganz oben, damit die Story auf dem Handy
 * bis in die Leiste reicht. Stat-Slides: die dunkle Seite ihres Verlaufs in der obersten Reihe (gradientTopColor); sonst der Grund der Karte (SCSS: $night mit
 * Tannen-Schein bzw. Outro rot mit Gold-Schein), oben gemittelt.
 */
const BAR_DEFAULT = '#123a33';
const BAR_OUTRO = '#a5452a';
/**
 * Farbe eines linearen Verlaufs ("linear-gradient(180deg, #a 0%, #b 100%)") in der obersten Pixelreihe einer Fläche
 * w × h. Die Slides verlaufen senkrecht (180deg), dann ist das genau die erste Farbe; bei einem schrägen Verlauf die
 * Stelle, wo er in dieser Reihe am weitesten ist (z.B. 160deg: oben rechts — die dunkle Seite; die erste
 * Farbe allein wäre die helle Ecke oben links). Daran setzt die Browser-Leiste an.
 * null, wenn sich der Verlauf nicht lesen lässt.
 */
export function gradientTopColor(background: string, w: number, h: number): string | null {
  const angle = /linear-gradient\(\s*(-?[\d.]+)deg/.exec(background);
  const stops = [...background.matchAll(/#([0-9a-f]{6})\s+([\d.]+)%/gi)]
    .map(m => ({ rgb: [0, 2, 4].map(i => parseInt(m[1].slice(i, i + 2), 16)), at: parseFloat(m[2]) / 100 }));
  if (!angle || stops.length < 2) return null;
  const a = parseFloat(angle[1]) * Math.PI / 180;
  // Länge der Verlaufslinie (CSS) und Lage des Punkts oben links/rechts darauf (0 … 1) — der weitere zählt
  const length = Math.abs(w * Math.sin(a)) + Math.abs(h * Math.cos(a));
  const t = 0.5 + (Math.abs(w / 2 * Math.sin(a)) + h / 2 * Math.cos(a)) / length;
  const i = Math.max(0, stops.findIndex(s => s.at >= t) - 1);
  const [s0, s1] = [stops[i], stops[Math.min(i + 1, stops.length - 1)]];
  const f = s1.at > s0.at ? Math.min(1, Math.max(0, (t - s0.at) / (s1.at - s0.at))) : 0;
  return '#' + s0.rgb.map((v, k) => Math.round(v + (s1.rgb[k] - v) * f).toString(16).padStart(2, '0')).join('');
}

/** Verlauf der ersten Slide (Intro) — zum Ausprobieren */
const INTRO_BACKGROUND = 'linear-gradient(180deg, #c04848 0%, #480048 100%)';

/** Muster über dem Verlauf (.wr__pattern--…), reihum je Slide — benachbarte Slides nie gleich */
const PATTERNS = ['diamonds', 'zigzag', 'pinstripes', 'dots'] as const;

/** Desktop: Grund um die Karte (.wr) */
const BAR_DESKTOP = '#03070f';

/** Ab so vielen Pixeln waagerecht gilt eine Bewegung als Wischen statt Tippen */
const SWIPE_PX = 50;

/** Konfetti für Platz 1 — Farben des Motivs (Gold, Weiß, Rot, helles Grün — Tanne ginge auf grünen Slides unter) */
const CONFETTI_COLORS = ['#f5c542', '#ffffff', '#e23b3b', '#8ee6a8', '#fff6d5'];
/** Start des Konfettis in s — wenn die Zahl fertig hochgezählt hat (Verzögerung 0,45 s + Dauer 1,4 s) */
const CONFETTI_START = 1.6;

/**
 * /wrapped — der Jahresrückblick als Story: Slides über die ganze Fläche (Handy) bzw. als hochkante Karte (Desktop).
 * Weiter: rechts tippen, nach links wischen, Pfeiltaste rechts / Leertaste; zurück: links tippen, nach rechts wischen,
 * Pfeiltaste links. Jede Slide baut sich beim Erscheinen neu animiert auf.
 * Nur im Zeitfenster (sonst Hinweis); Admins jederzeit, mit ?manager=<id> das Wrapped eines anderen Managers.
 */
@Component({
  selector: 'app-wrapped',
  standalone: false,
  templateUrl: './wrapped.component.html',
  styleUrl: './wrapped.component.scss',
})
export class WrappedComponent {
  private api = inject(ApiService);
  private auth = inject(AuthService);
  private route = inject(ActivatedRoute);
  private router = inject(Router);
  private location = inject(Location);
  readonly svc = inject(WrappedService);

  readonly data = signal<Wrapped | null>(null);
  readonly error = signal<'unavailable' | 'empty' | 'failed' | null>(null);
  readonly loading = signal(true);
  /** Gruppenfoto der letzten Slide (img/wrapped/{Jahr}/gruppenfoto.jpg) fehlt → ohne Foto */
  readonly photoFailed = signal(false);
  readonly index = signal(0);

  /** Wrapped-Karte zum Teilen (vorletzte Slide): gezeichnet, sobald das Wrapped geladen ist */
  readonly shareFile = signal<File | null>(null);
  readonly shareUrl = signal<string | null>(null);
  readonly shareFailed = signal(false);
  /** Teilen-Menü des Geräts mit Bild (Handy, z.B. direkt in die WhatsApp-Gruppe) — sonst nur Speichern */
  readonly canShareFiles = (() => {
    try {
      return typeof navigator.canShare === 'function'
        && navigator.canShare({ files: [new File([new Blob()], 'karte.png', { type: 'image/png' })] });
    } catch {
      return false;
    }
  })();

  /** Vorschau: Wrapped eines anderen Managers bzw. vor/nach dem Zeitfenster (nur Admins) */
  readonly previewManagerId = signal<string | null>(null);
  readonly preview = computed(() => !!this.previewManagerId() || (this.auth.isAdmin() && !this.svc.available()));

  readonly slides = computed<WrappedSlide[]>(() => {
    const d = this.data();
    return d ? buildSlides(d) : [];
  });
  readonly current = computed<WrappedSlide | null>(() => this.slides()[this.index()] ?? null);
  /**
   * Die angezeigte Slide als Liste mit einem Eintrag, Schlüssel = Index — für `@for … track f.index`, damit jede
   * Slide neu gebaut wird (Aufbau-Animation, Hochzählen, Titelgröße). `track index()` reichte nicht: @for rechnet den
   * Schlüssel auch für den alten Eintrag neu aus, bekam so zweimal den aktuellen Index und behielt das alte HTML.
   */
  readonly pattern = computed(() => PATTERNS[this.index() % PATTERNS.length]);
  readonly frame = computed(() => [{ index: this.index(), slide: this.current() }]);
  readonly statSlide = computed(() => {
    const s = this.current();
    return s?.kind === 'stat' ? s : null;
  });
  readonly xiSlide = computed(() => {
    const s = this.current();
    return s?.kind === 'xi' ? s : null;
  });
  readonly rivalsSlide = computed(() => {
    const s = this.current();
    return s?.kind === 'rivals' ? s : null;
  });
  /**
   * eigener Verlauf der Slide (Stat-Slides, Beste 11, Intro) — null = Grund der Karte aus dem SCSS. Solange noch keine
   * Slide da ist (Laden, Hinweis), schon der des Intros: sonst blendet die Karte beim Öffnen erst vom alten Grund über.
   */
  readonly cardBackground = computed<string | null>(() => {
    const s = this.current();
    if (s?.kind === 'stat' || s?.kind === 'xi' || s?.kind === 'rivals') return s.background;
    return !s || s.kind === 'intro' ? INTRO_BACKGROUND : null;
  });
  readonly isFirst = computed(() => this.index() === 0);
  readonly isLast = computed(() => this.index() >= this.slides().length - 1);

  private pointerStart: { x: number; y: number } | null = null;

  /** Konfetti-Teile, einmal gewürfelt — fällt bei jedem Erscheinen einer Platz-1-Slide neu */
  readonly confetti = Array.from({ length: 60 }, (_, i) => ({
    left: Math.random() * 100,
    w: 6 + Math.random() * 6,
    h: 8 + Math.random() * 8,
    color: CONFETTI_COLORS[i % CONFETTI_COLORS.length],
    dx: (Math.random() - 0.5) * 160,
    rot: (Math.random() < 0.5 ? -1 : 1) * (360 + Math.random() * 720),
    delay: CONFETTI_START + Math.random() * 0.7,
    duration: 2.2 + Math.random() * 1.4,
  }));

  constructor() {
    const params = this.route.snapshot.queryParamMap;
    const managerId = this.auth.isAdmin() ? params.get('manager') : null;
    this.previewManagerId.set(managerId);
    this.load(managerId);

    // Browser-Leiste in der Farbe der Slide (Handy: Karte füllt den Bildschirm; Desktop: dunkler Grund)
    const theme = inject(ThemeService);
    const phone = window.matchMedia('(max-width: 768px)');
    const isPhone = signal(phone.matches);
    const onPhone = (e: MediaQueryListEvent) => isPhone.set(e.matches);
    phone.addEventListener('change', onPhone);
    effect(() => {
      const bg = this.cardBackground();
      const top = !isPhone() ? BAR_DESKTOP
        : bg ? gradientTopColor(bg, window.innerWidth, window.innerHeight) ?? BAR_DEFAULT
        : this.current()?.kind === 'outro' ? BAR_OUTRO : BAR_DEFAULT;
      theme.barColor.set(top);
    });

    // Seite im Hintergrund nicht scrollen lassen, solange die Story offen ist
    document.body.style.overflow = 'hidden';
    inject(DestroyRef).onDestroy(() => {
      theme.barColor.set(null);
      phone.removeEventListener('change', onPhone);
      document.body.style.overflow = '';
      const url = this.shareUrl();
      if (url) URL.revokeObjectURL(url);
    });
  }

  private load(managerId: string | null): void {
    const path = managerId ? `wrapped?manager_id=${encodeURIComponent(managerId)}` : 'wrapped';
    this.api.get<Wrapped>(path).subscribe({
      next: w => {
        this.data.set(w);
        this.loading.set(false);
        this.prepareShareCard(w);
        if (!managerId && this.svc.available()) this.svc.markViewed();
      },
      error: (e: HttpErrorResponse) => {
        this.error.set(e.status === 403 ? 'unavailable' : e.status === 404 ? 'empty' : 'failed');
        this.loading.set(false);
      },
    });
  }

  private prepareShareCard(w: Wrapped): void {
    renderShareCard(w, this.slides())
      .then(blob => {
        if (!blob) { this.shareFailed.set(true); return; }
        this.shareFile.set(new File([blob], `die-bestesten-wrapped-${w.year}.png`, { type: 'image/png' }));
        this.shareUrl.set(URL.createObjectURL(blob));
      })
      .catch(() => this.shareFailed.set(true));
  }

  /** Teilen-Menü des Geräts mit der Karte; klappt es nicht (nicht abgebrochen), wird sie gespeichert */
  async shareCard(): Promise<void> {
    const file = this.shareFile();
    if (!file) return;
    try {
      await navigator.share({ files: [file] });
    } catch (e) {
      if ((e as DOMException)?.name !== 'AbortError') this.saveCard();
    }
  }

  saveCard(): void {
    const url = this.shareUrl();
    const file = this.shareFile();
    if (!url || !file) return;
    const a = document.createElement('a');
    a.href = url;
    a.download = file.name;
    a.click();
  }

  next(): void {
    if (!this.isLast()) this.index.update(i => i + 1);
  }

  prev(): void {
    if (!this.isFirst()) this.index.update(i => i - 1);
  }

  goTo(i: number): void {
    this.index.set(Math.max(0, Math.min(i, this.slides().length - 1)));
  }

  restart(): void { this.index.set(0); }

  close(): void {
    // zurück, woher man kam — ohne Verlauf (direkt aufgerufen) zur Startseite
    if (window.history.length > 1) this.location.back();
    else this.router.navigateByUrl('/');
  }

  @HostListener('document:keydown', ['$event'])
  onKey(e: KeyboardEvent): void {
    if (e.key === 'ArrowRight' || e.key === ' ') { e.preventDefault(); this.next(); }
    else if (e.key === 'ArrowLeft') { e.preventDefault(); this.prev(); }
    else if (e.key === 'Escape') this.close();
  }

  onPointerDown(e: PointerEvent): void {
    if (this.isControl(e)) return;
    this.pointerStart = { x: e.clientX, y: e.clientY };
  }

  onPointerUp(e: PointerEvent): void {
    const start = this.pointerStart;
    this.pointerStart = null;
    if (!start || this.isControl(e)) return;
    const dx = e.clientX - start.x;
    const dy = e.clientY - start.y;
    if (Math.abs(dx) >= SWIPE_PX && Math.abs(dx) > Math.abs(dy)) {
      dx < 0 ? this.next() : this.prev();
      return;
    }
    if (Math.abs(dx) > 10 || Math.abs(dy) > 10) return; // gezogen, aber kein Wischen
    // Tippen: linkes Drittel zurück, sonst weiter
    const rect = (e.currentTarget as HTMLElement).getBoundingClientRect();
    if (e.clientX - rect.left < rect.width / 3) this.prev(); else this.next();
  }

  onPointerCancel(): void { this.pointerStart = null; }

  /** Buttons und Links in der Slide bedienen sich selbst; die Karte zum Teilen blättert nicht (lange drücken = Bild) */
  private isControl(e: Event): boolean {
    return !!(e.target as HTMLElement).closest('button, a, .wr__share');
  }

  /** Position des Werts auf der Skala min..max der Liga, in Prozent */
  scalePos(value: number, min: number, max: number): number {
    if (max <= min) return 50;
    return ((value - min) / (max - min)) * 100;
  }

  teamLogoUrl(t: { id: string; season_id: string }): string {
    return `${environment.imageApiUrl}/team/${t.season_id}/${t.id}.png`;
  }

  hide(event: Event): void {
    (event.target as HTMLElement).style.visibility = 'hidden';
  }

  formatDate(iso: string | undefined): string {
    if (!iso) return '';
    return new Date(iso).toLocaleDateString('de-DE', { day: 'numeric', month: 'long' });
  }

  /** Letzter Tag des Zeitfensters (ends_at ist Mitternacht danach) */
  lastDay(iso: string | undefined): string {
    if (!iso) return '';
    return this.formatDate(new Date(Date.parse(iso) - 1).toISOString());
  }
}
