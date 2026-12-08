/* Rush AI agent — shared words, steps and small helpers. */
(function (RA) {
  'use strict';
  const words = {
    ar: {
      title: 'مساعد Rush الذكي', online: 'جاهز · يدير لوحة التحكم معك', thinking: 'يفكّر…', thought: 'فكّر لمدة {s} ث',
      knowledge: 'يراجع معلومات الشركة', web_search: 'يبحث على الويب', memory: 'يتذكر محادثاتكم السابقة',
      memory_update: 'يحدّث ما يتذكره عنك', verification: 'يتحقق من المستندات', action: 'ينجز طلبك',
      confirm: 'تأكيد', decline: 'رفض', confirmed: 'تم التأكيد', declined: 'تم الرفض', confirmTitle: 'هذا الإجراء يحتاج موافقتك',
      placeholder: 'اكتب رسالتك… (Enter للإرسال، Shift+Enter لسطر جديد)', send: 'إرسال', newChat: 'محادثة جديدة',
      chats: 'المحادثات', noChats: 'لا توجد محادثات بعد', older: 'تحميل الرسائل الأقدم', copy: 'نسخ', copied: 'تم النسخ',
      reply: 'رد', you: 'أنت', retry: 'أعد المحاولة', call: 'مكالمة صوتية', endCall: 'إنهاء', mute: 'كتم', unmute: 'إلغاء الكتم',
      listening: 'يستمع إليك…', speaking: 'يتحدث…', connecting: 'جارٍ الاتصال…', callEnded: 'انتهت المكالمة',
      needsHttps: 'المكالمة الصوتية تحتاج فتح اللوحة عبر HTTPS (أو localhost) حتى يسمح المتصفح بالميكروفون.',
      micDenied: 'لم يُسمح باستخدام الميكروفون.', hello: 'أهلًا {name} 👋', helloSub: 'أنا مساعدك لإدارة Rush: الطلبات، السائقون وفحص مستنداتهم، العملاء، التذاكر، السحوبات والعروض.',
      s1: 'ملخص أداء اليوم', s2: 'السائقون بانتظار الموافقة', s3: 'افحص مستندات السائقين المعلّقين', s4: 'الطلبات التي تنتظر سائقًا',
      s5: 'تذاكر الدعم المفتوحة', s6: 'طلبات السحب المعلّقة', error: 'حدث خطأ', toggle: 'إظهار/إخفاء المحادثات',
    },
    en: {
      title: 'Rush AI Agent', online: 'Ready · runs the dashboard with you', thinking: 'Thinking…', thought: 'Thought for {s}s',
      knowledge: 'Checking our information', web_search: 'Searching the web', memory: 'Remembering our earlier conversations',
      memory_update: 'Updating what I remember about you', verification: 'Checking the documents', action: 'Working on it',
      confirm: 'Confirm', decline: 'Decline', confirmed: 'Confirmed', declined: 'Declined', confirmTitle: 'This action needs your approval',
      placeholder: 'Write a message… (Enter to send, Shift+Enter for a new line)', send: 'Send', newChat: 'New chat',
      chats: 'Conversations', noChats: 'No conversations yet', older: 'Load older messages', copy: 'Copy', copied: 'Copied',
      reply: 'Reply', you: 'You', retry: 'Try again', call: 'Voice call', endCall: 'End', mute: 'Mute', unmute: 'Unmute',
      listening: 'Listening…', speaking: 'Speaking…', connecting: 'Connecting…', callEnded: 'Call ended',
      needsHttps: 'Voice calls need the dashboard on HTTPS (or localhost) so the browser allows the microphone.',
      micDenied: 'Microphone access was not allowed.', hello: 'Hi {name} 👋', helloSub: 'I help you run Rush: orders, drivers and their documents, customers, tickets, payouts and promos.',
      s1: "Today's performance summary", s2: 'Drivers waiting for approval', s3: 'Check the documents of pending drivers', s4: 'Orders waiting for a driver',
      s5: 'Open support tickets', s6: 'Pending payout requests', error: 'Something went wrong', toggle: 'Show/hide conversations',
    },
  };
  const icons = { knowledge: '📚', web_search: '🔎', memory: '🧠', memory_update: '✏️', verification: '📄', action: '⚙️' };
  const toolNames = {
    ar: {
      dashboard_overview: 'ملخص اللوحة', list_orders: 'قائمة الطلبات', get_order: 'تفاصيل الطلب', cancel_order: 'إلغاء طلب',
      list_drivers: 'قائمة السائقين', get_driver: 'بيانات سائق', check_driver_documents: 'فحص مستندات سائق', approve_driver: 'قبول سائق',
      reject_driver: 'رفض سائق', list_customers: 'العملاء', list_support_tickets: 'تذاكر الدعم', update_support_ticket: 'تحديث تذكرة',
      list_payout_requests: 'طلبات السحب', process_payout_request: 'معالجة طلب سحب', list_promo_codes: 'أكواد الخصم',
      create_promo_code: 'إنشاء كود خصم', set_promo_code_active: 'تفعيل/إيقاف كود', send_push_notification: 'إرسال إشعار',
    },
  };

  RA.lang = () => (document.documentElement.lang || 'en').toLowerCase().startsWith('ar') ? 'ar' : 'en';
  RA.t = (key, vars) => {
    let s = (words[RA.lang()] || words.en)[key] || words.en[key] || key;
    Object.entries(vars || {}).forEach(([k, v]) => { s = s.replace('{' + k + '}', v); });
    return s;
  };
  RA.stepIcon = (kind) => icons[kind] || icons.action;
  RA.stepText = (kind, query, tool) => {
    const k = icons[kind] ? kind : 'action';
    let s = RA.t(k);
    if ((k === 'web_search' || k === 'knowledge') && query) s += ': ' + query;
    if (k === 'action' && tool) s += ' · ' + RA.toolName(tool);
    return s + '…';
  };
  RA.toolName = (tool) => ((toolNames[RA.lang()] || {})[tool]) || String(tool || '').replace(/_/g, ' ');
  RA.el = (tag, cls, text) => {
    const n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text != null) n.textContent = text;
    return n;
  };
  RA.time = (at) => {
    const d = at ? new Date(at) : new Date();
    return isNaN(d) ? '' : d.toLocaleTimeString(RA.lang() === 'ar' ? 'ar-AE' : 'en-AE', { hour: '2-digit', minute: '2-digit' });
  };
  RA.day = (at) => {
    const d = new Date(at);
    return isNaN(d) ? '' : d.toLocaleDateString(RA.lang() === 'ar' ? 'ar-AE' : 'en-AE', { day: 'numeric', month: 'short' });
  };
  RA.copy = (text, node) => {
    navigator.clipboard?.writeText(text).then(() => {
      if (!node) return;
      node.classList.add('is-copied');
      const old = node.getAttribute('data-label');
      node.setAttribute('data-label', RA.t('copied'));
      setTimeout(() => { node.classList.remove('is-copied'); old ? node.setAttribute('data-label', old) : node.removeAttribute('data-label'); }, 1200);
    });
  };
  /** Reads a server-sent event stream and calls onEvent(name, data) for each event. */
  RA.readEvents = async (response, onEvent) => {
    const reader = response.body.pipeThrough(new TextDecoderStream()).getReader();
    let buffer = '';
    for (;;) {
      const { value, done } = await reader.read();
      if (done) break;
      buffer += value.replace(/\r\n/g, '\n');
      let end;
      while ((end = buffer.indexOf('\n\n')) >= 0) {
        const block = buffer.slice(0, end);
        buffer = buffer.slice(end + 2);
        const name = (block.match(/^event: ?(.*)$/m) || [])[1];
        const data = block.split('\n').filter((l) => l.startsWith('data:')).map((l) => l.replace(/^data: ?/, '')).join('\n');
        if (!name || !data) continue;
        try { onEvent(name.trim(), JSON.parse(data)); } catch (e) { /* ignore a broken event */ }
      }
    }
  };
})(window.RushAgent = window.RushAgent || {});
