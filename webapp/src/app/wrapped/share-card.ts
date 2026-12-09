import { Wrapped } from '../core/wrapped.service';
import { WrappedSlide } from './wrapped-slides';
import { environment } from '../../environments/environment';

/**
 * Wrapped-Karte zum Teilen: ein Bild im Format 4:5 (1080 × 1350 — passt in WhatsApp und Instagram), im Browser auf
 * ein Canvas gezeichnet. Oben Foto, Name und das neuere Team, darunter sechs Kacheln mit Wert und Titel der Slide, unten der MVP.
 * Fotos kommen vom Asset-Server (schickt Access-Control-Allow-Origin, sonst wäre das Canvas gesperrt); fehlt eins,
 * stehen dort Initialen bzw. nichts.
 */

const W = 1080;
const H = 1350;
const PAD = 72;

const NIGHT = '#0b1a2e';
const GOLD = '#f5c542';
const DISPLAY = 'Euclid, sans-serif';
const SOFT = 'Nunito, sans-serif';

/** Kacheln der Karte: die ersten sechs, die es für den Manager gibt — label = Zeile unter dem Wert */
const TILES: { key: string; label: string }[] = [
  { key: 'points', label: 'Punkte' },
  { key: 'matchday_wins', label: 'Spieltagssiege' },
  { key: 'best_matchday', label: 'Punkte am besten Spieltag' },
  { key: 'goals', label: 'Tore' },
  { key: 'sds', label: 'SdS' },
  { key: 'purchases', label: 'Spieler gekauft' },
  { key: 'assists', label: 'Vorlagen' },
  { key: 'clean_sheets', label: 'Weiße Westen' },
];

const fmt = (n: number, decimals = 0) =>
  new Intl.NumberFormat('de-DE', { maximumFractionDigits: decimals }).format(n);

/** Zeichnet die Karte → PNG; null, wenn der Browser kein Canvas kann */
export async function renderShareCard(w: Wrapped, slides: WrappedSlide[]): Promise<Blob | null> {
  const canvas = document.createElement('canvas');
  canvas.width = W;
  canvas.height = H;
  const ctx = canvas.getContext('2d');
  if (!ctx) return null;

  const top = w.top_players?.[0] ?? null;
  const [managerPhoto, playerPhoto] = await Promise.all([
    loadImage(`${environment.imageApiUrl}/manager/${w.manager.id}.jpg`),
    top?.photo_season_id ? loadImage(`${environment.imageApiUrl}/player/${top.photo_season_id}/${top.player_id}.png`) : null,
    loadFonts(),
  ]);

  drawBackground(ctx);

  // Kopf: Liga, "Wrapped 2026"
  ctx.textAlign = 'center';
  ctx.fillStyle = 'rgba(255, 255, 255, 0.7)';
  spaced(ctx, 8, () => {
    ctx.font = `700 28px ${DISPLAY}`;
    ctx.fillText((w.league.name ?? 'Die Bestesten').toUpperCase(), W / 2, 100);
  });
  ctx.font = `700 84px ${DISPLAY}`;
  ctx.fillStyle = goldGradient(ctx, 120, 190);
  ctx.fillText(`Wrapped ${w.year}`, W / 2, 186);

  // Foto des Managers mit goldenem Ring
  const name = w.manager.manager_name ?? '';
  drawAvatar(ctx, managerPhoto, W / 2, 330, 100, name);

  // Name und Team
  ctx.fillStyle = '#fff';
  fitFont(ctx, name, W - 2 * PAD, 64, 700, DISPLAY);
  ctx.fillText(name, W / 2, 506);
  // das neuere Team (Name meist über beide Saisons gleich)
  const team = w.teams[w.teams.length - 1]?.team_name ?? '';
  if (team) {
    ctx.fillStyle = 'rgba(255, 255, 255, 0.7)';
    fitFont(ctx, team, W - 2 * PAD, 30, 600, SOFT);
    ctx.fillText(team, W / 2, 552);
  }

  // Kacheln: Titel der Slide, Wert, was der Wert ist
  const stats = new Map(slides.flatMap(s => (s.kind === 'stat' ? [[s.key, s] as const] : [])));
  const tiles = TILES.flatMap(t => {
    const s = stats.get(t.key);
    return s ? [{ title: s.title, value: fmt(s.stat.value, s.decimals), label: t.label }] : [];
  }).slice(0, 6);
  const gap = 28;
  const tileW = (W - 2 * PAD - gap) / 2;
  const tileH = 176;
  const gridTop = 590;
  tiles.forEach((t, i) => {
    const x = PAD + (i % 2) * (tileW + gap);
    const y = gridTop + Math.floor(i / 2) * (tileH + gap);
    roundRect(ctx, x, y, tileW, tileH, 28);
    ctx.fillStyle = 'rgba(255, 255, 255, 0.08)';
    ctx.fill();
    ctx.textAlign = 'left';
    ctx.fillStyle = GOLD;
    fitFont(ctx, t.title, tileW - 56, 26, 800, SOFT);
    ctx.fillText(t.title, x + 28, y + 46);
    ctx.fillStyle = '#fff';
    fitFont(ctx, t.value, tileW - 56, 64, 700, DISPLAY);
    ctx.fillText(t.value, x + 28, y + 116);
    ctx.fillStyle = 'rgba(255, 255, 255, 0.65)';
    fitFont(ctx, t.label, tileW - 56, 24, 600, SOFT);
    ctx.fillText(t.label, x + 28, y + 152);
  });

  // MVP: Foto, Name, Punkte für ihn
  if (top) {
    const y = gridTop + 3 * tileH + 2 * gap + 26;
    const h = 104;
    roundRect(ctx, PAD, y, W - 2 * PAD, h, 28);
    ctx.fillStyle = 'rgba(245, 197, 66, 0.14)';
    ctx.fill();
    const r = 38;
    const cx = PAD + 28 + r;
    const cy = y + h / 2;
    ctx.beginPath();
    ctx.arc(cx, cy, r, 0, Math.PI * 2);
    ctx.fillStyle = 'rgba(255, 255, 255, 0.15)';
    ctx.fill();
    if (playerPhoto) drawCircleImage(ctx, playerPhoto, cx, cy, r, 'top');
    ring(ctx, cx, cy, r, 4);
    const tx = cx + r + 26;
    ctx.textAlign = 'left';
    ctx.fillStyle = GOLD;
    ctx.font = `800 24px ${SOFT}`;
    ctx.fillText('Dein MVP', tx, y + 42);
    const line = `${top.displayname} · ${fmt(top.points)} Punkte für dich`;
    ctx.fillStyle = '#fff';
    fitFont(ctx, line, W - PAD - 28 - tx, 36, 700, DISPLAY);
    ctx.fillText(line, tx, y + 82);
  }

  return new Promise(resolve => canvas.toBlob(b => resolve(b), 'image/png'));
}

/** Nacht mit Tannengrün oben links und Rot unten rechts (wie die Story), dazu leiser Schnee */
function drawBackground(ctx: CanvasRenderingContext2D): void {
  ctx.fillStyle = NIGHT;
  ctx.fillRect(0, 0, W, H);
  const glow = (x: number, y: number, r: number, color: string) => {
    const g = ctx.createRadialGradient(x, y, 0, x, y, r);
    g.addColorStop(0, color);
    g.addColorStop(1, 'rgba(0, 0, 0, 0)');
    ctx.fillStyle = g;
    ctx.fillRect(0, 0, W, H);
  };
  glow(W * 0.15, 0, 980, 'rgba(30, 132, 73, 0.6)');
  glow(W, H, 950, 'rgba(192, 57, 43, 0.45)');

  // Schnee — fest gewürfelt, damit jede Karte gleich aussieht
  let seed = 2026;
  const rand = () => ((seed = (seed * 16807) % 2147483647) - 1) / 2147483646;
  for (let i = 0; i < 80; i++) {
    ctx.beginPath();
    ctx.arc(rand() * W, rand() * H, 1.5 + rand() * 3, 0, Math.PI * 2);
    ctx.fillStyle = `rgba(255, 255, 255, ${0.12 + rand() * 0.3})`;
    ctx.fill();
  }
}

function drawAvatar(ctx: CanvasRenderingContext2D, img: HTMLImageElement | null, cx: number, cy: number, r: number,
                    name: string): void {
  ctx.beginPath();
  ctx.arc(cx, cy, r, 0, Math.PI * 2);
  ctx.fillStyle = 'rgba(255, 255, 255, 0.12)';
  ctx.fill();
  if (img) {
    drawCircleImage(ctx, img, cx, cy, r, 'center');
  } else {
    const initials = name.split(/\s+/).filter(Boolean).map(p => p[0]).join('').slice(0, 2).toUpperCase();
    ctx.textAlign = 'center';
    ctx.fillStyle = '#fff';
    ctx.font = `700 72px ${DISPLAY}`;
    ctx.fillText(initials, cx, cy + 26);
  }
  ring(ctx, cx, cy, r, 8);
}

/** Bild rund ausgeschnitten, füllend; focus top = Spielerfotos (Kopf oben) */
function drawCircleImage(ctx: CanvasRenderingContext2D, img: HTMLImageElement, cx: number, cy: number, r: number,
                         focus: 'center' | 'top'): void {
  const side = Math.min(img.naturalWidth, img.naturalHeight);
  const sx = (img.naturalWidth - side) / 2;
  const sy = focus === 'top' ? 0 : (img.naturalHeight - side) / 2;
  ctx.save();
  ctx.beginPath();
  ctx.arc(cx, cy, r, 0, Math.PI * 2);
  ctx.clip();
  ctx.drawImage(img, sx, sy, side, side, cx - r, cy - r, 2 * r, 2 * r);
  ctx.restore();
}

function ring(ctx: CanvasRenderingContext2D, cx: number, cy: number, r: number, width: number): void {
  ctx.beginPath();
  ctx.arc(cx, cy, r + width / 2, 0, Math.PI * 2);
  ctx.strokeStyle = GOLD;
  ctx.lineWidth = width;
  ctx.stroke();
}

function goldGradient(ctx: CanvasRenderingContext2D, y0: number, y1: number): CanvasGradient {
  const g = ctx.createLinearGradient(0, y0, 0, y1);
  g.addColorStop(0, '#fff6d5');
  g.addColorStop(0.55, GOLD);
  g.addColorStop(1, '#c98a12');
  return g;
}

/** Schrift so groß wie möglich (höchstens size), bis der Text in maxWidth passt */
function fitFont(ctx: CanvasRenderingContext2D, text: string, maxWidth: number, size: number, weight: number,
                 family: string): void {
  let s = size;
  ctx.font = `${weight} ${s}px ${family}`;
  while (s > 12 && ctx.measureText(text).width > maxWidth) {
    s -= 2;
    ctx.font = `${weight} ${s}px ${family}`;
  }
}

/** Sperrsatz, wo der Browser ihn kann (letterSpacing), sonst normal */
function spaced(ctx: CanvasRenderingContext2D, px: number, draw: () => void): void {
  const c = ctx as CanvasRenderingContext2D & { letterSpacing?: string };
  const had = 'letterSpacing' in c;
  if (had) c.letterSpacing = `${px}px`;
  draw();
  if (had) c.letterSpacing = '0px';
}

function roundRect(ctx: CanvasRenderingContext2D, x: number, y: number, w: number, h: number, r: number): void {
  ctx.beginPath();
  ctx.moveTo(x + r, y);
  ctx.arcTo(x + w, y, x + w, y + h, r);
  ctx.arcTo(x + w, y + h, x, y + h, r);
  ctx.arcTo(x, y + h, x, y, r);
  ctx.arcTo(x, y, x + w, y, r);
  ctx.closePath();
}

/** Bild mit CORS laden (eigene Adresse, damit kein Cache-Eintrag ohne CORS greift); null bei Fehler */
function loadImage(url: string): Promise<HTMLImageElement | null> {
  return new Promise(resolve => {
    const img = new Image();
    img.crossOrigin = 'anonymous';
    img.onload = () => resolve(img);
    img.onerror = () => resolve(null);
    img.src = `${url}${url.includes('?') ? '&' : '?'}card=1`;
  });
}

async function loadFonts(): Promise<void> {
  try {
    await Promise.all([
      document.fonts.load(`700 64px ${DISPLAY}`),
      document.fonts.load(`600 30px ${SOFT}`),
      document.fonts.load(`800 26px ${SOFT}`),
    ]);
  } catch {
    // ohne Webfont zeichnet das Canvas mit der Ersatzschrift
  }
}
