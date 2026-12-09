import { Wrapped, WrappedStat } from '../core/wrapped.service';

/**
 * Inhalt der Slides — die API liefert nur Zahlen (GET /wrapped → stats), Titel und Sätze stehen hier.
 * Reihenfolge der Slides = Reihenfolge in STAT_SLIDES; Kategorien ohne Eintrag hier werden nicht gezeigt.
 */

export interface StatSlideConfig {
  /** Schlüssel in GET /wrapped → stats */
  key: string;
  /** Titel-Varianten: die erste, deren when() passt, gewinnt — die letzte ohne when ist der Rückfall */
  titles: { when?: (s: WrappedStat) => boolean; title: string }[];
  /** Satz zum Wert — {value} wird groß und hochzählend eingesetzt, {year} = Jahr */
  text: string;
  /** Mehr ist besser? (bei Karten z.B. nicht) — steuert den Vergleichssatz */
  higherIsBetter?: boolean;
  /** Nachkommastellen des Werts (Standard 0) */
  decimals?: number;
  /** Hintergrund der Slide (eigenes Motiv, feste Farben) */
  background: string;
}

/**
 * Titel-Stufen nach Platz (nicht nach Durchschnitt — so bekommt jede Stufe etwa gleich viele Manager):
 * top = Platz 1–3, bottom = die letzten 3 (bei 12 Managern Platz 10–12), dazwischen der Rückfall ohne when.
 * Gleichstand = gleicher Platz, kann eine Stufe also etwas größer machen. Bei weniger als 7 Managern gewinnt top.
 */
const top = (s: WrappedStat) => s.rank <= 3;
const bottom = (s: WrappedStat) => s.rank > s.count - 3;

export const STAT_SLIDES: StatSlideConfig[] = [
  {
    key: 'points',
    titles: [
      { when: top, title: 'Punktemaschine' },
      { when: bottom, title: 'Mit angezogener Handbremse' },
      { title: 'Grundsolide' },
    ],
    text: 'Deine Teams haben {year} {value} Punkte geholt',
    background: 'linear-gradient(160deg, #1b2a6b 0%, #0b1a2e 100%)',
  },
  {
    key: 'goals',
    // Platzhalter — Titel kommen noch
    titles: [
      { when: top, title: 'Torfieber' },
      { when: bottom, title: 'Torflaute' },
      { title: 'Zug zum Tor' },
    ],
    text: 'Du konntest dich {year} über {value} Tore freuen',
    background: 'linear-gradient(160deg, #1e8449 0%, #0b2e1a 100%)',
  },
];

/** Eine Slide, fertig für die Anzeige */
export type WrappedSlide =
  | { kind: 'intro' }
  | { kind: 'stat'; key: string; title: string; before: string; after: string; stat: WrappedStat; decimals: number;
      comparison: string; background: string }
  | { kind: 'outro' };

const fmt = (n: number, decimals = 1) =>
  new Intl.NumberFormat('de-DE', { maximumFractionDigits: decimals }).format(n);

/** Vergleich mit dem Durchschnitt der Liga, z.B. "Das sind 8,5 mehr als beim durchschnittlichen Manager." */
export function comparisonText(s: WrappedStat, higherIsBetter = true): string {
  if (s.count <= 1) return '';
  if (s.value > 0 && s.rank === 1) {
    return higherIsBetter ? 'Das ist absoluter Spitzenwert.' : 'Davon hatte niemand mehr als du.';
  }
  const diff = s.value - s.average;
  // bis ±0,5 kein "0,1 mehr als …" — das wäre kleinlich
  if (Math.abs(diff) <= 0.5) return 'Das ist ziemlich genau der Durchschnitt.';
  return `Das sind ${fmt(Math.abs(diff))} ${diff > 0 ? 'mehr' : 'weniger'} als beim durchschnittlichen Manager.`;
}

export function buildSlides(w: Wrapped): WrappedSlide[] {
  const slides: WrappedSlide[] = [{ kind: 'intro' }];
  for (const cfg of STAT_SLIDES) {
    const stat = w.stats[cfg.key];
    if (!stat) continue;
    const title = cfg.titles.find(t => !t.when || t.when(stat))?.title ?? '';
    const [before, after = ''] = cfg.text.replaceAll('{year}', String(w.year)).split('{value}');
    slides.push({
      kind: 'stat', key: cfg.key, title, before, after, stat, decimals: cfg.decimals ?? 0,
      comparison: comparisonText(stat, cfg.higherIsBetter ?? true), background: cfg.background,
    });
  }
  slides.push({ kind: 'outro' });
  return slides;
}
