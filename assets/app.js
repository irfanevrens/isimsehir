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
        el('section', { class: 'stage' }, [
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
                el('input', { class: 'paper-input', name: 'code', required: true, minlength: '4', maxlength: '4', value: code, autocapitalize: 'characters' }),
            ]),
            el('label', { class: 'stack' }, [
                el('span', { text: 'Adın' }),
                el('input', { class: 'paper-input', name: 'name', required: true, maxlength: '24', autocomplete: 'nickname' }),
            ]),
            el('button', { class: 'btn', type: 'submit', text: 'Odaya katıl' }),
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
        el('div', { class: 'actions' }, [
            el('button', {
                class: 'btn',
                type: 'button',
                'data-start': true,
                disabled: active.length < 2,
                text: 'Oyunu başlat',
                onclick: onStart,
            }),
            el('button', { class: 'btn ghost', type: 'button', text: 'Linki kopyala', onclick: () => copyLink(state.room.code) }),
        ]),
        el('p', { class: 'hint', 'data-wait': true, text: active.length < 2 ? 'Başlamak için bir kişi daha gerekir.' : 'Herkes hazırsa kurucu başlatır.' })
    );
}

function paintPlay(state) {
    const seconds = liveSeconds(state);
    app.append(
        header(state),
        el('section', { class: 'stage' }, [
            disc(state.room.letter || '?', seconds / state.room.roundSeconds, seconds <= 10),
            el('p', { class: 'meta', 'data-timer': true, text: `${seconds} sn` }),
            el('p', { class: 'phase', text: `Tur ${state.room.roundNumber} · oda ${state.room.code}` }),
        ]),
        el('div', { class: 'fields' }, CATEGORIES.map(([key, label]) => field(state, key, label))),
        el('p', { class: 'hint', text: 'Cevap bu harfle başlamalı. Süre bitince kutular kilitlenir.' }),
        el('div', { class: 'actions' }, [
            el('button', { class: 'btn stop', type: 'button', text: 'Dur', onclick: onStop }),
        ])
    );
}

function paintScore(state) {
    const finished = state.room.status === 'finished';
    const seconds = 0;
    app.append(
        header(state),
        el('section', { class: 'stage' }, [
            disc(state.room.letter || '?', seconds, false),
            el('p', { class: 'phase', 'data-phase': true, text: phaseText(state) }),
        ]),
        sheetTable(state),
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
    const input = el('input', {
        type: 'text',
        maxlength: '40',
        value: state.myAnswers[key] || '',
        autocomplete: 'off',
        'aria-label': label,
    });
    input.addEventListener('input', () => scheduleSave(key, input.value));
    return el('label', { class: 'field' }, [el('span', { text: label }), input]);
}

function roster(players) {
    return players.map((player) => el('span', {
        class: 'chip',
        text: player.isHost ? `${player.displayName} · kurucu` : player.displayName,
    }));
}

function phaseText(state) {
    if (state.room.status === 'finished') return winnerText(state);
    if (state.room.stoppedBy) return `${state.room.stoppedBy} dur dedi.`;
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
        actions.push(el('button', { class: 'btn ghost', type: 'button', text: 'Oyunu bitir', onclick: onFinish }));
    }
    if (finished) {
        actions.push(el('button', { class: 'btn', type: 'button', text: 'Yeni oda kur', onclick: onLeave }));
    }
    return actions;
}

function sheetTable(state) {
    const head = el('tr', {}, [
        el('th', { class: 'who', text: '' }),
        ...CATEGORIES.map(([, label]) => el('th', { text: label })),
        el('th', { text: 'Tur' }),
        el('th', { text: 'Puan' }),
    ]);
    const bodyRows = (state.sheet?.rows || []).map((row) => {
        const cells = CATEGORIES.map(([key]) => sheetCell(state, row, key));
        return el('tr', {}, [
            el('td', { class: 'who', text: row.displayName }),
            ...cells,
            el('td', {}, [el('p', { class: 'pts', text: String(row.roundPoints) })]),
            el('td', {}, [el('p', { class: 'answer', text: String(row.totalPoints) })]),
        ]);
    });
    return el('div', { class: 'sheet-wrap', 'data-sheet': true }, [
        el('table', { class: 'sheet' }, [el('thead', {}, [head]), el('tbody', {}, bodyRows)]),
    ]);
}

function sheetCell(state, row, key) {
    const cell = row.cells[key];
    const children = [
        el('p', { class: 'answer', text: cell.value || '—' }),
        el('p', { class: 'pts' }, [
            document.createTextNode(''),
            el('strong', { text: String(cell.points) }),
        ]),
    ];
    if (cell.invalid) children.push(el('p', { class: 'note', text: 'İtirazlı' }));
    else if (cell.value && !cell.acceptable) children.push(el('p', { class: 'note', text: 'Harf uymuyor' }));
    if (state.player.isHost && state.room.status === 'scoring' && cell.value) {
        children.push(el('button', {
            class: 'cell-btn',
            type: 'button',
            text: cell.invalid ? 'Geri al' : 'Geçersiz',
            onclick: () => onInvalid(row.playerId, key, !cell.invalid),
        }));
    }
    return el('td', {}, children);
}

function patch(state) {
    const rosterNode = app.querySelector('[data-roster]');
    if (rosterNode) {
        const active = state.players.filter((player) => player.isActive);
        rosterNode.replaceChildren(...roster(active));
        const start = app.querySelector('[data-start]');
        const wait = app.querySelector('[data-wait]');
        if (start) start.disabled = active.length < 2;
        if (wait) wait.textContent = active.length < 2 ? 'Başlamak için bir kişi daha gerekir.' : 'Herkes hazırsa kurucu başlatır.';
    }
    paintClock(state);
    if (state.sheet) {
        const sig = JSON.stringify(state.sheet);
        if (sig !== sheetSig) {
            const holder = app.querySelector('[data-sheet]');
            const phase = app.querySelector('[data-phase]');
            if (phase) phase.textContent = phaseText(state);
            if (holder) holder.replaceWith(sheetTable(state));
            sheetSig = sig;
        }
    }
}

function paintClock(state) {
    if (!state.player || state.room.status !== 'playing') return;
    const seconds = liveSeconds(state);
    const timer = app.querySelector('[data-timer]');
    const arc = app.querySelector('[data-arc]');
    if (timer) timer.textContent = `${seconds} sn`;
    if (arc) {
        const progress = state.room.roundSeconds ? seconds / state.room.roundSeconds : 0;
        arc.style.setProperty('--p', String(Math.max(0, Math.min(1, progress))));
        arc.classList.toggle('is-late', seconds <= 10);
    }
    if (seconds <= 0 && nudgedRound !== state.room.roundNumber) {
        nudgedRound = state.room.roundNumber;
        poll();
    }
}

function scheduleSave(category, value) {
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

async function onStop() {
    try {
        showToast('');
        render(await api('/api/rooms/stop', { method: 'POST', body: '{}' }));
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
