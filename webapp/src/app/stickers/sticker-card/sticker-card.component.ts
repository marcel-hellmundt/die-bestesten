import { Component, DestroyRef, ElementRef, computed, effect, inject, input, signal } from '@angular/core';

export type StickerTier = 'common' | 'rare' | 'epic' | 'legendary';
/**
 * Holo-Variante einer Karte: glitzernde Facetten-Folie in Silber oder Gold (sonst normale Karte);
 * festive = "Kegeln": Bier als Grund (goldenes Bier mit Blasen, Schaum oben) unter der Facetten-Folie (nur aus dem Kegel-Pack, nie gewürfelt).
 */
export type StickerHolo = 'silver' | 'gold' | 'festive';

/** Alles, was eine Sticker-Karte zum Rendern braucht. */
export interface StickerCardData {
  // player = Spielerfoto (Standard); logo = großes Vereinswappen; stadium = Stadion-Foto als Bildfenster
  kind?: 'player' | 'logo' | 'stadium';
  stadiumUrl?: string | null;  // nur kind=stadium
  displayname: string;
  firstName?: string | null;   // klein über dem Namen (wie auf Panini-/Topps-Stickern)
  photoUrl: string | null;
  clubLogoUrl: string | null;
  clubName?: string;
  clubPrimaryColor?: string | null;   // Rand der Karte (Gradient); ohne → neutrales Silbergrau
  clubSecondaryColor?: string | null; // Akzentstreifen unter dem Namen; ohne → Primärfarbe
  tier: StickerTier;
  // Hintergrundbild(er) hinter dem Spieler (leicht geblurrt) — Kandidaten der Reihe nach, bei Ladefehler
  // wird der nächste versucht (z.B. .jpg, dann .png); keiner verfügbar → kein Hintergrund.
  // Holo-Karten haben nie ein Hintergrundbild (dort ist die Folie der Hintergrund).
  backgroundUrls?: string[];
  holo?: StickerHolo | null;   // Holo-Variante (Silber/Gold): Voronoi-Facetten-Folie, schimmert mit der Neigung
}

const MAX_TILT = 18; // Grad

/** Seltenheit nach Marktwert (Label oben rechts bei normalen Karten) */
export const STICKER_TIER_LABEL: Record<StickerTier, string> = {
  common: 'Häufig', rare: 'Selten', epic: 'Episch', legendary: 'Legendär',
};
/** Holo-Variante (Label oben rechts bei Holo-Karten) */
export const HOLO_LABEL: Record<StickerHolo, string> = { silver: 'Holo Silber', gold: 'Holo Gold', festive: 'Kegeln' };

/**
 * iOS (13+) liefert deviceorientation erst nach einer System-Abfrage ("Zugriff auf Bewegung und
 * Ausrichtung erlauben?") — die wollen wir nicht zeigen, deshalb bleibt die Karte dort gerade.
 * Erkennbar daran, dass es DeviceOrientationEvent.requestPermission nur auf iOS/iPadOS gibt.
 */
function tiltNeedsPermission(): boolean {
  return typeof (window as any).DeviceOrientationEvent?.requestPermission === 'function';
}

/**
 * Die eigentliche Sticker-Karte (hochkant). Statisch (Sammelalbum, `interactive` = false) oder
 * interaktiv: dann neigt sie sich auf Desktop mit der Maus, auf Touch-Geräten mit der
 * Geräteneigung (deviceorientation, erster Messwert = Nullstellung) — inkl. Glanzlicht.
 * Ausnahme iOS: keine Neigung (siehe tiltNeedsPermission).
 * Die Größe bestimmt der Container (Breite), die Höhe folgt aus dem Seitenverhältnis 5:7.
 */
@Component({
  selector: 'app-sticker-card',
  standalone: false,
  templateUrl: './sticker-card.component.html',
  styleUrl: './sticker-card.component.scss',
})
export class StickerCardComponent {
  data = input.required<StickerCardData>();
  interactive = input(false);

  private host = inject(ElementRef<HTMLElement>);

  /** Kleine Zeile (Vorname) — nur wenn vorhanden und nicht schon im Anzeigenamen enthalten. */
  firstLine = computed(() => {
    const { firstName, displayname } = this.data();
    if (!firstName || displayname.toLowerCase().includes(firstName.toLowerCase())) return null;
    return firstName;
  });

  /** Große Zeile: Anzeigename, ein führendes Initial ("J. Hofmann") entfällt, wenn der Vorname darüber steht. */
  mainLine = computed(() => {
    const { displayname } = this.data();
    return this.firstLine() ? displayname.replace(/^[A-ZÄÖÜ]\.\s+/, '') : displayname;
  });

  /**
   * Label oben rechts: bei Holo-Karten die Variante statt der Marktwert-Seltenheit — eine Holo-Karte ist
   * immer seltener als jede normale (Holo Silber 1 %, Gold 0,1 % je Karte), "Häufig" wäre dort irreführend.
   * Die Spieler-Seltenheit zeigt dann die große Karte darunter (sticker-card-dialog).
   */
  badge = computed(() => {
    const { holo, tier } = this.data();
    return holo ? { text: HOLO_LABEL[holo], variant: holo } : { text: STICKER_TIER_LABEL[tier], variant: null };
  });
  /** Schriftgröße der großen Zeile in cqw — lange Namen ("Chukwuemeka") schrumpfen statt abgeschnitten zu werden. */
  mainSize = computed(() => {
    const len = this.mainLine().length;
    return len <= 8 ? 10.5 : Math.max(5.5, (10.5 * 8) / len);
  });

  rotateX = signal(0);
  rotateY = signal(0);
  glareX = signal(50); // % — Position des Glanzlichts
  glareY = signal(30);
  /** 0 = gerade, 1 = maximal geneigt — steuert, wie stark die Holo-Folie leuchtet. */
  fromCenter = signal(0);
  /** Hintergrund-Position der Shine-Muster (37–63 %, wie im Pokémon-Card-CSS), folgt der Neigung. */
  posX = computed(() => 50 + (this.glareX() - 50) * 0.325);
  posY = computed(() => 50 + (this.glareY() - 50) * 0.325);
  /** Neigung je Achse, -1…1 (links/oben negativ) — steuert das Facetten-Licht der Holo-Karte. */
  tiltX = computed(() => (this.glareX() - 50) / 40);
  tiltY = computed(() => (this.glareY() - 50) / 40);

  /** Facetten-Texturen (Voronoi, generiert per scripts/generate-sticker-facets.js), relativ zur base href. */
  readonly facetUrls = {
    base: 'url(img/stickers/holo/facets-base.svg)',
    x: 'url(img/stickers/holo/facets-x.svg)',
    y: 'url(img/stickers/holo/facets-y.svg)',
  };
  photoFailed = signal(false);
  logoFailed = signal(false);
  stadiumFailed = signal(false);
  kind = computed(() => this.data().kind ?? 'player');

  /** Index des aktuell versuchten Hintergrund-Kandidaten (bei Ladefehler → nächster). */
  private bgIndex = signal(0);
  backgroundUrl = computed(() => {
    const d = this.data();
    if (d.holo || (d.kind ?? 'player') !== 'player') return null; // Holo + Vereins-Sticker ohne Hintergrundbild
    return d.backgroundUrls?.[this.bgIndex()] ?? null;
  });
  onBackgroundError(): void { this.bgIndex.update(i => i + 1); }

  constructor() {
    const destroyRef = inject(DestroyRef);
    let cleanup: (() => void) | null = null;

    // Neue Kartendaten (z.B. im Album wiederverwendete Komponente) → Bild-Fehlerzustände zurücksetzen
    effect(() => {
      this.data();
      this.bgIndex.set(0);
      this.photoFailed.set(false);
      this.logoFailed.set(false);
      this.stadiumFailed.set(false);
    });

    effect(() => {
      cleanup?.();
      cleanup = null;
      if (!this.interactive()) { this.reset(); return; }
      const coarse = window.matchMedia?.('(pointer: coarse)').matches;
      if (coarse && tiltNeedsPermission()) { this.reset(); return; }
      cleanup =coarse && 'DeviceOrientationEvent' in window ? this.listenOrientation() : this.listenPointer();
    });
    destroyRef.onDestroy(() => cleanup?.());
  }

  private reset(): void {
    this.rotateX.set(0); this.rotateY.set(0); this.glareX.set(50); this.glareY.set(30); this.fromCenter.set(0);
  }

  private apply(nx: number, ny: number): void {
    // nx/ny ∈ [-1, 1]: Auslenkung horizontal/vertikal
    const cx = Math.max(-1, Math.min(1, nx));
    const cy = Math.max(-1, Math.min(1, ny));
    this.rotateY.set(cx * MAX_TILT);
    this.rotateX.set(-cy * MAX_TILT);
    this.glareX.set(50 + cx * 40);
    this.glareY.set(50 + cy * 40);
    this.fromCenter.set(Math.min(1, Math.hypot(cx, cy)));
  }

  /** Desktop: Mausposition relativ zur Kartenmitte, normiert auf die halbe Viewport-Größe. */
  private listenPointer(): () => void {
    const onMove = (e: PointerEvent) => {
      const r = (this.host.nativeElement as HTMLElement).getBoundingClientRect();
      const nx = (e.clientX - (r.left + r.width / 2)) / (window.innerWidth / 2);
      const ny = (e.clientY - (r.top + r.height / 2)) / (window.innerHeight / 2);
      this.apply(nx, ny);
    };
    window.addEventListener('pointermove', onMove);
    return () => window.removeEventListener('pointermove', onMove);
  }

  /** Mobile: Geräteneigung, relativ zur Haltung beim Öffnen (erster Messwert = gerade). */
  private listenOrientation(): () => void {
    let base: { beta: number; gamma: number } | null = null;
    const range = 25; // Grad Geräteneigung für volle Kartenauslenkung
    const onOrient = (e: DeviceOrientationEvent) => {
      if (e.beta == null || e.gamma == null) return;
      base ??= { beta: e.beta, gamma: e.gamma };
      this.apply((e.gamma - base.gamma) / range, (e.beta - base.beta) / range);
    };
    window.addEventListener('deviceorientation', onOrient);
    return () => window.removeEventListener('deviceorientation', onOrient);
  }
}
