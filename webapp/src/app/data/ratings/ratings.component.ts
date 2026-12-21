import { Component, computed, DestroyRef, effect, ElementRef, HostListener, inject, signal, viewChild } from '@angular/core';
import { catchError, combineLatest, forkJoin, map, of, startWith, switchMap } from 'rxjs';
import { toObservable, toSignal } from '@angular/core/rxjs-interop';
import { ApiService } from '../../core/api.service';
import { AuthService } from '../../auth/auth.service';
import { DataCacheService } from '../../core/data-cache.service';
import { Matchday } from '../../core/models/matchday.model';
import { PlayerRating, RatingContributor } from '../../core/models/player-rating.model';
import { POSITION_LABEL } from '../../core/constants';

/** Eintragen ist ab 1 h vor dem Anpfiff freigeschaltet (wie PlayerRatingTrait::ratingsUnlockMinutes()) */
const RATINGS_UNLOCK_MS = 60 * 60 * 1000;

/** Gemeinsames Eintragen: so oft holt die Seite Änderungen anderer (GET /player_rating/live), solange ein Verein offen ist */
const LIVE_POLL_MS = 3000;

/** Felder einer Rating-Zeile, die eingetragen werden — gleiche Namen in API und Model */
const RATING_FIELDS = ['grade', 'participation', 'goals', 'assists', 'clean_sheet', 'sds', 'red_card', 'yellow_red_card'] as const;

interface RatingsLiveResponse {
  server_time: string;
  full: boolean;
  ratings: any[];
  viewers: { manager_id: string; manager_name: string; club_id: string }[];
}

/** GET /matchday_summary/wheel: Schalter "Dreh den Nils" und wer an dem Spieltag gedreht hat */
interface WheelSetting {
  ready: boolean;
  enabled: boolean;
  league: { name: string | null };
  spins?: {
    manager_id: string;
    manager_name: string;
    entries: number;   // Lukaten für Einträge
    seen: boolean;     // Zusammenfassung schon eingeblendet
    spin: { multiplier: number; base: number; bonus: number; total: number; created_at: string } | null;
  }[];
  totals?: { eligible: number; spun: number; base: number; bonus: number };
}

interface Club {
  id: string;
  name: string;
  short_name: string | null;
  logo_uploaded: boolean;
  country_id: string;
}

interface ClubInSeason {
  club_id: string;
  division_id: string;
}

interface Division {
  id: string;
  level: number;
  country_id: string;
  name: string;
}

@Component({
  selector: 'app-data-ratings',
  standalone: false,
  templateUrl: './ratings.component.html',
  styleUrl: './ratings.component.scss',
})
export class RatingsDataComponent {
  private api = inject(ApiService);
  private auth = inject(AuthService);
  private cache = inject(DataCacheService);

  isAdmin      = computed(() => this.auth.isAdmin());
  isMaintainer = computed(() => this.auth.isMaintainer());
  canEdit      = computed(() => this.auth.isMaintainer() || this.auth.isContributor());

  // ── Active season ──────────────────────────────────────────────
  private activeSeasonState = toSignal(
    this.api.get<any>('season/active').pipe(
      map((data) => ({ id: data.id as string, loading: false })),
      startWith({ id: null as string | null, loading: true }),
      catchError(() => of({ id: null as string | null, loading: false })),
    ),
  );
  activeSeasonId = computed(() => this.activeSeasonState()?.id ?? null);

  // ── Page data (matchdays + clubs) for active season ───────────
  private pageRefresh = signal(0);
  private pageData = toSignal(
    combineLatest([toObservable(this.activeSeasonId), toObservable(this.pageRefresh)]).pipe(
      switchMap(([seasonId]) => {
        if (!seasonId) return of(null);
        return forkJoin({
          matchdays: this.api.get<any[]>(`matchday?season_id=${seasonId}`),
          clubsInSeason: this.api.get<any[]>(`club_in_season?season_id=${seasonId}`),
          clubs: this.api.get<any[]>('club'),
          divisions: this.api.get<any[]>('division'),
        }).pipe(
          map(({ matchdays, clubsInSeason, clubs, divisions }) => ({
            matchdays: matchdays.map(Matchday.from),
            clubsInSeason: clubsInSeason as ClubInSeason[],
            clubs: clubs as Club[],
            divisions: divisions as Division[],
            loading: false,
          })),
          startWith({
            matchdays: [] as Matchday[],
            clubsInSeason: [] as ClubInSeason[],
            clubs: [] as Club[],
            divisions: [] as Division[],
            loading: true,
          }),
        );
      }),
    ),
  );

  pageLoading = computed(() => this.pageData()?.loading ?? true);

  // Previous season club_in_season — for position-based sorting
  private prevSeasonId = computed(() => this.cache.seasons()[1]?.id ?? null);

  private prevSeasonEntries = toSignal(
    toObservable(this.prevSeasonId).pipe(
      switchMap((id) => {
        if (!id) return of([] as any[]);
        return this.api
          .get<any[]>(`club_in_season?season_id=${id}`)
          .pipe(catchError(() => of([] as any[])));
      }),
    ),
    { initialValue: [] as any[] },
  );

  // Sorted ASC (lowest number = oldest = first uncompleted); matchdays are listed from 1 h before
  // kickoff on (RATINGS_UNLOCK_MS, same rule as PlayerRatingTrait::ratingsUnlocked() behind
  // POST /player_rating/init) — earlier there's nothing to enter yet. `now` ticks every minute, so a
  // page left open shows the matchday by itself once it unlocks.
  private now = signal(Date.now());
  private nowTimer = setInterval(() => this.now.set(Date.now()), 60_000);
  private stopNowTimer = inject(DestroyRef).onDestroy(() => clearInterval(this.nowTimer));
  matchdays = computed(() => {
    const now = this.now();
    return [...(this.pageData()?.matchdays ?? [])]
      .filter((m) => m.kickoff_date && new Date(m.kickoff_date.replace(' ', 'T')).getTime() - RATINGS_UNLOCK_MS <= now)
      .sort((a, b) => a.number - b.number);
  });

  bundesligaClubs = computed((): Club[] => {
    const pd = this.pageData();
    if (!pd || pd.loading) return [];

    const leagueDivisionId = this.cache.leagueDivisionId();
    if (!leagueDivisionId) return [];

    const leagueClubIds = new Set(
      pd.clubsInSeason
        .filter((cis: ClubInSeason) => cis.division_id === leagueDivisionId)
        .map((cis: ClubInSeason) => cis.club_id),
    );
    const positionMap = new Map<string, number>(
      this.prevSeasonEntries()
        .filter((e: any) => e.division_id === leagueDivisionId && e.position != null)
        .map((e: any) => [e.club_id as string, e.position as number]),
    );
    return pd.clubs
      .filter((c) => leagueClubIds.has(c.id))
      .sort((a, b) => (positionMap.get(a.id) ?? 999) - (positionMap.get(b.id) ?? 999));
  });

  // Auto-select: first uncompleted matchday (lowest number), fallback to last
  private autoSelected = computed(() => {
    const mds = this.matchdays();
    if (mds.length === 0) return null;
    return mds.find((m) => !m.completed) ?? mds[mds.length - 1];
  });

  selectedMatchday = signal<Matchday | null>(null);
  selectedClubId = signal<string | null>(null);

  // ── Club status per matchday ────────────────────────────────────
  clubStatuses = signal<
    { club_id: string; rating_count: number; starter_count: number; grade_count: number; red_card_no_grade_count: number; goals: number; assists: number; has_sds: boolean }[]
  >([]);

  private clubStatusMap = computed(() => {
    const m = new Map<
      string,
      { rating_count: number; starter_count: number; grade_count: number; red_card_no_grade_count: number; goals: number; assists: number; has_sds: boolean }
    >();
    for (const s of this.clubStatuses()) m.set(s.club_id, s);
    return m;
  });

  clubStats(clubId: string): { goals: number; assists: number; has_sds: boolean } | null {
    const s = this.clubStatusMap().get(clubId);
    if (!s || s.rating_count === 0) return null;
    return { goals: s.goals, assists: s.assists, has_sds: s.has_sds };
  }

  // Both status queries are matchday-wide (all clubs), not club-scoped, despite firing from
  // club-specific contexts (selectClub/init/loadRatings) — refreshed together here.
  private refreshClubStatuses(): void {
    const md = this.selectedMatchday();
    if (!md) return;
    this.api
      .get<any[]>(`player_rating/status?matchday_id=${md.id}`)
      .pipe(catchError(() => of([] as any[])))
      .subscribe((list) =>
        this.clubStatuses.set(
          list.map((s) => ({
            club_id: s.club_id,
            rating_count: Number(s.rating_count),
            starter_count: Number(s.starter_count),
            grade_count: Number(s.grade_count),
            red_card_no_grade_count: Number(s.red_card_no_grade_count ?? 0),
            goals: Number(s.goals ?? 0),
            assists: Number(s.assists ?? 0),
            has_sds: Boolean(Number(s.has_sds ?? 0)),
          })),
        ),
      );

    this.refreshContributionSummary(true);
    this.loadLeagueManagers(md.season_id);
  }

  contributionSummary = signal<
    { manager_id: string; manager_name: string; total: number; by_type: Record<string, number> }[]
  >([]);

  // Manager mit Team in der Saison des Spieltags (aktuelle Liga) — wer davon noch nichts
  // eingetragen hat, steht ausgegraut mit 0 unter "Gesamt".
  private leagueManagers = signal<{ manager_id: string; manager_name: string }[]>([]);
  private leagueManagersSeasonId: string | null = null;

  private loadLeagueManagers(seasonId: string): void {
    if (this.leagueManagersSeasonId === seasonId) return;
    this.leagueManagersSeasonId = seasonId;
    this.leagueManagers.set([]);
    this.api
      .get<any[]>(`team?season_id=${seasonId}`)
      .pipe(catchError(() => of([] as any[])))
      .subscribe((teams) => {
        if (this.leagueManagersSeasonId !== seasonId) return;
        this.leagueManagers.set(
          teams.map((t) => ({ manager_id: t.manager_id, manager_name: t.manager_name })),
        );
      });
  }

  totalRows = computed(() => {
    const list = this.contributionSummary().map((c) => ({ ...c, inactive: false }));
    const seen = new Set(list.map((c) => c.manager_id));
    const idle = this.leagueManagers()
      .filter((m) => !seen.has(m.manager_id))
      .sort((a, b) => a.manager_name.localeCompare(b.manager_name, 'de'))
      .map((m) => ({ ...m, total: 0, by_type: {} as Record<string, number>, inactive: true }));
    return [...list, ...idle];
  });

  detailsOpen = signal(false);

  // ── Live-Update der "Mitwirkende Manager"-Card (Sidebar, Desktop) ────────────────
  // Nach jeder eintragenden Aktion (Aufstellung/Statistik/Note) wird die Contribution-Summary
  // neu geladen und mit dem vorherigen Stand verglichen — jede Kategorie (total/participation/
  // stats/note), in der sich der Zähler eines Managers erhöht hat, bekommt eine kurze "+1"-
  // Animation neben der Zahl (grün, faded aus, wandert nach oben weg). silent=true (Navigation
  // zwischen Spieltagen/Vereinen, siehe refreshClubStatuses()) lädt nur neu, ohne zu vergleichen —
  // sonst würde jeder Seitenwechsel alle Zeilen fälschlich als "gerade eingetragen" animieren.
  contributionBumps = signal<{ id: number; managerId: string; mode: string }[]>([]);
  private bumpSeq = 0;

  bumpsFor(managerId: string, mode: string) {
    return this.contributionBumps().filter((b) => b.managerId === managerId && b.mode === mode);
  }

  removeBump(id: number): void {
    this.contributionBumps.update((arr) => arr.filter((b) => b.id !== id));
  }

  // Toggle über der Card: nur der gewählte Spieltag oder die ganze Saison (alle Spieltage derselben
  // Saison + Division, siehe ?scope=season) — pro Gerät gemerkt.
  summaryScope = signal<'matchday' | 'season'>(this.loadSummaryScope());

  private loadSummaryScope(): 'matchday' | 'season' {
    try {
      return localStorage.getItem('ratings-summary-scope') === 'season' ? 'season' : 'matchday';
    } catch {
      return 'matchday';
    }
  }

  setSummaryScope(scope: 'matchday' | 'season'): void {
    if (this.summaryScope() === scope) return;
    this.summaryScope.set(scope);
    try {
      localStorage.setItem('ratings-summary-scope', scope);
    } catch {}
    this.contributionSummary.set([]);
    this.refreshContributionSummary(true);
  }

  private refreshContributionSummary(silent = false): void {
    const md = this.selectedMatchday();
    if (!md) return;
    const scope = this.summaryScope();
    const scopeParam = scope === 'season' ? '&scope=season' : '';
    this.api
      .get<any[]>(`player_rating/contribution_summary?matchday_id=${md.id}${scopeParam}`)
      .pipe(catchError(() => of([] as any[])))
      .subscribe((list) => {
        // Spieltag oder Umfang inzwischen gewechselt → veraltete Antwort verwerfen
        if (this.selectedMatchday()?.id !== md.id || this.summaryScope() !== scope) return;
        if (!silent) {
          const modes: ('total' | 'participation' | 'stats' | 'note')[] = [
            'total', 'participation', 'stats', 'note',
          ];
          const prevByManager = new Map(this.contributionSummary().map((c) => [c.manager_id, c]));
          for (const c of list) {
            const prevC = prevByManager.get(c.manager_id);
            for (const mode of modes) {
              const prevCount = prevC ? this.countForMode(prevC, mode) : 0;
              const newCount = this.countForMode(c, mode);
              if (newCount > prevCount) {
                const id = ++this.bumpSeq;
                this.contributionBumps.update((arr) => [...arr, { id, managerId: c.manager_id, mode }]);
              }
            }
          }
        }
        this.contributionSummary.set(list);
      });
  }

  readonly summaryModes: { key: 'total' | 'participation' | 'stats' | 'note'; label: string }[] = [
    { key: 'total', label: 'Gesamt' },
    { key: 'participation', label: 'Aufstellung' },
    { key: 'stats', label: 'Stats' },
    { key: 'note', label: 'Noten' },
  ];
  // Die drei Teilbereiche — in der Card abgesetzt unter dem Gesamt-Block
  readonly summaryPartModes = this.summaryModes.filter((m) => m.key !== 'total');

  // 'total' returns the backend's already-total-sorted list as-is; every other category
  // re-sorts by that category's count and drops managers who didn't contribute to it at all —
  // showing a "0" entry under e.g. "Noten" for someone who only set the lineup would be noise,
  // not signal. All four groups render simultaneously (stacked), not behind a tab switch.
  summaryForMode(mode: 'total' | 'participation' | 'stats' | 'note') {
    const list = this.contributionSummary();
    if (mode === 'total') return list;
    return [...list]
      .filter((c) => (c.by_type[mode] ?? 0) > 0)
      .sort((a, b) => (b.by_type[mode] ?? 0) - (a.by_type[mode] ?? 0));
  }

  countForMode(
    c: { total: number; by_type: Record<string, number> },
    mode: 'total' | 'participation' | 'stats' | 'note',
  ): number {
    return mode === 'total' ? c.total : (c.by_type[mode] ?? 0);
  }

  clubStatusClass(clubId: string): string {
    const s = this.clubStatusMap().get(clubId);
    if (!s || s.rating_count === 0) return '';
    if (s.starter_count < 11) return 'club-tile--pending-dashed';
    // A player sent off early enough never gets a grade — count that player as "done" via
    // red_card_no_grade_count too, otherwise a club with a straight red plateaus below 11
    // grades forever even once every player has actually been fully processed.
    const done = s.grade_count + s.red_card_no_grade_count;
    if (done === 0) return 'club-tile--pending';
    if (done < 11) return 'club-tile--done-partial';
    return 'club-tile--done';
  }

  // Apply auto-selection once data is available
  constructor() {
    this.cache.ensureSeasons();
    this.cache.ensureLeague();
    effect(() => {
      const md = this.autoSelected();
      if (md && !this.selectedMatchday()) {
        this.selectedMatchday.set(md);
        this.refreshClubStatuses();
      }
    });
  }

  selectMatchday(md: Matchday): void {
    this.selectedMatchday.set(md);
    this.selectedClubId.set(null);
    this.liveSince = null;
    this.ratings.set([]);
    this.clubPlayers.set([]);
    this.initWarnings.set([]);
    this.beforeKickoff.set(false);
    this.ratingsState.set('idle');
    this.bulkInput.set('');
    this.bulkResult.set(null);
    this.csvResult.set(null);
    this.csvFile.set(null);
    this.participationError.set(null);
    this.sdsError.set(null);
    this.addMissingError.set(null);
    // Cleared synchronously (not just re-fetched) so allClubsDone() can't briefly evaluate
    // against the previous matchday's statuses — e.g. flashing the "Spieltag abschließen"-
    // Bar visible for a moment if the prior matchday happened to be fully graded — while the
    // fresh refreshClubStatuses() call for the newly selected matchday is still in flight.
    this.clubStatuses.set([]);
    this.contributionSummary.set([]);
    this.refreshClubStatuses();
  }

  // ── Ratings state ──────────────────────────────────────────────
  ratingsState = signal<'idle' | 'loading' | 'ready' | 'error' | 'no-ratings'>('idle');
  beforeKickoff = signal(false);
  ratings = signal<PlayerRating[]>([]);
  initWarnings = signal<string[]>([]);
  initCreatedNames = signal<string[]>([]);

  teamLogoErrors = new Set<string>();
  onTeamLogoError(teamId: string): void { this.teamLogoErrors.add(teamId); }

  // ── Vereinsleiste (Desktop) ──────────────────────────────────────
  // Ist die Vereinsauswahl nach oben aus dem Bild gescrollt, erscheint unter dem gepinnten Sub-Menü eine schmale
  // Leiste mit allen Vereinen (nur Logos), damit man ohne Zurückscrollen den Verein wechseln kann.
  private clubGrid = viewChild<ElementRef<HTMLElement>>('clubGrid');
  private clubStripAnchor = viewChild<ElementRef<HTMLElement>>('clubStripAnchor');
  clubGridHidden = signal(false);

  private clubStripEffect = effect((onCleanup) => {
    const grid = this.clubGrid()?.nativeElement;
    const anchor = this.clubStripAnchor()?.nativeElement;
    if (!grid || !anchor) {
      this.clubGridHidden.set(false);
      return;
    }
    // Oberkante der Leiste (sticky top) — so weit von oben gilt die Auswahl als verdeckt
    const top = parseFloat(getComputedStyle(anchor).top) || 0;
    const observer = new IntersectionObserver(
      ([entry]) => this.clubGridHidden.set(!entry.isIntersecting && entry.boundingClientRect.top < top),
      { rootMargin: `-${top}px 0px 0px 0px` },
    );
    observer.observe(grid);
    onCleanup(() => observer.disconnect());
  });

  // ── Gemeinsames Eintragen (live) ─────────────────────────────────
  // Mehrere Manager tragen gleichzeitig ein (jeder Eintrag bringt Lukaten). Solange ein Verein offen ist, holt die
  // Seite alle LIVE_POLL_MS die Änderungen anderer (GET /player_rating/live, nur Geändertes seit dem letzten Abruf)
  // und mischt sie ein; jede eigene Änderung schickt mit, auf welchem Wert sie beruht (expected) — war jemand
  // schneller, antwortet die API mit 409 und dem aktuellen Stand ("first wins").

  /** Wer denselben Verein gerade offen hat (ohne mich) */
  viewers = signal<{ manager_id: string; manager_name: string; club_id: string }[]>([]);
  /** Mitschauende je Verein — kleine Fotos oben links in der Vereins-Kachel */
  viewersByClub = computed(() => {
    const map = new Map<string, { manager_id: string; manager_name: string }[]>();
    for (const v of this.viewers()) {
      if (!map.has(v.club_id)) map.set(v.club_id, []);
      map.get(v.club_id)!.push(v);
    }
    return map;
  });
  /** Zeilen, die gerade jemand anderes geändert hat — kurz hervorgehoben */
  remoteChanged = signal<ReadonlySet<string>>(new Set());
  /** Hinweis an einer Zeile, z. B. "Schon eingetragen von Max" nach einem Konflikt */
  rowNotices = signal<ReadonlyMap<string, string>>(new Map());
  /** Zeilen mit eigenem, noch laufendem Speichern — das Polling überschreibt sie so lange nicht */
  private pendingIds = new Set<string>();
  private liveSince: string | null = null;
  private tabVisible = signal(!document.hidden);
  private onVisibility = () => this.tabVisible.set(!document.hidden);
  private liveTimer: ReturnType<typeof setInterval> | null = null;
  private liveBusy = false;

  /** Läuft das Polling? Verein offen, Spieltag nicht abgeschlossen, darf eintragen, Tab sichtbar */
  private liveActive = computed(() => {
    const md = this.selectedMatchday();
    const state = this.ratingsState();
    // ohne gewählten Verein (Vereinsauswahl) nur die Mitschauenden, mit Verein erst, wenn seine Ratings geladen sind
    return !!md && !md.completed && this.canEdit() && this.tabVisible()
      && (!this.selectedClubId() || state === 'ready' || state === 'no-ratings');
  });

  private liveEffect = effect((onCleanup) => {
    if (!this.liveActive()) {
      this.viewers.set([]);
      return;
    }
    const key = `${this.selectedMatchday()!.id}|${this.selectedClubId() ?? ''}`;
    this.pollLive(key);
    this.liveTimer = setInterval(() => this.pollLive(key), LIVE_POLL_MS);
    onCleanup(() => {
      if (this.liveTimer) clearInterval(this.liveTimer);
      this.liveTimer = null;
    });
  });

  private stopLive = (() => {
    document.addEventListener('visibilitychange', this.onVisibility);
    inject(DestroyRef).onDestroy(() => {
      document.removeEventListener('visibilitychange', this.onVisibility);
      if (this.liveTimer) clearInterval(this.liveTimer);
    });
  })();

  private pollLive(key: string): void {
    if (this.liveBusy) return; // vorheriger Abruf noch unterwegs
    const [matchdayId, clubId] = key.split('|');
    const since = this.liveSince ? `&since=${encodeURIComponent(this.liveSince)}` : '';
    this.liveBusy = true;
    const club = clubId ? `&club_id=${clubId}${since}` : '';
    this.api.get<RatingsLiveResponse>(`player_rating/live?matchday_id=${matchdayId}${club}`).subscribe({
      next: (res) => {
        this.liveBusy = false;
        // inzwischen anderer Verein/Spieltag gewählt → Antwort verwerfen
        if (this.selectedMatchday()?.id !== matchdayId || (this.selectedClubId() ?? '') !== clubId) return;
        this.viewers.set(res.viewers ?? []);
        if (!clubId) return;
        this.liveSince = res.server_time;
        this.mergeLiveRatings(res.ratings ?? [], clubId);
      },
      error: () => { this.liveBusy = false; },
    });
  }

  /** Geänderte Zeilen anderer einmischen; eigene, noch speichernde Zeilen bleiben unberührt */
  private mergeLiveRatings(rows: any[], clubId: string): void {
    if (!rows.length) return;
    const current = new Map(this.ratings().map((r) => [r.id, r]));
    const changed: string[] = [];
    const next = [...this.ratings()];
    for (const row of rows) {
      if (this.pendingIds.has(row.id)) continue;
      const incoming = PlayerRating.from(row);
      const existing = current.get(incoming.id);
      if (!existing) {
        next.push(incoming);
        changed.push(incoming.id);
      } else if (RATING_FIELDS.some((f) => (existing as any)[f] !== (incoming as any)[f]) || existing.points !== incoming.points) {
        next[next.indexOf(existing)] = incoming;
        changed.push(incoming.id);
      }
    }
    if (!changed.length) return;

    this.ratings.set(next);
    // erst jetzt Zeilen da (jemand anderes hat den Verein angelegt) → wie nach dem eigenen Laden
    if (this.ratingsState() === 'no-ratings') {
      this.ratingsState.set('ready');
      this.loadClubPlayers(clubId);
    } else {
      this.flashRemote(changed);
    }
    this.refreshClubStatuses();
    this.refreshContributionSummary(true);
  }

  private flashRemote(ids: string[]): void {
    this.remoteChanged.update((s) => new Set([...s, ...ids]));
    setTimeout(() => this.remoteChanged.update((s) => {
      const n = new Set(s);
      ids.forEach((id) => n.delete(id));
      return n;
    }), 1500);
  }

  private showRowNotice(id: string, text: string): void {
    this.rowNotices.update((m) => new Map(m).set(id, text));
    setTimeout(() => this.rowNotices.update((m) => {
      if (m.get(id) !== text) return m;
      const n = new Map(m);
      n.delete(id);
      return n;
    }), 4000);
  }

  rowNotice(id: string): string | null {
    return this.rowNotices().get(id) ?? null;
  }

  /** Zeile durch den Stand vom Server ersetzen; lokale Zusatzfelder (Starts, Fantasy-Team) bleiben */
  private applyServerRow(row: any): void {
    if (!row) return;
    this.ratings.update((list) =>
      list.map((r) =>
        r.id === row.id
          ? PlayerRating.from({
              ...row,
              starting_count: r.starting_count,
              team_id: r.team_id,
              team_season_id: r.team_season_id,
              team_nominated: r.team_nominated,
            })
          : r,
      ),
    );
  }

  /**
   * Eine Rating-Zeile speichern. Schickt mit, auf welchem Stand die Änderung beruht (expected = die geänderten
   * Felder, wie sie gerade angezeigt werden): hat jemand anderes inzwischen etwas eingetragen, antwortet die API
   * mit 409 und dem aktuellen Stand — die Zeile springt darauf, mit Hinweis, wer schneller war.
   */
  private patchRating(ratingId: string, body: Record<string, any>, after?: () => void): void {
    const row = this.ratings().find((r) => r.id === ratingId);
    const expected: Record<string, any> = {};
    if (row) {
      for (const f of RATING_FIELDS) {
        if (f in body) expected[f] = (row as any)[f];
      }
    }
    this.pendingIds.add(ratingId);
    this.api.patch<any>(`player_rating/${ratingId}`, { ...body, expected }).subscribe({
      next: (res) => {
        this.pendingIds.delete(ratingId);
        this.applyServerRow(res.rating);
        after?.();
        this.refreshContributionSummary();
      },
      error: (err) => {
        this.pendingIds.delete(ratingId);
        if (err?.status === 409 && err.error?.rating) {
          this.applyServerRow(err.error.rating);
          this.showRowNotice(ratingId, err.error.by ? `Schon eingetragen von ${err.error.by}` : 'Inzwischen geändert');
          this.refreshContributionSummary(true);
        } else {
          this.showRowNotice(ratingId, 'Speichern fehlgeschlagen');
        }
      },
    });
  }

  viewerPhotoFailed = signal<ReadonlySet<string>>(new Set());
  onViewerPhotoError(id: string): void { this.viewerPhotoFailed.update((s) => new Set(s).add(id)); }

  selectClub(clubId: string): void {
    if (this.selectedClubId() === clubId) return;
    this.selectedClubId.set(clubId);
    this.liveSince = null;
    this.clubPlayers.set([]);
    this.initWarnings.set([]);
    this.initCreatedNames.set([]);
    this.beforeKickoff.set(false);
    this.bulkInput.set('');
    this.bulkResult.set(null);
    this.participationError.set(null);
    this.sdsError.set(null);
    this.addMissingError.set(null);

    const md = this.selectedMatchday();
    if (!md) return;

    if (md.completed || !this.canEdit()) {
      this.loadRatings(md.id, clubId);
    } else {
      this.ratingsState.set('loading');
      this.api.get<any[]>(`player_rating?matchday_id=${md.id}&club_id=${clubId}`).subscribe({
        next: (data) => {
          if (data.length > 0) {
            this.ratings.set(data.map(PlayerRating.from));
            this.ratingsState.set('ready');
            this.refreshClubStatuses();
            this.loadClubPlayers(clubId);
          } else {
            this.ratingsState.set('no-ratings');
          }
        },
        error: () => this.ratingsState.set('error'),
      });
    }
  }

  initBlank(): void {
    const md = this.selectedMatchday();
    const clubId = this.selectedClubId();
    if (!md || !clubId) return;

    this.ratingsState.set('loading');
    this.api.post<any>('player_rating/init', { matchday_id: md.id, club_id: clubId }).subscribe({
      next: () => this.loadRatings(md.id, clubId),
      error: (err) => {
        if (err?.error?.message === 'Spieltag hat noch nicht begonnen') {
          this.beforeKickoff.set(true);
          this.ratingsState.set('idle');
        } else {
          this.ratingsState.set('error');
        }
      },
    });
  }

  initWithBulk(): void {
    const md = this.selectedMatchday();
    const clubId = this.selectedClubId();
    if (!md || !clubId || !this.bulkInput().trim()) return;

    this.ratingsState.set('loading');
    this.api.post<any>('player_rating/init', { matchday_id: md.id, club_id: clubId }).subscribe({
      next: () => {
        this.api.get<any[]>(`player_rating?matchday_id=${md.id}&club_id=${clubId}`).subscribe({
          next: (data) => {
            this.ratings.set(data.map(PlayerRating.from));
            this.ratingsState.set('ready');
            this.refreshClubStatuses();
            this.parseBulkLineup();
          },
          error: () => this.ratingsState.set('error'),
        });
      },
      error: (err) => {
        if (err?.error?.message === 'Spieltag hat noch nicht begonnen') {
          this.beforeKickoff.set(true);
          this.ratingsState.set('idle');
        } else {
          this.ratingsState.set('error');
        }
      },
    });
  }

  private loadRatings(matchdayId: string, clubId: string): void {
    this.ratingsState.set('loading');
    this.api.get<any[]>(`player_rating?matchday_id=${matchdayId}&club_id=${clubId}`).subscribe({
      next: (data) => {
        this.ratings.set(data.map(PlayerRating.from));
        this.ratingsState.set('ready');
        this.refreshClubStatuses();
        if (!this.selectedMatchday()?.completed) {
          this.loadClubPlayers(clubId);
        }
      },
      error: () => this.ratingsState.set('error'),
    });
  }

  // season_position (nicht "position", siehe player.database.php's "pis.position AS
  // season_position") ist null, wenn der Spieler kein player_in_season für die aktive Saison
  // hat — z.B. noch nicht per CSV-Import ins Spieler-Pool aufgenommen. POST /player_rating/init
  // erstellt ohnehin nur für Spieler MIT player_in_season Ratings (siehe
  // initPlayerRatingsForClub()), daher darf missingPlayers() unten auch nur diese anzeigen.
  clubPlayers = signal<{ id: string; displayname: string; season_position: string | null }[]>([]);

  private loadClubPlayers(clubId: string): void {
    this.api.get<any[]>(`player?club_id=${clubId}`).pipe(
      catchError(() => of([]))
    ).subscribe(players => this.clubPlayers.set(players));
  }

  missingPlayers = computed(() => {
    if (this.selectedMatchday()?.completed) return [];
    const existingIds = new Set(this.ratings().map(r => r.player_id));
    return this.clubPlayers().filter(p => p.season_position != null && !existingIds.has(p.id));
  });

  addingMissing = signal(false);
  addMissingError = signal<string | null>(null);

  addMissing(): void {
    const md = this.selectedMatchday();
    const clubId = this.selectedClubId();
    if (!md || !clubId) return;
    this.addingMissing.set(true);
    this.addMissingError.set(null);
    this.api.post<any>('player_rating/init', { matchday_id: md.id, club_id: clubId }).subscribe({
      next: (res) => {
        this.addingMissing.set(false);
        // POST /player_rating/init matcht player_in_season strikt über die Division des
        // aktuellen Vereins (siehe initPlayerRatingsForClub()) — created+existing beide leer
        // heißt, dass der/die angezeigten Spieler dort keine Zeile mit Position+Marktwert>0
        // haben (z.B. player_in_season noch für die falsche/andere Division angelegt). Der
        // Button tat in diesem Fall bisher stillschweigend nichts — jetzt zumindest ein Hinweis
        // statt eines wirkungslosen Klicks ohne jede Rückmeldung.
        if (!res?.created?.length && !res?.existing?.length) {
          this.addMissingError.set(
            'Keine Ratings angelegt — player_in_season der betroffenen Spieler passt vermutlich nicht zur aktuellen Division dieses Vereins.',
          );
        }
        this.loadRatings(md.id, clubId);
      },
      error: () => this.addingMissing.set(false),
    });
  }

  // ── Helpers ────────────────────────────────────────────────────
  matchdayById(id: string): Matchday | null {
    return this.matchdays().find((m) => m.id === id) ?? null;
  }

  clubById(id: string | null): Club | null {
    if (!id) return null;
    return this.bundesligaClubs().find((c) => c.id === id) ?? null;
  }

  logoUrl(club: Club): string {
    return club.logo_uploaded
      ? `https://img.die-bestesten.de/club/${club.id}.png`
      : 'img/placeholders/club.png';
  }

  private static readonly POSITION_ORDER: Record<string, number> = {
    GOALKEEPER: 0,
    DEFENDER: 1,
    MIDFIELDER: 2,
    FORWARD: 3,
  };
  posLabel(pos: string | null): string {
    return pos ? (POSITION_LABEL[pos] ?? pos) : '';
  }

  contributorPhotoUrl(managerId: string): string | null {
    return this.cache.managerPhotoUrl(managerId);
  }

  private static readonly CONTRIBUTION_LABEL: Record<string, string> = {
    create: 'Aufstellung angelegt',
    participation: 'Startelf/Eingewechselt gesetzt',
    stats: 'Statistiken eingetragen',
    note: 'Note eingetragen',
  };

  contributorTypeLabels(c: RatingContributor): string[] {
    return c.types.map((t) => RatingsDataComponent.CONTRIBUTION_LABEL[t] ?? t);
  }

  contributorTooltip = signal<RatingContributor | null>(null);
  contributorTooltipPos = signal<{ top: number; left: number } | null>(null);

  onContributorEnter(event: MouseEvent, c: RatingContributor): void {
    const rect = (event.currentTarget as HTMLElement).getBoundingClientRect();
    this.contributorTooltip.set(c);
    this.contributorTooltipPos.set({ top: rect.top, left: rect.left + rect.width / 2 });
  }

  onContributorLeave(): void {
    this.contributorTooltip.set(null);
    this.contributorTooltipPos.set(null);
  }

  private byPositionOnly = (a: PlayerRating, b: PlayerRating) => {
    const qa = RatingsDataComponent.POSITION_ORDER[a.position ?? ''] ?? 9;
    const qb = RatingsDataComponent.POSITION_ORDER[b.position ?? ''] ?? 9;
    if (qa !== qb) return qa - qb;
    return (b.price ?? 0) - (a.price ?? 0);
  };

  private byBench = (a: PlayerRating, b: PlayerRating) => {
    if (b.starting_count !== a.starting_count) return b.starting_count - a.starting_count;
    const qa = RatingsDataComponent.POSITION_ORDER[a.position ?? ''] ?? 9;
    const qb = RatingsDataComponent.POSITION_ORDER[b.position ?? ''] ?? 9;
    if (qa !== qb) return qa - qb;
    return (b.price ?? 0) - (a.price ?? 0);
  };

  startingRatings = computed(() =>
    [...this.ratings()].filter((r) => r.participation === 'starting').sort(this.byPositionOnly),
  );
  substituteRatings = computed(() =>
    [...this.ratings()].filter((r) => r.participation === 'substitute').sort(this.byPositionOnly),
  );
  benchRatings = computed(() =>
    [...this.ratings()].filter((r) => !r.participation).sort(this.byBench),
  );

  // Grouped by position (goalkeeper row, then defender, midfielder, forward) for the bench
  // card grid — byBench already sorts by starting_count DESC then price DESC within a position
  // once filtered down to it, so no extra sort is needed per group.
  benchGroups = computed(() => {
    const bench = this.benchRatings();
    return (['GOALKEEPER', 'DEFENDER', 'MIDFIELDER', 'FORWARD'] as const)
      .map((position) => ({ position, players: bench.filter((r) => r.position === position) }))
      .filter((g) => g.players.length > 0);
  });

  participationError = signal<string | null>(null);
  sdsError = signal<string | null>(null);

  private toggleBool(
    ratingId: string,
    field: 'clean_sheet' | 'red_card' | 'yellow_red_card',
    current: boolean,
  ): void {
    this.patchRating(ratingId, { [field]: current ? 0 : 1 });
  }

  toggleCleanSheet(ratingId: string, current: boolean): void {
    this.toggleBool(ratingId, 'clean_sheet', current);
  }

  toggleRedCard(ratingId: string, current: boolean): void {
    const body: any = { red_card: current ? 0 : 1 };
    if (!current) body['yellow_red_card'] = 0;
    this.patchRating(ratingId, body);
  }

  toggleYellowRedCard(ratingId: string, current: boolean): void {
    const body: any = { yellow_red_card: current ? 0 : 1 };
    if (!current) body['red_card'] = 0;
    this.patchRating(ratingId, body);
  }

  toggleSds(ratingId: string, current: boolean): void {
    const newVal = !current;
    if (newVal && this.ratings().some((r) => r.sds && r.id !== ratingId)) {
      this.sdsError.set('Pro Spieltag kann nur ein Spieler SdS sein');
      return;
    }
    this.sdsError.set(null);
    this.patchRating(ratingId, { sds: newVal ? 1 : 0 });
  }

  incrementGoals(ratingId: string, current: number): void {
    this.patchStat(ratingId, 'goals', current + 1);
  }

  decrementGoals(ratingId: string, current: number): void {
    if (current <= 0) return;
    this.patchStat(ratingId, 'goals', current - 1);
  }

  incrementAssists(ratingId: string, current: number): void {
    this.patchStat(ratingId, 'assists', current + 1);
  }

  decrementAssists(ratingId: string, current: number): void {
    if (current <= 0) return;
    this.patchStat(ratingId, 'assists', current - 1);
  }

  resetRating(ratingId: string): void {
    const reset = {
      participation: null,
      grade: null,
      goals: 0,
      assists: 0,
      clean_sheet: 0,
      sds: 0,
      red_card: 0,
      yellow_red_card: 0,
    };
    this.patchRating(ratingId, reset);
  }

  private patchStat(ratingId: string, field: 'goals' | 'assists', value: number): void {
    this.patchRating(ratingId, { [field]: value });
  }

  setParticipation(ratingId: string, value: 'starting' | 'substitute'): void {
    const limit = value === 'starting' ? 11 : 5;
    const current = this.ratings().filter(
      (r) => r.participation === value && r.id !== ratingId,
    ).length;
    if (current >= limit) {
      this.participationError.set(
        value === 'starting'
          ? `Maximal 11 Startspieler erlaubt`
          : `Maximal 5 Einwechslungen erlaubt`,
      );
      return;
    }
    this.participationError.set(null);
    // Marking a bench card as starting/substitute moves a row into a table further up the
    // page (Startelf/Eingewechselt) while removing a card further down (Nicht eingesetzt) —
    // the resulting height delta shifts the viewport out from under the user mid-click-spree.
    // If they were scrolled to the bottom, snap back there once the DOM has actually updated.
    const wasAtBottom = this.isScrolledToBottom();
    this.patchRating(ratingId, { participation: value }, () => { if (wasAtBottom) this.scrollToBottomNextFrame(); });
  }

  private isScrolledToBottom(): boolean {
    const threshold = 40;
    return window.innerHeight + window.scrollY >= document.body.offsetHeight - threshold;
  }

  private scrollToBottomNextFrame(): void {
    requestAnimationFrame(() =>
      requestAnimationFrame(() => window.scrollTo({ top: document.body.scrollHeight })),
    );
  }

  // ── CSV validation ────────────────────────────────────────────────
  allClubsDone = computed(() => {
    const clubs = this.bundesligaClubs();
    if (clubs.length === 0) return false;
    const map = this.clubStatusMap();
    return clubs.every((c) => {
      const s = map.get(c.id);
      // See clubStatusClass() — a straight-red player never gets a grade, so grade_count alone
      // would never reach 11 for that club even once fully processed.
      return s && s.grade_count + s.red_card_no_grade_count >= 11;
    });
  });

  csvValidating = signal(false);
  csvResult = signal<{
    ok: boolean;
    checked?: number;
    mismatches?: {
      kicker_id: number;
      displayname: string;
      csv_points: number;
      db_points: number | null;
      error: string;
      first_name?: string;
      last_name?: string;
      club_name?: string;
      club_id?: string;
      position?: string;
      price?: number;
    }[];
  } | null>(null);

  createdPlayerIds = signal<Map<number, string>>(new Map());
  creatingPlayers  = signal<Set<number>>(new Set());

  private findClubId(clubName: string): string | null {
    const clubs = this.pageData()?.clubs ?? [];
    const norm = (s: string) => s.toLowerCase().trim();
    const n = norm(clubName);
    return clubs.find(c =>
      norm(c.name) === n || norm(c.name).includes(n) || n.includes(norm(c.name))
    )?.id ?? null;
  }

  createPlayer(m: { kicker_id: number; displayname: string; first_name?: string; last_name?: string; club_name?: string; position?: string; price?: number }): void {
    const md = this.selectedMatchday();
    if (!md) return;
    const clubId = m.club_name ? this.findClubId(m.club_name) : null;
    this.creatingPlayers.update(s => new Set([...s, m.kicker_id]));
    this.api.post<{ id: string }>('player/create', {
      kicker_id:   m.kicker_id,
      first_name:  m.first_name,
      last_name:   m.last_name,
      displayname: m.displayname,
      season_id:   md.season_id,
      position:    m.position,
      price:       m.price,
      club_id:     clubId,
    }).subscribe({
      next: ({ id }) => {
        this.creatingPlayers.update(s => { const n = new Set(s); n.delete(m.kicker_id); return n; });
        this.createdPlayerIds.update(map => new Map([...map, [m.kicker_id, id]]));
        window.open(`/daten/player/${id}`, '_blank');
      },
      error: () => {
        this.creatingPlayers.update(s => { const n = new Set(s); n.delete(m.kicker_id); return n; });
      },
    });
  }

  csvFile = signal<File | null>(null);

  onCsvFileSelected(event: Event): void {
    const file = (event.target as HTMLInputElement).files?.[0];
    (event.target as HTMLInputElement).value = '';
    if (!file) return;
    this.csvFile.set(file);
    this.runCsvValidation(file);
  }

  /** Re-runs validation against the already-selected file, e.g. after fixing a mismatch. */
  revalidateCsv(): void {
    const file = this.csvFile();
    if (!file) return;
    this.runCsvValidation(file);
  }

  private runCsvValidation(file: File): void {
    const md = this.selectedMatchday();
    if (!md) return;
    const formData = new FormData();
    formData.append('matchday_id', md.id);
    formData.append('csv', file);
    this.csvValidating.set(true);
    this.csvResult.set(null);
    this.api.postForm<any>('player_rating/validate-csv', formData).subscribe({
      next: (res) => {
        this.csvValidating.set(false);
        this.csvResult.set(res);
      },
      error: () => {
        this.csvValidating.set(false);
        this.csvResult.set(null);
      },
    });
  }

  // ── Glücksrad "Dreh den Nils" (Admin): je Spieltag und Liga freischalten ──
  /** null = lädt bzw. nicht Admin; ready = Migration vorhanden; spins = wer das Rad bekommt und was daraus wurde */
  wheel = signal<WheelSetting | null>(null);
  wheelSaving = signal(false);
  private wheelLoad = toSignal(
    toObservable(computed(() => (this.isAdmin() ? this.selectedMatchday()?.id ?? null : null))).pipe(
      switchMap(id => id
        ? this.api.get<WheelSetting>(`matchday_summary/wheel?matchday_id=${id}`)
            .pipe(catchError(() => of(null)), startWith(null))
        : of(null)),
    ),
  );
  private wheelSync = effect(() => this.wheel.set(this.wheelLoad() ?? null));

  setWheel(enabled: boolean): void {
    const md = this.selectedMatchday();
    if (!md || this.wheelSaving()) return;
    this.wheelSaving.set(true);
    this.api.patch<{ enabled: boolean }>('matchday_summary/wheel', { matchday_id: md.id, enabled }).subscribe({
      next: r => {
        this.wheelSaving.set(false);
        this.wheel.update(w => w && { ...w, enabled: r.enabled });
      },
      error: () => {
        this.wheelSaving.set(false);
        this.wheel.update(w => w && { ...w }); // Schalter springt auf den gespeicherten Stand zurück
      },
    });
  }

  /** "×0,75" */
  wheelFactor(m: number): string { return '×' + m.toLocaleString('de-DE', { maximumFractionDigits: 2 }); }
  /** "+12" / "−3" / "±0" */
  wheelSigned(v: number): string {
    const n = Math.abs(v).toLocaleString('de-DE', { maximumFractionDigits: 2 });
    return v > 0 ? `+${n}` : v < 0 ? `−${n}` : '±0';
  }
  wheelNumber(v: number): string { return v.toLocaleString('de-DE', { maximumFractionDigits: 2 }); }

  // ── Matchday close ────────────────────────────────────────────────
  closingMatchday = signal(false);

  closeMatchday(): void {
    const md = this.selectedMatchday();
    if (!md || this.closingMatchday()) return;
    this.closingMatchday.set(true);
    this.api.patch<any>(`matchday/${md.id}`, { completed: true }).subscribe({
      next: () => {
        this.closingMatchday.set(false);
        this.csvResult.set(null);
        this.csvFile.set(null);
        this.selectedMatchday.set({ ...md, completed: true } as Matchday);
        this.pageRefresh.update((v) => v + 1);
      },
      error: () => this.closingMatchday.set(false),
    });
  }

  // ── Bulk lineup import ────────────────────────────────────────────
  bulkInput = signal('');
  bulkResult = signal<{ matched: string[]; already: string[]; unmatched: string[] } | null>(null);

  /**
   * Startelf aus eingefügtem Text übernehmen. Trägt jemand anderes gleichzeitig einzeln ein, ergänzt das nur die
   * Fehlenden: wer schon in der Startelf steht, wird übersprungen (kein PATCH → kein Eintrag, keine Lukate),
   * höchstens bis 11; was ein anderer im selben Moment gesetzt hat, fängt der "first wins"-Check der API ab.
   */
  parseBulkLineup(): void {
    const tokens = this.extractNames(this.bulkInput());
    if (!tokens.length) return;

    const matched: string[] = [];
    const already: string[] = [];
    const unmatched: string[] = [];
    const seen = new Set<string>();

    const alreadyStarting = this.ratings().filter((r) => r.participation === 'starting').length;
    let newlyAssigned = 0;

    for (const token of tokens) {
      const player = this.findBestMatch(token);
      if (!player) {
        unmatched.push(token);
        continue;
      }
      if (seen.has(player.id)) continue; // derselbe Spieler doppelt im Text
      seen.add(player.id);
      if (player.participation === 'starting') {
        already.push(player.displayname);
        continue;
      }
      if (alreadyStarting + newlyAssigned >= 11) {
        unmatched.push(token);
        continue;
      }
      newlyAssigned++;
      matched.push(player.displayname);
      this.patchRating(player.id, { participation: 'starting' });
    }

    this.bulkResult.set({ matched, already, unmatched });
    this.bulkInput.set('');
  }

  private extractNames(text: string): string[] {
    const lines = text
      .split(/\n+/)
      .map((l) => l.trim())
      .filter((l) => l.length > 0);

    // Find the Startelf line; fall back to first non-Bank line
    const startelfLine =
      lines.find((l) => /^startelf/i.test(l)) ?? lines.find((l) => !/^bank/i.test(l)) ?? '';

    // Strip label prefix ("Startelf: ") if present
    const cleaned = startelfLine.replace(/^[^:]*:\s*/, '').trim();

    return cleaned
      .split(/\s*[–—,]\s*/)
      .map((s) => s.trim())
      .filter((s) => s.length > 1);
  }

  private findBestMatch(token: string): PlayerRating | null {
    const norm = this.normalize(token);
    const pool = this.ratings();

    const exact = pool.find(
      (r) => this.normalize(r.last_name ?? '') === norm || this.normalize(r.displayname) === norm,
    );
    if (exact) return exact;

    // Der Anbieter schreibt manchmal nur den Vornamen ("Jobe"): kein Nachname passt → genau ein Spieler mit
    // diesem Vornamen im Kader? Bei mehreren gleichen Vornamen lieber gar keinen als den falschen.
    const byFirst = pool.filter((r) => this.normalize(r.first_name ?? '') === norm);
    if (byFirst.length === 1) return byFirst[0];

    const partial = pool.find((r) => {
      const ln = this.normalize(r.last_name ?? '');
      return ln && (ln.includes(norm) || norm.includes(ln));
    });
    if (partial) return partial;

    const words = norm.split(/\s+/).filter((w) => w.length > 2);
    return (
      pool.find((r) => {
        const dn = this.normalize(r.displayname).split(/\s+/);
        return words.some((w) => dn.some((dw) => dw === w || dw.includes(w) || w.includes(dw)));
      }) ?? null
    );
  }

  /**
   * Namen vergleichbar machen, egal wie Anbieter und DB Sonderzeichen schreiben: "Gr\u00f8nb\u00e6k" (Anbieter) und
   * "Gr\u00f6nbaek" (DB) werden beide zu "gronbak", "M\u00fcller"/"Mueller" zu "muller". Buchstaben ohne Zerlegung in
   * Grundbuchstabe + Akzent (\u00f8, \u00e6, \u00df, \u0142 \u2026) werden ersetzt, Akzente entfernt, danach ae/oe/ue auf a/o/u
   * zusammengezogen (auf beiden Seiten gleich); Bindestriche/Apostrophe/Punkte z\u00e4hlen nicht.
   */
  private normalize(s: string): string {
    const special: Record<string, string> = {
      '\u00f8': 'o', '\u00e6': 'ae', '\u0153': 'oe', '\u00df': 'ss', '\u0142': 'l', '\u0111': 'd', '\u00f0': 'd', '\u00fe': 'th', '\u0131': 'i', '\u0127': 'h',
    };
    return (s ?? '')
      .toLowerCase()
      .replace(/[\u00f8\u00e6\u0153\u00df\u0142\u0111\u00f0\u00fe\u0131\u0127]/g, (c) => special[c])
      .normalize('NFD')
      .replace(/[\u0300-\u036f]/g, '')
      .replace(/ae/g, 'a').replace(/oe/g, 'o').replace(/ue/g, 'u')
      .replace(/['\u2019`\u00b4.]/g, '')
      .replace(/-/g, ' ')
      .replace(/\s+/g, ' ')
      .trim();
  }

  gradeVar(grade: number | null): string {
    if (!grade) return 'var(--grade-unset)';
    const key = Math.round(grade * 2) * 5; // 1.0→10, 1.5→15, …, 6.0→60
    return `var(--grade-${key})`;
  }

  // ── Grade picker ────────────────────────────────────────────────
  readonly GRADES = [1.0, 1.5, 2.0, 2.5, 3.0, 3.5, 4.0, 4.5, 5.0, 5.5, 6.0];
  gradePickerRatingId = signal<string | null>(null);

  @HostListener('document:click')
  onDocumentClick(): void {
    this.gradePickerRatingId.set(null);
  }

  openGradePicker(ratingId: string): void {
    this.gradePickerRatingId.set(this.gradePickerRatingId() === ratingId ? null : ratingId);
  }

  closeGradePicker(): void {
    this.gradePickerRatingId.set(null);
  }

  selectGrade(ratingId: string, grade: number): void {
    this.gradePickerRatingId.set(null);
    this.patchRating(ratingId, { grade });
  }

  clearGrade(ratingId: string): void {
    this.gradePickerRatingId.set(null);
    this.patchRating(ratingId, { grade: null });
  }

  range(n: number | null): number[] {
    if (!n || n <= 0) return [];
    return Array.from({ length: n }, (_, i) => i);
  }
}
