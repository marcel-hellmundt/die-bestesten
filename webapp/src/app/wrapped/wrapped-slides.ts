import { Wrapped, WrappedDuel, WrappedPlayer, WrappedStat } from '../core/wrapped.service';
import { environment } from '../../environments/environment';

/**
 * Inhalt der Slides — die API liefert nur Zahlen (GET /wrapped → stats), Titel und Sätze stehen hier.
 * Reihenfolge der Slides = Reihenfolge in STAT_SLIDES; Kategorien ohne Eintrag hier werden nicht gezeigt.
 */

export interface StatSlideConfig {
  /** Schlüssel in GET /wrapped → stats */
  key: string;
  /** Name der Kategorie (Übersicht im UI-Test) */
  label: string;
  /**
   * Vier Titel, einer je Gruppe (tier aus der API), von den höchsten zu den niedrigsten Werten:
   * [über dem Schnitt, obere Hälfte · über dem Schnitt, untere Hälfte · unter dem Schnitt, obere Hälfte · unter dem
   * Schnitt, untere Hälfte]. Bei Kategorien, wo weniger besser ist (Karten), entsprechend umgekehrt formulieren.
   * Nur bei Slides mit Vergleich — sonst title.
   */
  titles?: [string, string, string, string];
  /**
   * Fester Titel = persönliches Best-of ohne Vergleich (kein Vergleichssatz, keine Skala, kein Konfetti); die Werte
   * kommen dann nicht aus stats, sondern aus personalStat()
   */
  title?: string;
  /** eigener Titel für genau 0 (z.B. gar kein Eintrag) — sonst der Titel der Gruppe */
  titleZero?: string;
  /** Titel, wenn der Manager nicht verglichen wird (count 0, z.B. zu wenige Tipps) — sonst der erste aus titles */
  titleSolo?: string;
  /**
   * Satz zum Wert — {value} wird groß und hochzählend eingesetzt, {year} = Jahr, {player} = bester Spieler (nur
   * top_player; fehlt er, entfällt die Slide)
   */
  text: string;
  /** Satz, wenn der Wert genau 1 oder -1 ist (Einzahl) — sonst gilt text */
  textOne?: string;
  /**
   * Satz für Werte unter dem Schnitt (tier 3 und 4) — z.B. mit "nur", damit man schon beim Lesen weiß, dass es wenig
   * ist; sonst gilt text bzw. textOne
   */
  textLow?: string;
  /** wie textLow, aber Einzahl */
  textOneLow?: string;
  /**
   * kleine Zeile unter dem Satz — {matchday} = Nummer, {season} = "2025/26" (bester/schlechtester Spieltag),
   * {matchdays} = so oft war der beste Spieler aufgestellt, {top_buy}/{top_buy_price}/{sales}/{spent}/{earned} =
   * teuerster Kauf, Verkäufe und Summen (Käufe), {correct}/{evaluated} = richtige/ausgewertete Tipps, {entries_participation}/{entries_note}/
   * {entries_stats} = "4.088 Einsätze" usw. (Einträge), {saldo} = "Saldo +550 Lukaten" bzw. "ohne
   * Einsatz" (Bestico), {trade_offers}{top_decliner} = "109 Angebote verschickt" + " · Größter Korbgeber: …" (Körbe); fehlt ein Wert,
   * entfällt die Zeile
   */
  detail?: string;
  /** Einheit im Vergleichssatz ("8 Prozentpunkte mehr als …") — ohne: nur die Zahl */
  unit?: string;
  /** Mehr ist besser? (bei Karten z.B. nicht) — steuert den Vergleichssatz */
  higherIsBetter?: boolean;
  /** Nachkommastellen des Werts (Standard 0) */
  decimals?: number;
  /** Hintergrund der Slide (eigenes Motiv, feste Farben) */
  background: string;
}

export const STAT_SLIDES: StatSlideConfig[] = [
  {
    key: 'points',
    label: 'Punkte',
    titles: ['Punktemaschine', 'Grundsolide', 'Luft nach oben', 'Mit angezogener Handbremse'],
    text: 'Deine Teams haben {year} {value} Punkte geholt',
    background: 'linear-gradient(180deg, #1b2a6b 0%, #0b1a2e 100%)',
  },
  {
    // Punkte des besten gewerteten Spieltags
    key: 'best_matchday',
    label: 'Bester Spieltag',
    titles: ['Gala-Vorstellung', 'Starker Auftritt', 'Kleiner Höhenflug', 'Kein Glanztag'],
    text: 'An deinem besten Spieltag {year} holtest du {value} Punkte',
    detail: '{matchday}. Spieltag · Saison {season}',
    background: 'linear-gradient(180deg, #2471a3 0%, #0a2233 100%)',
  },
  {
    // Punkte des schlechtesten gewerteten Spieltags (kann negativ sein) — mehr ist besser
    key: 'worst_matchday',
    label: 'Schlechtester Spieltag',
    titles: ['Nervenstark', 'Halb so wild', 'Gebrauchter Tag', 'Totalausfall'],
    text: 'An deinem schlechtesten Spieltag {year} waren es {value} Punkte',
    textOne: 'An deinem schlechtesten Spieltag {year} war es {value} Punkt',
    detail: '{matchday}. Spieltag · Saison {season}',
    background: 'linear-gradient(180deg, #4d5656 0%, #121515 100%)',
  },
  {
    // Erster am Spieltag (unter den gewerteten Teams, Gleichstand zählt für alle)
    key: 'matchday_wins',
    label: 'Spieltagssiege',
    titles: ['Seriensieger', 'Gipfelstürmer', 'Ab und zu ganz oben', 'Selten ganz oben'],
    text: 'Du hast {year} {value} Spieltage gewonnen',
    textOne: 'Du hast {year} {value} Spieltag gewonnen',
    background: 'linear-gradient(180deg, #148f77 0%, #05241e 100%)',
  },
  {
    // Letzter am Spieltag ("rote Laterne") — weniger ist besser
    key: 'matchday_last',
    label: 'Letzter Platz',
    titles: ['Rote Laterne', 'Kellerkind', 'Selten im Keller', 'Kaum im Keller'],
    text: 'Du warst {year} an {value} Spieltagen Letzter',
    textOne: 'Du warst {year} an {value} Spieltag Letzter',
    higherIsBetter: false,
    background: 'linear-gradient(180deg, #a04000 0%, #260f00 100%)',
  },
  {
    key: 'goals',
    label: 'Tore',
    titles: ['Torfieber', 'Zug zum Tor', 'Ladehemmung', 'Torflaute'],
    text: 'Du konntest dich {year} über {value} Tore freuen',
    background: 'linear-gradient(180deg, #1e8449 0%, #0b2e1a 100%)',
  },
  {
    key: 'assists',
    label: 'Vorlagen',
    titles: ['Spielmacher', 'Ballverteiler', 'Selbst ist der Stürmer', 'Querpass ins Nichts'],
    text: 'Deine Spieler haben {year} {value} Tore vorbereitet',
    background: 'linear-gradient(180deg, #6c3483 0%, #1e0b2b 100%)',
  },
  {
    // Weiße Weste gibt es nur für Torhüter — gezählt, wenn er aufgestellt war
    key: 'clean_sheets',
    label: 'Weiße Westen',
    titles: ['Die Null steht', 'Sicherer Rückhalt', 'Offene Türen', 'Fleckige Weste'],
    text: 'Deine Torhüter blieben {year} in {value} Spielen ohne Gegentor',
    textOne: 'Deine Torhüter blieben {year} in {value} Spiel ohne Gegentor',
    background: 'linear-gradient(180deg, #5d6d7e 0%, #1c2329 100%)',
  },
  {
    // SdS der aufgestellten Spieler
    key: 'sds',
    label: 'SdS',
    titles: ['Sternstunden', 'Glanzmomente', 'Wenig Glanz', 'Ohne Glanz'],
    text: 'Deine Spieler holten {year} {value} SdS',
    background: 'linear-gradient(180deg, #c27c0e 0%, #2e1c03 100%)',
  },
  {
    // Rote + Gelb-Rote Karten der aufgestellten Spieler — Gruppe 2 ist 2026 bisher leer (Rückfall-Titel)
    key: 'sending_offs',
    label: 'Platzverweise',
    titles: ['Hitzköpfe', 'Etwas ungestüm', 'Meist fair', 'Fair Play'],
    text: 'Deine Spieler sahen {year} {value} Platzverweise',
    textOne: 'Deine Spieler sahen {year} {value} Platzverweis',
    higherIsBetter: false,
    background: 'linear-gradient(180deg, #c0392b 0%, #2b0807 100%)',
  },
  {
    // positive Punkte von Kaderspielern, die an dem Spieltag nicht aufgestellt waren
    key: 'bench_points',
    label: 'Punkte auf der Bank',
    titles: ['Was frisst der Bieber? Holz Holz Holz', 'Verschenkte Punkte', 'Gutes Gespür', 'Aufstellungsprofi'],
    text: 'Du hast {year} {value} Punkte auf der Bank liegen lassen',
    textOne: 'Du hast {year} {value} Punkt auf der Bank liegen lassen',
    textLow: 'Du hast {year} nur {value} Punkte auf der Bank liegen lassen',
    textOneLow: 'Du hast {year} nur {value} Punkt auf der Bank liegen lassen',
    higherIsBetter: false,
    background: 'linear-gradient(180deg, #7d6608 0%, #241d02 100%)',
  },
  {
    // Tore von Kaderspielern, die an dem Spieltag nicht aufgestellt waren
    key: 'bench_goals',
    label: 'Banktore',
    titles: ['Tore für die Tribüne', 'Pech gehabt', 'Richtiger Riecher', 'Trainerfuchs'],
    text: '{value} Tore schossen deine Spieler {year}, während sie bei dir auf der Bank saßen',
    higherIsBetter: false,
    background: 'linear-gradient(180deg, #7a4a24 0%, #2a170b 100%)',
  },
  {
    // persönliches Best-of ohne Vergleich: dein punktbester Spieler (nur aufgestellt, für dich), Foto + die zwei
    // dahinter — Werte aus GET /wrapped → top_players
    key: 'top_player',
    label: 'Bester Spieler',
    title: 'Dein MVP',
    text: '{player} holte {year} {value} Punkte für dich',
    detail: 'an {matchdays} Spieltagen aufgestellt',
    background: 'linear-gradient(180deg, #922b5e 0%, #2a0b1b 100%)',
  },
  {
    // gekaufte Spieler (Gebot, Sofortkauf, Direktangebot — ohne Zulosung und Tausch), dazu der teuerste Kauf
    key: 'purchases',
    label: 'Käufe',
    titles: ['Kaufrausch', 'Fleißiger Händler', 'Gezielt eingekauft', 'Treue Seele'],
    text: 'Du hast {year} {value} Spieler gekauft',
    detail: 'Teuerster Kauf: {top_buy} für {top_buy_price}',
    background: 'linear-gradient(180deg, #117a8b 0%, #04242a 100%)',
  },
  {
    // Trefferquote im Bestico (richtige in % der ausgewerteten Tipps) — nur für Manager mit Tipps; verglichen erst
    // ab 5 Tipps (API: bets_min), darunter ohne Vergleich mit titleSolo (vorläufig)
    key: 'bets',
    label: 'Bestico',
    titles: ['Orakel', 'Treffsicher', 'Glücksritter', 'Die Bank liebt dich'],
    titleSolo: 'Gelegenheitstipper',
    text: '{value} % deiner Tipps lagen {year} richtig',
    unit: 'Prozentpunkte',
    detail: '{correct} von {evaluated} richtig · {saldo}',
    background: 'linear-gradient(180deg, #3d3d9e 0%, #0e0f2b 100%)',
  },
  {
    // Körbe: abgelehnte eigene Angebote in der Sticker-Tauschbörse — nur für Manager, die eins verschickt haben
    key: 'trade_rejections',
    label: 'Körbe in der Tauschbörse',
    titles: ['Kennt kein Nein', 'Hartnäckig', 'Fast unwiderstehlich', 'Charmeur'],
    text: 'Du hast dir {year} mit deinen Tauschangeboten {value} Körbe geholt',
    textOne: 'Du hast dir {year} mit deinen Tauschangeboten {value} Korb geholt',
    detail: '{trade_offers}{top_decliner}',
    higherIsBetter: false,
    background: 'linear-gradient(180deg, #bb4a69 0%, #32101b 100%)',
  },
  {
    // Einträge auf /daten/ratings (Einsatz, Note, Statistik — es zählt, was jetzt gilt)
    key: 'entries',
    label: 'Einträge',
    titles: ['Datenkrake', 'Fleißiges Bienchen', 'Gelegentlicher Helfer', 'Teilzeitkraft'],
    titleZero: 'Zuschauer',
    text: 'Du hast {year} {value} Einträge zu Spielern gemacht',
    textOne: 'Du hast {year} {value} Eintrag zu einem Spieler gemacht',
    detail: '{entries_participation} · {entries_note} · {entries_stats}',
    background: 'linear-gradient(180deg, #4f6f2b 0%, #141d0b 100%)',
  },
];

/** Eine Slide, fertig für die Anzeige */
export type WrappedSlide =
  | { kind: 'intro' }
  | { kind: 'stat'; key: string; title: string; before: string; after: string; stat: WrappedStat; decimals: number;
      comparison: string; background: string;
      /** Zeile unter dem Satz (z.B. welcher Spieltag), leer = keine */
      detail: string;
      /** bester Spieler (top_player): Foto über dem Satz */
      player: { name: string; photo: string | null } | null;
      /** die Spieler dahinter, z.B. "Atubolu 96 · Anton 79" — leer = keine */
      runnersUp: string;
      /** Platz 1 (mit Wert > 0) in einer Kategorie, in der mehr besser ist → Konfetti */
      celebrate: boolean }
  /** Beste 11 des Jahres: Spielfeld, Sturm oben, Tor unten */
  | { kind: 'xi'; title: string; year: number; formation: string; stat: WrappedStat | null; total: number; background: string; rows: XiPlayer[][] }
  /** Bieterduelle: wen du am häufigsten überboten hast, wer dich */
  | { kind: 'rivals'; title: string; background: string; duels: RivalDuel[] }
  /** die Wrapped-Karte als Bild zum Teilen (share-card.ts) */
  | { kind: 'share' }
  | { kind: 'outro' };

/** ein Bieterduell, fertig für die Anzeige */
export interface RivalDuel { label: string; name: string; photo: string; initials: string; count: number; players: string }

function duel(label: string, d: WrappedDuel | null): RivalDuel | null {
  if (!d) return null;
  const name = d.manager_name ?? '?';
  return {
    label, name, count: d.count,
    photo: `${environment.imageApiUrl}/manager/${d.manager_id}.jpg`,
    initials: name.split(/\s+/).filter(Boolean).map(s => s[0]).join('').slice(0, 2).toUpperCase(),
    players: d.players.length ? 'u. a. ' + d.players.join(', ') : '',
  };
}

/** Bieterduelle — direkt hinter den Käufen; entfällt ohne überbotene oder verlorene Gebote */
function rivalsSlide(w: Wrapped): WrappedSlide | null {
  const duels = [
    duel('Am häufigsten überboten hast du', w.rivals?.overbid ?? null),
    duel('Am häufigsten überboten hat dich', w.rivals?.overbid_by ?? null),
  ].filter((d): d is RivalDuel => !!d);
  if (!duels.length) return null;
  return { kind: 'rivals', title: 'Bieterduelle', duels, background: 'linear-gradient(180deg, #a3471b 0%, #2a1006 100%)' };
}

/** ein Spieler der Besten 11 */
export interface XiPlayer { id: string; name: string; points: number; photo: string | null; initials: string;
  /** Reihenfolge des Aufbaus (Tor zuerst) */
  i: number }

const playerPhoto = (p: WrappedPlayer) =>
  p.photo_season_id ? `https://img.die-bestesten.de/player/${p.photo_season_id}/${p.player_id}.png` : null;

const XI_ROWS = ['FORWARD', 'MIDFIELDER', 'DEFENDER', 'GOALKEEPER'];

function xiSlide(w: Wrapped): WrappedSlide | null {
  const xi = w.best_xi;
  if (!xi || xi.players.length !== 11) return null;
  let i = 0;
  const rows = [...XI_ROWS].reverse().map(pos => xi.players.filter(p => p.position === pos).map(p => ({
    id: p.player_id, name: p.displayname, points: p.points, photo: playerPhoto(p), i: i++,
    initials: p.displayname.split(/[\s.-]+/).filter(Boolean).map(s => s[0]).join('').slice(0, 2).toUpperCase(),
  }))).reverse();
  return {
    kind: 'xi', title: 'Was wäre, wenn …', year: w.year, stat: w.stats['best_xi'] ?? null, formation: xi.formation, total: xi.points, rows,
    background: 'linear-gradient(180deg, #1d7a46 0%, #06200f 100%)',
  };
}

const fmt = (n: number, decimals = 1) =>
  new Intl.NumberFormat('de-DE', { maximumFractionDigits: decimals }).format(n);

/** Euro, z.B. "15,3 Mio. €" bzw. "800.000 €" */
const money = (n: number) => n >= 1_000_000 ? `${fmt(n / 1_000_000)} Mio. €` : `${fmt(n, 0)} €`;

/** Platzhalter der Detail-Zeile ({matchday}, {top_buy} …) — welche es gibt, hängt an den Daten der Slide */
function detailValues(stat: WrappedStat): Record<string, string> {
  const v: Record<string, string> = {};
  const md = stat.matchday;
  if (md) { v['matchday'] = String(md.number); v['season'] = md.season; }
  const top = stat.players?.[0];
  if (top) v['matchdays'] = String(top.matchdays);
  const m = stat.market;
  if (m) {
    v['sales'] = fmt(m.sales, 0);
    v['spent'] = money(m.spent);
    v['earned'] = money(m.earned);
    if (m.top_buy?.displayname) { v['top_buy'] = m.top_buy.displayname; v['top_buy_price'] = money(m.top_buy.price); }
  }
  const b = stat.betting;
  if (b) {
    v['correct'] = fmt(b.correct, 0);
    v['evaluated'] = fmt(b.evaluated, 0);
    const saldo = Math.round(b.payouts - b.stakes);
    v['saldo'] = b.stakes <= 0 ? 'ohne Einsatz'
      : `Saldo ${saldo > 0 ? '+' : saldo < 0 ? '−' : '±'}${fmt(Math.abs(saldo), 0)} Lukaten`;
  }
  const t = stat.trading;
  if (t) {
    v['trade_offers'] = `${fmt(t.offers, 0)} ${t.offers === 1 ? 'Angebot' : 'Angebote'} verschickt`;
    // ab drei gleichauf sticht niemand heraus → weglassen
    const top = t.top_decliners;
    v['top_decliner'] = top.length === 1 || top.length === 2
      ? ` · ${top.length > 1 ? 'Größte' : 'Größter'} Korbgeber: ${top.map(d => d.manager_name).join(' und ')} (${top.length > 1 ? 'je ' : ''}${top[0].count}×)`
      : '';
  }
  const e = stat.entries;
  if (e) {
    const count = (n: number, one: string, many: string) => `${fmt(n, 0)} ${n === 1 ? one : many}`;
    v['entries_participation'] = count(e.participation, 'Einsatz', 'Einsätze');
    v['entries_note'] = count(e.note, 'Note', 'Noten');
    v['entries_stats'] = count(e.stats, 'Statistik', 'Statistiken');
  }
  return v;
}

/** Vergleich mit dem Durchschnitt der Liga, z.B. "Das sind 8,5 mehr als beim durchschnittlichen Manager." */
export function comparisonText(s: WrappedStat, higherIsBetter = true, unit = ''): string {
  if (s.count <= 1) return '';
  if (s.value > 0 && s.rank === 1) {
    return higherIsBetter ? 'Das ist absoluter Spitzenwert.' : 'Niemand hatte mehr als du.';
  }
  const diff = s.value - s.average;
  // bis ±0,5 kein "0,1 mehr als …" — das wäre kleinlich
  if (Math.abs(diff) <= 0.5) return 'Das ist ziemlich genau der Durchschnitt.';
  return `Das sind ${fmt(Math.abs(diff))}${unit ? ' ' + unit : ''} ${diff > 0 ? 'mehr' : 'weniger'} als beim durchschnittlichen Manager.`;
}

/**
 * Werte der Best-of-Slides (fester Titel, kein Vergleich) — als WrappedStat mit count 0, dann entfallen
 * Vergleichssatz, Skala und Konfetti von selbst. undefined = nichts zu zeigen.
 */
function personalStat(w: Wrapped, key: string): WrappedStat | undefined {
  if (key === 'top_player') {
    const top = w.top_players?.[0];
    if (!top) return undefined;
    return { value: top.points, average: 0, rank: 0, count: 0, min: 0, max: 0, above: 0, tier: 1, players: w.top_players };
  }
  return undefined;
}

export function buildSlides(w: Wrapped): WrappedSlide[] {
  const slides: WrappedSlide[] = [{ kind: 'intro' }];
  for (const cfg of STAT_SLIDES) {
    const stat = cfg.title ? personalStat(w, cfg.key) : w.stats[cfg.key];
    if (!stat) continue;
    const title = cfg.title ?? (stat.count === 0 ? cfg.titleSolo : undefined)
      ?? (stat.count > 0 && stat.value === 0 ? cfg.titleZero : undefined)
      ?? cfg.titles?.[(stat.tier || 1) - 1] ?? cfg.titles?.[0] ?? '';
    const low = stat.count > 0 && stat.tier >= 3;
    const one = Math.abs(stat.value) === 1;
    const text = (low && one ? cfg.textOneLow : undefined) ?? (low ? cfg.textLow : undefined)
      ?? (one ? cfg.textOne : undefined) ?? cfg.text;
    const top = stat.players?.[0];
    if (text.includes('{player}') && !top) continue;
    const [before, after = ''] = text.replaceAll('{year}', String(w.year))
      .replaceAll('{player}', top?.displayname ?? '').split('{value}');
    const values = detailValues(stat);
    let missing = false;
    let detail = (cfg.detail ?? '').replace(/\{(\w+)\}/g, (_, k: string) => values[k] ?? ((missing = true), ''));
    if (missing) detail = '';
    const player = top ? { name: top.displayname, photo: playerPhoto(top) } : null;
    const runnersUp = (stat.players ?? []).slice(1).map(p => `${p.displayname} ${fmt(p.points, 0)}`).join(' · ');
    slides.push({
      kind: 'stat', key: cfg.key, title, before, after, stat, decimals: cfg.decimals ?? 0,
      comparison: comparisonText(stat, cfg.higherIsBetter ?? true, cfg.unit), background: cfg.background, detail, player, runnersUp,
      celebrate: stat.rank === 1 && stat.value > 0 && (cfg.higherIsBetter ?? true),
    });
    if (cfg.key === 'top_player') {
      const xi = xiSlide(w);
      if (xi) slides.push(xi);
    }
  }
  // Bieterduelle hinter die Käufe (ohne Käufe-Slide vor die übrigen, sonst vor die Karte zum Teilen)
  const rivals = rivalsSlide(w);
  if (rivals) {
    const after = slides.findIndex(s => s.kind === 'stat' && s.key === 'purchases');
    slides.splice(after >= 0 ? after + 1 : slides.length, 0, rivals);
  }
  slides.push({ kind: 'share' }, { kind: 'outro' });
  return slides;
}
