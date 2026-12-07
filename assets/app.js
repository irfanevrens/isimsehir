const CATEGORIES = [
    ['name', 'İsim'],
    ['city', 'Şehir'],
    ['country', 'Ülke'],
    ['animal', 'Hayvan'],
    ['plant', 'Bitki'],
    ['object', 'Eşya'],
];

const BASE = document.documentElement.dataset.base || '';
const app = document.getElementById('app');
const toast = document.getElementById('toast');

let lastState = null;
let viewKey = '';
let sheetSig = '';
let syncedAt = 0;
let syncedLeft = 0;
let pollInFlight = false;
let nudgedRound = 0;
const saveTimers = {};

function el(tag, attrs = {}, children = []) {
    const node = document.createElement(tag);
    for (const [key, value] of Object.entries(attrs)) {
        if (value === null || value === undefined || value === false) continue;
        if (key === 'class') node.className = value;
        else if (key === 'text') node.textContent = String(value);
        else if (key.startsWith('on') && typeof value === 'function') node.addEventListener(key.slice(2).toLowerCase(), value);
        else node.setAttribute(key, String(value));
    }
    for (const child of children) node.append(child);
    return node;
}

function showToast(message) {
    toast.textContent = message || '';
}

async function api(path, options = {}) {
    const response = await fetch(BASE + path, {
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        ...options,
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(data.error || 'Bir şeyler ters gitti.');
    return data;
}

function roomKey(state) {
    if (!state.player) return 'gate';
    return `${state.room.status}:${state.room.roundNumber}:${state.player.id}`;
}

function liveSeconds(state) {
    if (!state.player || state.room.status !== 'playing') return state.player ? state.room.secondsLeft : 0;
    return Math.max(0, Math.ceil(syncedLeft - (Date.now() - syncedAt) / 1000));
}

function formatClock(seconds) {
    const safe = Math.max(0, seconds);
    const minutes = Math.floor(safe / 60);
    const rest = safe % 60;
    return `${minutes}:${String(rest).padStart(2, '0')}`;
}

function render(state) {
    lastState = state;
    syncedAt = Date.now();
    syncedLeft = state.player ? state.room.secondsLeft : 0;
    const key = roomKey(state);
    if (key !== viewKey) {
        viewKey = key;
        sheetSig = '';
        paint(state);
    } else {
        patch(state);
    }
    document.title = state.player && state.room.letter ? `${state.room.letter} · İsim Şehir` : 'İsim Şehir';
}

function paint(state) {
    app.replaceChildren();
    if (!state.player) {
        paintGate();
        return;
    }
    if (state.room.status === 'lobby') {
        paintLobby(state);
        return;
    }
    if (state.room.status === 'playing') {
        paintPlay(state);
        return;
    }
    paintScore(state);
}

function paintGate() {
    const params = new URLSearchParams(location.search);
    const code = (params.get('kod') || '').toUpperCase();
    app.append(
        el('header', { class: 'top' }, [el('h1', { class: 'wordmark', text: 'İsim Şehir' })]),
        el('section', { class: 'stage is-gate' }, [
            disc('Ş', 1, false),
            el('p', { class: 'meta', text: 'Aynı harf, altı kutu, bir masa.' }),
        ]),
        el('form', { class: 'panel gate', onsubmit: onCreate }, [
            el('label', { class: 'stack' }, [
                el('span', { text: 'Adın' }),
                el('input', { class: 'paper-input', name: 'name', required: true, maxlength: '24', autocomplete: 'nickname' }),
            ]),
            el('button', { class: 'btn', type: 'submit', text: 'Oda kur' }),
        ]),
        el('p', { class: 'or', text: 'veya' }),
        el('form', { class: 'panel', onsubmit: onJoin }, [
            el('label', { class: 'stack' }, [
                el('span', { text: 'Oda kodu' }),
                el('input', { class: 'paper-input code-input', name: 'code', required: true, minlength: '4', maxlength: '4', inputmode: 'numeric', pattern: '[0-9]{4}', value: code, autocomplete: 'off' }),
            ]),
            el('label', { class: 'stack' }, [
                el('span', { text: 'Adın' }),
                el('input', { class: 'paper-input', name: 'name', required: true, maxlength: '24', autocomplete: 'nickname' }),
            ]),
            el('button', { class: 'btn btn--outline', type: 'submit', text: 'Odaya katıl' }),
        ])
    );
}

function paintLobby(state) {
    const active = state.players.filter((player) => player.isActive);
    app.append(
        header(state),
        el('section', { class: 'stage' }, [
            el('p', { class: 'code', 'data-code': true, text: state.room.code }),
            el('p', { class: 'meta', text: 'Bu kodu arkadaşlarına gönder.' }),
        ]),
        el('div', { class: 'chips', 'data-roster': true }, roster(active)),
        el('div', { class: 'actions' }, lobbyActions(state, active)),
        el('p', {
            class: state.player.isHost ? 'hint' : 'hint host-note',
            'data-wait': true,
            text: lobbyHint(state, active),
        })
    );
}

function paintPlay(state) {
    const seconds = liveSeconds(state);
    app.append(
        header(state),
        el('section', { class: 'stage is-play' }, [
            disc(state.room.letter || '?', seconds / state.room.roundSeconds, seconds <= 20),
            el('div', { class: 'play-readout' }, [
                el('p', { class: 'timer', 'data-timer': true, text: formatClock(seconds) }),
                el('p', { class: 'phase', text: `Tur ${state.room.roundNumber} · ${state.room.code}` }),
            ]),
        ]),
        el('div', { class: 'fields' }, CATEGORIES.map(([key, label]) => field(state, key, label))),
        el('div', { class: 'actions is-dock play-actions' }, playDock(state))
    );
}

function paintScore(state) {
    const finished = state.room.status === 'finished';
    const seconds = 0;
    app.append(
        header(state),
        el('section', { class: 'stage is-score' }, [
            disc(state.room.letter || '?', seconds, false),
            el('p', { class: 'phase', 'data-phase': true, text: phaseText(state) }),
        ]),
        sheetBoard(state),
        el('div', { class: 'actions' }, scoreActions(state, finished))
    );
    sheetSig = JSON.stringify(state.sheet);
}

function header(state) {
    return el('header', { class: 'top' }, [
        el('h1', { class: 'wordmark', text: 'İsim Şehir' }),
        el('button', { class: 'quiet-link', type: 'button', text: 'Ayrıl', onclick: onLeave }),
    ]);
}

function disc(letter, progress, late) {
    const clamped = Math.max(0, Math.min(1, progress));
    return el('div', { class: late ? 'disc is-late' : 'disc', 'data-arc': true, style: `--p:${clamped}` }, [
        el('div', { class: 'disc-hole' }, [el('span', { 'data-letter': true, text: letter })]),
    ]);
}

function field(state, key, label) {
    const locked = Boolean(state.myReady);
    const input = el('input', {
        type: 'text',
        maxlength: '40',
        value: state.myAnswers[key] || '',
        autocomplete: 'off',
        'aria-label': label,
        readOnly: locked,
        disabled: locked,
    });
    if (!locked) {
        input.addEventListener('input', () => scheduleSave(key, input.value));
    }
    return el('label', { class: locked ? 'field is-locked' : 'field' }, [el('span', { text: label }), input]);
}

function lobbyActions(state, active) {
    const actions = [
        el('button', { class: 'btn btn--outline', type: 'button', text: 'Linki kopyala', onclick: () => copyLink(state.room.code) }),
    ];
    if (state.player.isHost) {
        actions.unshift(el('button', {
            class: 'btn',
            type: 'button',
            'data-start': true,
            disabled: active.length < 2,
            text: 'Oyunu başlat',
            onclick: onStart,
        }));
    }
    return actions;
}

function lobbyHint(state, active) {
    if (!state.player.isHost) return 'Oyunu kurucu başlatacak.';
    if (active.length < 2) return 'Başlamak için bir kişi daha gerekir.';
    return 'Herkes hazırsa oyunu başlat.';
}

function roster(players) {
    return players.map((player) => el('span', {
        class: 'chip',
        text: player.isHost ? `${player.displayName} · kurucu` : player.displayName,
    }));
}

function activePlayers(state) {
    return state.players.filter((player) => player.isActive);
}

function readyMeta(state) {
    const total = activePlayers(state).length;
    const done = state.room.readyCount ?? 0;
    if (done <= 0) return 'Kutularını doldurup bitti de.';
    if (done >= total) return 'Herkes bitti işaretledi.';
    return `${done}/${total} oyuncu bitti işaretledi.`;
}

function playDock(state) {
    const ready = Boolean(state.myReady);
    return [
        el('p', { class: 'ready-meta', 'data-ready': true, text: readyMeta(state) }),
        el('button', {
            class: 'btn',
            type: 'button',
            'data-ready-btn': true,
            disabled: ready,
            text: ready ? 'Bitti işaretlendi' : 'Bitti',
            onclick: onReady,
        }),
    ];
}

function phaseText(state) {
    if (state.room.status === 'finished') return winnerText(state);
    if (state.room.roundCloseReason === 'all_ready') return 'Herkes bitti işaretledi.';
    if (state.room.roundCloseReason === 'stopped' && state.room.stoppedBy) {
        return `${state.room.stoppedBy} dur dedi.`;
    }
    return 'Süre doldu.';
}

function winnerText(state) {
    const rows = state.sheet?.rows || [];
    if (rows.length === 0) return 'Oyun bitti.';
    const top = Math.max(...rows.map((row) => row.totalPoints));
    if (top <= 0) return 'Oyun bitti. Bu masada puan çıkmadı.';
    const names = rows.filter((row) => row.totalPoints === top).map((row) => row.displayName);
    if (names.length === 1) return `${names[0]} kazandı · ${top} puan`;
    return `${names.join(', ')} berabere · ${top} puan`;
}

function scoreActions(state, finished) {
    const actions = [];
    if (state.player.isHost && !finished) {
        const last = state.room.roundNumber >= state.room.maxRounds;
        if (!last) {
            actions.push(el('button', { class: 'btn', type: 'button', text: 'Sonraki tur', onclick: onNext }));
        }
            actions.push(el('button', { class: 'btn btn--outline', type: 'button', text: 'Oyunu bitir', onclick: onFinish }));
    }
    if (finished) {
        actions.push(el('button', { class: 'btn', type: 'button', text: 'Yeni oda kur', onclick: onLeave }));
    }
    return actions;
}

function sheetBoard(state) {
    const rows = state.sheet?.rows || [];
    return el('div', { class: 'board-wrap', 'data-sheet': true }, [
        scoreTable(state, rows),
        el('div', { class: 'board board--cards' }, rows.map((row) => playerCard(state, row))),
    ]);
}

function scoreTable(state, rows) {
    const head = el('thead', {}, [
        el('tr', {}, [
            el('th', { text: 'Oyuncu', scope: 'col' }),
            ...CATEGORIES.map(([, label]) => el('th', { text: label, scope: 'col' })),
            el('th', { text: 'Tur', scope: 'col' }),
            el('th', { text: 'Toplam', scope: 'col' }),
        ]),
    ]);
    const body = el('tbody', {}, rows.map((row) => scoreRow(state, row)));
    return el('div', { class: 'score-table-wrap' }, [
        el('table', { class: 'score-table' }, [head, body]),
    ]);
}

function scoreRow(state, row) {
    return el('tr', {}, [
        el('th', { scope: 'row', text: row.displayName }),
        ...CATEGORIES.map(([key]) => scoreCell(state, row, key)),
        el('td', { class: 'num', text: String(row.roundPoints) }),
        el('td', { class: 'num total', text: String(row.totalPoints) }),
    ]);
}

function scoreCell(state, row, key) {
    const cell = row.cells[key];
    const bits = [el('span', { class: 'answer', text: cell.value || '—' })];
    if (cell.invalid) bits.push(el('span', { class: 'note', text: 'İtirazlı' }));
    else if (cell.value && !cell.acceptable) bits.push(el('span', { class: 'note', text: 'Harf uymuyor' }));
    bits.push(el('span', { class: 'pts', text: String(cell.points) }));
    if (state.player.isHost && state.room.status === 'scoring' && cell.value) {
        bits.push(el('button', {
            class: 'cell-btn',
            type: 'button',
            text: cell.invalid ? 'Geri al' : 'Geçersiz',
            onclick: () => onInvalid(row.playerId, key, !cell.invalid),
        }));
    }
    return el('td', { class: 'score-cell' }, bits);
}

function playerCard(state, row) {
    const lines = CATEGORIES.map(([key, label]) => answerLine(state, row, key, label));
    return el('article', { class: 'player-card' }, [
        el('header', { class: 'player-head' }, [
            el('h2', { text: row.displayName }),
            el('p', { class: 'player-score' }, [
                el('span', { text: `Tur ${row.roundPoints}` }),
                el('strong', { text: String(row.totalPoints) }),
            ]),
        ]),
        ...lines,
    ]);
}

function answerLine(state, row, key, label) {
    const cell = row.cells[key];
    const children = [
        el('span', { class: 'cat', text: label }),
        el('span', { class: 'answer', text: cell.value || '—' }),
        el('span', { class: 'pts', text: String(cell.points) }),
    ];
    if (cell.invalid) children.push(el('span', { class: 'note', text: 'İtirazlı' }));
    else if (cell.value && !cell.acceptable) children.push(el('span', { class: 'note', text: 'Harf uymuyor' }));
    if (state.player.isHost && state.room.status === 'scoring' && cell.value) {
        children.push(el('button', {
            class: 'cell-btn',
            type: 'button',
            text: cell.invalid ? 'Geri al' : 'Geçersiz',
            onclick: () => onInvalid(row.playerId, key, !cell.invalid),
        }));
    }
    return el('div', { class: 'line' }, children);
}

function patch(state) {
    const rosterNode = app.querySelector('[data-roster]');
    if (rosterNode) {
        const active = state.players.filter((player) => player.isActive);
        rosterNode.replaceChildren(...roster(active));
        const start = app.querySelector('[data-start]');
        const wait = app.querySelector('[data-wait]');
        if (start) start.disabled = active.length < 2;
        if (wait) wait.textContent = lobbyHint(state, active);
    }
    paintClock(state);
    patchPlayReady(state);
    if (state.sheet) {
        const sig = JSON.stringify(state.sheet);
        if (sig !== sheetSig) {
            const holder = app.querySelector('[data-sheet]');
            const phase = app.querySelector('[data-phase]');
            if (phase) phase.textContent = phaseText(state);
            if (holder) holder.replaceWith(sheetBoard(state));
            sheetSig = sig;
        }
    }
}

function patchPlayReady(state) {
    if (!state.player || state.room.status !== 'playing') return;
    const meta = app.querySelector('[data-ready]');
    const button = app.querySelector('[data-ready-btn]');
    if (meta) meta.textContent = readyMeta(state);
    if (button) {
        button.disabled = Boolean(state.myReady);
        button.textContent = state.myReady ? 'Bitti işaretlendi' : 'Bitti';
    }
    const locked = Boolean(state.myReady);
    app.querySelectorAll('.fields .field input').forEach((input) => {
        input.disabled = locked;
        input.readOnly = locked;
        input.closest('.field')?.classList.toggle('is-locked', locked);
    });
}

function paintClock(state) {
    if (!state.player || state.room.status !== 'playing') return;
    const seconds = liveSeconds(state);
    const timer = app.querySelector('[data-timer]');
    const arc = app.querySelector('[data-arc]');
    if (timer) timer.textContent = formatClock(seconds);
    if (arc) {
        const progress = state.room.roundSeconds ? seconds / state.room.roundSeconds : 0;
        arc.style.setProperty('--p', String(Math.max(0, Math.min(1, progress))));
        arc.classList.toggle('is-late', seconds <= 20);
    }
    if (seconds <= 0 && nudgedRound !== state.room.roundNumber) {
        nudgedRound = state.room.roundNumber;
        poll();
    }
}

function scheduleSave(category, value) {
    if (lastState?.myReady) return;
    clearTimeout(saveTimers[category]);
    saveTimers[category] = setTimeout(async () => {
        try {
            await api('/api/answers', { method: 'POST', body: JSON.stringify({ category, value }) });
        } catch (error) {
            showToast(error.message);
        }
    }, 250);
}

async function onCreate(event) {
    event.preventDefault();
    const name = new FormData(event.target).get('name');
    try {
        const state = await api('/api/rooms', { method: 'POST', body: JSON.stringify({ displayName: name }) });
        history.replaceState(null, '', `${location.pathname}?kod=${encodeURIComponent(state.room.code)}`);
        showToast('');
        render(state);
    } catch (error) {
        showToast(error.message);
    }
}

async function onJoin(event) {
    event.preventDefault();
    const form = new FormData(event.target);
    try {
        const state = await api('/api/rooms/join', {
            method: 'POST',
            body: JSON.stringify({ code: form.get('code'), displayName: form.get('name') }),
        });
        showToast('');
        render(state);
    } catch (error) {
        showToast(error.message);
    }
}

async function onStart() {
    try {
        showToast('');
        render(await api('/api/rooms/start', { method: 'POST', body: '{}' }));
    } catch (error) {
        showToast(error.message);
    }
}

async function onReady() {
    if (lastState?.myReady) return;
    const ok = window.confirm(
        'Bitti işaretlenince cevapların kilitlenir ve değiştirilemez. Devam edilsin mi?'
    );
    if (!ok) return;
    try {
        Object.values(saveTimers).forEach((timer) => clearTimeout(timer));
        showToast('');
        render(await api('/api/rooms/ready', { method: 'POST', body: '{}' }));
    } catch (error) {
        showToast(error.message);
    }
}

async function onNext() {
    try {
        showToast('');
        render(await api('/api/rooms/next', { method: 'POST', body: '{}' }));
    } catch (error) {
        showToast(error.message);
    }
}

async function onFinish() {
    try {
        showToast('');
        render(await api('/api/rooms/finish', { method: 'POST', body: '{}' }));
    } catch (error) {
        showToast(error.message);
    }
}

async function onLeave() {
    try {
        showToast('');
        render(await api('/api/rooms/leave', { method: 'POST', body: '{}' }));
        history.replaceState(null, '', location.pathname);
    } catch (error) {
        showToast(error.message);
    }
}

async function onInvalid(playerId, category, invalid) {
    try {
        showToast('');
        render(await api('/api/answers/invalid', {
            method: 'POST',
            body: JSON.stringify({ playerId, category, invalid }),
        }));
    } catch (error) {
        showToast(error.message);
    }
}

async function copyLink(code) {
    const url = `${location.origin}${location.pathname}?kod=${code}`;
    try {
        await navigator.clipboard.writeText(url);
        showToast('Davet linki kopyalandı.');
    } catch {
        showToast(url);
    }
}

async function poll() {
    if (pollInFlight) return;
    pollInFlight = true;
    try {
        const state = await api('/api/state');
        render(state);
    } catch (error) {
        showToast(error.message);
    } finally {
        pollInFlight = false;
    }
}

setInterval(() => {
    if (lastState?.room?.status === 'playing') paintClock(lastState);
}, 200);

poll();
setInterval(poll, 1000);
