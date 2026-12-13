/* Rush AI agent — one agent answer: steps, live reply, confirmations (thinking stays hidden). */
(function (RA) {
  'use strict';
  const { el, t } = RA;

  class Turn {
    constructor(chat) {
      this.chat = chat;
      this.text = '';
      this.started = Date.now();
      this.hideThinking = chat.cfg.hideThinking !== false;
      this.node = el('div', 'ra-msg ra-agent');
      const avatar = el('div', 'ra-avatar');
      avatar.innerHTML = '<span>✦</span>';
      this.body = el('div', 'ra-body');
      this.think = el('details', 'ra-think');
      this.think.hidden = true;
      this.think.open = false;
      this.thinkLabel = el('summary', 'ra-think-label', t('thinking'));
      this.thinkText = el('div', 'ra-think-text');
      this.thinkText.dir = 'auto';
      this.think.append(this.thinkLabel, this.thinkText);
      this.steps = el('ol', 'ra-steps');
      this.typing = el('div', 'ra-typing');
      this.typing.innerHTML = '<i></i><i></i><i></i>';
      this.reply = el('div', 'ra-reply ra-md');
      this.reply.dir = 'auto';
      this.actions = el('div', 'ra-actions');
      this.meta = el('div', 'ra-meta');
      this.body.append(this.think, this.steps, this.typing, this.reply, this.actions, this.meta);
      this.node.append(avatar, this.body);
    }

    thinking(delta) {
      if (this.hideThinking) return;
      this.think.hidden = false;
      this.thinkText.textContent += delta;
      this.chat.scroll();
    }

    tool(data) {
      this.finishStep();
      this.clearTyping();
      this.text = '';
      this.reply.innerHTML = '';
      const kind = data.kind || 'action';
      const li = el('li', 'ra-step is-active ra-kind-' + kind);
      li.append(el('span', 'ra-step-icon', RA.stepIcon(kind)), el('span', 'ra-step-text', RA.stepText(kind, data.query, data.tool)),
        el('span', 'ra-step-secs'));
      this.steps.append(li);
      this.active = li;
      this.chat.scroll();
    }

    working(seconds) {
      if (this.active) this.active.querySelector('.ra-step-secs').textContent = seconds + (RA.lang() === 'ar' ? ' ث' : 's');
    }

    finishStep() {
      if (!this.active) return;
      this.active.classList.remove('is-active');
      this.active.classList.add('is-done');
      this.active = null;
    }

    clearTyping() {
      this.typing.hidden = true;
      this.typing.remove();
      this.reply.querySelectorAll('.ra-caret').forEach((n) => n.remove());
    }

    delta(text) {
      this.finishStep();
      this.typing.hidden = true;
      this.collapseThinking();
      this.text += text;
      if (!this.frame) {
        this.frame = requestAnimationFrame(() => {
          this.frame = null;
          this.reply.innerHTML = RA.renderMarkdown(this.text) + '<span class="ra-caret"></span>';
          this.chat.scroll();
        });
      }
    }

    collapseThinking() {
      if (this.hideThinking) {
        this.think.hidden = true;
        this.thinkText.textContent = '';
        return;
      }
      if (this.think.hidden || this.collapsed) return;
      this.collapsed = true;
      this.think.open = false;
      this.thinkLabel.textContent = t('thought', { s: Math.max(1, Math.round((Date.now() - this.started) / 1000)) });
    }

    confirm(data) {
      this.clearTyping();
      const card = el('div', 'ra-confirm');
      card.append(el('div', 'ra-confirm-title', '⚠️ ' + t('confirmTitle')), el('div', 'ra-confirm-tool', RA.toolName(data.tool)));
      const list = el('dl', 'ra-confirm-args');
      Object.entries(data.arguments || {}).forEach(([k, v]) => {
        list.append(el('dt', '', k.replace(/_/g, ' ')), el('dd', '', typeof v === 'object' ? JSON.stringify(v) : String(v)));
      });
      const row = el('div', 'ra-confirm-buttons');
      const yes = el('button', 'ra-btn ra-btn-primary', t('confirm'));
      const no = el('button', 'ra-btn ra-btn-ghost', t('decline'));
      yes.type = no.type = 'button';
      const answer = (accept) => {
        yes.disabled = no.disabled = true;
        card.classList.add(accept ? 'is-accepted' : 'is-declined');
        row.replaceChildren(el('span', 'ra-confirm-done', accept ? '✓ ' + t('confirmed') : '✕ ' + t('declined')));
        this.chat.answer(data.id, accept);
      };
      yes.onclick = () => answer(true);
      no.onclick = () => answer(false);
      row.append(yes, no);
      card.append(list, row);
      this.actions.append(card);
      this.chat.scroll();
    }

    done(data) {
      this.finishStep();
      if (this.frame) cancelAnimationFrame(this.frame);
      this.frame = null;
      this.clearTyping();
      this.collapseThinking();
      const finalText = data.reply != null ? data.reply : this.text;
      this.text = finalText || '';
      this.reply.innerHTML = RA.renderMarkdown(this.text);
      this.reply.querySelectorAll('.ra-caret').forEach((n) => n.remove());
      this.setMeta(data.replyAt);
      if (data.status === 'failed') this.node.classList.add('is-failed');
      this.chat.scroll();
    }

    error(detail) {
      this.finishStep();
      this.clearTyping();
      const box = el('div', 'ra-error', '⚠️ ' + (detail || t('error')));
      const retry = el('button', 'ra-btn ra-btn-ghost ra-btn-sm', t('retry'));
      retry.type = 'button';
      retry.onclick = () => { box.remove(); this.chat.retry(); };
      box.append(retry);
      this.actions.append(box);
      this.chat.scroll();
    }

    setMeta(at) {
      this.at = at;
      this.meta.replaceChildren(el('span', '', RA.time(at)));
      const copy = el('button', 'ra-link', t('copy'));
      copy.type = 'button';
      copy.onclick = () => RA.copy(this.text, copy);
      this.meta.append(copy);
      if (at) {
        const reply = el('button', 'ra-link', '↩ ' + t('reply'));
        reply.type = 'button';
        reply.onclick = () => this.chat.setReplyTo({ at, text: this.text });
        this.meta.append(reply);
      }
    }

    /** A saved agent message from history. */
    static fromHistory(chat, item) {
      const turn = new Turn(chat);
      turn.clearTyping();
      turn.text = item.text || '';
      turn.reply.innerHTML = RA.renderMarkdown(turn.text);
      turn.setMeta(item.at);
      return turn;
    }
  }

  RA.Turn = Turn;
})(window.RushAgent = window.RushAgent || {});
