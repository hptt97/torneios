
document.addEventListener('DOMContentLoaded', () => {
  const teams = document.getElementById('teams_count');
  const groups = document.getElementById('groups_count');
  const placement = document.getElementById('placement_mode');

  const allowedMap = {
    8: [2, 4],
    16: [2, 4, 8],
    24: [4, 6, 8],
    32: [4, 8]
  };

  const knockoutSizes = [2, 4, 8, 16, 32];

  function allowedPlacements(teamCount, groupsCount) {
    const sizes = [];
    const groupSize = Math.floor(teamCount / groupsCount);
    knockoutSizes.forEach((size) => {
      if (size > teamCount) return;
      if (size < groupsCount) return;
      const base = Math.floor(size / groupsCount);
      if (base < 1) return;
      if (base > groupSize) return;
      sizes.push(`top${size}`);
    });
    return sizes.length ? sizes : ['top2'];
  }

  function syncGroups() {
    if (!teams || !groups) return;
    const t = parseInt(teams.value || '16', 10);
    const allowed = allowedMap[t] || [2, 4];
    [...groups.options].forEach(opt => {
      const val = parseInt(opt.value, 10);
      opt.hidden = !allowed.includes(val);
    });
    if (!allowed.includes(parseInt(groups.value, 10))) {
      groups.value = String(allowed[0]);
    }
  }

  function syncPlacements() {
    if (!teams || !groups || !placement) return;
    const t = parseInt(teams.value || '16', 10);
    const g = parseInt(groups.value || '4', 10);
    const allowed = allowedPlacements(t, g);
    [...placement.options].forEach(opt => {
      opt.hidden = !allowed.includes(opt.value);
    });
    if (!allowed.includes(placement.value)) {
      placement.value = allowed[allowed.length - 1];
    }
  }

  function syncAll() {
    syncGroups();
    syncPlacements();
  }

  if (teams && groups) {
    teams.addEventListener('change', syncAll);
    groups.addEventListener('change', syncPlacements);
    syncAll();
  }

  function initTeamNameAutosave() {
    const inputs = [...document.querySelectorAll('.team-name-input[data-team-id]')];
    if (!inputs.length) return;

    const debounceMs = 350;
    const timers = new Map();
    const controllers = new Map();
    let isNavigatingAfterSave = false;

    function normalizeValue(value) {
      return String(value || '').trim();
    }

    function isDirty(input) {
      return normalizeValue(input.value) !== (input.dataset.lastSaved || '');
    }

    function getStatusNode(input) {
      const wrap = input.closest('.team-name-wrap');
      return wrap ? wrap.querySelector('.team-save-status') : null;
    }

    function setStatus(input, text, state = '') {
      const node = getStatusNode(input);
      if (!node) return;
      node.textContent = text;
      node.className = `team-save-status${state ? ` ${state}` : ''}`;
    }

    async function saveName(input, options = {}) {
      const keepalive = Boolean(options.keepalive);
      const silent = Boolean(options.silent);
      const teamId = input.dataset.teamId || '';
      const name = normalizeValue(input.value);
      if (!teamId) return;
      if (!name) {
        if (!silent) setStatus(input, 'Nome vazio', 'error');
        return;
      }
      if (!isDirty(input)) {
        return;
      }

      const previousController = controllers.get(input);
      if (previousController) previousController.abort();

      const controller = new AbortController();
      controllers.set(input, controller);
      if (!silent) setStatus(input, 'A guardar...', 'saving');

      const body = new URLSearchParams();
      body.set('autosave_team_name', '1');
      body.set('team_id', teamId);
      body.set('team_name', name);

      try {
        const response = await fetch(window.location.pathname + window.location.search, {
          method: 'POST',
          headers: {
            'Accept': 'application/json',
            'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
            'X-Requested-With': 'XMLHttpRequest'
          },
          body: body.toString(),
          keepalive,
          signal: controller.signal
        });

        if (!response.ok) throw new Error('save_failed');
        const payload = await response.json();
        if (!payload || payload.ok !== true) throw new Error('save_failed');

        input.value = payload.name || name;
        input.dataset.lastSaved = normalizeValue(input.value);
        if (!silent) setStatus(input, 'Guardado', 'saved');
      } catch (error) {
        if (error && error.name === 'AbortError') return;
        if (!silent) setStatus(input, 'Erro ao guardar', 'error');
      } finally {
        if (controllers.get(input) === controller) {
          controllers.delete(input);
        }
      }
    }

    inputs.forEach((input) => {
      input.dataset.lastSaved = input.value.trim();

      input.addEventListener('input', () => {
        if (isNavigatingAfterSave) return;
        const existing = timers.get(input);
        if (existing) clearTimeout(existing);
        setStatus(input, 'A editar...');
        timers.set(input, setTimeout(() => {
          saveName(input);
          timers.delete(input);
        }, debounceMs));
      });

      input.addEventListener('blur', () => {
        if (isNavigatingAfterSave) return;
        const existing = timers.get(input);
        if (existing) {
          clearTimeout(existing);
          timers.delete(input);
        }
        saveName(input);
      });

      input.addEventListener('change', () => {
        if (isNavigatingAfterSave) return;
        const existing = timers.get(input);
        if (existing) {
          clearTimeout(existing);
          timers.delete(input);
        }
        saveName(input);
      });

      input.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
          event.preventDefault();
          input.blur();
        }
      });
    });

    function flushPendingSaves(options = {}) {
      const keepalive = Boolean(options.keepalive);
      const dirty = inputs.filter(isDirty);
      if (!dirty.length) return Promise.resolve();
      return Promise.all(dirty.map((input) => saveName(input, { keepalive, silent: true })));
    }

    document.addEventListener('click', (event) => {
      if (isNavigatingAfterSave) return;
      const link = event.target.closest('a[href]');
      if (!link) return;
      if (event.defaultPrevented) return;
      if (event.button !== 0) return;
      if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
      if (link.target && link.target !== '_self') return;

      const href = link.getAttribute('href') || '';
      if (!href || href.startsWith('#') || href.startsWith('javascript:')) return;

      const url = new URL(link.href, window.location.href);
      if (url.origin !== window.location.origin) return;

      const hasDirty = inputs.some(isDirty);
      if (!hasDirty) return;

      event.preventDefault();
      isNavigatingAfterSave = true;
      flushPendingSaves({ keepalive: true }).finally(() => {
        window.location.href = link.href;
      });
    });

    window.addEventListener('pagehide', () => {
      inputs.forEach((input) => {
        if (!isDirty(input)) return;
        saveName(input, { keepalive: true, silent: true });
      });
    });
  }

  function initMatchScoreAutosave() {
    const cards = [...document.querySelectorAll('.autosave-match[data-match-id]')];
    if (!cards.length) return;

    const debounceMs = 320;
    const timers = new Map();
    const controllers = new Map();
    let isNavigatingAfterSave = false;
    const tournamentId = new URL(window.location.href).searchParams.get('id') || '0';
    const round16PromptKey = `s7_round16_prompt_${tournamentId}`;
    let round16PromptShown = false;

    function normalizeScore(value) {
      return String(value || '').trim();
    }

    function escapeHtml(value) {
      return String(value || '').replace(/[&<>"']/g, (ch) => {
        if (ch === '&') return '&amp;';
        if (ch === '<') return '&lt;';
        if (ch === '>') return '&gt;';
        if (ch === '"') return '&quot;';
        return '&#39;';
      });
    }

    function updateGroupMiniStandings(card, groupTable, qualifiersPerGroup) {
      if (!Array.isArray(groupTable)) return;
      const block = card.closest('.sub-block');
      if (!block) return;
      const tbody = block.querySelector('.mini-standings-table tbody');
      if (!tbody) return;

      if (!groupTable.length) {
        tbody.innerHTML = '<tr><td colspan="4">Sem dados.</td></tr>';
        return;
      }

      const qualifiers = Number.isFinite(Number(qualifiersPerGroup))
        ? Math.max(0, parseInt(String(qualifiersPerGroup), 10))
        : 0;

      tbody.innerHTML = groupTable.map((row, index) => {
        const pos = index + 1;
        const isQualified = qualifiers > 0 && pos <= qualifiers;
        const teamName = escapeHtml(row && row.team_name ? row.team_name : '');
        const played = Number.isFinite(Number(row && row.p)) ? parseInt(String(row.p), 10) : 0;
        const pts = Number.isFinite(Number(row && row.pts)) ? parseInt(String(row.pts), 10) : 0;
        return `
          <tr class="${isQualified ? 'mini-row-qualified' : ''}">
            <td>${pos}</td>
            <td><span class="mini-team-name">${teamName}</span></td>
            <td>${played}</td>
            <td><strong>${pts}</strong></td>
          </tr>
        `;
      }).join('');
    }

    function updateKnockoutCards(knockoutUpdates) {
      if (!Array.isArray(knockoutUpdates) || !knockoutUpdates.length) return;
      let changed = false;
      knockoutUpdates.forEach((row) => {
        const matchId = row && row.match_id !== undefined && row.match_id !== null ? String(row.match_id) : '';
        if (!matchId) return;
        const targetCard = document.querySelector(`.autosave-match[data-match-id="${matchId}"]`);
        if (!targetCard) return;
        const teamRows = targetCard.querySelectorAll('.team-row');
        if (teamRows[0] && typeof row.home_html === 'string') {
          teamRows[0].innerHTML = row.home_html;
          changed = true;
        }
        if (teamRows[1] && typeof row.away_html === 'string') {
          teamRows[1].innerHTML = row.away_html;
          changed = true;
        }
      });
      if (changed) {
        initLogoFallbacks();
      }
    }

    function getInputs(card) {
      return {
        home: card.querySelector('input[name="home_score"]'),
        away: card.querySelector('input[name="away_score"]'),
        etHome: card.querySelector('input[name="et_home_score"]'),
        etAway: card.querySelector('input[name="et_away_score"]'),
        penHome: card.querySelector('input[name="pen_home_score"]'),
        penAway: card.querySelector('input[name="pen_away_score"]'),
      };
    }

    function readScores(card) {
      const { home, away, etHome, etAway, penHome, penAway } = getInputs(card);
      return {
        home: normalizeScore(home ? home.value : ''),
        away: normalizeScore(away ? away.value : ''),
        etHome: normalizeScore(etHome ? etHome.value : ''),
        etAway: normalizeScore(etAway ? etAway.value : ''),
        penHome: normalizeScore(penHome ? penHome.value : ''),
        penAway: normalizeScore(penAway ? penAway.value : ''),
      };
    }

    function setSavedState(card, scores) {
      card.dataset.lastHome = scores.home;
      card.dataset.lastAway = scores.away;
      card.dataset.lastEtHome = scores.etHome;
      card.dataset.lastEtAway = scores.etAway;
      card.dataset.lastPenHome = scores.penHome;
      card.dataset.lastPenAway = scores.penAway;
    }

    function isDirty(card) {
      const scores = readScores(card);
      return (
        scores.home !== (card.dataset.lastHome || '')
        || scores.away !== (card.dataset.lastAway || '')
        || scores.etHome !== (card.dataset.lastEtHome || '')
        || scores.etAway !== (card.dataset.lastEtAway || '')
        || scores.penHome !== (card.dataset.lastPenHome || '')
        || scores.penAway !== (card.dataset.lastPenAway || '')
      );
    }

    function getStatusNode(card) {
      return card.querySelector('.match-save-status');
    }

    function setStatus(card, text, state = '') {
      const node = getStatusNode(card);
      if (!node) return;
      node.textContent = text;
      node.className = `match-save-status${state ? ` ${state}` : ''}`;
    }

    function setRound16PromptSeen() {
      try {
        window.sessionStorage.setItem(round16PromptKey, '1');
      } catch (e) {
        // ignore storage failures
      }
    }

    function wasRound16PromptSeen() {
      try {
        return window.sessionStorage.getItem(round16PromptKey) === '1';
      } catch (e) {
        return false;
      }
    }

    function showRound16KickoffOverlay() {
      if (round16PromptShown || wasRound16PromptSeen()) return;
      round16PromptShown = true;
      setRound16PromptSeen();

      const overlay = document.createElement('div');
      overlay.className = 'draw-overlay';
      overlay.innerHTML = `
        <div class="draw-overlay-card round16-kickoff-card">
          <div class="draw-head">
            <h2>Fase de grupos concluida</h2>
            <p class="draw-status">Tudo pronto para o sorteio dos oitavos de final estilo UEFA TV.</p>
          </div>
          <div class="round16-kickoff-flow" aria-hidden="true">
            <div class="round16-kickoff-step"><strong>Oitavos</strong><small>16 clubes</small></div>
            <span class="round16-kickoff-arrow">></span>
            <div class="round16-kickoff-step"><strong>Quartos</strong><small>8 clubes</small></div>
            <span class="round16-kickoff-arrow">></span>
            <div class="round16-kickoff-step"><strong>Meias</strong><small>4 clubes</small></div>
            <span class="round16-kickoff-arrow">></span>
            <div class="round16-kickoff-step"><strong>Final</strong><small>2 clubes</small></div>
          </div>
          <ul class="round16-kickoff-rules">
            <li>Os primeiros classificados jogam contra os segundos.</li>
            <li>O sorteio tenta evitar clubes do mesmo grupo e do mesmo pais.</li>
            <li>Os vencedores dos oitavos passam automaticamente aos quartos.</li>
          </ul>
          <div class="draw-actions">
            <button type="button" class="btn ghost js-close-round16-kickoff">Fechar</button>
            <button type="button" class="btn primary js-start-round16-draw">Iniciar sorteio dos oitavos</button>
          </div>
        </div>
      `;

      document.body.appendChild(overlay);
      requestAnimationFrame(() => overlay.classList.add('open'));

      const closeButton = overlay.querySelector('.js-close-round16-kickoff');
      const startButton = overlay.querySelector('.js-start-round16-draw');

      if (closeButton) {
        closeButton.addEventListener('click', () => {
          overlay.remove();
        });
      }

      if (startButton) {
        startButton.addEventListener('click', () => {
          const url = new URL(window.location.href);
          url.searchParams.set('tab', 'bracket');
          url.searchParams.set('auto_draw_round16', '1');
          url.searchParams.delete('draw_error');
          window.location.href = url.toString();
        });
      }
    }

    async function saveCard(card, options = {}) {
      const keepalive = Boolean(options.keepalive);
      const silent = Boolean(options.silent);
      const matchId = card.dataset.matchId || '';
      if (!matchId) return;
      if (!isDirty(card)) return;

      const previousController = controllers.get(card);
      if (previousController) previousController.abort();

      const controller = new AbortController();
      controllers.set(card, controller);
      if (!silent) setStatus(card, 'A guardar...', 'saving');

      const currentScores = readScores(card);
      const body = new URLSearchParams();
      body.set('autosave_match_score', '1');
      body.set('match_id', matchId);
      body.set('home_score', currentScores.home);
      body.set('away_score', currentScores.away);
      body.set('et_home_score', currentScores.etHome);
      body.set('et_away_score', currentScores.etAway);
      body.set('pen_home_score', currentScores.penHome);
      body.set('pen_away_score', currentScores.penAway);

      try {
        const response = await fetch(window.location.pathname + window.location.search, {
          method: 'POST',
          headers: {
            'Accept': 'application/json',
            'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
            'X-Requested-With': 'XMLHttpRequest',
          },
          body: body.toString(),
          keepalive,
          signal: controller.signal,
        });

        if (!response.ok) throw new Error('save_failed');
        const payload = await response.json();
        if (!payload || payload.ok !== true) throw new Error('save_failed');

        const nextHome = payload.home_score === null || payload.home_score === undefined ? '' : String(payload.home_score);
        const nextAway = payload.away_score === null || payload.away_score === undefined ? '' : String(payload.away_score);
        const nextEtHome = payload.et_home_score === null || payload.et_home_score === undefined ? '' : String(payload.et_home_score);
        const nextEtAway = payload.et_away_score === null || payload.et_away_score === undefined ? '' : String(payload.et_away_score);
        const nextPenHome = payload.pen_home_score === null || payload.pen_home_score === undefined ? '' : String(payload.pen_home_score);
        const nextPenAway = payload.pen_away_score === null || payload.pen_away_score === undefined ? '' : String(payload.pen_away_score);
        const { home, away, etHome, etAway, penHome, penAway } = getInputs(card);
        if (home) home.value = nextHome;
        if (away) away.value = nextAway;
        if (etHome) etHome.value = nextEtHome;
        if (etAway) etAway.value = nextEtAway;
        if (penHome) penHome.value = nextPenHome;
        if (penAway) penAway.value = nextPenAway;
        setSavedState(card, {
          home: nextHome,
          away: nextAway,
          etHome: nextEtHome,
          etAway: nextEtAway,
          penHome: nextPenHome,
          penAway: nextPenAway,
        });
        updateGroupMiniStandings(card, payload.group_table, payload.qualifiers_per_group);
        updateKnockoutCards(payload.knockout_updates);
        if (!silent && payload.group_stage_completed === true && payload.round16_draw_available === true) {
          showRound16KickoffOverlay();
        }
        if (!silent) setStatus(card, 'Guardado', 'saved');
      } catch (error) {
        if (error && error.name === 'AbortError') return;
        if (!silent) setStatus(card, 'Erro ao guardar', 'error');
      } finally {
        if (controllers.get(card) === controller) {
          controllers.delete(card);
        }
      }
    }

    cards.forEach((card) => {
      setSavedState(card, readScores(card));
      const { home, away, etHome, etAway, penHome, penAway } = getInputs(card);
      [home, away, etHome, etAway, penHome, penAway].forEach((input) => {
        if (!input) return;

        input.addEventListener('input', () => {
          if (isNavigatingAfterSave) return;
          const existing = timers.get(card);
          if (existing) clearTimeout(existing);
          setStatus(card, 'A editar...');
          timers.set(card, setTimeout(() => {
            saveCard(card);
            timers.delete(card);
          }, debounceMs));
        });

        input.addEventListener('blur', () => {
          if (isNavigatingAfterSave) return;
          const existing = timers.get(card);
          if (existing) {
            clearTimeout(existing);
            timers.delete(card);
          }
          saveCard(card);
        });

        input.addEventListener('change', () => {
          if (isNavigatingAfterSave) return;
          const existing = timers.get(card);
          if (existing) {
            clearTimeout(existing);
            timers.delete(card);
          }
          saveCard(card);
        });

        input.addEventListener('keydown', (event) => {
          if (event.key === 'Enter') {
            event.preventDefault();
            input.blur();
          }
        });
      });
    });

    function flushPendingSaves(options = {}) {
      const keepalive = Boolean(options.keepalive);
      const dirty = cards.filter(isDirty);
      if (!dirty.length) return Promise.resolve();
      return Promise.all(dirty.map((card) => saveCard(card, { keepalive, silent: true })));
    }

    document.addEventListener('click', (event) => {
      if (isNavigatingAfterSave) return;
      const link = event.target.closest('a[href]');
      if (!link) return;
      if (event.defaultPrevented) return;
      if (event.button !== 0) return;
      if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
      if (link.target && link.target !== '_self') return;

      const href = link.getAttribute('href') || '';
      if (!href || href.startsWith('#') || href.startsWith('javascript:')) return;

      const url = new URL(link.href, window.location.href);
      if (url.origin !== window.location.origin) return;

      const hasDirty = cards.some(isDirty);
      if (!hasDirty) return;

      event.preventDefault();
      isNavigatingAfterSave = true;
      flushPendingSaves({ keepalive: true }).finally(() => {
        window.location.href = link.href;
      });
    });

    window.addEventListener('pagehide', () => {
      cards.forEach((card) => {
        if (!isDirty(card)) return;
        saveCard(card, { keepalive: true, silent: true });
      });
    });
  }

  function initTeamCatalogSelectors() {
    const selectors = [...document.querySelectorAll('.team-catalog-select[data-target-input]')];
    if (!selectors.length) return;

    function normalizeValue(value) {
      return String(value || '').trim();
    }

    selectors.forEach((select) => {
      const targetId = select.dataset.targetInput || '';
      const input = targetId ? document.getElementById(targetId) : null;
      if (!input) return;

      const syncSelectFromInput = () => {
        const current = normalizeValue(input.value);
        const hasMatch = [...select.options].some((opt) => normalizeValue(opt.value) === current && current !== '');
        select.value = hasMatch ? input.value : '';
      };

      select.addEventListener('change', () => {
        if (!select.value) return;
        input.value = select.value;
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
      });

      input.addEventListener('input', syncSelectFromInput);
      syncSelectFromInput();
    });
  }

  function initBracketDrawAnimation() {
    const bracket = document.querySelector('.bracket[data-draw-animation="1"]');
    if (!bracket) return;

    const rounds = [...bracket.querySelectorAll('.bracket-round')];
    if (!rounds.length) return;

    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      return;
    }

    bracket.classList.add('draw-anim-ready');
    const baseDelay = 120;
    const roundStep = 280;
    const matchStep = 120;

    rounds.forEach((round, roundIndex) => {
      const roundDelay = baseDelay + (roundIndex * roundStep);
      window.setTimeout(() => {
        round.classList.add('is-visible');
      }, roundDelay);

      const matches = [...round.querySelectorAll('.bracket-match')];
      matches.forEach((match, matchIndex) => {
        window.setTimeout(() => {
          match.classList.add('is-visible');
        }, roundDelay + 90 + (matchIndex * matchStep));
      });
    });
  }

  function initLogoFallbacks() {
    const images = [...document.querySelectorAll('img[data-logo-fallback], .team-ident-logo img, .team-logo img')];
    if (!images.length) return;

    function showFallback(image) {
      const wrap = image.closest('.team-ident-logo, .team-logo');
      if (!wrap) return;
      wrap.classList.add('is-fallback');
    }

    images.forEach((image) => {
      if (!image || image.dataset.logoFallbackBound === '1') return;
      image.dataset.logoFallbackBound = '1';

      image.addEventListener('error', () => {
        const fallbackSrc = image.getAttribute('data-logo-fallback') || '';
        if (fallbackSrc && image.dataset.logoFallbackTried !== '1') {
          image.dataset.logoFallbackTried = '1';
          image.src = fallbackSrc;
          return;
        }
        showFallback(image);
      });

      if (image.complete && image.naturalWidth === 0) {
        const fallbackSrc = image.getAttribute('data-logo-fallback') || '';
        if (fallbackSrc && image.dataset.logoFallbackTried !== '1') {
          image.dataset.logoFallbackTried = '1';
          image.src = fallbackSrc;
        } else {
          showFallback(image);
        }
      }
    });
  }

  function initRoundOf16DrawAnimation() {
    const form = document.querySelector('.draw-oitavos-form');
    if (!form) return;
    const button = form.querySelector('button[name="draw_round16_uefa"]');
    const manualCheckbox = form.querySelector('input[name="draw_round16_manual"]');
    if (!button) return;

    function teamInitials(name) {
      const safe = String(name || '').trim();
      if (!safe) return 'T';
      const parts = safe.split(/\s+/).slice(0, 2);
      const letters = parts.map((part) => part[0] || '').join('').toUpperCase();
      return letters || safe.slice(0, 1).toUpperCase();
    }

    function teamPoolKey(team) {
      const teamId = Number.isFinite(Number(team && team.id)) ? parseInt(String(team.id), 10) : 0;
      if (teamId > 0) return `id${teamId}`;
      const seed = String(team && team.seed ? team.seed : '');
      const name = String(team && team.name ? team.name : '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '');
      return `${seed || 'seed'}-${name || 'team'}`;
    }

    function renderDrawTeam(team) {
      const wrap = document.createElement('div');
      wrap.className = 'uefa-draw-team';

      const logoWrap = document.createElement('span');
      logoWrap.className = 'draw-team-logo';
      if (team.logo) {
        const image = document.createElement('img');
        image.src = team.logo;
        image.alt = team.name || '';
        image.addEventListener('error', () => {
          logoWrap.innerHTML = '';
          const initials = document.createElement('span');
          initials.textContent = teamInitials(team.name);
          logoWrap.appendChild(initials);
        });
        logoWrap.appendChild(image);
      } else {
        const initials = document.createElement('span');
        initials.textContent = teamInitials(team.name);
        logoWrap.appendChild(initials);
      }

      const copy = document.createElement('span');
      copy.className = 'draw-team-copy';
      const name = document.createElement('strong');
      name.textContent = team.name || 'TBD';
      copy.appendChild(name);
      if (team.country) {
        const country = document.createElement('small');
        country.textContent = team.country;
        copy.appendChild(country);
      }

      wrap.appendChild(logoWrap);
      wrap.appendChild(copy);
      return wrap;
    }

    function renderSeedItem(entry) {
      const team = entry && entry.team ? entry.team : {};
      const item = document.createElement('li');
      item.className = 'uefa-seed-item';
      item.dataset.poolKey = entry && entry.key ? entry.key : '';

      const seed = document.createElement('span');
      seed.className = 'uefa-seed-tag';
      seed.textContent = team.seed || '-';

      const teamNode = renderDrawTeam(team);
      item.appendChild(seed);
      item.appendChild(teamNode);
      return item;
    }

    function pendingSeedCount(entries) {
      return (Array.isArray(entries) ? entries : []).reduce(
        (count, entry) => count + (entry && entry.drawn ? 0 : 1),
        0
      );
    }

    function buildSeedPools(matches) {
      const winnersMap = new Map();
      const runnersMap = new Map();

      (Array.isArray(matches) ? matches : []).forEach((match) => {
        const home = match && match.home ? match.home : {};
        const away = match && match.away ? match.away : {};

        const homeKey = teamPoolKey(home);
        const awayKey = teamPoolKey(away);

        if (homeKey && !winnersMap.has(homeKey)) {
          winnersMap.set(homeKey, {
            key: homeKey,
            team: Object.assign({}, home),
            drawn: false,
          });
        }
        if (awayKey && !runnersMap.has(awayKey)) {
          runnersMap.set(awayKey, {
            key: awayKey,
            team: Object.assign({}, away),
            drawn: false,
          });
        }
      });

      return {
        winners: [...winnersMap.values()],
        runners: [...runnersMap.values()],
      };
    }

    function renderMatchItem(match) {
      const item = document.createElement('li');
      item.className = 'uefa-draw-match';

      const home = document.createElement('div');
      home.className = 'uefa-draw-side is-home';
      const homeSeed = document.createElement('span');
      homeSeed.className = 'uefa-draw-seed';
      homeSeed.textContent = match.home && match.home.seed ? match.home.seed : '-';
      home.appendChild(homeSeed);
      home.appendChild(renderDrawTeam(match.home || {}));

      const away = document.createElement('div');
      away.className = 'uefa-draw-side is-away';
      const awaySeed = document.createElement('span');
      awaySeed.className = 'uefa-draw-seed';
      awaySeed.textContent = match.away && match.away.seed ? match.away.seed : '-';
      away.appendChild(awaySeed);
      away.appendChild(renderDrawTeam(match.away || {}));

      const vs = document.createElement('span');
      vs.className = 'uefa-draw-vs';
      vs.textContent = 'vs';

      item.appendChild(home);
      item.appendChild(vs);
      item.appendChild(away);
      return item;
    }

    function renderSeedPools(overlay, pools) {
      const winnersList = overlay.querySelector('.uefa-seed-list[data-seed-list="winners"]');
      const runnersList = overlay.querySelector('.uefa-seed-list[data-seed-list="runners"]');
      const winnersCount = overlay.querySelector('[data-seed-count="winners"]');
      const runnersCount = overlay.querySelector('[data-seed-count="runners"]');

      if (winnersList) {
        winnersList.innerHTML = '';
        (Array.isArray(pools.winners) ? pools.winners : []).forEach((entry) => {
          if (entry && !entry.drawn) {
            winnersList.appendChild(renderSeedItem(entry));
          }
        });
      }
      if (runnersList) {
        runnersList.innerHTML = '';
        (Array.isArray(pools.runners) ? pools.runners : []).forEach((entry) => {
          if (entry && !entry.drawn) {
            runnersList.appendChild(renderSeedItem(entry));
          }
        });
      }
      if (winnersCount) {
        winnersCount.textContent = `${pendingSeedCount(pools.winners)} por sortear`;
      }
      if (runnersCount) {
        runnersCount.textContent = `${pendingSeedCount(pools.runners)} por sortear`;
      }
    }

    function markSeedDrawn(overlay, pools, kind, key) {
      if (!key) return;
      const entries = kind === 'winners' ? pools.winners : pools.runners;
      const entry = (Array.isArray(entries) ? entries : []).find((row) => row && row.key === key);
      if (!entry || entry.drawn) return;
      entry.drawn = true;

      const list = overlay.querySelector(`.uefa-seed-list[data-seed-list="${kind}"]`);
      if (list) {
        const items = [...list.querySelectorAll('.uefa-seed-item')];
        const node = items.find((item) => item.dataset.poolKey === key);
        if (node) {
          node.classList.add('is-drawn');
          window.setTimeout(() => {
            if (node.parentNode) node.parentNode.removeChild(node);
          }, 260);
        }
      }

      const countNode = overlay.querySelector(`[data-seed-count="${kind}"]`);
      if (countNode) {
        countNode.textContent = `${pendingSeedCount(entries)} por sortear`;
      }
    }

    function markHomeSeedDrawn(overlay, pools, match) {
      const home = match && match.home ? match.home : {};
      markSeedDrawn(overlay, pools, 'winners', teamPoolKey(home));
    }

    function markAwaySeedDrawn(overlay, pools, match) {
      const away = match && match.away ? match.away : {};
      markSeedDrawn(overlay, pools, 'runners', teamPoolKey(away));
    }

    function createOverlay(pools) {
      const overlay = document.createElement('div');
      overlay.className = 'draw-overlay';
      overlay.innerHTML = `
        <div class="draw-overlay-card uefa-show-card">
          <div class="draw-head">
            <h2>Sorteio dos oitavos</h2>
            <p class="draw-status">A preparar...</p>
          </div>
          <div class="uefa-show-roadmap">
            <span class="uefa-stage-pill active">Oitavos</span>
            <span class="uefa-stage-dot"></span>
            <span class="uefa-stage-pill">Quartos</span>
            <span class="uefa-stage-dot"></span>
            <span class="uefa-stage-pill">Meias</span>
            <span class="uefa-stage-dot"></span>
            <span class="uefa-stage-pill">Final</span>
          </div>
          <div class="uefa-show-layout">
            <aside class="uefa-seed-panel">
              <div class="uefa-seed-head">
                <h3>Pote 1</h3>
                <small data-seed-count="winners"></small>
              </div>
              <ul class="uefa-seed-list" data-seed-list="winners"></ul>
            </aside>
            <section class="uefa-show-center">
              <div class="uefa-center-label">
                <span>Sorteio live</span>
                <small>1o dos grupos vs 2o dos grupos</small>
              </div>
              <ul class="uefa-draw-list uefa-draw-grid"></ul>
            </section>
            <aside class="uefa-seed-panel">
              <div class="uefa-seed-head">
                <h3>Pote 2</h3>
                <small data-seed-count="runners"></small>
              </div>
              <ul class="uefa-seed-list" data-seed-list="runners"></ul>
            </aside>
          </div>
          <div class="draw-actions"></div>
        </div>
      `;
      document.body.appendChild(overlay);
      requestAnimationFrame(() => overlay.classList.add('open'));
      renderSeedPools(overlay, pools);
      return overlay;
    }

    function setStatus(overlay, text) {
      const node = overlay.querySelector('.draw-status');
      if (node) node.textContent = text;
    }

    function showActions(overlay) {
      const actions = overlay.querySelector('.draw-actions');
      if (!actions) return;
      actions.innerHTML = '';

      const toBracket = document.createElement('button');
      toBracket.type = 'button';
      toBracket.className = 'btn primary';
      toBracket.textContent = 'Ver bracket';
      toBracket.addEventListener('click', () => {
        const url = new URL(window.location.href);
        url.searchParams.set('tab', 'bracket');
        url.searchParams.set('draw_anim', '1');
        url.searchParams.delete('draw_error');
        window.location.href = url.toString();
      });

      const toMatches = document.createElement('button');
      toMatches.type = 'button';
      toMatches.className = 'btn ghost';
      toMatches.textContent = 'Inserir resultados';
      toMatches.addEventListener('click', () => {
        const url = new URL(window.location.href);
        url.searchParams.set('tab', 'matches');
        url.searchParams.delete('draw_anim');
        url.searchParams.delete('draw_error');
        window.location.href = url.toString();
      });

      actions.appendChild(toMatches);
      actions.appendChild(toBracket);
    }

    function revealMatch(overlay, match, index) {
      const list = overlay.querySelector('.uefa-draw-list');
      if (!list) return null;
      const item = renderMatchItem(match);
      item.dataset.revealIndex = String(index + 1);
      list.appendChild(item);
      requestAnimationFrame(() => item.classList.add('show'));
      return item;
    }

    function revealMatchHome(item, overlay, pools, match) {
      if (!item) return;
      item.classList.add('reveal-home');
      markHomeSeedDrawn(overlay, pools, match);
    }

    function revealMatchAway(item, overlay, pools, match) {
      if (!item) return;
      item.classList.add('reveal-away');
      markAwaySeedDrawn(overlay, pools, match);
    }

    function runManualReveal(overlay, matches, pools) {
      let cursor = 0;
      let phase = 'home';
      let activeItem = null;
      const actions = overlay.querySelector('.draw-actions');
      if (!actions) return;
      actions.innerHTML = '';

      const nextButton = document.createElement('button');
      nextButton.type = 'button';
      nextButton.className = 'btn primary';
      actions.appendChild(nextButton);

      const updateButtonLabel = () => {
        nextButton.textContent = phase === 'home' ? 'Revelar equipa do Pote 1' : 'Revelar equipa do Pote 2';
      };

      if (!matches.length) {
        nextButton.remove();
        setStatus(overlay, 'Sem confrontos para revelar.');
        showActions(overlay);
        return;
      }
      updateButtonLabel();
      setStatus(overlay, `Modo manual ativo. Confronto 1/${matches.length} pronto para revelar.`);

      nextButton.addEventListener('click', () => {
        if (cursor >= matches.length) return;
        const match = matches[cursor];
        const homeName = match.home && match.home.name ? match.home.name : 'TBD';
        const awayName = match.away && match.away.name ? match.away.name : 'TBD';

        if (phase === 'home') {
          activeItem = revealMatch(overlay, match, cursor);
          revealMatchHome(activeItem, overlay, pools, match);
          setStatus(overlay, `Confronto ${cursor + 1}/${matches.length}: saiu ${homeName} (Pote 1).`);
          phase = 'away';
          updateButtonLabel();
          return;
        }

        revealMatchAway(activeItem, overlay, pools, match);
        setStatus(overlay, `Confronto ${cursor + 1}/${matches.length}: ${homeName} vs ${awayName}`);
        cursor++;
        activeItem = null;
        phase = 'home';

        if (cursor >= matches.length) {
          nextButton.remove();
          setStatus(overlay, 'Sorteio concluido.');
          showActions(overlay);
          return;
        }

        updateButtonLabel();
      });
    }

    function runAutoReveal(overlay, matches, pools) {
      const baseDelay = 420;
      const perStep = 1520;
      matches.forEach((match, index) => {
        const delay = baseDelay + (index * perStep);
        window.setTimeout(() => {
          const item = revealMatch(overlay, match, index);
          const homeName = match.home && match.home.name ? match.home.name : 'TBD';
          const awayName = match.away && match.away.name ? match.away.name : 'TBD';
          setStatus(overlay, `Confronto ${index + 1}/${matches.length}: saiu ${homeName} (Pote 1).`);
          revealMatchHome(item, overlay, pools, match);
          window.setTimeout(() => {
            revealMatchAway(item, overlay, pools, match);
            setStatus(overlay, `Confronto ${index + 1}/${matches.length}: ${homeName} vs ${awayName}`);
          }, 700);
        }, delay);
      });

      const doneDelay = baseDelay + (matches.length * perStep) + 840;
      window.setTimeout(() => {
        setStatus(overlay, 'Sorteio concluido.');
        showActions(overlay);
      }, doneDelay);
    }

    function drawErrorMessage(errorCode) {
      if (errorCode === 'group_stage_not_finished') return 'Termina todos os jogos da fase de grupos para desbloquear o sorteio dos oitavos.';
      if (errorCode === 'knockout_already_started') return 'A eliminatoria ja comecou. Ja nao e possivel voltar a sortear os oitavos.';
      if (errorCode === 'round16_unavailable') return 'Este torneio nao tem oitavos disponiveis para este sorteio.';
      if (errorCode === 'invalid_qualifier_mode') return 'Este formato nao suporta sorteio de 1o vs 2o.';
      if (errorCode === 'seed_pool_mismatch') return 'Nao foi possivel montar os potes de vencedores e segundos.';
      return 'Nao foi possivel concluir o sorteio dos oitavos. Tenta novamente.';
    }

    async function runDraw() {
      button.disabled = true;
      const originalLabel = button.textContent;
      const manualMode = Boolean(manualCheckbox && manualCheckbox.checked);
      button.textContent = 'A sortear...';

      try {
        const response = await fetch(window.location.pathname + window.location.search, {
          method: 'POST',
          headers: {
            'Accept': 'application/json',
            'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
            'X-Requested-With': 'XMLHttpRequest',
          },
          body: new URLSearchParams({ draw_round16_uefa: '1' }).toString(),
        });

        let payload = null;
        try {
          payload = await response.json();
        } catch (e) {
          payload = null;
        }

        if (!response.ok || !payload || payload.ok !== true || !Array.isArray(payload.matches)) {
          throw new Error(payload && payload.error ? payload.error : 'draw_failed');
        }

        const matches = Array.isArray(payload.matches) ? payload.matches.slice() : [];
        for (let i = matches.length - 1; i > 0; i--) {
          const swapIndex = Math.floor(Math.random() * (i + 1));
          [matches[i], matches[swapIndex]] = [matches[swapIndex], matches[i]];
        }
        const pools = buildSeedPools(matches);
        const overlay = createOverlay(pools);
        if (manualMode) {
          runManualReveal(overlay, matches, pools);
        } else {
          runAutoReveal(overlay, matches, pools);
        }
      } catch (error) {
        button.disabled = false;
        button.textContent = originalLabel;
        window.alert(drawErrorMessage(error && error.message ? error.message : 'draw_failed'));
      }
    }

    form.addEventListener('submit', (event) => {
      event.preventDefault();
      runDraw();
    });

    const url = new URL(window.location.href);
    if (url.searchParams.get('auto_draw_round16') === '1') {
      url.searchParams.delete('auto_draw_round16');
      if (window.history && typeof window.history.replaceState === 'function') {
        window.history.replaceState({}, '', url.toString());
      }
      window.setTimeout(() => {
        runDraw();
      }, 320);
    }
  }

  function initGroupDrawAnimation() {
    const form = document.querySelector('.draw-pots-form');
    if (!form) return;
    const button = form.querySelector('button[name="draw_pots"]');
    const manualCheckbox = form.querySelector('input[name="draw_manual"]');
    if (!button) return;

    function teamInitials(name) {
      const safe = String(name || '').trim();
      if (!safe) return 'T';
      const parts = safe.split(/\s+/).slice(0, 2);
      const letters = parts.map((part) => part[0] || '').join('').toUpperCase();
      return letters || safe.slice(0, 1).toUpperCase();
    }

    function escapeHtml(value) {
      return String(value || '').replace(/[&<>"']/g, (ch) => {
        if (ch === '&') return '&amp;';
        if (ch === '<') return '&lt;';
        if (ch === '>') return '&gt;';
        if (ch === '"') return '&quot;';
        return '&#39;';
      });
    }

    function teamDrawKey(team, potIndex, groupIndex) {
      const rawId = Number.isFinite(Number(team && team.id)) ? `id${parseInt(String(team.id), 10)}` : '';
      const nameSeed = String(team && team.name ? team.name : 'team')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '');
      const safeName = nameSeed || 'team';
      const base = rawId || `n${safeName}`;
      return `p${potIndex + 1}-${base}-g${groupIndex + 1}`;
    }

    function renderTeamItem(team) {
      const item = document.createElement('li');
      item.className = 'draw-team-item';

      const logoWrap = document.createElement('span');
      logoWrap.className = 'draw-team-logo';
      if (team.logo) {
        const image = document.createElement('img');
        image.src = team.logo;
        image.alt = team.name || '';
        image.addEventListener('error', () => {
          logoWrap.innerHTML = '';
          const initials = document.createElement('span');
          initials.textContent = teamInitials(team.name);
          logoWrap.appendChild(initials);
        });
        logoWrap.appendChild(image);
      } else {
        const initials = document.createElement('span');
        initials.textContent = teamInitials(team.name);
        logoWrap.appendChild(initials);
      }

      const copy = document.createElement('span');
      copy.className = 'draw-team-copy';
      const name = document.createElement('strong');
      name.textContent = team.name || '';
      copy.appendChild(name);

      if (team.country) {
        const country = document.createElement('small');
        country.textContent = team.country;
        copy.appendChild(country);
      }

      item.appendChild(logoWrap);
      item.appendChild(copy);
      return item;
    }

    function renderPotItem(entry) {
      const team = entry && entry.team ? entry.team : {};
      const item = document.createElement('li');
      item.className = 'draw-pot-item';
      item.dataset.potTeamKey = entry && entry.potTeamKey ? entry.potTeamKey : '';

      const wrap = document.createElement('span');
      wrap.className = 'draw-pot-team';

      const logoWrap = document.createElement('span');
      logoWrap.className = 'draw-team-logo';
      if (team.logo) {
        const image = document.createElement('img');
        image.src = team.logo;
        image.alt = team.name || '';
        image.addEventListener('error', () => {
          logoWrap.innerHTML = '';
          const initials = document.createElement('span');
          initials.textContent = teamInitials(team.name);
          logoWrap.appendChild(initials);
        });
        logoWrap.appendChild(image);
      } else {
        const initials = document.createElement('span');
        initials.textContent = teamInitials(team.name);
        logoWrap.appendChild(initials);
      }

      const name = document.createElement('span');
      name.className = 'draw-pot-name';
      name.textContent = team.name || '';

      wrap.appendChild(logoWrap);
      wrap.appendChild(name);
      item.appendChild(wrap);
      return item;
    }

    function shuffleInPlace(list) {
      for (let i = list.length - 1; i > 0; i--) {
        const j = Math.floor(Math.random() * (i + 1));
        const tmp = list[i];
        list[i] = list[j];
        list[j] = tmp;
      }
      return list;
    }

    function buildPotBuckets(groups) {
      const buckets = [];
      const maxPotSize = Math.max(...groups.map((g) => Array.isArray(g.teams) ? g.teams.length : 0), 0);
      for (let potIndex = 0; potIndex < maxPotSize; potIndex++) {
        const entries = [];
        for (let groupIndex = 0; groupIndex < groups.length; groupIndex++) {
          const group = groups[groupIndex];
          const groupTeams = group && Array.isArray(group.teams) ? group.teams : [];
          const team = groupTeams[potIndex];
          if (!team) continue;
          entries.push({
            team,
            groupIndex,
            potIndex,
            potTeamKey: teamDrawKey(team, potIndex, groupIndex),
          });
        }
        if (entries.length > 1) {
          shuffleInPlace(entries);
        }
        buckets.push({ potIndex, entries });
      }
      return buckets;
    }

    function createOverlay(groups) {
      const overlay = document.createElement('div');
      overlay.className = 'draw-overlay';

      const groupCards = groups.map((group, index) => `
        <article class="draw-group-card" data-group-index="${index}">
          <h3>${escapeHtml(group.name)}</h3>
          <small class="draw-group-hint"></small>
          <ul class="draw-team-list"></ul>
        </article>
      `).join('');

      overlay.innerHTML = `
        <div class="draw-overlay-card">
          <div class="draw-head">
            <h2>Sorteio dos grupos</h2>
            <p class="draw-status">A preparar...</p>
          </div>
          <div class="draw-actions"></div>
          <div class="draw-layout">
            <div class="draw-board">${groupCards}</div>
            <aside class="draw-pots-side"></aside>
          </div>
        </div>
      `;

      document.body.appendChild(overlay);
      requestAnimationFrame(() => overlay.classList.add('open'));

      return overlay;
    }

    function setStatus(overlay, text) {
      const node = overlay.querySelector('.draw-status');
      if (node) node.textContent = text;
    }

    function normalizeCountry(value) {
      return String(value || '').trim().toLowerCase().replace(/\s+/g, ' ');
    }

    function groupLabel(drawState, groupIndex) {
      const groups = Array.isArray(drawState && drawState.groups) ? drawState.groups : [];
      const group = groups[groupIndex] || null;
      if (group && group.name) return String(group.name);
      const letter = String.fromCharCode(65 + Number(groupIndex || 0));
      return `Grupo ${letter}`;
    }

    function previewStepEligibility(drawState, step) {
      const overlay = drawState && drawState.overlay ? drawState.overlay : null;
      if (!overlay) return;

      const cards = Array.from(overlay.querySelectorAll('.draw-group-card'));
      cards.forEach((card) => {
        card.classList.remove('is-eligible', 'is-blocked', 'is-occupied', 'is-target');
        const hint = card.querySelector('.draw-group-hint');
        if (hint) hint.textContent = '';
      });

      if (!step) return;

      const usedByPot = (Array.isArray(drawState.potUsedGroups) && drawState.potUsedGroups[step.potIndex] instanceof Set)
        ? drawState.potUsedGroups[step.potIndex]
        : new Set();
      const countryKey = normalizeCountry(step.team && step.team.country ? step.team.country : '');

      const availableGroups = [];
      const blockedByCountry = [];
      const eligibleByRule = [];

      cards.forEach((_, groupIndex) => {
        if (usedByPot.has(groupIndex)) {
          return;
        }
        availableGroups.push(groupIndex);
        const revealed = Array.isArray(drawState.revealedByGroup[groupIndex]) ? drawState.revealedByGroup[groupIndex] : [];
        const hasCountryConflict = countryKey !== '' && revealed.some(
          (entry) => entry && entry.countryKey !== '' && entry.countryKey === countryKey
        );
        if (hasCountryConflict) {
          blockedByCountry.push(groupIndex);
        } else {
          eligibleByRule.push(groupIndex);
        }
      });

      const eligibleGroups = eligibleByRule.length > 0 ? eligibleByRule : availableGroups;
      const usedFallback = eligibleByRule.length === 0 && blockedByCountry.length > 0 && availableGroups.length > 0;
      const eligibleSet = new Set(eligibleGroups);
      const blockedSet = new Set(blockedByCountry);

      cards.forEach((card, groupIndex) => {
        const hint = card.querySelector('.draw-group-hint');
        if (usedByPot.has(groupIndex)) {
          card.classList.add('is-occupied');
          if (hint) hint.textContent = 'Ja tem equipa deste pote';
          return;
        }
        if (eligibleSet.has(groupIndex)) {
          card.classList.add('is-eligible');
          if (hint) {
            hint.textContent = 'Pode receber';
          }
          return;
        }
        if (blockedSet.has(groupIndex)) {
          card.classList.add('is-blocked');
          if (hint) hint.textContent = 'Bloqueado (mesmo pais)';
        }
      });

      const eligibleNames = eligibleGroups.map((groupIndex) => groupLabel(drawState, groupIndex));
      const optionsText = eligibleNames.length > 0 ? eligibleNames.join(', ') : 'sem opcoes';
      const fallbackText = usedFallback ? ' Sem alternativa pela regra de pais.' : '';
      setStatus(overlay, `Pote ${step.potIndex + 1} - ${step.team.name} pode ir para: ${optionsText}.${fallbackText}`);
    }

    function renderActivePot(drawState, potIndex) {
      const overlay = drawState && drawState.overlay ? drawState.overlay : null;
      if (!overlay) return;
      const side = overlay.querySelector('.draw-pots-side');
      if (!side) return;

      const bucket = Array.isArray(drawState.potBuckets) ? drawState.potBuckets[potIndex] : null;
      drawState.activePotIndex = potIndex;
      side.innerHTML = '';

      if (!bucket) {
        side.innerHTML = '<article class="draw-pot-card"><div class="draw-pot-head"><h3>Pote</h3><small>Sem dados</small></div></article>';
        return;
      }

      const drawnKeys = drawState.drawnKeys || new Set();
      const pending = (Array.isArray(bucket.entries) ? bucket.entries : []).filter(
        (entry) => !drawnKeys.has(entry.potTeamKey)
      );

      const card = document.createElement('article');
      card.className = 'draw-pot-card';
      card.innerHTML = `
        <div class="draw-pot-head">
          <h3>Pote ${potIndex + 1}</h3>
          <small>${pending.length} por sortear</small>
        </div>
      `;

      const list = document.createElement('ul');
      list.className = 'draw-pot-list';
      if (!pending.length) {
        const done = document.createElement('li');
        done.className = 'draw-pot-item is-drawn';
        done.innerHTML = '<span class="draw-pot-name">Pote concluido.</span>';
        list.appendChild(done);
      } else {
        pending.forEach((entry) => {
          list.appendChild(renderPotItem(entry));
        });
      }

      card.appendChild(list);
      side.appendChild(card);
    }

    function markPotDrawn(drawState, step) {
      if (!drawState || !step || !step.potTeamKey) return;
      if (!drawState.drawnKeys) drawState.drawnKeys = new Set();
      drawState.drawnKeys.add(step.potTeamKey);
      if (!Array.isArray(drawState.revealedByGroup)) drawState.revealedByGroup = [];
      if (!Array.isArray(drawState.potUsedGroups)) drawState.potUsedGroups = [];
      if (!Array.isArray(drawState.revealedByGroup[step.groupIndex])) {
        drawState.revealedByGroup[step.groupIndex] = [];
      }
      drawState.revealedByGroup[step.groupIndex].push({
        countryKey: normalizeCountry(step.team && step.team.country ? step.team.country : ''),
        potIndex: step.potIndex,
        potTeamKey: step.potTeamKey,
      });
      if (!(drawState.potUsedGroups[step.potIndex] instanceof Set)) {
        drawState.potUsedGroups[step.potIndex] = new Set();
      }
      drawState.potUsedGroups[step.potIndex].add(step.groupIndex);
      renderActivePot(drawState, step.potIndex);
    }

    function showActions(overlay) {
      const actions = overlay.querySelector('.draw-actions');
      if (!actions) return;
      actions.innerHTML = '';
      const toStandings = document.createElement('button');
      toStandings.className = 'btn primary';
      toStandings.type = 'button';
      toStandings.textContent = 'Ver classificacao';
      toStandings.addEventListener('click', () => {
        const url = new URL(window.location.href);
        url.searchParams.set('tab', 'standings');
        url.searchParams.delete('draw_anim');
        window.location.href = url.toString();
      });

      const toBracket = document.createElement('button');
      toBracket.className = 'btn ghost';
      toBracket.type = 'button';
      toBracket.textContent = 'Ver bracket';
      toBracket.addEventListener('click', () => {
        const url = new URL(window.location.href);
        url.searchParams.set('tab', 'bracket');
        url.searchParams.set('draw_anim', '1');
        window.location.href = url.toString();
      });

      actions.appendChild(toStandings);
      actions.appendChild(toBracket);
    }

    function buildDrawSequence(potBuckets) {
      const sequence = [];
      const buckets = Array.isArray(potBuckets) ? potBuckets : [];
      for (let potIndex = 0; potIndex < buckets.length; potIndex++) {
        const bucket = buckets[potIndex];
        const entries = bucket && Array.isArray(bucket.entries) ? bucket.entries : [];
        entries.forEach((entry) => {
          if (!entry || !entry.team) return;
          sequence.push({
            potIndex,
            groupIndex: entry.groupIndex,
            team: entry.team,
            potTeamKey: entry.potTeamKey,
          });
        });
      }
      return sequence;
    }

    function revealTeam(overlay, step, drawState) {
      const groupCard = overlay.querySelector(`.draw-group-card[data-group-index="${step.groupIndex}"] .draw-team-list`);
      if (!groupCard) return;
      const item = renderTeamItem(step.team);
      groupCard.appendChild(item);
      requestAnimationFrame(() => item.classList.add('show'));
      markPotDrawn(drawState, step);
    }

    function runManualReveal(overlay, sequence, drawState) {
      let cursor = 0;
      const actions = overlay.querySelector('.draw-actions');
      if (!actions) return;
      actions.innerHTML = '';

      const nextButton = document.createElement('button');
      nextButton.type = 'button';
      nextButton.className = 'btn primary';
      nextButton.textContent = 'Introduzir equipa';
      actions.appendChild(nextButton);
      if (sequence.length > 0) {
        renderActivePot(drawState, sequence[0].potIndex);
        previewStepEligibility(drawState, sequence[0]);
      }
      if (!sequence.length) {
        nextButton.remove();
        setStatus(overlay, 'Sem equipas para sortear.');
        showActions(overlay);
        return;
      }

      nextButton.addEventListener('click', () => {
        if (cursor >= sequence.length) return;
        const step = sequence[cursor];
        if (drawState && drawState.activePotIndex !== step.potIndex) {
          renderActivePot(drawState, step.potIndex);
        }
        setStatus(overlay, `Pote ${step.potIndex + 1} - ${step.team.name} introduzida.`);
        revealTeam(overlay, step, drawState);
        cursor++;
        if (cursor >= sequence.length) {
          nextButton.remove();
          previewStepEligibility(drawState, null);
          setStatus(overlay, 'Sorteio concluido.');
          showActions(overlay);
          return;
        }

        const nextStep = sequence[cursor];
        if (nextStep && nextStep.potIndex !== step.potIndex) {
          renderActivePot(drawState, nextStep.potIndex);
        }
        previewStepEligibility(drawState, nextStep);
      });
    }

    function runAutoReveal(overlay, sequence, drawState) {
      const baseDelay = 420;
      const perStep = 820;
      let lastPotIndex = -1;
      if (sequence.length > 0) {
        renderActivePot(drawState, sequence[0].potIndex);
        previewStepEligibility(drawState, sequence[0]);
      }

      sequence.forEach((step, index) => {
        const delay = baseDelay + (index * perStep);
        window.setTimeout(() => {
          if (step.potIndex !== lastPotIndex) {
            lastPotIndex = step.potIndex;
            renderActivePot(drawState, step.potIndex);
          }
          previewStepEligibility(drawState, step);
          revealTeam(overlay, step, drawState);
        }, delay);
      });

      const doneDelay = baseDelay + (sequence.length * perStep) + 200;
      window.setTimeout(() => {
        previewStepEligibility(drawState, null);
        setStatus(overlay, 'Sorteio concluido.');
        showActions(overlay);
      }, doneDelay);
    }

    async function runDraw(options = {}) {
      const forceManual = Boolean(options.forceManual);
      button.disabled = true;
      const originalLabel = button.textContent;
      const manualMode = forceManual || Boolean(manualCheckbox && manualCheckbox.checked);
      if (forceManual && manualCheckbox) {
        manualCheckbox.checked = true;
      }
      button.textContent = 'A sortear...';

      try {
        const response = await fetch(window.location.pathname + window.location.search, {
          method: 'POST',
          headers: {
            'Accept': 'application/json',
            'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
            'X-Requested-With': 'XMLHttpRequest',
          },
          body: new URLSearchParams({ draw_pots: '1' }).toString(),
        });
        if (!response.ok) throw new Error('draw_failed');
        const payload = await response.json();
        if (!payload || payload.ok !== true || !Array.isArray(payload.groups)) throw new Error('draw_failed');

        const groups = payload.groups;
        const overlay = createOverlay(groups);
        const drawState = {
          overlay,
          groups: Array.isArray(groups) ? groups : [],
          potBuckets: buildPotBuckets(groups),
          drawnKeys: new Set(),
          activePotIndex: -1,
          revealedByGroup: Array.from({ length: Array.isArray(groups) ? groups.length : 0 }, () => []),
          potUsedGroups: [],
        };
        const sequence = buildDrawSequence(drawState.potBuckets);
        if (manualMode) {
          runManualReveal(overlay, sequence, drawState);
        } else {
          runAutoReveal(overlay, sequence, drawState);
        }
      } catch (error) {
        button.disabled = false;
        button.textContent = originalLabel;
        window.alert('Nao foi possivel concluir o sorteio com animacao. Tenta novamente.');
        return;
      }
    }

    form.addEventListener('submit', (event) => {
      event.preventDefault();
      runDraw();
    });

    const url = new URL(window.location.href);
    if (url.searchParams.get('auto_draw_pots') === '1') {
      url.searchParams.delete('auto_draw_pots');
      if (window.history && typeof window.history.replaceState === 'function') {
        window.history.replaceState({}, '', url.toString());
      }
      window.setTimeout(() => {
        runDraw({ forceManual: true });
      }, 320);
    }
  }

  function initFinishTournamentShow() {
    const form = document.querySelector('.finish-tournament-form');
    if (!form) return;
    const button = form.querySelector('button[name="finish_tournament_show"]');
    if (!button) return;

    function teamInitials(name) {
      const safe = String(name || '').trim();
      if (!safe) return 'T';
      const parts = safe.split(/\s+/).slice(0, 2);
      const letters = parts.map((part) => part[0] || '').join('').toUpperCase();
      return letters || safe.slice(0, 1).toUpperCase();
    }

    function escapeHtml(value) {
      return String(value || '').replace(/[&<>"']/g, (ch) => {
        if (ch === '&') return '&amp;';
        if (ch === '<') return '&lt;';
        if (ch === '>') return '&gt;';
        if (ch === '"') return '&quot;';
        return '&#39;';
      });
    }

    function renderClubRow(team, kindClass) {
      const item = document.createElement('li');
      item.className = `finish-team-row finish-reveal ${kindClass}`;

      const logoWrap = document.createElement('span');
      logoWrap.className = 'draw-team-logo';
      if (team.logo) {
        const image = document.createElement('img');
        image.src = team.logo;
        image.alt = team.name || '';
        image.addEventListener('error', () => {
          logoWrap.innerHTML = '';
          const initials = document.createElement('span');
          initials.textContent = teamInitials(team.name);
          logoWrap.appendChild(initials);
        });
        logoWrap.appendChild(image);
      } else {
        const initials = document.createElement('span');
        initials.textContent = teamInitials(team.name);
        logoWrap.appendChild(initials);
      }

      const copy = document.createElement('span');
      copy.className = 'finish-team-copy';
      const name = document.createElement('strong');
      name.textContent = team.name || 'TBD';
      const meta = document.createElement('small');
      meta.textContent = team.country || '';
      copy.appendChild(name);
      copy.appendChild(meta);

      item.appendChild(logoWrap);
      item.appendChild(copy);
      return item;
    }

    function createOverlay(payload) {
      const overlay = document.createElement('div');
      overlay.className = 'draw-overlay finish-overlay';
      overlay.innerHTML = `
        <div class="draw-overlay-card finish-overlay-card">
          <div class="draw-head finish-head">
            <h2>Encerramento da ediÃ§Ã£o</h2>
            <p class="draw-status">A preparar resumo final...</p>
          </div>
          <div class="finish-stats"></div>
          <section class="finish-federations finish-reveal">
            <div class="finish-federations-head">
              <h3>Coeficientes das federacoes (torneio atual)</h3>
              <small>1. lugar: 2 vagas | 2. lugar: 1 vaga (so para esta edicao)</small>
            </div>
            <div class="table-wrap">
              <table class="finish-fed-table">
                <thead>
                  <tr>
                    <th>#</th>
                    <th>Federacao</th>
                    <th>Clubes</th>
                    <th>Pontos</th>
                    <th>Coef.</th>
                    <th>Vagas</th>
                  </tr>
                </thead>
                <tbody class="finish-federations-body"></tbody>
              </table>
            </div>
          </section>
          <div class="finish-lists">
            <section class="finish-col">
              <h3>Equipas que descem</h3>
              <ul class="finish-team-list finish-relegated-list"></ul>
            </section>
            <section class="finish-col">
              <h3>Equipas que sobem</h3>
              <ul class="finish-team-list finish-promoted-list"></ul>
            </section>
          </div>
          <div class="draw-actions"></div>
        </div>
      `;
      document.body.appendChild(overlay);
      requestAnimationFrame(() => overlay.classList.add('open'));

      const statsNode = overlay.querySelector('.finish-stats');
      if (statsNode) {
        const s = payload && payload.stats ? payload.stats : {};
        const avgGoals = Number.isFinite(Number(s.avg_goals)) ? Number(s.avg_goals).toFixed(2) : '0.00';
        statsNode.innerHTML = `
          <article class="finish-stat finish-reveal"><span>Campeao</span><strong>${payload.winner_name || '-'}</strong></article>
          <article class="finish-stat finish-reveal"><span>Finalista</span><strong>${payload.finalist_name || '-'}</strong></article>
          <article class="finish-stat finish-reveal"><span>Jogos</span><strong>${Number(s.matches_played || 0)}</strong></article>
          <article class="finish-stat finish-reveal"><span>Golos</span><strong>${Number(s.total_goals || 0)}</strong></article>
          <article class="finish-stat finish-reveal"><span>Media g/j</span><strong>${avgGoals}</strong></article>
          <article class="finish-stat finish-reveal"><span>Paises</span><strong>${Number(s.countries || 0)}</strong></article>
        `;
      }

      const federationsBody = overlay.querySelector('.finish-federations-body');
      if (federationsBody) {
        const federations = Array.isArray(payload.federations) ? payload.federations : [];
        if (!federations.length) {
          federationsBody.innerHTML = '<tr class="finish-reveal"><td colspan="6">Sem dados de coeficiente.</td></tr>';
        } else {
          federationsBody.innerHTML = federations.map((fed, index) => {
            const pos = index + 1;
            const country = escapeHtml(fed && fed.country ? fed.country : '-');
            const clubs = Number.isFinite(Number(fed && fed.clubs)) ? Number(fed.clubs) : 0;
            const points = Number.isFinite(Number(fed && fed.pts_total)) ? Number(fed.pts_total) : 0;
            const coef = Number.isFinite(Number(fed && fed.coef)) ? Number(fed.coef).toFixed(2) : '0.00';
            const slotLabel = pos === 1 ? '2 vagas' : (pos === 2 ? '1 vaga' : '-');
            const rowClass = pos === 1 ? 'fed-row-1' : (pos === 2 ? 'fed-row-2' : '');
            return `
              <tr class="${rowClass} finish-reveal">
                <td>${pos}</td>
                <td>${country}</td>
                <td>${clubs}</td>
                <td>${points}</td>
                <td>${coef}</td>
                <td><span class="coef-slot-pill">${slotLabel}</span></td>
              </tr>
            `;
          }).join('');
        }
      }

      const relegatedList = overlay.querySelector('.finish-relegated-list');
      (Array.isArray(payload.relegated) ? payload.relegated : []).forEach((team) => {
        if (!relegatedList) return;
        relegatedList.appendChild(renderClubRow(team, 'down'));
      });

      const promotedList = overlay.querySelector('.finish-promoted-list');
      (Array.isArray(payload.promoted) ? payload.promoted : []).forEach((team) => {
        if (!promotedList) return;
        promotedList.appendChild(renderClubRow(team, 'up'));
      });

      return overlay;
    }

    function setStatus(overlay, text) {
      const node = overlay.querySelector('.draw-status');
      if (node) node.textContent = text;
    }

    function revealSequence(overlay) {
      const nodes = [...overlay.querySelectorAll('.finish-reveal')];
      nodes.forEach((node, index) => {
        window.setTimeout(() => {
          node.classList.add('show');
        }, 200 + (index * 160));
      });
      const doneDelay = 200 + (nodes.length * 160) + 300;
      window.setTimeout(() => {
        setStatus(overlay, 'Resumo concluido. Torneio terminado.');
      }, doneDelay);
    }

    function showActions(overlay) {
      const actions = overlay.querySelector('.draw-actions');
      if (!actions) return;
      actions.innerHTML = '';

      const stayButton = document.createElement('button');
      stayButton.type = 'button';
      stayButton.className = 'btn ghost';
      stayButton.textContent = 'Continuar no torneio';
      stayButton.addEventListener('click', () => {
        overlay.classList.remove('open');
        window.setTimeout(() => overlay.remove(), 180);
      });

      const backButton = document.createElement('button');
      backButton.type = 'button';
      backButton.className = 'btn primary';
      backButton.textContent = 'Ir para torneios';
      backButton.addEventListener('click', () => {
        window.location.href = 'index.php';
      });

      actions.appendChild(stayButton);
      actions.appendChild(backButton);
    }

    function setFinishedStateOnPage() {
      const statusNode = document.querySelector('[data-tournament-status]');
      if (statusNode) statusNode.textContent = 'finished';
      const activateButton = document.querySelector('button[name="set_active"]');
      if (activateButton) {
        const activateForm = activateButton.closest('form');
        if (activateForm) activateForm.remove();
      }
      form.remove();
    }

    function finishErrorMessage(errorCode) {
      if (errorCode === 'final_not_played') return 'Ainda nao podes terminar: a final precisa estar concluida.';
      if (errorCode === 'already_finished') return 'Este torneio ja esta terminado.';
      return 'Nao foi possivel terminar o torneio agora. Tenta novamente.';
    }

    async function runFinishShow() {
      button.disabled = true;
      const originalLabel = button.textContent;
      button.textContent = 'A terminar...';

      try {
        const response = await fetch(window.location.pathname + window.location.search, {
          method: 'POST',
          headers: {
            'Accept': 'application/json',
            'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
            'X-Requested-With': 'XMLHttpRequest',
          },
          body: new URLSearchParams({ finish_tournament_show: '1' }).toString(),
        });

        let payload = null;
        try {
          payload = await response.json();
        } catch (e) {
          payload = null;
        }

        if (!response.ok || !payload || payload.ok !== true) {
          throw new Error(payload && payload.error ? payload.error : 'finish_failed');
        }

        const overlay = createOverlay(payload);
        setStatus(overlay, 'A mostrar resumo da edicao...');
        revealSequence(overlay);
        showActions(overlay);
        setFinishedStateOnPage();
      } catch (error) {
        button.disabled = false;
        button.textContent = originalLabel;
        window.alert(finishErrorMessage(error && error.message ? error.message : 'finish_failed'));
      }
    }

    form.addEventListener('submit', (event) => {
      event.preventDefault();
      runFinishShow();
    });
  }

  function initClassificacaoScrollRestore() {
    const path = String(window.location.pathname || '').toLowerCase();
    if (!path.endsWith('/classificacao.php') && !path.endsWith('classificacao.php')) return;

    const storageKey = 's7_classificacao_scroll_y';
    const rowKeyStorage = 's7_classificacao_scroll_row';
    const forms = document.querySelectorAll('form.pot-edit-form, form.country-filter-form, .table-actions form');
    forms.forEach((form) => {
      form.addEventListener('submit', () => {
        try {
          window.sessionStorage.setItem(storageKey, String(window.scrollY || window.pageYOffset || 0));
          const row = form.closest('tr[data-club-key]');
          const rowKey = row && row.dataset ? String(row.dataset.clubKey || '') : '';
          if (rowKey !== '') {
            window.sessionStorage.setItem(rowKeyStorage, rowKey);
          } else {
            window.sessionStorage.removeItem(rowKeyStorage);
          }
        } catch (e) {
          // ignore storage errors
        }
      }, true);
    });

    let savedY = null;
    let savedRowKey = null;
    try {
      savedY = window.sessionStorage.getItem(storageKey);
      savedRowKey = window.sessionStorage.getItem(rowKeyStorage);
      window.sessionStorage.removeItem(storageKey);
      window.sessionStorage.removeItem(rowKeyStorage);
    } catch (e) {
      savedY = null;
      savedRowKey = null;
    }

    const selectorEscape = (value) => {
      const raw = String(value || '');
      if (window.CSS && typeof window.CSS.escape === 'function') {
        return window.CSS.escape(raw);
      }
      return raw.replace(/\\/g, '\\\\').replace(/"/g, '\\"');
    };

    const restoreByRow = () => {
      if (!savedRowKey) return false;
      const row = document.querySelector(`tr[data-club-key="${selectorEscape(savedRowKey)}"]`);
      if (!row) return false;
      const top = row.getBoundingClientRect().top + window.scrollY - 120;
      window.scrollTo(0, Math.max(0, top));
      return true;
    };

    const restoreByPosition = () => {
      if (savedY === null) return false;
      const targetY = parseInt(savedY, 10);
      if (!Number.isFinite(targetY) || targetY < 0) return false;
      window.scrollTo(0, targetY);
      return true;
    };

    if (savedY === null && !savedRowKey) return;

    // Repeat restore because table layout can shift slightly after paint.
    window.requestAnimationFrame(() => {
      const restoredNow = restoreByRow() || restoreByPosition();
      if (!restoredNow) return;
      window.setTimeout(() => {
        restoreByRow() || restoreByPosition();
      }, 160);
      window.setTimeout(() => {
        restoreByRow() || restoreByPosition();
      }, 380);
    });
  }

  function initClassificacaoPotAutosave() {
    const path = String(window.location.pathname || '').toLowerCase();
    if (!path.endsWith('/classificacao.php') && !path.endsWith('classificacao.php')) return;

    const potFilter = new URL(window.location.href).searchParams.get('pot') || 'all';
    const forms = [...document.querySelectorAll('form.pot-edit-form')];
    if (!forms.length) return;

    const controllers = new Map();

    function ensureStatusNode(form) {
      let node = form.querySelector('.pot-save-inline');
      if (node) return node;
      node = document.createElement('small');
      node.className = 'pot-save-inline';
      form.appendChild(node);
      return node;
    }

    function setStatus(form, text, state) {
      const node = ensureStatusNode(form);
      node.textContent = text;
      node.className = `pot-save-inline${state ? ` ${state}` : ''}`;
    }

    function updatePotCell(form, newPot) {
      const cell = form.closest('td');
      const potCell = cell ? cell.previousElementSibling : null;
      if (!potCell) return;
      if (newPot >= 1 && newPot <= 3) {
        potCell.innerHTML = `<span class="pot-pill pot-${newPot}">Pote ${newPot}</span>`;
      } else {
        potCell.innerHTML = '<span class="pot-pill">-</span>';
      }
    }

    async function saveForm(form) {
      const select = form.querySelector('select[name="team_pot"]');
      if (!select) return;

      const oldController = controllers.get(form);
      if (oldController) oldController.abort();

      const controller = new AbortController();
      controllers.set(form, controller);
      setStatus(form, 'A guardar...', 'saving');

      const body = new URLSearchParams(new FormData(form));
      try {
        const response = await fetch(window.location.pathname + window.location.search, {
          method: 'POST',
          headers: {
            'Accept': 'application/json',
            'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
            'X-Requested-With': 'XMLHttpRequest',
          },
          body: body.toString(),
          signal: controller.signal,
        });

        const payload = await response.json();
        if (!response.ok || !payload || payload.ok !== true) {
          throw new Error('save_failed');
        }

        const newPot = parseInt(String(payload.team_pot ?? select.value), 10) || 0;
        updatePotCell(form, newPot);
        setStatus(form, 'Guardado', 'saved');

        if (potFilter !== 'all') {
          const wantedPot = parseInt(String(potFilter), 10) || 0;
          if (wantedPot > 0 && newPot !== wantedPot) {
            const row = form.closest('tr');
            if (row && row.parentNode) {
              row.parentNode.removeChild(row);
            }
          }
        }
      } catch (error) {
        if (error && error.name === 'AbortError') return;
        setStatus(form, 'Erro ao guardar', 'error');
      } finally {
        if (controllers.get(form) === controller) {
          controllers.delete(form);
        }
      }
    }

    forms.forEach((form) => {
      const select = form.querySelector('select[name="team_pot"]');
      if (!select) return;
      select.removeAttribute('onchange');

      form.addEventListener('submit', (event) => {
        event.preventDefault();
        saveForm(form);
      });

      select.addEventListener('change', () => {
        saveForm(form);
      });
    });
  }

  function initShareLinkButtons() {
    const buttons = [...document.querySelectorAll('.js-copy-share-link')];
    if (!buttons.length) return;

    async function copyText(text) {
      if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function' && window.isSecureContext) {
        await navigator.clipboard.writeText(text);
        return;
      }

      const area = document.createElement('textarea');
      area.value = text;
      area.setAttribute('readonly', 'readonly');
      area.style.position = 'fixed';
      area.style.left = '-9999px';
      document.body.appendChild(area);
      area.select();
      document.execCommand('copy');
      document.body.removeChild(area);
    }

    buttons.forEach((button) => {
      const originalLabel = (button.textContent || '').trim() || 'Copiar link';
      button.addEventListener('click', async () => {
        const explicitUrl = String(button.dataset.shareUrl || '').trim();
        const sharePath = String(button.dataset.sharePath || '').trim();
        if (!explicitUrl && !sharePath) return;

        let shareUrl = explicitUrl;
        if (!shareUrl) {
          try {
            shareUrl = new URL(sharePath, window.location.href).toString();
          } catch (e) {
            shareUrl = sharePath;
          }
        }
        if (!shareUrl) return;

        try {
          await copyText(shareUrl);
          button.textContent = 'Link copiado';
          button.classList.add('is-copied');
          window.setTimeout(() => {
            button.textContent = originalLabel;
            button.classList.remove('is-copied');
          }, 1400);
        } catch (error) {
          window.prompt('Copia este link:', shareUrl);
        }
      });
    });
  }

  initShareLinkButtons();
  initClassificacaoPotAutosave();
  initClassificacaoScrollRestore();
  initFinishTournamentShow();
  initGroupDrawAnimation();
  initRoundOf16DrawAnimation();
  initBracketDrawAnimation();
  initLogoFallbacks();
  initTeamCatalogSelectors();
  initTeamNameAutosave();
  initMatchScoreAutosave();
});
