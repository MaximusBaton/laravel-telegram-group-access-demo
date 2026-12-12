@extends('layouts.page')

@section('title', 'Simulator')

@section('style')
    .intro { margin: -8px 0 18px; }
    .personas { display: flex; gap: 8px; margin-bottom: 16px; flex-wrap: wrap; }
    .personas button { border: 1px solid var(--line); background: var(--panel); border-radius: 999px; padding: 6px 16px; font: inherit; cursor: pointer; }
    .personas button.active { border-color: var(--accent); background: var(--accent-soft); color: var(--accent); font-weight: 600; }
    .grid { display: grid; grid-template-columns: minmax(0, 1.4fr) minmax(0, 1fr); gap: 16px; align-items: start; }
    @media (max-width: 860px) { .grid { grid-template-columns: 1fr; } }
    .panel h2 { font-size: 15px; margin: 0; padding: 12px 16px; border-bottom: 1px solid var(--line); display: flex; justify-content: space-between; gap: 8px; }
    .panel h2 small { font-weight: normal; color: var(--muted); }
    .chat { height: 460px; overflow-y: auto; padding: 16px; display: flex; flex-direction: column; gap: 8px; background: #eef1f5; }
    .bubble { max-width: 82%; padding: 8px 12px; border-radius: 12px; white-space: pre-wrap; word-wrap: break-word; }
    .bubble.you { align-self: flex-end; background: var(--accent); color: #fff; border-bottom-right-radius: 4px; }
    .bubble.bot { align-self: flex-start; background: var(--panel); border: 1px solid var(--line); border-bottom-left-radius: 4px; }
    .bubble.bot .buttons { display: flex; flex-direction: column; gap: 6px; margin-top: 8px; }
    .bubble.bot .buttons button { border: 1px solid var(--accent); background: var(--accent-soft); color: var(--accent); border-radius: 8px; padding: 6px 10px; font: inherit; cursor: pointer; }
    .event { align-self: center; font-size: 13px; color: var(--muted); background: #e2e6ec; border-radius: 999px; padding: 2px 12px; }
    .empty { margin: auto; color: var(--muted); text-align: center; }
    form.composer { display: flex; gap: 8px; padding: 12px 16px; border-top: 1px solid var(--line); }
    form.composer input { flex: 1; min-width: 0; border: 1px solid var(--line); border-radius: 8px; padding: 8px 10px; font: inherit; }
    .quick { display: flex; gap: 6px; flex-wrap: wrap; padding: 0 16px 12px; }
    .quick button { border: 1px solid var(--line); background: var(--panel); border-radius: 8px; padding: 4px 10px; font: inherit; font-size: 13px; cursor: pointer; }
    .section { padding: 12px 16px; border-bottom: 1px solid var(--line); }
    .section:last-child { border-bottom: 0; }
    .section h3 { margin: 0 0 8px; font-size: 13px; text-transform: uppercase; letter-spacing: .04em; color: var(--muted); }
    .members { list-style: none; margin: 0; padding: 0; }
    .members li { display: flex; justify-content: space-between; padding: 3px 0; }
    .members li.you { font-weight: 600; }
    .badge { display: inline-block; font-size: 12px; padding: 1px 8px; border-radius: 999px; background: #eceff3; color: var(--muted); }
    .badge.ok { background: var(--ok-soft); color: var(--ok); }
    .badge.warn { background: var(--warn-soft); color: var(--warn); }
    .badge.bad { background: var(--bad-soft); color: var(--bad); }
    .actions { display: flex; gap: 8px; flex-wrap: wrap; }
    .actions .button { padding: 5px 10px; font-size: 14px; }
    dl { display: grid; grid-template-columns: auto 1fr; gap: 2px 12px; margin: 0; }
    dt { color: var(--muted); }
    dd { margin: 0; }
    .try { padding: 12px 16px; margin-bottom: 16px; }
    .try h3 { margin: 0 0 6px; font-size: 13px; text-transform: uppercase; letter-spacing: .04em; color: var(--muted); }
    .try ol { margin: 0; padding-left: 20px; display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 4px 24px; }
    .personas .reset { margin-left: auto; border-radius: 8px; color: var(--muted); }
    .hint { margin: 6px 0 0; font-size: 13px; color: var(--muted); }
    .toast { position: fixed; bottom: 20px; left: 50%; transform: translateX(-50%); background: var(--bad); color: #fff; padding: 8px 16px; border-radius: 8px; display: none; }
@endsection

@section('body')
<div class="wrap">
    <div class="top">
        <h1>Simulator</h1>
        <nav><a href="{{ route('home') }}">Home</a><a href="{{ url('/admin') }}">Admin panel</a></nav>
    </div>
    <p class="intro muted">
        Play one of three fictional people. The simulator stands in for Telegram: it sends the bot the same updates
        Telegram would, to the same webhook. Nothing leaves this server.
    </p>

    @if ($seeded)
        <div class="panel try">
            <h3>Try this</h3>
            <ol>
                <li>As Anna, tap <b>Open link with {{ \App\Simulator\DemoCodes::JOIN }}</b>.</li>
                <li>Tap <b>Join the group</b> in the bot's reply.</li>
                <li>Switch to Alex and tap <b>Try Anna's invite link</b>: the bot declines.</li>
                <li>Back as Anna, tap <b>Expire now</b>: the bot removes her and tells her.</li>
                <li>Tap <b>Open link with {{ \App\Simulator\DemoCodes::RETURN }}</b>, then <b>Join the group</b> again.</li>
            </ol>
        </div>
    @endif

    @unless ($seeded)
        <div class="panel section">The demo group is missing. Run <code>php artisan migrate:fresh --seed</code> first.</div>
    @else
    <div class="personas" id="personas">
        @foreach ($personas as $key => $persona)
            <button type="button" data-persona="{{ $key }}">{{ $persona['first_name'] }}</button>
        @endforeach
        <button type="button" class="reset" id="reset" title="Anna, Alex, Maria and the two demo codes start over. Other data stays.">Reset simulation</button>
    </div>

    <div class="grid">
        <div class="panel">
            <h2><span>Chat with {{ '@'.$botUsername }}</span><small id="blocked-note"></small></h2>
            <div class="chat" id="chat"></div>
            <form class="composer" id="composer">
                <input id="text" autocomplete="off" placeholder="Write a message or paste a t.me link">
                <button class="button" type="submit">Send</button>
            </form>
            <div class="quick">
                <button type="button" data-say="/status">/status</button>
                <button type="button" data-say="/help">/help</button>
                @foreach ($codes as $code => $link)
                    <button type="button" data-link="{{ $link }}">Open link with {{ $code }}</button>
                @endforeach
            </div>
        </div>

        <div>
            <div class="panel">
                <h2><span id="group-title">Group</span><small>private group</small></h2>
                <div class="section">
                    <h3>In the group</h3>
                    <ul class="members" id="members"></ul>
                </div>
                <div class="section">
                    <h3>You</h3>
                    <div class="actions">
                        <button class="button secondary" type="button" id="anna-link">Try Anna's invite link</button>
                        <button class="button secondary" type="button" id="leave">Leave the group</button>
                        <button class="button secondary" type="button" id="block">Block the bot</button>
                    </div>
                    <p class="hint" id="anna-link-hint"></p>
                </div>
            </div>

            <div class="panel" style="margin-top:16px">
                <h2><span>Your access</span><small>in the bot's database</small></h2>
                <div class="section" id="access"></div>
                <div class="section">
                    <h3>Fast-forward</h3>
                    <p class="muted" style="margin:0 0 8px">Moves the end of your access and runs the scheduler's tasks.</p>
                    <div class="actions">
                        <button class="button secondary" type="button" data-forward="3d">3 days left</button>
                        <button class="button secondary" type="button" data-forward="1d">1 day left</button>
                        <button class="button secondary" type="button" data-forward="expired">Expire now</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
    @endunless
</div>
<div class="toast" id="toast"></div>

@if ($seeded)
<script>
(() => {
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const urls = {
        state: @json(route('simulator.state')),
        message: @json(route('simulator.message')),
        openLink: @json(route('simulator.open-link')),
        leave: @json(route('simulator.leave')),
        block: @json(route('simulator.block')),
        forward: @json(route('simulator.fast-forward')),
        reset: @json(route('simulator.reset')),
    };
    const $ = (id) => document.getElementById(id);
    let persona = localStorage.getItem('simulator-persona') || 'anna';
    let lastChat = '';
    let blocked = false;
    let annaLink = null;

    function el(tag, attrs = {}, text) {
        const node = document.createElement(tag);
        Object.entries(attrs).forEach(([key, value]) => node.setAttribute(key, value));
        if (text !== undefined) node.textContent = text;
        return node;
    }

    // The bot speaks Telegram HTML. Keep only the tags Telegram allows; everything else becomes text.
    function safeHtml(html) {
        const source = new DOMParser().parseFromString('<div>' + html + '</div>', 'text/html').body.firstChild;
        const target = el('div');
        (function copy(from, to) {
            from.childNodes.forEach((node) => {
                if (node.nodeType === Node.TEXT_NODE) {
                    to.appendChild(document.createTextNode(node.textContent));
                } else if (node.nodeType === Node.ELEMENT_NODE) {
                    const tag = node.tagName.toLowerCase();
                    const href = node.getAttribute('href') || '';
                    let copyNode = null;
                    if (['b', 'strong', 'i', 'em', 'u', 's', 'code', 'pre'].includes(tag)) copyNode = el(tag);
                    if (tag === 'a' && /^https?:\/\//.test(href)) copyNode = el('a', { href, target: '_blank', rel: 'noopener' });
                    if (copyNode) { copy(node, copyNode); to.appendChild(copyNode); } else { copy(node, to); }
                }
            });
        })(source, target);
        return target;
    }

    async function send(url, data = {}) {
        const response = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify({ persona, ...data }),
        });
        if (!response.ok) {
            const body = await response.json().catch(() => ({}));
            toast(body.message || 'Something went wrong (HTTP ' + response.status + ').');
        }
        await refresh();
    }

    function toast(text) {
        const box = $('toast');
        box.textContent = text;
        box.style.display = 'block';
        clearTimeout(toast.timer);
        toast.timer = setTimeout(() => { box.style.display = 'none'; }, 4000);
    }

    function openLink(url) {
        return send(urls.openLink, { url });
    }

    function renderChat(items) {
        const key = JSON.stringify(items);
        if (key === lastChat) return;
        lastChat = key;
        const chat = $('chat');
        chat.replaceChildren();
        if (items.length === 0) {
            chat.appendChild(el('div', { class: 'empty' }, 'No messages yet. Open a link with a code to start.'));
        }
        items.forEach((item) => {
            if (item.from === 'event') {
                chat.appendChild(el('div', { class: 'event' }, item.text));
            } else if (item.from === 'you') {
                chat.appendChild(el('div', { class: 'bubble you' }, item.text));
            } else {
                const bubble = el('div', { class: 'bubble bot' });
                bubble.appendChild(safeHtml(item.html));
                if (item.buttons.length) {
                    const buttons = el('div', { class: 'buttons' });
                    item.buttons.forEach((button) => {
                        const node = el('button', { type: 'button', title: button.url || '' }, button.text);
                        node.addEventListener('click', () => openLink(button.url));
                        buttons.appendChild(node);
                    });
                    bubble.appendChild(buttons);
                }
                chat.appendChild(bubble);
            }
        });
        chat.scrollTop = chat.scrollHeight;
    }

    function badge(text, kind) {
        return el('span', { class: 'badge ' + (kind || '') }, text);
    }

    function render(state) {
        document.querySelectorAll('#personas button').forEach((button) => {
            button.classList.toggle('active', button.dataset.persona === persona);
        });
        renderChat(state.chat);

        blocked = state.persona.blocked_bot;
        $('blocked-note').textContent = blocked ? 'You blocked this bot' : '';
        $('block').textContent = blocked ? 'Unblock the bot' : 'Block the bot';

        $('group-title').textContent = state.group.title;
        const members = $('members');
        members.replaceChildren();
        state.group.members.forEach((member) => {
            const row = el('li', member.you ? { class: 'you' } : {});
            row.appendChild(el('span', {}, member.name + (member.you ? ' (you)' : '')));
            if (member.role !== 'member') row.appendChild(badge(member.role === 'creator' ? 'owner' : 'admin'));
            members.appendChild(row);
        });
        $('leave').disabled = !state.group.you_are_in;

        // As if Anna forwarded the group link she got from the bot.
        annaLink = state.anna_invite_link;
        const annaButton = $('anna-link');
        annaButton.style.display = persona === 'anna' ? 'none' : '';
        annaButton.disabled = !annaLink || state.group.you_are_in;
        $('anna-link-hint').textContent = persona === 'anna' ? ''
            : !annaLink ? 'Anna has no invite link yet: as Anna, open the link with a code first.'
            : state.group.you_are_in ? '' : 'Asks to join with the group link the bot sent Anna.';

        const access = $('access');
        access.replaceChildren();
        if (!state.access) {
            access.appendChild(el('span', { class: 'muted' }, 'No access yet.'));
        } else {
            const list = el('dl');
            const kinds = { active: 'ok', expired: 'bad', revoked: 'bad', none: 'warn' };
            list.append(el('dt', {}, 'Status'), el('dd'));
            list.lastChild.appendChild(badge(state.access.status, kinds[state.access.status]));
            list.append(el('dt', {}, 'Ends'), el('dd', {}, state.access.lifetime ? 'Never (lifetime)' : (state.access.ends_at || '–')));
            list.append(el('dt', {}, 'In the group'), el('dd', {}, state.access.group_state.replace('_', ' ')));
            access.appendChild(list);
        }
    }

    async function refresh() {
        const response = await fetch(urls.state + '?persona=' + encodeURIComponent(persona), { headers: { Accept: 'application/json' } });
        if (response.ok) render(await response.json());
    }

    document.querySelectorAll('#personas button').forEach((button) => button.addEventListener('click', () => {
        persona = button.dataset.persona;
        localStorage.setItem('simulator-persona', persona);
        lastChat = '';
        refresh();
    }));
    $('composer').addEventListener('submit', (event) => {
        event.preventDefault();
        const text = $('text').value.trim();
        if (!text) return;
        $('text').value = '';
        /^https:\/\/t\.me\//.test(text) ? openLink(text) : send(urls.message, { text });
    });
    document.querySelectorAll('[data-say]').forEach((button) => button.addEventListener('click', () => send(urls.message, { text: button.dataset.say })));
    document.querySelectorAll('[data-link]').forEach((button) => button.addEventListener('click', () => openLink(button.dataset.link)));
    document.querySelectorAll('[data-forward]').forEach((button) => button.addEventListener('click', () => send(urls.forward, { to: button.dataset.forward })));
    $('leave').addEventListener('click', () => send(urls.leave));
    $('anna-link').addEventListener('click', () => annaLink && openLink(annaLink));
    $('reset').addEventListener('click', () => { lastChat = ''; send(urls.reset); });
    $('block').addEventListener('click', () => send(urls.block, { blocked: !blocked }));

    refresh();
    // Jobs run in the queue worker: keep the page up to date.
    setInterval(refresh, 1500);
})();
</script>
@endif
@endsection
