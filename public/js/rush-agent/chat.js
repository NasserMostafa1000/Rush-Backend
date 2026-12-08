/* Rush AI agent — the conversation: sending, streaming, history and the conversation list. */
(function (RA) {
  'use strict';
  const { el, t } = RA;

  class Chat {
    constructor(root) {
      this.root = root;
      this.cfg = JSON.parse(root.dataset.config || '{}');
      this.log = root.querySelector('.ra-log');
      this.input = root.querySelector('.ra-input');
      this.sendBtn = root.querySelector('.ra-send');
      this.replyBar = root.querySelector('.ra-replying');
      this.list = root.querySelector('.ra-list');
      this.conversationId = null;
      this.busy = false;
      this.replyTo = null;
      this.bind();
      this.welcome();
      this.loadConversations();
    }

    headers(json) {
      const h = { 'X-CSRF-TOKEN': this.cfg.csrf, 'X-Requested-With': 'XMLHttpRequest', Accept: json ? 'application/json' : 'text/event-stream' };
      if (json !== null) h['Content-Type'] = 'application/json';
      return h;
    }

    bind() {
      this.root.querySelector('.ra-composer').addEventListener('submit', (e) => { e.preventDefault(); this.submit(); });
      this.input.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); this.submit(); }
      });
      this.input.addEventListener('input', () => this.grow());
      this.root.querySelectorAll('[data-new-chat]').forEach((b) => b.addEventListener('click', () => this.reset()));
      this.root.querySelector('[data-toggle-side]')?.addEventListener('click', () => this.root.classList.toggle('is-side-open'));
      this.replyBar.querySelector('button').addEventListener('click', () => this.setReplyTo(null));
      this.root.addEventListener('click', (e) => {
        const c = e.target.closest('[data-copy]');
        if (c) RA.copy(c.getAttribute('data-copy'), c);
        const s = e.target.closest('[data-suggest]');
        if (s) { this.input.value = s.textContent.trim(); this.submit(); }
      });
    }

    grow() {
      this.input.style.height = 'auto';
      this.input.style.height = Math.min(this.input.scrollHeight, 180) + 'px';
    }

    scroll() {
      const near = this.log.scrollHeight - this.log.scrollTop - this.log.clientHeight < 160;
      if (near || this.busy) this.log.scrollTop = this.log.scrollHeight;
    }

    welcome() {
      const box = el('div', 'ra-welcome');
      const orb = el('div', 'ra-orb ra-orb-lg');
      box.append(orb, el('h2', '', t('hello', { name: this.cfg.name || '' })), el('p', '', t('helloSub')));
      const grid = el('div', 'ra-suggest');
      ['s1', 's2', 's3', 's4', 's5', 's6'].forEach((k) => {
        const b = el('button', 'ra-suggest-item', t(k));
        b.type = 'button';
        b.dataset.suggest = '1';
        grid.append(b);
      });
      box.append(grid);
      this.log.replaceChildren(box);
    }

    reset() {
      this.conversationId = null;
      this.setReplyTo(null);
      this.welcome();
      this.markActive();
      this.input.focus();
    }

    setReplyTo(message) {
      this.replyTo = message;
      this.replyBar.hidden = !message;
      this.replyBar.querySelector('span').textContent = message ? '↩ ' + message.text.slice(0, 140) : '';
      if (message) this.input.focus();
    }

    userBubble(text, at, quote) {
      this.log.querySelector('.ra-welcome')?.remove();
      const node = el('div', 'ra-msg ra-user');
      const body = el('div', 'ra-body');
      if (quote) body.append(el('div', 'ra-quote', quote.text ? quote.text.slice(0, 160) : ''));
      const bubble = el('div', 'ra-bubble', text);
      bubble.dir = 'auto';
      const meta = el('div', 'ra-meta');
      meta.append(el('span', '', RA.time(at)));
      body.append(bubble, meta);
      node.append(body);
      node.dataset.at = at || '';
      this.log.append(node);
      return node;
    }

    submit() {
      const text = this.input.value.trim();
      if (!text || this.busy) return;
      this.input.value = '';
      this.grow();
      const body = { message: text };
      if (this.replyTo) body.replyTo = { at: this.replyTo.at };
      this.lastSent = this.userBubble(text, null, this.replyTo);
      this.lastBody = body;
      this.setReplyTo(null);
      this.stream(body);
    }

    answer(id, accept) { this.stream({ confirmation: { id, accept } }); }

    retry() { if (this.lastBody) this.stream(this.lastBody); }

    async stream(body) {
      if (this.busy) return;
      this.busy = true;
      this.root.classList.add('is-busy');
      this.log.querySelector('.ra-welcome')?.remove();
      const turn = new RA.Turn(this);
      this.log.append(turn.node);
      this.scroll();
      try {
        const res = await fetch(this.cfg.routes.chat, {
          method: 'POST', headers: this.headers(false), credentials: 'same-origin',
          body: JSON.stringify({ ...body, conversationId: this.conversationId }),
        });
        if (!res.ok || !(res.headers.get('content-type') || '').includes('event-stream')) {
          const problem = await res.json().catch(() => ({}));
          if (res.ok && problem.reply != null) this.finish(turn, problem);
          else turn.error(problem.detail || problem.message || t('error') + ' (' + res.status + ')');
        } else {
          await RA.readEvents(res, (name, data) => {
            if (name === 'thinking') turn.thinking(data.delta || '');
            else if (name === 'tool') turn.tool(data);
            else if (name === 'working') turn.working(data.seconds);
            else if (name === 'text') turn.delta(data.delta || '');
            else if (name === 'confirmation_required') turn.pendingConfirm = data;
            else if (name === 'done') this.finish(turn, data);
            else if (name === 'error') turn.error(data.detail);
          });
        }
      } catch (e) {
        turn.error(e.message);
      } finally {
        this.busy = false;
        this.root.classList.remove('is-busy');
        this.input.focus();
      }
    }

    finish(turn, data) {
      const isNew = !this.conversationId;
      if (data.conversationId) this.conversationId = data.conversationId;
      if (this.lastSent && data.messageAt) {
        this.lastSent.dataset.at = data.messageAt;
        this.lastSent.querySelector('.ra-meta span').textContent = RA.time(data.messageAt);
        const at = data.messageAt;
        const text = this.lastSent.querySelector('.ra-bubble').textContent;
        const reply = el('button', 'ra-link', '↩ ' + t('reply'));
        reply.type = 'button';
        reply.onclick = () => this.setReplyTo({ at, text });
        this.lastSent.querySelector('.ra-meta').append(reply);
        this.lastSent = null;
      }
      turn.done(data);
      const pending = data.confirmation || turn.pendingConfirm;
      if (data.status === 'waiting_for_confirmation' && pending) turn.confirm(pending);
      if (isNew) this.loadConversations();
    }

    async loadConversations() {
      try {
        const res = await fetch(this.cfg.routes.conversations, { headers: this.headers(true), credentials: 'same-origin' });
        const page = await res.json();
        if (!res.ok) throw new Error(page.detail);
        this.renderList(page.items || []);
      } catch (e) {
        this.list.replaceChildren(el('div', 'ra-list-empty', e.message || t('noChats')));
      }
    }

    renderList(items) {
      if (!items.length) { this.list.replaceChildren(el('div', 'ra-list-empty', t('noChats'))); return; }
      this.list.replaceChildren(...items.map((c) => {
        const b = el('button', 'ra-list-item');
        b.type = 'button';
        b.dataset.id = c.conversationId;
        b.append(el('span', 'ra-list-title', c.firstMessage || '…'), el('span', 'ra-list-sub', c.lastReply || ''),
          el('span', 'ra-list-date', RA.day(c.updatedAt || c.lastMessageAt || c.createdAt)));
        b.querySelector('.ra-list-title').dir = b.querySelector('.ra-list-sub').dir = 'auto';
        b.onclick = () => { this.root.classList.remove('is-side-open'); this.open(c.conversationId); };
        return b;
      }));
      this.markActive();
    }

    markActive() {
      this.list.querySelectorAll('.ra-list-item').forEach((b) => b.classList.toggle('is-active', b.dataset.id === this.conversationId));
    }

    async open(id, page = 1) {
      if (this.busy) return;
      const url = this.cfg.routes.messages.replace('__ID__', encodeURIComponent(id)) + '?page=' + page;
      const res = await fetch(url, { headers: this.headers(true), credentials: 'same-origin' });
      const data = await res.json().catch(() => ({}));
      if (!res.ok) return;
      if (page === 1) { this.conversationId = id; this.log.replaceChildren(); this.markActive(); }
      const nodes = (data.items || []).map((m) => this.historyNode(m));
      const first = this.log.firstChild;
      this.log.querySelector('.ra-older')?.remove();
      nodes.forEach((n) => this.log.insertBefore(n, page === 1 ? null : first));
      if (data.hasMore) {
        const more = el('button', 'ra-older', t('older'));
        more.type = 'button';
        more.onclick = () => this.open(id, page + 1);
        this.log.prepend(more);
      }
      if (page === 1) this.log.scrollTop = this.log.scrollHeight;
    }

    historyNode(m) {
      if (m.role === 'agent' || m.role === 'assistant') return RA.Turn.fromHistory(this, m).node;
      if (m.role === 'customer' || m.role === 'user') {
        const node = this.userBubble(m.text || '', m.at, m.replyTo);
        node.remove();
        return node;
      }
      return el('div', 'ra-system', m.text || '');
    }
  }

  RA.Chat = Chat;
})(window.RushAgent = window.RushAgent || {});
