/* Rush AI agent — voice call: the agent hears the admin and answers with its own voice. */
(function (RA) {
  'use strict';
  const { el, t } = RA;
  const WORKLET = `class Pcm16k extends AudioWorkletProcessor {
    constructor() { super(); this.step = sampleRate / 16000; this.t = 0; this.out = []; this.muted = false;
      this.port.onmessage = (e) => { this.muted = !!e.data.muted; }; }
    process([input]) {
      const s = input[0] || [];
      for (let i = 0; i < s.length; i++) {
        if ((this.t += 1) >= this.step) { this.t -= this.step; const v = this.muted ? 0 : Math.max(-1, Math.min(1, s[i]));
          this.out.push(v < 0 ? v * 32768 : v * 32767); }
      }
      if (this.out.length >= 640) { this.port.postMessage(new Int16Array(this.out).buffer); this.out = []; }
      return true;
    }
  }
  registerProcessor('pcm16k', Pcm16k);`;

  class Voice {
    constructor(chat) {
      this.chat = chat;
      this.box = chat.root.querySelector('.ra-call');
      this.status = this.box.querySelector('.ra-call-status');
      this.step = this.box.querySelector('.ra-call-step');
      this.captions = this.box.querySelector('.ra-call-captions');
      this.sheet = this.box.querySelector('.ra-call-confirm');
      this.muteBtn = this.box.querySelector('[data-call-mute]');
      this.box.querySelector('[data-call-end]').onclick = () => this.hangUp();
      this.muteBtn.onclick = () => this.toggleMute();
      // Composer mic uses chat.actionBtn click; keep legacy [data-call-start] for any leftover buttons.
      chat.root.querySelectorAll('[data-call-start]').forEach((b) => {
        if (b.matches('[data-composer-action]')) return;
        b.onclick = () => this.start();
      });
    }

    setState(state, text) {
      this.box.dataset.state = state;
      this.status.textContent = text;
    }

    async start() {
      if (this.ws) return;
      if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia) { alert(t('needsHttps')); return; }
      this.box.hidden = false;
      this.captions.replaceChildren();
      this.step.textContent = '';
      this.setState('connecting', t('connecting'));
      this.speaker = new AudioContext();
      this.playAt = 0;
      this.playing = new Set();
      try {
        this.stream = await navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true } });
      } catch (e) {
        this.cleanup();
        alert(t('micDenied'));
        return;
      }
      const res = await fetch(this.chat.cfg.routes.voice, {
        method: 'POST', headers: this.chat.headers(true), credentials: 'same-origin',
        body: JSON.stringify({ conversationId: this.chat.conversationId }),
      });
      const session = await res.json().catch(() => ({}));
      if (!res.ok || !session.url) { this.cleanup(); alert(session.detail || t('error')); return; }
      if (session.conversationId) this.chat.conversationId = session.conversationId;
      this.open(session);
    }

    open(session) {
      const ws = new WebSocket(session.url);
      this.ws = ws;
      ws.binaryType = 'arraybuffer';
      ws.onopen = () => ws.send(JSON.stringify({ type: 'start', ticket: session.ticket }));
      ws.onmessage = ({ data }) => (data instanceof ArrayBuffer ? this.play(data) : this.event(JSON.parse(data)));
      ws.onclose = () => this.cleanup();
    }

    event(e) {
      switch (e.type) {
        case 'ready':
          if (e.conversationId) this.chat.conversationId = e.conversationId;
          this.ws.send(JSON.stringify({ type: 'greet', language: RA.lang() }));
          this.microphone();
          this.setState('listening', t('listening'));
          break;
        case 'transcript': this.caption(e.role, e.text || ''); break;
        case 'tool': this.step.textContent = RA.stepIcon(e.kind) + ' ' + RA.stepText(e.kind, null, e.tool); break;
        case 'interrupted': this.stopPlayback(); this.setState('listening', t('listening')); break;
        case 'turn_complete': this.step.textContent = ''; break;
        case 'confirmation_required': this.confirm(e); break;
        case 'session_ending': this.step.textContent = '⏳ ' + t('callEnded'); break;
        case 'error': this.step.textContent = '⚠️ ' + (e.detail || t('error')); break;
      }
    }

    play(pcm) {
      const samples = new Int16Array(pcm);
      if (!samples.length || !this.speaker) return;
      const buffer = this.speaker.createBuffer(1, samples.length, 24000);
      const ch = buffer.getChannelData(0);
      for (let i = 0; i < samples.length; i++) ch[i] = samples[i] / 32768;
      const src = this.speaker.createBufferSource();
      src.buffer = buffer;
      src.connect(this.speaker.destination);
      this.playAt = Math.max(this.playAt, this.speaker.currentTime + 0.02);
      src.start(this.playAt);
      this.playAt += buffer.duration;
      this.playing.add(src);
      this.setState('speaking', t('speaking'));
      src.onended = () => {
        this.playing.delete(src);
        if (!this.playing.size && this.ws) this.setState('listening', t('listening'));
      };
    }

    stopPlayback() {
      this.playing?.forEach((s) => { try { s.stop(); } catch (e) { /* already stopped */ } });
      this.playing?.clear();
      this.playAt = 0;
    }

    async microphone() {
      this.mic = new AudioContext();
      const url = URL.createObjectURL(new Blob([WORKLET], { type: 'application/javascript' }));
      await this.mic.audioWorklet.addModule(url);
      this.capture = new AudioWorkletNode(this.mic, 'pcm16k');
      this.capture.port.onmessage = ({ data }) => this.ws?.readyState === WebSocket.OPEN && this.ws.send(data);
      const source = this.mic.createMediaStreamSource(this.stream);
      const meter = this.mic.createAnalyser();
      meter.fftSize = 256;
      source.connect(meter);
      source.connect(this.capture);
      const levels = new Uint8Array(meter.frequencyBinCount);
      const tick = () => {
        if (!this.mic) return;
        meter.getByteFrequencyData(levels);
        const level = levels.reduce((a, b) => a + b, 0) / levels.length / 255;
        this.box.style.setProperty('--level', this.muted ? 0 : Math.min(1, level * 2.5).toFixed(2));
        requestAnimationFrame(tick);
      };
      tick();
    }

    toggleMute() {
      this.muted = !this.muted;
      this.capture?.port.postMessage({ muted: this.muted });
      if (this.muted) this.ws?.send(JSON.stringify({ type: 'mic_off' }));
      this.muteBtn.textContent = this.muted ? '🔇 ' + t('unmute') : '🎙️ ' + t('mute');
      this.box.classList.toggle('is-muted', this.muted);
    }

    caption(role, text) {
      const last = this.captions.lastElementChild;
      if (last && last.dataset.role === role) last.textContent += text;
      else {
        const line = el('p', 'ra-caption ra-caption-' + role, text);
        line.dataset.role = role;
        line.dir = 'auto';
        this.captions.append(line);
      }
      this.captions.scrollTop = this.captions.scrollHeight;
    }

    confirm({ id, tool, arguments: args }) {
      this.sheet.hidden = false;
      this.sheet.querySelector('.ra-call-confirm-tool').textContent = RA.toolName(tool);
      const list = this.sheet.querySelector('dl');
      list.replaceChildren();
      Object.entries(args || {}).forEach(([k, v]) => list.append(el('dt', '', k.replace(/_/g, ' ')), el('dd', '', String(v))));
      const answer = (accept) => { this.sheet.hidden = true; this.ws?.send(JSON.stringify({ type: 'confirm', id, accept })); };
      this.sheet.querySelector('[data-yes]').onclick = () => answer(true);
      this.sheet.querySelector('[data-no]').onclick = () => answer(false);
    }

    hangUp() { if (this.ws) this.ws.close(1000, 'hang up'); else this.cleanup(); }

    cleanup() {
      const id = this.chat.conversationId;
      const hadCall = !!this.ws;
      this.ws = null;
      this.stream?.getTracks().forEach((tr) => tr.stop());
      this.stopPlayback();
      this.mic?.close().catch(() => {});
      this.speaker?.close().catch(() => {});
      this.mic = this.speaker = this.stream = this.capture = null;
      this.muted = false;
      this.box.classList.remove('is-muted');
      this.muteBtn.textContent = '🎙️ ' + t('mute');
      this.sheet.hidden = true;
      this.box.hidden = true;
      if (hadCall && id) { this.chat.open(id); this.chat.loadConversations(); }
    }
  }

  RA.Voice = Voice;
})(window.RushAgent = window.RushAgent || {});
